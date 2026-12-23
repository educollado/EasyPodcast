<?php

declare(strict_types=1);

require_once __DIR__ . '/view_helpers.php';
require_once __DIR__ . '/public_episode_helpers.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/scheduler.php';

/**
 * Intenta extraer {year, month, slug} de un enlace en formato /YYYY/MM/slug.
 *
 * @return ?array{year:string, month:string, slug:string}
 */
function extractEpisodeRouteFromLink(?string $link): ?array
{
    $raw = trim((string) $link);
    if ($raw === '') {
        return null;
    }

    $path = (string) parse_url($raw, PHP_URL_PATH);
    if ($path === '') {
        return null;
    }

    if (preg_match('#^/(?:[a-z0-9-]+/)?([0-9]{4})/([0-9]{2})/([a-z0-9-]+)/?$#', $path, $matches) !== 1) {
        return null;
    }

    return [
        'year'  => $matches[1],
        'month' => $matches[2],
        'slug'  => $matches[3],
    ];
}

/**
 * Comprueba si una fila de episodio corresponde a la ruta /YYYY/MM/slug solicitada.
 *
 * Regla:
 * - Si el enlace guardado contiene una ruta válida /YYYY/MM/slug, se usa como fuente de verdad.
 * - Si no hay enlace válido, se usa fallback por pub_date + slug del título.
 */
function episodeMatchesRoute(array $row, string $year, string $month, string $slug): bool
{
    $routeFromLink = extractEpisodeRouteFromLink((string) ($row['link'] ?? ''));
    if ($routeFromLink !== null) {
        return $routeFromLink['year'] === $year
            && $routeFromLink['month'] === $month
            && $routeFromLink['slug'] === $slug;
    }

    $pubDate = trim((string) ($row['pub_date'] ?? ''));
    if ($pubDate === '') {
        return false;
    }

    $ts = strtotime($pubDate);
    if ($ts === false) {
        return false;
    }

    if (date('Y', $ts) !== $year || date('m', $ts) !== $month) {
        return false;
    }

    return slugify((string) ($row['title'] ?? '')) === $slug;
}

/**
 * Carga el podcast y el episodio resolviendo la URL amigable /YYYY/MM/slug.
 * Devuelve httpStatus 404 si el episodio no existe o los parámetros son inválidos,
 * y 500 en caso de error de BD. El dispatcher debe llamar a http_response_code().
 * Si $allowUnpublished es true también busca entre episodios no publicados (solo para admin).
 *
 * @return array{podcast:?array, episode:?array, error:string, httpStatus:int}
 */
function loadEpisodeData(string $dbPath, string $year, string $month, string $slug, bool $allowUnpublished = false): array
{
    $podcast = null;
    $episode = null;
    $error = '';
    $httpStatus = 200;

    // Valida parámetros de ruta al inicio para devolver 404 consistente.
    if (!preg_match('/^\d{4}$/', $year) || !preg_match('/^\d{2}$/', $month) || !preg_match('/^[a-z0-9-]+$/', $slug)) {
        return ['podcast' => null, 'episode' => null, 'error' => __('Capítulo no encontrado.'), 'httpStatus' => 404];
    }

    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        try {
            publishScheduledEpisodesAndRefresh($pdo);
        } catch (Throwable $e) {
            // Silencioso: el detalle debe seguir cargando aunque falle el scheduler.
        }

        $podcast = activePodcast($pdo);
        $podcastId = (int) ($podcast['id'] ?? 0);

        $statusClause = $allowUnpublished
            ? "status IN ('published', 'draft', 'scheduled')"
            : "status = 'published'";

        // Fast path: búsqueda por link indexado (O(log n)).
        // Cubre rutas relativas (/YYYY/MM/slug) y URLs absolutas (...host.../YYYY/MM/slug),
        // ya que buildEpisodePublicLink guarda el link con dominio completo.
        $linkPath = "/$year/$month/$slug";
        $fastStmt = $pdo->prepare(
            "SELECT * FROM episodes WHERE podcast_id = :podcast_id AND (link = :link OR link LIKE :suffix) AND $statusClause LIMIT 1"
        );
        $fastStmt->execute([':podcast_id' => $podcastId, ':link' => $linkPath, ':suffix' => '%' . $linkPath]);
        $episode = $fastStmt->fetch() ?: null;

        // Fallback legacy: episodios sin link (importados antes de que se guardara la ruta).
        // Se filtra por pub_date en SQL y se resuelve el slug exacto en PHP.
        if ($episode === null) {
            $fallbackStmt = $pdo->prepare(
                "SELECT *
                 FROM episodes
                 WHERE podcast_id = :podcast_id AND $statusClause
                   AND (link IS NULL OR TRIM(link) = '')
                   AND strftime('%Y', pub_date) = :year
                   AND strftime('%m', pub_date) = :month
                 ORDER BY datetime(pub_date) DESC, id DESC"
            );
            $fallbackStmt->execute([':podcast_id' => $podcastId, ':year' => $year, ':month' => $month]);
            foreach ($fallbackStmt->fetchAll() as $row) {
                if (episodeMatchesRoute($row, $year, $month, $slug)) {
                    $episode = $row;
                    break;
                }
            }
        }

        if (!$episode) {
            $error = __('Capítulo no encontrado.');
            $httpStatus = 404;
        }
    } catch (Throwable $e) {
        $error = __('No se pudo cargar el capítulo: %s', publicAppError($e, basename(__FILE__)));
        $httpStatus = 500;
    }

    return compact('podcast', 'episode', 'error', 'httpStatus');
}

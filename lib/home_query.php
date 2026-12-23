<?php

declare(strict_types=1);

require_once __DIR__ . '/scheduler.php';
require_once __DIR__ . '/i18n.php';

/**
 * Carga los datos de la portada: podcast, episodios publicados paginados y metadatos de paginación.
 * Si hay error de BD devuelve la clave 'error' con el mensaje; el resto de claves quedan en sus valores por defecto.
 *
 * @return array{podcast:?array, episodes:array, page:int, perPage:int, totalEpisodes:int, totalPages:int, error:string}
 */
function loadHomeData(string $dbPath, int $requestedPage): array
{
    $podcast = null;
    $episodes = [];
    $error = '';
    $page = $requestedPage;
    $perPage = 20;
    $totalEpisodes = 0;
    $totalPages = 1;

    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        try {
            publishScheduledEpisodesAndRefresh($pdo);
        } catch (Throwable $e) {
            // Silencioso: la portada debe seguir cargando aunque falle el scheduler.
        }

        // La app está diseñada alrededor de una única fila de podcast.
        $podcast = activePodcast($pdo);
        $podcastId = (int) ($podcast['id'] ?? 0);
        $configuredPerPage = (int) (($podcast['home_items_per_page'] ?? null) ?? 20);
        if ($configuredPerPage >= 1) {
            $perPage = $configuredPerPage;
        }

        // Calcula paginación total antes de consultar la página actual.
        $totalStmt = $pdo->prepare("SELECT COUNT(*) FROM episodes WHERE podcast_id = :podcast_id AND status = 'published'");
        $totalStmt->execute([':podcast_id' => $podcastId]);
        $totalEpisodes = (int) $totalStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($totalEpisodes / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;

        // Recupera solo episodios de la página actual (solo publicados).
        $stmt = $pdo->prepare(
            "SELECT id, title, content, short_description, link, pub_date, audio_url, duration, image_url
             FROM episodes
             WHERE podcast_id = :podcast_id AND status = 'published'
             ORDER BY datetime(pub_date) DESC, id DESC
             LIMIT :limit OFFSET :offset"
        );
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->bindValue(':podcast_id', $podcastId, PDO::PARAM_INT);
        $stmt->execute();
        $episodes = $stmt->fetchAll();
    } catch (Throwable $e) {
        $error = 'No se pudo cargar la portada: ' . publicAppError($e, basename(__FILE__));
    }

    return compact('podcast', 'episodes', 'page', 'perPage', 'totalEpisodes', 'totalPages', 'error');
}

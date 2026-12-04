<?php

declare(strict_types=1);

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/episode_helpers.php';
require_once __DIR__ . '/podcast_context.php';

const MAX_EPISODE_CHAPTERS = 500;
const MAX_CHAPTER_TITLE_LENGTH = 200;

/** Convierte segundos o una marca HH:MM:SS(.mmm) a segundos decimales. */
function parseChapterStartTime(mixed $value): ?float
{
    if (is_int($value) || is_float($value)) {
        $seconds = (float) $value;
        return is_finite($seconds) && $seconds >= 0 ? $seconds : null;
    }

    $value = trim((string) $value);
    if ($value === '') {
        return null;
    }
    if (preg_match('/^\d+(?:\.\d{1,3})?$/', $value) === 1) {
        return (float) $value;
    }
    if (preg_match('/^(\d+):([0-5]\d):([0-5]\d)(?:\.(\d{1,3}))?$/', $value, $matches) !== 1) {
        return null;
    }

    $fraction = isset($matches[4]) ? (float) ('0.' . str_pad($matches[4], 3, '0')) : 0.0;
    return ((int) $matches[1] * 3600) + ((int) $matches[2] * 60) + (int) $matches[3] + $fraction;
}

/** Devuelve la duración conocida del episodio en segundos. */
function chapterDurationSeconds(string $duration): ?float
{
    return parseChapterStartTime($duration);
}

/**
 * Valida URLs de capítulos. Los recursos externos deben usar HTTPS; las rutas
 * locales se limitan a rutas absolutas limpias de la propia instalación.
 */
function normalizeChapterResourceUrl(mixed $value, bool $isImage = false): ?string
{
    $url = trim((string) $value);
    if ($url === '') {
        return null;
    }
    if (strlen($url) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
        throw new RuntimeException(__('La URL del capítulo no es válida o no es segura.'));
    }

    if (str_starts_with($url, '/')) {
        $decodedPath = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        if (str_starts_with($url, '//') || preg_match('#(?:^|/)\.\.(?:/|$)#', $decodedPath) === 1) {
            throw new RuntimeException(__('La URL del capítulo no es válida o no es segura.'));
        }
        if ($isImage && preg_match('#^/(?:[a-z0-9-]+/)?images/.+#', $decodedPath) !== 1) {
            throw new RuntimeException(__('Las imágenes locales de capítulos deben estar dentro de /images/.'));
        }
        return $url;
    }

    $parts = parse_url($url);
    if (!is_array($parts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || trim((string) ($parts['host'] ?? '')) === ''
        || isset($parts['user'])
        || isset($parts['pass'])
        || filter_var($url, FILTER_VALIDATE_URL) === false) {
        throw new RuntimeException(__('La URL del capítulo no es válida o no es segura.'));
    }
    return $url;
}

/** Indica si una imagen absoluta apunta al mismo host que el podcast. */
function chapterImageIsLocal(string $imageUrl, array $podcast): bool
{
    if (str_starts_with($imageUrl, '/')) {
        return true;
    }
    $imageHost = strtolower((string) parse_url($imageUrl, PHP_URL_HOST));
    $podcastHost = strtolower((string) parse_url((string) ($podcast['link'] ?? ''), PHP_URL_HOST));
    return $imageHost !== '' && $podcastHost !== '' && hash_equals($podcastHost, $imageHost);
}

/**
 * Comprueba que el fichero local ya pertenece al podcast por alguna referencia
 * propia. En modo único cualquier imagen local existente pertenece al canal.
 */
function podcastOwnsChapterImage(PDO $pdo, int $podcastId, string $imageUrl, bool $isMulti, ?string $applicationRoot = null): bool
{
    $targetPath = resolveLocalImagePathFromUrl($imageUrl, $applicationRoot);
    if ($targetPath === null) {
        return false;
    }
    if (!$isMulti) {
        return true;
    }

    $references = [];
    $episodeStmt = $pdo->prepare('SELECT image_url FROM episodes WHERE podcast_id = :podcast_id AND image_url IS NOT NULL');
    $episodeStmt->execute([':podcast_id' => $podcastId]);
    $references = array_merge($references, $episodeStmt->fetchAll(PDO::FETCH_COLUMN));
    $podcastStmt = $pdo->prepare('SELECT image_url, hero_image_url FROM podcast WHERE id = :podcast_id');
    $podcastStmt->execute([':podcast_id' => $podcastId]);
    $podcastRow = $podcastStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $references[] = $podcastRow['image_url'] ?? '';
    $references[] = $podcastRow['hero_image_url'] ?? '';
    $chapterStmt = $pdo->prepare('SELECT image_url FROM episode_chapters WHERE podcast_id = :podcast_id AND image_url IS NOT NULL');
    $chapterStmt->execute([':podcast_id' => $podcastId]);
    $references = array_merge($references, $chapterStmt->fetchAll(PDO::FETCH_COLUMN));

    foreach ($references as $reference) {
        $referencePath = resolveLocalImagePathFromUrl((string) $reference, $applicationRoot);
        if ($referencePath !== null && hash_equals($targetPath, $referencePath)) {
            return true;
        }
    }
    return false;
}

/** Valida la pertenencia de todas las imágenes locales antes de persistir. */
function validateChapterImageOwnership(PDO $pdo, array $chapters, array $podcast, bool $isMulti, array $additionalOwnedUrls = [], ?string $applicationRoot = null): void
{
    $podcastId = (int) ($podcast['id'] ?? 0);
    foreach ($chapters as $chapter) {
        $imageUrl = (string) ($chapter['image_url'] ?? '');
        if ($imageUrl === '' || !chapterImageIsLocal($imageUrl, $podcast)) {
            continue;
        }
        $localPath = rawurldecode((string) parse_url($imageUrl, PHP_URL_PATH));
        if (preg_match('#^/(?:[a-z0-9-]+/)?images/.+#', $localPath) !== 1) {
            throw new RuntimeException(__('Las imágenes locales de capítulos deben estar dentro de /images/.'));
        }
        if (resolveLocalImagePathFromUrl($imageUrl, $applicationRoot) === null) {
            throw new RuntimeException(__('La imagen local del capítulo no pertenece al podcast activo.'));
        }
        $owned = podcastOwnsChapterImage($pdo, $podcastId, $imageUrl, $isMulti, $applicationRoot);
        if (!$owned && $additionalOwnedUrls !== []) {
            $wantedPath = resolveLocalImagePathFromUrl($imageUrl, $applicationRoot);
            foreach ($additionalOwnedUrls as $ownedUrl) {
                $candidatePath = resolveLocalImagePathFromUrl((string) $ownedUrl, $applicationRoot);
                if ($wantedPath !== null && $candidatePath !== null && hash_equals($wantedPath, $candidatePath)) {
                    $owned = true;
                    break;
                }
            }
        }
        if (!$owned) {
            throw new RuntimeException(__('La imagen local del capítulo no pertenece al podcast activo.'));
        }
    }
}

/**
 * Normaliza y valida los capítulos antes de cualquier escritura.
 * Los tiempos deben ser estrictamente crecientes y quedar dentro del audio.
 *
 * @return array<int, array{start_time:float,title:string}>
 */
function validateEpisodeChapters(array $chapters, string $duration = ''): array
{
    if (count($chapters) > MAX_EPISODE_CHAPTERS) {
        throw new RuntimeException(__('Los capítulos interactivos no tienen un formato válido.'));
    }

    $normalized = [];
    $previous = null;
    $durationSeconds = chapterDurationSeconds($duration);
    foreach ($chapters as $chapter) {
        if (!is_array($chapter)) {
            throw new RuntimeException(__('Los capítulos interactivos no tienen un formato válido.'));
        }
        $title = trim((string) ($chapter['title'] ?? ''));
        if ($title === '') {
            throw new RuntimeException(__('Cada capítulo interactivo debe tener un título.'));
        }
        // Cuenta caracteres UTF-8 sin exigir la extensión mbstring, que no está
        // disponible en todas las instalaciones compatibles de EasyPodcast.
        $titleLength = preg_match_all('/./us', $title, $unusedMatches);
        if ($titleLength === false || $titleLength > MAX_CHAPTER_TITLE_LENGTH) {
            throw new RuntimeException(__('Los capítulos interactivos no tienen un formato válido.'));
        }
        $start = parseChapterStartTime($chapter['start_time'] ?? $chapter['startTime'] ?? null);
        if ($start === null) {
            throw new RuntimeException(__('Usa tiempos de capítulo válidos, por ejemplo 00:01:30.'));
        }
        if ($previous !== null && $start <= $previous) {
            throw new RuntimeException(__('Los tiempos de capítulos deben estar ordenados y no pueden repetirse.'));
        }
        if ($durationSeconds !== null && $durationSeconds > 0 && $start >= $durationSeconds) {
            throw new RuntimeException(__('El inicio de un capítulo no puede alcanzar ni superar la duración del episodio.'));
        }
        $normalized[] = [
            'start_time' => $start,
            'title' => $title,
            'url' => normalizeChapterResourceUrl($chapter['url'] ?? null),
            'image_url' => normalizeChapterResourceUrl($chapter['image_url'] ?? $chapter['img'] ?? null, true),
        ];
        $previous = $start;
    }

    return $normalized;
}

/** Decodifica la representación usada por el editor sin aceptar JSON ambiguo. */
function decodeEpisodeChapters(string $json, string $duration = ''): array
{
    if (trim($json) === '') {
        return [];
    }
    $decoded = json_decode($json, true);
    if (!is_array($decoded) || !array_is_list($decoded)) {
        throw new RuntimeException(__('Los capítulos interactivos no tienen un formato válido.'));
    }
    return validateEpisodeChapters($decoded, $duration);
}

/** Consulta capítulos garantizando el aislamiento por podcast. */
function loadEpisodeChapters(PDO $pdo, int $episodeId, int $podcastId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, start_time, title, url, image_url FROM episode_chapters
         WHERE episode_id = :episode_id AND podcast_id = :podcast_id
         ORDER BY position ASC, start_time ASC'
    );
    $stmt->execute([':episode_id' => $episodeId, ':podcast_id' => $podcastId]);
    return array_map(static fn (array $row): array => [
        'id' => (int) $row['id'],
        'startTime' => (float) $row['start_time'],
        'title' => (string) $row['title'],
        'url' => (string) ($row['url'] ?? ''),
        'img' => (string) ($row['image_url'] ?? ''),
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Sustituye la lista completa ya validada conservando un orden determinista. */
function replaceEpisodeChapters(PDO $pdo, int $episodeId, int $podcastId, array $chapters): void
{
    $delete = $pdo->prepare('DELETE FROM episode_chapters WHERE episode_id = :episode_id AND podcast_id = :podcast_id');
    $delete->execute([':episode_id' => $episodeId, ':podcast_id' => $podcastId]);

    $insert = $pdo->prepare(
        'INSERT INTO episode_chapters (podcast_id, episode_id, start_time, title, url, image_url, position)
         VALUES (:podcast_id, :episode_id, :start_time, :title, :url, :image_url, :position)'
    );
    foreach ($chapters as $position => $chapter) {
        $insert->execute([
            ':podcast_id' => $podcastId,
            ':episode_id' => $episodeId,
            ':start_time' => $chapter['start_time'],
            ':title' => $chapter['title'],
            // Los consumidores internos anteriores a la fase enriquecida pueden
            // seguir enviando capítulos sin los dos recursos opcionales.
            ':url' => (string) ($chapter['url'] ?? ''),
            ':image_url' => (string) ($chapter['image_url'] ?? ''),
            ':position' => $position,
        ]);
    }
}

/** Construye una URL pública estable en la raíz de la instalación. */
function buildChaptersUrl(string $baseUrl, int $episodeId): string
{
    $parts = parse_url($baseUrl);
    $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? 'localhost');
    if (isset($parts['port'])) {
        $origin .= ':' . $parts['port'];
    }
    return rtrim($origin, '/') . '/chapters?' . http_build_query(['episode_id' => $episodeId]);
}

/** Genera el documento Podcasting 2.0 sin campos de la fase avanzada. */
function chapterDocument(array $chapters): array
{
    return [
        'version' => '1.2.0',
        'chapters' => array_map(static function (array $chapter): array {
            $item = [
                'startTime' => (float) ($chapter['startTime'] ?? $chapter['start_time']),
                'title' => (string) $chapter['title'],
            ];
            $imageUrl = trim((string) ($chapter['img'] ?? $chapter['image_url'] ?? ''));
            $url = trim((string) ($chapter['url'] ?? ''));
            if ($imageUrl !== '') {
                $item['img'] = $imageUrl;
            }
            if ($url !== '') {
                $item['url'] = $url;
            }
            return $item;
        }, $chapters),
    ];
}

/** Presenta segundos como HH:MM:SS, conservando milisegundos cuando existen. */
function formatChapterStartTime(float $seconds): string
{
    $hours = (int) floor($seconds / 3600);
    $minutes = (int) floor(fmod($seconds, 3600) / 60);
    $remaining = $seconds - ($hours * 3600) - ($minutes * 60);
    $formatted = sprintf('%02d:%02d:%06.3f', $hours, $minutes, $remaining);
    return rtrim(rtrim($formatted, '0'), '.');
}

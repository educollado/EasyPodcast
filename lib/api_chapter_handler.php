<?php

declare(strict_types=1);

require_once __DIR__ . '/api_helpers.php';
require_once __DIR__ . '/chapter_service.php';
require_once __DIR__ . '/cache_service.php';
require_once __DIR__ . '/../feed_builder.php';

/** Comprueba que el episodio pertenece al podcast autenticado y obtiene su duración. */
function apiChapterEpisode(PDO $pdo, int $episodeId): array
{
    $stmt = $pdo->prepare('SELECT id, duration FROM episodes WHERE id = :id AND podcast_id = :podcast_id LIMIT 1');
    $stmt->execute([':id' => $episodeId, ':podcast_id' => activePodcastId($pdo)]);
    $episode = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$episode) {
        apiError(__('Capítulo no encontrado.'), 404);
    }
    return $episode;
}

/** Regenera el RSS e invalida el HTML público tras cambiar capítulos. */
function apiRefreshChapters(PDO $pdo): void
{
    try {
        writePodcastFeedFile($pdo, dirname(__DIR__) . '/feed.xml', resolveFeedSelfHref($pdo));
    } catch (Throwable $e) {
        // El dato ya quedó guardado; la siguiente regeneración reparará el fichero.
    }
    clearWebCache();
}

function apiListChapters(PDO $pdo, int $episodeId): void
{
    apiChapterEpisode($pdo, $episodeId);
    apiJsonResponse(['success' => true, 'data' => loadEpisodeChapters($pdo, $episodeId, activePodcastId($pdo))]);
}

/** Valida el conjunto completo y devuelve la posición cronológica del nuevo valor. */
function apiValidateChapterMutation(PDO $pdo, int $episodeId, array $candidate, ?int $replacedId = null): array
{
    $episode = apiChapterEpisode($pdo, $episodeId);
    $current = loadEpisodeChapters($pdo, $episodeId, activePodcastId($pdo));
    $combined = [];
    foreach ($current as $chapter) {
        if ($replacedId !== null && (int) $chapter['id'] === $replacedId) {
            continue;
        }
        $combined[] = $chapter;
    }
    $combined[] = $candidate;
    usort($combined, static fn (array $a, array $b): int =>
        (parseChapterStartTime($a['startTime'] ?? $a['start_time'] ?? null) ?? -1)
        <=> (parseChapterStartTime($b['startTime'] ?? $b['start_time'] ?? null) ?? -1)
    );
    $validated = validateEpisodeChapters($combined, (string) ($episode['duration'] ?? ''));
    validateChapterImageOwnership(
        $pdo,
        $validated,
        activePodcast($pdo) ?? [],
        multipodcastEnabled($pdo)
    );
    $targetStart = parseChapterStartTime($candidate['startTime'] ?? $candidate['start_time'] ?? null);
    if ($targetStart === null) {
        throw new RuntimeException(__('Usa tiempos de capítulo válidos, por ejemplo 00:01:30.'));
    }
    foreach ($validated as $position => $chapter) {
        if ((float) $chapter['start_time'] === $targetStart) {
            return [$chapter, $position];
        }
    }
    throw new RuntimeException(__('Los capítulos interactivos no tienen un formato válido.'));
}

/** Recalcula posiciones usando una fase negativa para no violar el índice único. */
function apiReorderChapters(PDO $pdo, int $episodeId, int $podcastId): void
{
    $stmt = $pdo->prepare('SELECT id FROM episode_chapters WHERE episode_id = :episode_id AND podcast_id = :podcast_id ORDER BY start_time ASC');
    $stmt->execute([':episode_id' => $episodeId, ':podcast_id' => $podcastId]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $temporary = $pdo->prepare('UPDATE episode_chapters SET position = :position WHERE id = :id AND podcast_id = :podcast_id');
    foreach ($ids as $id) {
        $temporary->execute([':position' => -$id - 1, ':id' => $id, ':podcast_id' => $podcastId]);
    }
    foreach ($ids as $position => $id) {
        $temporary->execute([':position' => $position, ':id' => $id, ':podcast_id' => $podcastId]);
    }
}

function apiCreateChapter(PDO $pdo, int $episodeId, array $body): void
{
    try {
        [$chapter] = apiValidateChapterMutation($pdo, $episodeId, $body);
    } catch (RuntimeException $e) {
        apiError(publicAppError($e, basename(__FILE__)), $e instanceof UserFacingError ? 400 : 500);
    }
    $podcastId = activePodcastId($pdo);
    $position = count(loadEpisodeChapters($pdo, $episodeId, $podcastId));
    $stmt = $pdo->prepare('INSERT INTO episode_chapters (podcast_id, episode_id, start_time, title, url, image_url, position) VALUES (:podcast_id, :episode_id, :start_time, :title, :url, :image_url, :position)');
    $pdo->beginTransaction();
    try {
        $stmt->execute([
            ':podcast_id' => $podcastId,
            ':episode_id' => $episodeId,
            ':start_time' => $chapter['start_time'],
            ':title' => $chapter['title'],
            ':url' => $chapter['url'],
            ':image_url' => $chapter['image_url'],
            ':position' => $position,
        ]);
        $id = (int) $pdo->lastInsertId();
        apiReorderChapters($pdo, $episodeId, $podcastId);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    apiRefreshChapters($pdo);
    foreach (loadEpisodeChapters($pdo, $episodeId, $podcastId) as $saved) {
        if ((int) $saved['id'] === $id) {
            apiJsonResponse(['success' => true, 'data' => $saved], 201);
        }
    }
    apiError(__('Los capítulos interactivos no tienen un formato válido.'), 500);
}

function apiUpdateChapter(PDO $pdo, int $episodeId, int $chapterId, array $body): void
{
    $podcastId = activePodcastId($pdo);
    $find = $pdo->prepare('SELECT start_time, title, url, image_url FROM episode_chapters WHERE id = :id AND episode_id = :episode_id AND podcast_id = :podcast_id LIMIT 1');
    $find->execute([':id' => $chapterId, ':episode_id' => $episodeId, ':podcast_id' => $podcastId]);
    $existing = $find->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        apiError(__('Capítulo no encontrado.'), 404);
    }
    $candidate = [
        'startTime' => $body['startTime'] ?? $body['start_time'] ?? $existing['start_time'],
        'title' => $body['title'] ?? $existing['title'],
        'url' => $body['url'] ?? $existing['url'],
        'img' => $body['img'] ?? $body['image_url'] ?? $existing['image_url'],
    ];
    try {
        [$chapter] = apiValidateChapterMutation($pdo, $episodeId, $candidate, $chapterId);
    } catch (RuntimeException $e) {
        apiError(publicAppError($e, basename(__FILE__)), $e instanceof UserFacingError ? 400 : 500);
    }
    $update = $pdo->prepare('UPDATE episode_chapters SET start_time = :start_time, title = :title, url = :url, image_url = :image_url WHERE id = :id AND episode_id = :episode_id AND podcast_id = :podcast_id');
    $pdo->beginTransaction();
    try {
        $update->execute([
            ':start_time' => $chapter['start_time'],
            ':title' => $chapter['title'],
            ':url' => $chapter['url'],
            ':image_url' => $chapter['image_url'],
            ':id' => $chapterId,
            ':episode_id' => $episodeId,
            ':podcast_id' => $podcastId,
        ]);
        apiReorderChapters($pdo, $episodeId, $podcastId);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    apiRefreshChapters($pdo);
    foreach (loadEpisodeChapters($pdo, $episodeId, $podcastId) as $saved) {
        if ((int) $saved['id'] === $chapterId) {
            apiJsonResponse(['success' => true, 'data' => $saved]);
        }
    }
}

function apiDeleteChapter(PDO $pdo, int $episodeId, int $chapterId): void
{
    apiChapterEpisode($pdo, $episodeId);
    $podcastId = activePodcastId($pdo);
    $stmt = $pdo->prepare('DELETE FROM episode_chapters WHERE id = :id AND episode_id = :episode_id AND podcast_id = :podcast_id');
    $pdo->beginTransaction();
    try {
        $stmt->execute([':id' => $chapterId, ':episode_id' => $episodeId, ':podcast_id' => $podcastId]);
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            apiError(__('Capítulo no encontrado.'), 404);
        }
        apiReorderChapters($pdo, $episodeId, $podcastId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    apiRefreshChapters($pdo);
    apiJsonResponse(['success' => true, 'data' => ['deleted' => true]]);
}

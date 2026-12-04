<?php

declare(strict_types=1);

require_once __DIR__ . '/canonical_redirect.php';
require_once __DIR__ . '/lib/chapter_service.php';

// Documento público consumido por reproductores Podcasting 2.0. El ID del
// episodio es global, pero solo se aceptan registros publicados con capítulos.
$dbPath = getenv('PODCAST_DB_PATH') ?: __DIR__ . '/podcast.sqlite';
enforceCanonicalHostFromPodcastLink($dbPath);
$episodeId = (int) ($_GET['episode_id'] ?? 0);
if ($episodeId <= 0) {
    http_response_code(400);
    exit;
}

try {
    $pdo = openPodcastDatabase($dbPath);
    $stmt = $pdo->prepare("SELECT id, podcast_id FROM episodes WHERE id = :id AND status = 'published' LIMIT 1");
    $stmt->execute([':id' => $episodeId]);
    $episode = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$episode) {
        http_response_code(404);
        exit;
    }
    $chapters = loadEpisodeChapters($pdo, $episodeId, (int) $episode['podcast_id']);
    if ($chapters === []) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: application/json+chapters; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(chapterDocument($chapters), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('Error en chapters.php: ' . $e->getMessage());
    http_response_code(500);
}

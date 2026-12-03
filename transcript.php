<?php

declare(strict_types=1);

require_once __DIR__ . '/canonical_redirect.php';

// Endpoint público consumido por aplicaciones compatibles con Podcasting 2.0.
// El contenido se lee de SQLite para que forme parte de los backups normales y
// no requiera administrar otro directorio de ficheros en producción.
$dbPath = getenv('PODCAST_DB_PATH') ?: __DIR__ . '/podcast.sqlite';
enforceCanonicalHostFromPodcastLink($dbPath);
$episodeId = (int) ($_GET['episode_id'] ?? 0);

// Un identificador ausente o inválido es una petición incorrecta, no un recurso
// que deba buscarse en la base de datos.
if ($episodeId <= 0) {
    http_response_code(400);
    exit;
}

try {
    $pdo = openPodcastDatabase($dbPath);
    // Solo se exponen transcripciones de episodios publicados. Los borradores
    // pueden previsualizarse en administración, pero nunca mediante esta URL.
    $stmt = $pdo->prepare(
        "SELECT transcript_vtt
         FROM episodes
         WHERE id = :id AND status = 'published' AND transcript_vtt IS NOT NULL
         LIMIT 1"
    );
    $stmt->execute([':id' => $episodeId]);
    $transcript = $stmt->fetchColumn();
    if (!is_string($transcript) || $transcript === '') {
        http_response_code(404);
        exit;
    }

    // text/vtt es el MIME exigido por Podcasting 2.0 para este formato. nosniff
    // evita que el navegador intente interpretarlo como HTML u otro contenido.
    header('Content-Type: text/vtt; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    echo $transcript;
} catch (Throwable $e) {
    // El detalle se conserva en el log del servidor sin revelar rutas ni datos
    // internos en la respuesta pública.
    error_log('Error en transcript.php: ' . $e->getMessage());
    http_response_code(500);
}

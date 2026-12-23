<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/session.php';
require_once __DIR__ . '/lib/podcast_context.php';
require_once __DIR__ . '/lib/migration_runner.php';
require_once __DIR__ . '/lib/local_audio.php';

// Apache y Nginx conservan la URL original al dirigir la petición a este punto.
// Los parámetros de consulta no seleccionan el fichero ni el podcast.
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

$key = localAudioKey((string) ($_SERVER['REQUEST_URI'] ?? ''));
$path = $key !== null ? localAudioFile($key) : null;
if ($path === null) {
    http_response_code(404);
    exit;
}

try {
    $dbPath = getenv('PODCAST_DB_PATH') ?: __DIR__ . '/podcast.sqlite';
    runMigrations($dbPath);
    $pdo = openPodcastDatabase($dbPath);
    // Solo se inicia sesión cuando el navegador ya tiene cookie. Se libera
    // el bloqueo de la sesión antes de transmitir un audio potencialmente largo.
    if (isset($_COOKIE[session_name()])) {
        startSecureSession();
    }
    $allowed = canServeLocalAudio($pdo, $key);
} catch (Throwable $e) {
    error_log('Error al comprobar el audio local: ' . $e->getMessage());
    http_response_code(503);
    exit;
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

// Una despublicación debe surtir efecto incluso en un proxy que ya sirvió el audio.
header('Cache-Control: private, no-store');
if (!$allowed) {
    http_response_code(404);
    exit;
}

$stream = @fopen($path, 'rb');
$size = $stream !== false ? fstat($stream)['size'] ?? 0 : 0;
if ($stream === false || $size <= 0) {
    http_response_code(404);
    exit;
}

// Sin un validador para If-Range, se devuelve el archivo completo.
$range = $method === 'GET' && !isset($_SERVER['HTTP_IF_RANGE']) ? (string) ($_SERVER['HTTP_RANGE'] ?? '') : '';
$bounds = localAudioRange($range, $size);
header('Accept-Ranges: bytes');
if ($bounds === null) {
    header('Content-Range: bytes */' . $size);
    http_response_code(416);
    exit;
}

[$start, $end] = $bounds;
if ($range !== '') {
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}
$length = $end - $start + 1;
header('Content-Type: ' . localAudioMime($path));
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . $length);
if ($method === 'GET') {
    fseek($stream, $start);
    stream_copy_to_stream($stream, fopen('php://output', 'wb'), $length);
}
fclose($stream);

<?php

declare(strict_types=1);

require_once __DIR__ . '/access_control.php';

/** Tipos servidos por el reproductor local. La extensión nunca se usa para ejecutar el archivo. */
function localAudioMime(string $filename): ?string
{
    return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'aac' => 'audio/aac',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'webm' => 'audio/webm',
        default => null,
    };
}

/**
 * Da la misma identidad a URLs absolutas, rutas relativas y alias históricos
 * de Multipodcast. La clave es relativa al directorio audios/.
 */
function localAudioKey(string $url): ?string
{
    $path = parse_url(trim($url), PHP_URL_PATH);
    if (!is_string($path)) {
        return null;
    }

    $parts = array_map('rawurldecode', explode('/', ltrim($path, '/')));
    $filename = array_pop($parts);
    if ($filename === '' || $filename[0] === '.' || str_contains($filename, '\\')
        || preg_match('~[/\x00-\x1f\x7f]~', $filename)
        || localAudioMime($filename) === null) {
        return null;
    }
    if ($parts === ['audios']) {
        return $filename;
    }
    if (count($parts) !== 2 || !in_array('audios', $parts, true)) {
        return null;
    }
    $slug = $parts[0] === 'audios' ? $parts[1] : $parts[0];
    return preg_match('/^[a-z0-9-]+$/D', $slug) ? $slug . '/' . $filename : null;
}

/** Solo admite archivos ordinarios del almacén, sin resolver enlaces a otros medios o directorios. */
function localAudioFile(string $key, ?string $applicationRoot = null): ?string
{
    $root = realpath($applicationRoot ?? dirname(__DIR__));
    $encodedKey = implode('/', array_map('rawurlencode', explode('/', $key)));
    if ($root === false || localAudioKey('/audios/' . $encodedKey) !== $key) {
        return null;
    }
    $path = $root . DIRECTORY_SEPARATOR . 'audios' . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $key);
    return realpath($path) === $path && is_file($path) ? $path : null;
}

/**
 * Registra el propietario de una subida o de un audio de una instalación con
 * un único podcast. Una referencia posterior no puede reasignar un archivo.
 */
function claimLocalAudio(PDO $pdo, string $key, int $podcastId): bool
{
    $stmt = $pdo->prepare(
        'INSERT OR IGNORE INTO local_audio_owners (path, podcast_id)
         SELECT :path, :podcast_id WHERE NOT EXISTS (SELECT 1 FROM local_audio_owners WHERE path = :path)'
    );
    $stmt->execute([':path' => $key, ':podcast_id' => $podcastId]);
    return podcastOwnsLocalAudio($pdo, $key, $podcastId);
}

/** Comprueba la propiedad registrada sin confiar en el dominio o URL del formulario. */
function podcastOwnsLocalAudio(PDO $pdo, string $key, int $podcastId): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM local_audio_owners WHERE path = :path AND podcast_id = :podcast_id');
    $stmt->execute([':path' => $key, ':podcast_id' => $podcastId]);
    return $stmt->fetchColumn() !== false;
}

/** Los archivos compartidos históricamente tienen varios propietarios y no se editan en el sitio. */
function podcastExclusivelyOwnsLocalAudio(PDO $pdo, string $key, int $podcastId): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) = 1 AND MIN(podcast_id) = :podcast_id FROM local_audio_owners WHERE path = :path');
    $stmt->bindValue(':path', $key);
    $stmt->bindValue(':podcast_id', $podcastId, PDO::PARAM_INT);
    $stmt->execute();
    return (int) $stmt->fetchColumn() === 1;
}

/**
 * Un audio publicado solo se sirve si cada propietario que lo usa tiene un
 * episodio publicado con ese archivo. Ante referencias privadas entre
 * podcasts, solo puede previsualizar quien tenga acceso a todos ellos.
 */
function canServeLocalAudio(PDO $pdo, string $key): bool
{
    $stmt = $pdo->prepare(
        "SELECT owner.podcast_id, COUNT(episode.id) AS uses_count,
                MAX(CASE WHEN episode.status = 'published' THEN 1 ELSE 0 END) AS published
         FROM local_audio_owners owner
         LEFT JOIN episodes episode ON episode.local_audio_path = owner.path AND episode.podcast_id = owner.podcast_id
         WHERE owner.path = :path GROUP BY owner.podcast_id"
    );
    $stmt->execute([':path' => $key]);
    $owners = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($owners === []) {
        return false;
    }

    $hasPublished = false;
    $privateOwners = [];
    foreach ($owners as $owner) {
        if ((int) $owner['published'] === 1) {
            $hasPublished = true;
        } elseif ((int) $owner['uses_count'] > 0) {
            $privateOwners[] = (int) $owner['podcast_id'];
        }
    }
    if ($hasPublished && $privateOwners === []) {
        return true;
    }

    // Las subidas AJAX aún sin episodio son privadas para su propietario.
    if ($privateOwners === []) {
        $privateOwners = array_map('intval', array_column($owners, 'podcast_id'));
    }
    return adminCanPreviewPodcasts($pdo, $privateOwners);
}

/** Interpreta el rango único que usan los reproductores para saltar dentro del audio. */
function localAudioRange(string $range, int $size): ?array
{
    if ($range === '') {
        return [0, $size - 1];
    }
    if (!preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $matches)
        || ($matches[1] === '' && (int) $matches[2] === 0)) {
        return null;
    }
    if ($matches[1] === '') {
        return [max(0, $size - (int) $matches[2]), $size - 1];
    }
    $start = (int) $matches[1];
    $end = $matches[2] === '' ? $size - 1 : min((int) $matches[2], $size - 1);
    return $start <= $end ? [$start, $end] : null;
}

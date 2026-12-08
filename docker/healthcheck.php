#!/usr/bin/env php
<?php

declare(strict_types=1);

// Verificar primero la base persistente. Esto detecta tanto un volumen vacío
// sin inicializar como una ruta distinta de la usada por la aplicación.
$dbPath = getenv('PODCAST_DB_PATH') ?: dirname(__DIR__) . '/data/podcast.sqlite';
try {
    if (!is_file($dbPath)) {
        exit(1);
    }
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $hasPodcastTable = (int) $pdo
        ->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'podcast'")
        ->fetchColumn();
    if ($hasPodcastTable !== 1) {
        exit(1);
    }
    // Preparar una consulta real valida que el esquema mínimo se puede leer sin
    // recorrer por completo una base potencialmente grande en cada comprobación.
    $pdo->query('SELECT id FROM podcast LIMIT 1')->fetchColumn();
} catch (Throwable) {
    exit(1);
}

// La portada funciona también antes de crear el primer podcast. Leer la
// respuesta completa permite rechazar errores fatales servidos por Apache.
$socket = @fsockopen('127.0.0.1', 80, $errorCode, $errorMessage, 2.0);
if ($socket === false) {
    exit(1);
}

stream_set_timeout($socket, 2);
fwrite(
    $socket,
    "GET / HTTP/1.0\r\nHost: localhost\r\nConnection: close\r\n\r\n"
);

$statusLine = fgets($socket);
$responseBody = stream_get_contents($socket);
fclose($socket);

$healthy = is_string($statusLine)
    && preg_match('/^HTTP\/\d(?:\.\d)? [23]\d{2}\b/', $statusLine) === 1
    && is_string($responseBody)
    && !str_contains($responseBody, 'Fatal error')
    && !str_contains($responseBody, 'Uncaught ');

exit($healthy ? 0 : 1);

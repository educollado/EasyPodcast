<?php

declare(strict_types=1);

require_once __DIR__ . '/scheduler.php';

/** Guarda solo la fecha y el resultado mientras la CLI tiene el bloqueo exclusivo. */
function recordScheduledCliResult($lock, string $status): bool
{
    $record = time() . ' ' . $status . "\n";
    return @rewind($lock)
        && @fwrite($lock, $record) === strlen($record)
        && @ftruncate($lock, strlen($record))
        && @fflush($lock);
}

/**
 * Lee el último ciclo de CLI. Las visitas web adquieren el mismo bloqueo,
 * pero nunca escriben en él, de modo que no aparentan ser ejecuciones de cron.
 *
 * @return array{state:string,time:?int}
 */
function readScheduledCliResult(string $dbPath, ?int $now = null): array
{
    $path = scheduledPublicationLockPath($dbPath);
    $lock = @fopen($path, 'rb');
    if ($lock === false) {
        return ['state' => file_exists($path) ? 'unavailable' : 'unknown', 'time' => null];
    }

    try {
        if (!@flock($lock, LOCK_SH | LOCK_NB)) {
            return ['state' => 'busy', 'time' => null];
        }
        $record = @stream_get_contents($lock, 64);
    } finally {
        fclose($lock);
    }

    if ($record === '') {
        return ['state' => 'unknown', 'time' => null];
    }
    if ($record === false || !preg_match('/\A([1-9][0-9]{0,11}) (ok|warning|error)\n\z/', $record, $match)) {
        return ['state' => 'unavailable', 'time' => null];
    }

    $now ??= time();
    $timestamp = (int) $match[1];
    // El ejemplo de cron se ejecuta cada minuto. Cinco minutos dejan margen
    // para ciclos omitidos por bloqueo y para retrasos puntuales del sistema.
    $state = $timestamp > $now ? 'unavailable' : ($now - $timestamp > 300 ? 'stale' : $match[2]);
    return ['state' => $state, 'time' => $timestamp];
}

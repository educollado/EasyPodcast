#!/usr/bin/env php
<?php

declare(strict_types=1);

// Este fichero vive bajo la raíz pública por compatibilidad con instalaciones
// existentes, pero nunca debe permitir que una petición HTTP publique contenido.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Comando idempotente para cron: publica todos los episodios cuya fecha haya
// vencido y actualiza las salidas públicas solo cuando existe algún cambio.
require_once __DIR__ . '/../lib/migration_runner.php';
require_once __DIR__ . '/../lib/podcast_context.php';
require_once __DIR__ . '/../lib/scheduler.php';

$dbPath = getenv('PODCAST_DB_PATH') ?: dirname(__DIR__) . '/podcast.sqlite';

try {
    runMigrations($dbPath);
    $result = withScheduledPublicationLock($dbPath, static function () use ($dbPath): array {
        return publishAllScheduledEpisodesAndRefresh(openPodcastDatabase($dbPath));
    });

    if ($result === null) {
        fwrite(STDOUT, "Planificador omitido: ya hay otra ejecución activa.\n");
        exit(0);
    }

    fwrite(STDOUT, sprintf("Episodios publicados: %d.\n", $result['published']));
    foreach ($result['warnings'] as $warning) {
        fwrite(STDERR, 'Aviso: ' . $warning . "\n");
    }
    exit($result['warnings'] === [] ? 0 : 1);
} catch (Throwable $e) {
    // El detalle se limita al proceso CLI, donde ayuda a diagnosticar permisos
    // o configuración sin exponerlo en ninguna respuesta pública.
    fwrite(STDERR, 'Error del planificador: ' . $e->getMessage() . "\n");
    exit(1);
}

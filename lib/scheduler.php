<?php

declare(strict_types=1);

require_once __DIR__ . '/../feed_builder.php';
require_once __DIR__ . '/sitemap_builder.php';
require_once __DIR__ . '/cache_service.php';

/**
 * Devuelve el instante de corte del scheduler en el mismo formato local que usa pub_date.
 *
 * La publicación programada guarda las fechas con la zona horaria actual de PHP,
 * así que aquí debemos comparar contra esa misma referencia y no contra el UTC de SQLite.
 */
function scheduledPublicationCutoff(?DateTimeInterface $now = null): string
{
    $now ??= new DateTimeImmutable('now');
    return $now->format('Y-m-d H:i:s');
}

/**
 * Publica en BD los episodios programados cuya fecha ya ha llegado.
 *
 * Devuelve cuántos episodios han pasado a published. No regenera feed/sitemap ni limpia caché;
 * esos efectos secundarios se ejecutan fuera para que esta función sea testeable.
 */
function publishScheduledEpisodesInDatabase(PDO $pdo, ?string $cutoff = null, ?int $podcastId = null): int
{
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $cutoff ??= scheduledPublicationCutoff();

    $scopeClause = $podcastId !== null ? 'podcast_id = :podcast_id AND ' : '';
    $params = [':cutoff' => $cutoff];
    if ($podcastId !== null) {
        $params[':podcast_id'] = $podcastId;
    }
    $updateStmt = $pdo->prepare(
        "UPDATE episodes
         SET status = 'published',
             updated_at = :cutoff
         WHERE {$scopeClause}status = 'scheduled' AND datetime(pub_date) <= datetime(:cutoff)"
    );
    $updateStmt->execute($params);

    // rowCount() refleja solo las filas cambiadas por esta ejecución. Así dos
    // procesos que coincidieran nunca informarían dos veces del mismo episodio.
    return $updateStmt->rowCount();
}

/**
 * Ruta del bloqueo compartido por el scheduler web y el comando CLI.
 *
 * Se guarda junto a la base de datos para que todas las formas de ejecutar la
 * aplicación usen el mismo inode, incluso si tienen directorios temporales distintos.
 */
function scheduledPublicationLockPath(string $dbPath): string
{
    return $dbPath . '.scheduler.lock';
}

/**
 * Ejecuta un ciclo del scheduler si puede obtener su bloqueo exclusivo.
 *
 * Devuelve null cuando ya existe otra ejecución activa. El bloqueo es no
 * bloqueante para que ni una visita web ni cron acumulen procesos en espera.
 * El callback recibe el fichero bloqueado para que la CLI registre ahí su estado.
 */
function withScheduledPublicationLock(string $dbPath, callable $callback): mixed
{
    $handle = @fopen(scheduledPublicationLockPath($dbPath), 'c');
    if ($handle === false) {
        throw new RuntimeException('No se pudo abrir el bloqueo del planificador.');
    }
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return null;
    }

    try {
        return $callback($handle);
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * Regenera los XML estáticos que actúan como alias del podcast principal y
 * vacía la caché pública. Los endpoints de podcasts secundarios son dinámicos
 * y se reconstruyen tras esta invalidación global.
 *
 * @return list<string> Avisos producidos durante la regeneración.
 */
function refreshScheduledPublicationOutputs(PDO $pdo): array
{
    $warnings = [];
    $settings = loadAppSettings($pdo);
    $previousPodcast = activePodcast($pdo);
    $podcast = primaryPodcast($pdo);
    activatePodcastContext($podcast, $settings['multipodcast_enabled'] === 1);

    try {
        if ($podcast !== null) {
            try {
                writePodcastFeedFile($pdo, dirname(__DIR__) . '/feed.xml', resolveFeedSelfHref($pdo));
            } catch (Throwable $e) {
                $warnings[] = 'No se pudo regenerar feed.xml.';
            }
            try {
                writePodcastSitemapFile($pdo, dirname(__DIR__) . '/sitemap.xml');
            } catch (Throwable $e) {
                $warnings[] = 'No se pudo regenerar sitemap.xml.';
            }
        }
    } finally {
        // Una petición lazy puede pertenecer a un podcast secundario. Restaurar
        // su contexto evita que el resto de esa misma respuesta use el principal.
        activatePodcastContext($previousPodcast, $settings['multipodcast_enabled'] === 1);
    }
    if (!clearWebCache()) {
        $warnings[] = 'No se pudo limpiar completamente la caché.';
    }

    return $warnings;
}

/**
 * Publica todos los episodios vencidos de la instalación para el uso desde CLI.
 * La actualización se hace en una sola sentencia y los efectos derivados solo
 * se ejecutan cuando SQLite confirma que alguna fila cambió.
 *
 * @return array{published:int,warnings:list<string>}
 */
function publishAllScheduledEpisodesAndRefresh(PDO $pdo): array
{
    $published = publishScheduledEpisodesInDatabase($pdo);
    return [
        'published' => $published,
        'warnings' => $published > 0 ? refreshScheduledPublicationOutputs($pdo) : [],
    ];
}

/** Devuelve la ruta real de la base principal asociada a una conexión SQLite. */
function scheduledPublicationDatabasePath(PDO $pdo): ?string
{
    $databases = $pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($databases as $database) {
        if (($database['name'] ?? '') === 'main') {
            $path = trim((string) ($database['file'] ?? ''));
            return $path !== '' ? $path : null;
        }
    }
    return null;
}

/** Publica el podcast activo cuando el caller ya posee el bloqueo común. */
function publishScheduledEpisodesForActivePodcast(PDO $pdo, int $podcastId): int
{
    $count = publishScheduledEpisodesInDatabase($pdo, null, $podcastId);
    if ($count > 0) {
        refreshScheduledPublicationOutputs($pdo);
    }
    return $count;
}

/**
 * Publica episodios programados vencidos y ejecuta los efectos secundarios asociados.
 *
 * Usa el mismo PDO del caller para evitar aperturas extra de conexión en flujos
 * que ya están consultando la base de datos.
 */
function publishScheduledEpisodesAndRefresh(PDO $pdo): int
{
    $podcast = activePodcast($pdo);
    if ($podcast === null) {
        return 0;
    }
    $podcastId = (int) $podcast['id'];
    $dbPath = scheduledPublicationDatabasePath($pdo);
    if ($dbPath === null) {
        // Las conexiones SQLite en memoria solo se usan en pruebas y no pueden
        // compartirse entre procesos, por lo que no necesitan bloqueo de fichero.
        return publishScheduledEpisodesForActivePodcast($pdo, $podcastId);
    }

    $result = withScheduledPublicationLock(
        $dbPath,
        static fn (): int => publishScheduledEpisodesForActivePodcast($pdo, $podcastId)
    );
    return is_int($result) ? $result : 0;
}

/**
 * Publica automáticamente los episodios programados cuya fecha ya ha llegado.
 *
 * Se ejecuta en cada petición web (lazy scheduling, sin cron).
 * Si no hay episodios pendientes no regenera nada.
 * Todo el bloque va en try/catch para que un fallo no rompa la petición.
 */
function publishScheduledEpisodes(string $dbPath): void
{
    try {
        $pdo = openPodcastDatabase($dbPath);
        publishScheduledEpisodesAndRefresh($pdo);
    } catch (Throwable $e) {
        // Silencioso: no bloquear la petición.
    }
}

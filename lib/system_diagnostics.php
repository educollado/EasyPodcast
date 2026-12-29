<?php

declare(strict_types=1);

require_once __DIR__ . '/scheduler_status.php';
require_once __DIR__ . '/view_helpers.php';

/** Abre solo una base existente y limita la espera para no bloquear el panel. */
function openDiagnosticsDatabase(string $dbPath, bool $readOnly = true): PDO
{
    $realPath = realpath($dbPath);
    if ($realPath === false || !is_file($realPath)) {
        throw new RuntimeException('SQLite');
    }

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 0,
    ];
    // open_basedir comprueba la ruta del DSN y puede rechazar los URI file:.
    // El controlador moderno permite evitar la creación con una opción nativa.
    if (defined('Pdo\\Sqlite::ATTR_OPEN_FLAGS')) {
        $options[\Pdo\Sqlite::ATTR_OPEN_FLAGS] = $readOnly ? \Pdo\Sqlite::OPEN_READONLY : \Pdo\Sqlite::OPEN_READWRITE;
    }
    $pdo = new PDO('sqlite:' . $realPath, null, null, $options);
    if ($readOnly) {
        $pdo->exec('PRAGMA query_only = ON');
    }
    return $pdo;
}

/** Comprueba permisos y bloqueo de escritura sin ejecutar cambios en SQLite. */
function diagnosticsSqliteState(string $dbPath): string
{
    try {
        $pdo = openDiagnosticsDatabase($dbPath, false);
        if (!is_writable($dbPath) || !is_writable(dirname($dbPath)) || !is_writable(dirname(realpath($dbPath)))) {
            return 'error';
        }
        $pdo->exec('BEGIN IMMEDIATE');
        $pdo->exec('ROLLBACK');
        return 'ok';
    } catch (Throwable $e) {
        // SQLite puede devolver códigos extendidos. Su byte inferior identifica BUSY o LOCKED.
        return $e instanceof PDOException && in_array((int) ($e->errorInfo[1] ?? 0) & 255, [5, 6], true)
            ? 'busy'
            : 'error';
    }
}

/** Busca el volumen y el permiso de creación sin tocar los directorios opcionales. */
function diagnosticsDirectory(string $path): array
{
    $existing = $path;
    while (!file_exists($existing) && !is_link($existing) && dirname($existing) !== $existing) {
        $existing = dirname($existing);
    }
    return [
        'existing' => $existing,
        'writable' => is_dir($existing) && is_writable($existing) && is_executable($existing),
        'present' => $existing === $path,
    ];
}

/** Ejecuta los mismos generadores que la publicación, sin volcar el XML a disco. */
function diagnosticsXmlChecks(PDO $pdo): array
{
    $settings = loadAppSettings($pdo);
    $primary = primaryPodcast($pdo);
    if ($primary === null) {
        return ['feed.xml' => 'missing', 'sitemap.xml' => 'missing'];
    }

    $previous = activePodcast($pdo);
    $multipodcast = $settings['multipodcast_enabled'] === 1;
    activatePodcastContext($primary, $multipodcast);
    try {
        $builders = [
            'feed.xml' => [static fn (): string => buildPodcastFeedXml($pdo, resolveFeedSelfHref($pdo)), 'rss'],
            'sitemap.xml' => [static fn (): string => buildPodcastSitemapXml($pdo), 'urlset'],
        ];
        $results = [];
        foreach ($builders as $file => [$build, $root]) {
            try {
                $xml = simplexml_load_string(@$build(), SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                $results[$file] = $xml !== false && $xml->getName() === $root ? 'ok' : 'error';
            } catch (Throwable $e) {
                $results[$file] = 'error';
            }
        }
        return $results;
    } finally {
        activatePodcastContext($previous, $multipodcast);
    }
}

/** Reúne resultados y acciones sin devolver rutas absolutas ni errores internos. */
function loadSystemDiagnostics(PDO $pdo, string $dbPath, string $root): array
{
    $extensions = ['curl', 'dom', 'fileinfo', 'gd', 'iconv', 'pdo_sqlite', 'simplexml', 'sqlite3', 'xmlwriter', 'zip'];
    $missing = array_filter($extensions, static fn (string $extension): bool => !extension_loaded($extension));
    $sqlite = diagnosticsSqliteState($dbPath);
    $checks = [
        ['PHP', PHP_VERSION_ID >= 80100 ? 'ok' : 'error', PHP_VERSION . ' · ' . __('Se requiere PHP 8.1 o posterior.')],
        [__('Extensiones PHP'), $missing === [] ? 'ok' : 'error', $missing === []
            ? __('Las extensiones requeridas están disponibles.')
            : __('Instala o habilita estas extensiones: %s', implode(', ', $missing))],
        ['SQLite', $sqlite === 'busy' ? 'warning' : $sqlite, match ($sqlite) {
            'ok' => __('SQLite permite iniciar una transacción de escritura.'),
            'busy' => __('SQLite está ocupado. Vuelve a cargar el diagnóstico.'),
            default => __('Revisa los permisos del archivo SQLite y de su directorio para el usuario de PHP.'),
        }],
    ];

    $directories = [
        __('Directorio de SQLite') => dirname(realpath($dbPath) ?: $dbPath),
        __('Raíz de la aplicación') => $root,
        __('Audios') => $root . '/audios',
        __('Imágenes') => $root . '/images',
        __('Caché') => cacheDirectoryPath(),
        __('Backups') => podcastBackupDirectory($root),
    ];
    $disks = [];
    foreach ($directories as $label => $path) {
        $directory = diagnosticsDirectory($path);
        $checks[] = [$label, $directory['writable'] ? 'ok' : 'error', match (true) {
            !$directory['writable'] => __('Revisa el propietario y los permisos del directorio para el usuario de PHP.'),
            !$directory['present'] => __('El directorio aún no existe y se puede crear cuando haga falta.'),
            default => __('El directorio permite escritura.'),
        }];

        // Docker puede montar los medios y SQLite en volúmenes distintos.
        $device = @stat($directory['existing'])['dev'] ?? $path;
        if (!isset($disks[$device])) {
            $disks[$device] = ['labels' => [], 'free' => @disk_free_space($directory['existing'])];
        }
        $disks[$device]['labels'][] = $label;
    }
    foreach ($disks as $disk) {
        $free = $disk['free'];
        // Aviso orientativo para que el administrador pueda actuar antes de agotar el volumen.
        $minimum = 100 * 1024 * 1024;
        $checks[] = [__('Espacio libre') . ' · ' . implode(', ', $disk['labels']), $free !== false && $free >= $minimum ? 'ok' : 'warning', match (true) {
            $free === false => __('No se pudo consultar el espacio disponible.'),
            $free < $minimum => __('Quedan menos de 100 MiB. Libera espacio o amplía el volumen.'),
            default => formatBytes($free),
        }];
    }

    try {
        $xmlChecks = diagnosticsXmlChecks($pdo);
    } catch (Throwable $e) {
        $xmlChecks = ['feed.xml' => 'error', 'sitemap.xml' => 'error'];
    }
    foreach ($xmlChecks as $file => $state) {
        $target = $root . '/' . $file;
        // RSS sobrescribe el fichero existente. El sitemap se reemplaza mediante rename.
        $writable = is_writable($root) && is_executable($root) && (
            $file === 'sitemap.xml' || (!file_exists($target) && !is_link($target))
            || (is_file($target) && is_writable($target))
        ) && !is_dir($target);
        $checks[] = [$file, $state === 'ok' && $writable ? 'ok' : 'warning', match (true) {
            $state === 'missing' => __('Crea el podcast principal para comprobar este XML.'),
            $state === 'error' => __('No se pudo generar XML válido. Revisa las extensiones PHP, la configuración del podcast y sus episodios publicados.'),
            !$writable => __('El XML se generó en memoria. Revisa los permisos de publicación del archivo.'),
            default => __('XML generado y validado en memoria.'),
        }];
    }

    $scheduler = readScheduledCliResult($dbPath);
    $checks[] = [__('Planificador por cron'), match ($scheduler['state']) {
        'ok' => 'ok',
        'error' => 'error',
        'unknown' => 'info',
        default => 'warning',
    }, match ($scheduler['state']) {
        'ok' => __('Última ejecución de CLI correcta.'),
        'warning', 'error' => __('La última ejecución de CLI tuvo incidencias. Revisa el registro del comando.'),
        'stale' => __('Han pasado más de cinco minutos. Si usas cron cada minuto, revisa su configuración y registro.'),
        'busy' => __('El planificador está ocupado. Vuelve a cargar el diagnóstico.'),
        'unavailable' => __('No se puede leer el estado. Revisa los permisos del archivo de bloqueo y la hora del servidor.'),
        default => __('Aún no se ha registrado una ejecución. Si usas cron, ejecuta el comando con el usuario de PHP.'),
    } . ($scheduler['time'] !== null ? ' · ' . date('Y-m-d H:i T', $scheduler['time']) : '')];

    return $checks;
}

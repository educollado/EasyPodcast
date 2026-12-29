<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/system_diagnostics.php';
require_once __DIR__ . '/../lib/i18n.php';

test('el diagnóstico abre una base existente sin modificarla ni esperar a otro escritor', function () {
    if (!extension_loaded('pdo_sqlite')) {
        return;
    }
    $reservedPath = tempnam(sys_get_temp_dir(), 'ep-diag-');
    // Elimina el fichero reservado por tempnam y usa un nombre con caracteres de URI.
    unlink($reservedPath);
    $dbPath = $reservedPath . ' %?.sqlite';
    try {
        try {
            openDiagnosticsDatabase($dbPath);
            throw new AssertionError('Se abrió una base inexistente.');
        } catch (RuntimeException $e) {
            assert_true(!file_exists($dbPath));
        }

        $writer = new PDO('sqlite:' . $dbPath);
        $writer->exec('CREATE TABLE sample (id INTEGER PRIMARY KEY)');
        $before = file_get_contents($dbPath);
        $reader = openDiagnosticsDatabase($dbPath);
        assert_eq(1, (int) $reader->query('PRAGMA query_only')->fetchColumn());
        assert_eq('ok', diagnosticsSqliteState($dbPath));
        $writer->exec('BEGIN IMMEDIATE');
        try {
            assert_eq('busy', diagnosticsSqliteState($dbPath));
            assert_eq(0, (int) openDiagnosticsDatabase($dbPath)->query('SELECT COUNT(*) FROM sample')->fetchColumn());
        } finally {
            $writer->exec('ROLLBACK');
        }
        assert_eq($before, file_get_contents($dbPath));
    } finally {
        if (is_file($dbPath)) {
            unlink($dbPath);
        }
    }
});

test('el diagnóstico abre SQLite cuando PHP restringe los archivos con open_basedir', function () {
    if (!extension_loaded('pdo_sqlite') || !function_exists('exec')) {
        return;
    }
    $dbPath = tempnam(sys_get_temp_dir(), 'ep-diag-basedir-');
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->exec('CREATE TABLE sample (id INTEGER PRIMARY KEY)');
        // open_basedir solo puede endurecerse durante una petición. La prueba
        // usa otro proceso para reproducir la configuración web sin afectar al runner.
        $source = <<<'PHP'
            require $argv[1] . '/lib/system_diagnostics.php';
            echo openDiagnosticsDatabase($argv[2])->query('SELECT COUNT(*) FROM sample')->fetchColumn();
            echo ' ', diagnosticsSqliteState($argv[2]);
            PHP;
        $root = dirname(__DIR__);
        $allowedPaths = 'open_basedir=' . $root . PATH_SEPARATOR . dirname($dbPath);
        $command = escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg($allowedPaths) . ' -r ' . escapeshellarg($source)
            . ' -- ' . escapeshellarg($root) . ' ' . escapeshellarg($dbPath) . ' 2>&1';
        exec($command, $output, $status);
        assert_eq(0, $status, implode("\n", $output));
        assert_eq(['0 ok'], $output);
    } finally {
        unlink($dbPath);
    }
});

test('el diagnóstico valida el XML del podcast principal y conserva el contexto activo', function () {
    if (!extension_loaded('pdo_sqlite') || !extension_loaded('xmlwriter') || !extension_loaded('simplexml')) {
        return;
    }
    $previous = $GLOBALS['_active_podcast'] ?? null;
    $multipodcast = $GLOBALS['_multipodcast_enabled'] ?? false;
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    assert_eq(['feed.xml' => 'missing', 'sitemap.xml' => 'missing'], diagnosticsXmlChecks($pdo));

    // Un podcast secundario activo no sustituye al principal en los XML globales.
    $pdo->exec("INSERT INTO podcast (id, title, description, link) VALUES (1, 'Principal', '', 'https://example.test')");
    $pdo->exec('UPDATE app_settings SET multipodcast_enabled = 1, primary_podcast_id = 1 WHERE id = 1');
    $secondary = ['id' => 2, 'title' => 'Secundario'];
    activatePodcastContext($secondary, true);
    try {
        assert_eq(['feed.xml' => 'ok', 'sitemap.xml' => 'ok'], diagnosticsXmlChecks($pdo));
        assert_eq(2, activePodcastId($pdo));
        assert_true(multipodcastEnabled($pdo));
    } finally {
        activatePodcastContext($previous, $multipodcast);
    }
});

test('el diagnóstico distingue los ciclos CLI de las visitas y detecta un registro antiguo', function () {
    $dbPath = tempnam(sys_get_temp_dir(), 'ep-cron-');
    $path = scheduledPublicationLockPath($dbPath);
    try {
        assert_eq('unknown', readScheduledCliResult($dbPath)['state']);
        assert_true(!file_exists($path));
        withScheduledPublicationLock($dbPath, static fn (): int => 0);
        assert_eq('unknown', readScheduledCliResult($dbPath)['state']);

        foreach (['warning', 'error', 'ok'] as $state) {
            withScheduledPublicationLock($dbPath, static function ($lock) use ($dbPath, $state): void {
                assert_eq('busy', readScheduledCliResult($dbPath)['state']);
                assert_true(recordScheduledCliResult($lock, $state));
            });
            $current = readScheduledCliResult($dbPath);
            assert_eq($state, $current['state']);
            withScheduledPublicationLock($dbPath, static fn (): int => 0);
            assert_eq($current, readScheduledCliResult($dbPath));
            assert_eq('stale', readScheduledCliResult($dbPath, $current['time'] + 301)['state']);
        }
    } finally {
        unlink($path);
        unlink($dbPath);
    }
});

test('todas las cadenas del diagnóstico tienen traducción en los nueve catálogos', function () {
    $keys = ['Comprueba PHP, almacenamiento y publicación programada'];
    // Extrae las llamadas literales para que la prueba cubra también textos añadidos después.
    foreach (['system_diagnostics.php', 'lib/system_diagnostics.php'] as $source) {
        preg_match_all("/__\\('([^']+)'/", (string) file_get_contents(__DIR__ . '/../' . $source), $matches);
        array_push($keys, ...$matches[1]);
    }
    $catalogs = glob(__DIR__ . '/../locale/*.po') ?: [];
    assert_eq(9, count($catalogs));
    foreach ($catalogs as $catalog) {
        $messages = i18n_parse_po($catalog);
        foreach (array_unique($keys) as $key) {
            assert_true(!empty($messages[$key]), basename($catalog) . ' no traduce: ' . $key);
            assert_eq(substr_count($key, '%s'), substr_count($messages[$key], '%s'));
        }
    }
});

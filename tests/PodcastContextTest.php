<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/i18n.php';
require_once __DIR__ . '/../lib/podcast_context.php';

test('podcastStorageDirectory mantiene un almacén multimedia global en modo Multipodcast', function () {
    assert_eq('/srv/app/audios', podcastStorageDirectory('/srv/app', 'audios', ['slug' => 'aratos'], true));
    assert_eq('/srv/app/images', podcastStorageDirectory('/srv/app', 'images', ['slug' => 'otro'], false));
});

test('podcastBackupDirectory admite almacenamiento privado y conserva la ruta histórica', function () {
    $previous = getenv('PODCAST_BACKUP_DIR');
    try {
        putenv('PODCAST_BACKUP_DIR');
        assert_eq('/srv/public/backups', podcastBackupDirectory('/srv/public'));
        putenv('PODCAST_BACKUP_DIR=/srv/private/copias/');
        assert_eq('/srv/private/copias', podcastBackupDirectory('/srv/public'));
    } finally {
        putenv($previous === false ? 'PODCAST_BACKUP_DIR' : 'PODCAST_BACKUP_DIR=' . $previous);
    }
});

test('normalizePodcastSlug translitera y normaliza el directorio', function () {
    assert_eq('aratos-tecnologia', normalizePodcastSlug('  Aratós Tecnología  '));
    assert_eq('mi-podcast-2', normalizePodcastSlug('Mi Podcast 2'));
});

test('validatePodcastSlug rechaza rutas reservadas e inválidas', function () {
    assert_not_null(validatePodcastSlug('admin'));
    assert_not_null(validatePodcastSlug('transcript'));
    assert_not_null(validatePodcastSlug('2026'));
    assert_not_null(validatePodcastSlug('Podcast_Malo'));
    assert_null(validatePodcastSlug('podcast-valido'));
});

test('podcastPath añade el directorio únicamente en modo multipodcast', function () {
    $podcast = ['slug' => 'redes'];
    assert_eq('/redes/feed.xml', podcastPath($podcast, 'feed.xml', true));
    assert_eq('/feed.xml', podcastPath($podcast, 'feed.xml', false));
});

test('adminPodcastDashboardUrl conserva el podcast administrado en Multipodcast', function () {
    $podcast = ['slug' => 'redes y más'];

    assert_eq('admin.php?podcast=redes%20y%20m%C3%A1s&manage=1', adminPodcastDashboardUrl($podcast, true));
    assert_eq('admin.php', adminPodcastDashboardUrl($podcast, false));
    assert_eq('admin.php', adminPodcastDashboardUrl(null, true));
});

test('resolvePublicPodcast usa el podcast principal cuando Multipodcast está desactivado', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('CREATE TABLE podcast (id INTEGER PRIMARY KEY, title TEXT)');
    $pdo->exec("INSERT INTO podcast VALUES (1, 'Primero'), (2, 'Principal')");
    $pdo->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY, multipodcast_enabled INTEGER, homepage_podcast_id INTEGER, summary_hero_image_url TEXT, summary_title TEXT, summary_subtitle TEXT, summary_theme TEXT, summary_language TEXT, primary_podcast_id INTEGER)');
    $pdo->exec("INSERT INTO app_settings VALUES (1, 0, NULL, NULL, NULL, NULL, 'easypodcast', 'es_ES', 2)");

    assert_eq(2, (int) (resolvePublicPodcast($pdo)['id'] ?? 0));
});

test('resolveFeedPodcast usa el principal en la raíz y respeta el directorio solicitado', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('CREATE TABLE podcast (id INTEGER PRIMARY KEY, title TEXT, slug TEXT)');
    $pdo->exec("INSERT INTO podcast VALUES (1, 'Principal', 'principal'), (2, 'Secundario', 'secundario')");
    $pdo->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY, multipodcast_enabled INTEGER, homepage_podcast_id INTEGER, summary_hero_image_url TEXT, summary_title TEXT, summary_subtitle TEXT, summary_theme TEXT, summary_language TEXT, primary_podcast_id INTEGER)');
    $pdo->exec("INSERT INTO app_settings VALUES (1, 1, 2, NULL, NULL, NULL, 'easypodcast', 'es_ES', 1)");

    assert_eq(1, (int) (resolveFeedPodcast($pdo)['id'] ?? 0));
    assert_eq(2, (int) (resolveFeedPodcast($pdo, 'secundario')['id'] ?? 0));
    assert_null(resolveFeedPodcast($pdo, 'inexistente'));
});

test('resolveAdminPodcast limita el selector a los podcasts asignados', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { return; }
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('CREATE TABLE podcast (id INTEGER PRIMARY KEY, title TEXT, slug TEXT)');
    $pdo->exec("INSERT INTO podcast VALUES (1, 'Uno', 'uno'), (2, 'Dos', 'dos'), (3, 'Tres', 'tres')");
    $_SESSION['admin_user'] = 'user@example.com';
    $_SESSION['admin_is_global'] = 0;
    $_SESSION['admin_podcast_ids'] = [1, 3];
    unset($_SESSION['active_podcast_id']);

    assert_eq(3, (int) (resolveAdminPodcast($pdo, 'tres')['id'] ?? 0));
    assert_eq(3, (int) (resolveAdminPodcast($pdo, 'dos')['id'] ?? 0));
    unset($_SESSION['admin_user'], $_SESSION['admin_is_global'], $_SESSION['admin_podcast_ids'], $_SESSION['active_podcast_id']);
});

test('openPodcastDatabase configura busy_timeout, foreign_keys y synchronous', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { return; }
    $tmpDb = tempnam(sys_get_temp_dir(), 'ep_test_open_');
    try {
        $pdo = openPodcastDatabase($tmpDb);
        $busyTimeout = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
        $foreignKeys = (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn();
        $synchronous = (int) $pdo->query('PRAGMA synchronous')->fetchColumn();

        assert_eq(5000, $busyTimeout, 'Se esperaba busy_timeout = 5000');
        assert_eq(1, $foreignKeys, 'Se esperaba foreign_keys = 1 (ON)');
        assert_eq(1, $synchronous, 'Se esperaba synchronous = 1 (NORMAL)');
    } finally {
        unset($pdo);
        if (file_exists($tmpDb)) { @unlink($tmpDb); }
        if (file_exists($tmpDb . '-wal')) { @unlink($tmpDb . '-wal'); }
        if (file_exists($tmpDb . '-shm')) { @unlink($tmpDb . '-shm'); }
    }
});

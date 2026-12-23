<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/local_audio.php';
require_once __DIR__ . '/../lib/download_handler.php';
require_once __DIR__ . '/../lib/i18n.php';
require_once __DIR__ . '/../lib/migration_runner.php';

test('la identidad del audio coincide entre las tres formas históricas de URL', function () {
    assert_eq('canal/episodio uno.mp3', localAudioKey('https://example.test/canal/audios/episodio%20uno.mp3?v=1'));
    assert_eq('canal/episodio uno.mp3', localAudioKey('/audios/canal/episodio%20uno.mp3'));
    assert_eq('episodio.mp3', localAudioKey('audios/episodio.mp3'));
    assert_null(localAudioKey('/images/episodio.mp3'));
    assert_null(localAudioKey('/audios/.oculto.mp3'));
    assert_null(localAudioKey('/audios/no-es-audio.txt'));
});

test('el audio local admite rangos simples para reproducción y descarga', function () {
    assert_eq([0, 99], localAudioRange('', 100));
    assert_eq([3, 8], localAudioRange('bytes=3-8', 100));
    assert_eq([3, 99], localAudioRange('bytes=3-', 100));
    assert_eq([96, 99], localAudioRange('bytes=-4', 100));
    assert_eq([0, 99], localAudioRange('bytes=0-300', 100));
    assert_null(localAudioRange('bytes=100-', 100));
    assert_null(localAudioRange('bytes=-0', 100));
});

test('la migración registra referencias históricas sin cambiar sus URLs', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }

    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE podcast (id INTEGER PRIMARY KEY)');
    $pdo->exec('CREATE TABLE episodes (id INTEGER PRIMARY KEY, podcast_id INTEGER, audio_url TEXT, status TEXT)');
    $pdo->exec('INSERT INTO podcast (id) VALUES (1), (2)');
    $pdo->exec("INSERT INTO episodes VALUES (1, 1, 'https://example.test/uno/audios/viejo.mp3', 'published'),
        (2, 2, '/audios/uno/viejo.mp3?v=1', 'draft')");
    migration_v34($pdo);
    assert_eq(['uno/viejo.mp3', 'uno/viejo.mp3'], $pdo->query('SELECT local_audio_path FROM episodes ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    assert_eq('/audios/uno/viejo.mp3?v=1', $pdo->query('SELECT audio_url FROM episodes WHERE id = 2')->fetchColumn());
    assert_true(!podcastExclusivelyOwnsLocalAudio($pdo, 'uno/viejo.mp3', 1));
    assert_true(!canServeLocalAudio($pdo, 'uno/viejo.mp3'));
    $pdo->exec("UPDATE episodes SET status = 'published' WHERE id = 2");
    assert_true(canServeLocalAudio($pdo, 'uno/viejo.mp3'));
});

test('la publicación y los permisos limitan el tracking, la vista previa y el audio', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }

    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec(file_get_contents(__DIR__ . '/../schema.sql'));
    $pdo->exec("INSERT INTO podcast (id, title, description, link) VALUES (1, 'Uno', '', ''), (2, 'Dos', '', '')");
    $pdo->exec("INSERT INTO management (id, username, email, password, is_global) VALUES (1, 'editor', 'editor@example.test', 'fixture', 0)");
    $pdo->exec('INSERT INTO management_podcasts (management_id, podcast_id) VALUES (1, 2)');
    $pdo->exec("INSERT INTO episodes (id, podcast_id, guid, title, content, status, audio_url, local_audio_path, audio_mime_type, audio_size_bytes)
        VALUES (11, 1, 'privado', 'Privado', '', 'draft', '/audios/privado.mp3', 'privado.mp3', 'audio/mpeg', 100),
               (12, 2, 'publico', 'Público', '', 'published', '/audios/publico.mp3', 'publico.mp3', 'audio/mpeg', 100)");
    assert_true(claimLocalAudio($pdo, 'privado.mp3', 1));
    assert_true(!claimLocalAudio($pdo, 'privado.mp3', 2));
    assert_true(claimLocalAudio($pdo, 'publico.mp3', 2));

    $previousSession = $_SESSION ?? [];
    $hadPodcast = array_key_exists('_active_podcast', $GLOBALS);
    $previousPodcast = $GLOBALS['_active_podcast'] ?? null;
    $hadMultipodcast = array_key_exists('_multipodcast_enabled', $GLOBALS);
    $previousMultipodcast = $GLOBALS['_multipodcast_enabled'] ?? null;
    try {
        $_SESSION = [];
        assert_true(!canServeLocalAudio($pdo, 'privado.mp3'));
        assert_true(canServeLocalAudio($pdo, 'publico.mp3'));
        assert_true(!activateEpisodePodcastContext($pdo, 11));
        assert_null(getEpisodeInfo($pdo, 11));
        assert_null(getEpisodeAudioUrl($pdo, 11));

        establishAdminSession(['username' => 'editor', 'id' => 1, 'password' => 'fixture']);
        assert_true(adminCanPreviewPodcasts($pdo, [2]));
        assert_true(!adminCanPreviewPodcasts($pdo, [1]));
        assert_true(!canServeLocalAudio($pdo, 'privado.mp3'));
        $pdo->exec('DELETE FROM management_podcasts WHERE management_id = 1');
        assert_true(!adminCanPreviewPodcasts($pdo, [2]));

        $pdo->exec("UPDATE episodes SET status = 'published' WHERE id = 11");
        $_SESSION = [];
        assert_true(canServeLocalAudio($pdo, 'privado.mp3'));
        assert_true(activateEpisodePodcastContext($pdo, 11));
        assert_eq('/audios/privado.mp3', getEpisodeAudioUrl($pdo, 11));
    } finally {
        $_SESSION = $previousSession;
        unset($GLOBALS['_active_podcast'], $GLOBALS['_multipodcast_enabled']);
        if ($hadPodcast) {
            $GLOBALS['_active_podcast'] = $previousPodcast;
        }
        if ($hadMultipodcast) {
            $GLOBALS['_multipodcast_enabled'] = $previousMultipodcast;
        }
    }
});

test('el mensaje de propiedad del audio se traduce en todos los catálogos', function () {
    foreach (glob(__DIR__ . '/../locale/*.po') as $path) {
        $translations = i18n_parse_po($path);
        foreach (['El audio local no pertenece al podcast activo.', 'Limpiar', 'Borra audios e imágenes que no usa ningún episodio'] as $message) {
            if (basename($path) === 'es_ES.po') {
                assert_contains('msgid "' . $message . '"', file_get_contents($path));
            } else {
                assert_true(trim($translations[$message] ?? '') !== '', basename($path) . ' ' . $message);
            }
        }
    }
});

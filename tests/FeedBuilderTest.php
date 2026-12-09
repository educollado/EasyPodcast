<?php

declare(strict_types=1);

require_once __DIR__ . '/../feed_builder.php';

test('buildFeedTrackingUrl: genera URL absoluta al endpoint de tracking del feed', function () {
    $url = buildFeedTrackingUrl('https://example.com', 7);

    assert_eq('https://example.com/track?episode_id=7&action=feed', $url);
});

test('buildFeedTrackingUrl: mantiene el tracking en la raíz si la base contiene un slug', function () {
    $url = buildFeedTrackingUrl('https://example.com/mi-podcast', 7);

    assert_eq('https://example.com/track?episode_id=7&action=feed', $url);
});

test('buildTranscriptUrl: mantiene la transcripción en la raíz si la base contiene un slug', function () {
    assert_eq(
        'https://example.com/transcript?episode_id=7',
        buildTranscriptUrl('https://example.com/mi-podcast', 7)
    );
});

test('buildChaptersUrl mantiene los capítulos en la raíz si la base contiene un slug', function () {
    assert_eq('https://example.com/chapters?episode_id=7', buildChaptersUrl('https://example.com/mi-podcast', 7));
});

test('buildPodcastFeedXml publica podcast:chapters con el MIME oficial', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true) || !class_exists('XMLWriter')) {
        return;
    }

    // Esta prueba modifica el contexto global que comparten todos los tests del
    // runner. Se conserva el estado previo para no condicionar pruebas posteriores.
    $hadActivePodcast = array_key_exists('_active_podcast', $GLOBALS);
    $previousActivePodcast = $GLOBALS['_active_podcast'] ?? null;
    $hadMultipodcastState = array_key_exists('_multipodcast_enabled', $GLOBALS);
    $previousMultipodcastState = $GLOBALS['_multipodcast_enabled'] ?? null;

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    $pdo->exec("INSERT INTO podcast (id, title, description, link) VALUES (1, 'Canal', 'Descripción', 'https://example.com')");
    $pdo->exec("INSERT INTO episodes (id, podcast_id, guid, title, content, pub_date, audio_url, audio_mime_type, audio_size_bytes, duration, status) VALUES (7, 1, 'g-7', 'Episodio', 'Texto', '2026-01-01 10:00:00', 'https://example.com/audio.mp3', 'audio/mpeg', 100, '00:02:00', 'published')");
    $pdo->exec("INSERT INTO episode_chapters (podcast_id, episode_id, start_time, title, position) VALUES (1, 7, 0, 'Inicio', 0)");
    $pdo->exec("INSERT INTO podcast_funding_links (podcast_id, label, url, position) VALUES (1, 'Apoya & escucha', 'https://example.com/apoyo?a=1&b=2', 0)");

    try {
        // El feed necesita el podcast completo; usar la fila real evita avisos por
        // campos ausentes y reproduce el contexto de ejecución de la aplicación.
        $podcast = $pdo->query('SELECT * FROM podcast WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        activatePodcastContext(is_array($podcast) ? $podcast : null, false);

        $xml = buildPodcastFeedXml($pdo, 'https://example.com/feed.xml');
        assert_contains('<podcast:chapters url="https://example.com/chapters?episode_id=7" type="application/json+chapters"/>', $xml);
        assert_contains('<podcast:funding url="https://example.com/apoyo?a=1&amp;b=2">Apoya &amp; escucha</podcast:funding>', $xml);
    } finally {
        if ($hadActivePodcast) {
            $GLOBALS['_active_podcast'] = $previousActivePodcast;
        } else {
            unset($GLOBALS['_active_podcast']);
        }
        if ($hadMultipodcastState) {
            $GLOBALS['_multipodcast_enabled'] = $previousMultipodcastState;
        } else {
            unset($GLOBALS['_multipodcast_enabled']);
        }
    }
});

test('applicationHomeUrlFromBaseUrl: elimina el directorio del podcast', function () {
    assert_eq(
        'https://podcasts.example:8443',
        applicationHomeUrlFromBaseUrl('https://podcasts.example:8443/tecnologia')
    );
});

test('normalizeEnclosureMime: usa el MIME original aunque la URL de tracking no tenga extensión', function () {
    $mime = normalizeEnclosureMime('audio/mpeg', 'https://example.com/track.php?episode_id=7&action=feed');

    assert_eq('audio/mpeg', $mime);
});

test('normalizeItunesKeywords: descarta elementos vacíos y conserva una lista separada por comas', function () {
    assert_eq(
        'MotoGP, Moto2, motociclismo',
        normalizeItunesKeywords(' MotoGP, , Moto2 , motociclismo ')
    );
});

test('writeItunesKeywords: emite la etiqueta itunes:keywords solo con valores', function () {
    $xml = new XMLWriter();
    $xml->openMemory();
    writeItunesKeywords($xml, ' MotoGP, , Moto2 ');

    assert_eq('<itunes:keywords>MotoGP, Moto2</itunes:keywords>', $xml->outputMemory());
});

test('buildPodcastFeedXml respeta límite cero, límite positivo y excluye borradores', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true) || !class_exists('XMLWriter')) {
        return;
    }

    $hadActivePodcast = array_key_exists('_active_podcast', $GLOBALS);
    $previousActivePodcast = $GLOBALS['_active_podcast'] ?? null;
    $hadMultipodcastState = array_key_exists('_multipodcast_enabled', $GLOBALS);
    $previousMultipodcastState = $GLOBALS['_multipodcast_enabled'] ?? null;

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    $pdo->exec("INSERT INTO podcast (id, title, description, link, rss_item_limit) VALUES (1, 'Canal', 'Descripción', 'https://example.com', 0)");
    $insert = $pdo->prepare("INSERT INTO episodes (id, podcast_id, guid, title, content, pub_date, audio_url, audio_mime_type, audio_size_bytes, status) VALUES (:id, 1, :guid, :title, 'Texto', :date, :audio, 'audio/mpeg', 100, :status)");
    foreach ([
        [1, 'g-1', 'Publicado antiguo', '2026-01-01 10:00:00', 'https://example.com/1.mp3', 'published'],
        [2, 'g-2', 'Publicado nuevo', '2026-02-01 10:00:00', 'https://example.com/2.mp3', 'published'],
        [3, 'g-3', 'Borrador', '2026-03-01 10:00:00', 'https://example.com/3.mp3', 'draft'],
    ] as [$id, $guid, $title, $date, $audio, $status]) {
        $insert->execute(compact('id', 'guid', 'title', 'date', 'audio', 'status'));
    }

    try {
        $podcast = $pdo->query('SELECT * FROM podcast WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        activatePodcastContext(is_array($podcast) ? $podcast : null, false);
        $unlimitedXml = buildPodcastFeedXml($pdo, 'https://example.com/feed.xml');
        assert_eq(2, substr_count($unlimitedXml, '<item>'));
        assert_true(!str_contains($unlimitedXml, 'Borrador'));

        $pdo->exec('UPDATE podcast SET rss_item_limit = 1 WHERE id = 1');
        $podcast = $pdo->query('SELECT * FROM podcast WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        activatePodcastContext(is_array($podcast) ? $podcast : null, false);
        $limitedXml = buildPodcastFeedXml($pdo, 'https://example.com/feed.xml');
        assert_eq(1, substr_count($limitedXml, '<item>'));
        assert_contains('Publicado nuevo', $limitedXml);
        assert_true(!str_contains($limitedXml, 'Publicado antiguo'));
    } finally {
        if ($hadActivePodcast) {
            $GLOBALS['_active_podcast'] = $previousActivePodcast;
        } else {
            unset($GLOBALS['_active_podcast']);
        }
        if ($hadMultipodcastState) {
            $GLOBALS['_multipodcast_enabled'] = $previousMultipodcastState;
        } else {
            unset($GLOBALS['_multipodcast_enabled']);
        }
    }
});

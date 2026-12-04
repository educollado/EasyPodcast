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

    try {
        // El feed necesita el podcast completo; usar la fila real evita avisos por
        // campos ausentes y reproduce el contexto de ejecución de la aplicación.
        $podcast = $pdo->query('SELECT * FROM podcast WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        activatePodcastContext(is_array($podcast) ? $podcast : null, false);

        $xml = buildPodcastFeedXml($pdo, 'https://example.com/feed.xml');
        assert_contains('<podcast:chapters url="https://example.com/chapters?episode_id=7" type="application/json+chapters"/>', $xml);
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

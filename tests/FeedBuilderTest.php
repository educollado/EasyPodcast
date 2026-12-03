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

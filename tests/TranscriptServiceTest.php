<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/transcript_service.php';

test('normalizeWebVtt normaliza saltos y conserva un WebVTT válido', function () {
    $vtt = normalizeWebVtt("\xEF\xBB\xBFWEBVTT\r\n\r\n00:00:00.000 --> 00:00:02.000\r\nHola\r\n");
    assert_eq("WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nHola\n", $vtt);
});

test('normalizeWebVtt rechaza contenido que no es WebVTT', function () {
    $failed = false;
    try {
        normalizeWebVtt('Esto no es WebVTT');
    } catch (RuntimeException $e) {
        $failed = true;
    }
    assert_true($failed);
});

test('normalizeWebVtt rechaza un encabezado sin cues válidos', function () {
    $failed = false;
    try {
        normalizeWebVtt("WEBVTT\n\nTexto sin marcas de tiempo\n");
    } catch (RuntimeException $e) {
        $failed = true;
    }
    assert_true($failed);
});

test('webVttToPlainText extrae cues y elimina marcas', function () {
    $vtt = "WEBVTT\n\n1\n00:00:00.000 --> 00:00:02.000\n<v Ana>Hola &amp; bienvenidos</v>\n\n00:00:02.000 --> 00:00:04.000\nSegundo párrafo\n";
    assert_eq("Hola & bienvenidos\nSegundo párrafo", webVttToPlainText($vtt));
});

test('normalizeTranscriptLanguage valida códigos habituales', function () {
    assert_eq('es-ES', normalizeTranscriptLanguage('es-ES'));
    assert_null(normalizeTranscriptLanguage(''));
});

test('buildTranscriptUrl mantiene el endpoint en la raíz', function () {
    assert_eq(
        'https://example.com/transcript?episode_id=12',
        buildTranscriptUrl('https://example.com/mi-podcast', 12)
    );
});

test('las cadenas de transcripción están traducidas en todos los idiomas', function () {
    $messages = [
        'Transcripción WebVTT',
        'Formato Podcasting 2.0; máximo 2 MB.',
        'Idioma de la transcripción',
        'Eliminar la transcripción actual',
        'Leer transcripción',
        'Descargar WebVTT',
        'La transcripción supera el máximo de 2 MB.',
        'La transcripción debe ser un fichero WebVTT UTF-8 válido.',
        'El fichero de transcripción debe comenzar por WEBVTT.',
        'No se pudo subir la transcripción.',
        'La transcripción debe tener extensión .vtt.',
        'La subida de la transcripción no es válida.',
        'No se pudo leer la transcripción subida.',
        'El idioma de la transcripción no es válido. Usa un código como es o es-ES.',
    ];
    foreach (glob(__DIR__ . '/../locale/*.po') ?: [] as $localeFile) {
        $translations = i18n_parse_po($localeFile);
        foreach ($messages as $message) {
            assert_true(isset($translations[$message]) && $translations[$message] !== '', basename($localeFile) . ' no traduce: ' . $message);
        }
    }
});

<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/chapter_service.php';

test('parseChapterStartTime acepta segundos y HH:MM:SS', function () {
    assert_eq(90.5, parseChapterStartTime('90.5'));
    assert_eq(3723.25, parseChapterStartTime('01:02:03.250'));
    assert_null(parseChapterStartTime('01:72:00'));
});

test('validateEpisodeChapters exige orden, títulos y duración', function () {
    $valid = validateEpisodeChapters([
        ['startTime' => 0, 'title' => 'Inicio'],
        ['startTime' => 30, 'title' => 'Tema'],
    ], '00:01:00');
    assert_eq(30.0, $valid[1]['start_time']);

    foreach ([
        [['startTime' => 0, 'title' => '']],
        [['startTime' => 30, 'title' => 'A'], ['startTime' => 30, 'title' => 'B']],
        [['startTime' => 60, 'title' => 'Final']],
    ] as $invalid) {
        $failed = false;
        try {
            validateEpisodeChapters($invalid, '00:01:00');
        } catch (RuntimeException $e) {
            $failed = true;
        }
        assert_true($failed);
    }
});

test('chapterDocument genera JSON Chapters 1.2.0', function () {
    assert_eq([
        'version' => '1.2.0',
        'chapters' => [['startTime' => 12.0, 'title' => 'Tema']],
    ], chapterDocument([['startTime' => 12, 'title' => 'Tema', 'id' => 4]]));
});

test('buildChaptersUrl mantiene el endpoint en la raíz', function () {
    assert_eq('https://example.com/chapters?episode_id=8', buildChaptersUrl('https://example.com/podcast', 8));
});

test('la migración y el servicio aíslan capítulos por podcast', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    require_once __DIR__ . '/../lib/migration_runner.php';
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE podcast (id INTEGER PRIMARY KEY)');
    $pdo->exec('CREATE TABLE episodes (id INTEGER PRIMARY KEY, podcast_id INTEGER NOT NULL)');
    $pdo->exec('INSERT INTO podcast (id) VALUES (1), (2)');
    $pdo->exec('INSERT INTO episodes (id, podcast_id) VALUES (10, 1), (20, 2)');
    migration_v31($pdo);
    replaceEpisodeChapters($pdo, 10, 1, [['start_time' => 0.0, 'title' => 'Uno']]);
    replaceEpisodeChapters($pdo, 20, 2, [['start_time' => 5.0, 'title' => 'Dos']]);
    assert_eq('Uno', loadEpisodeChapters($pdo, 10, 1)[0]['title']);
    assert_eq([], loadEpisodeChapters($pdo, 10, 2));
});

test('las cadenas de capítulos interactivos existen en todos los idiomas', function () {
    $messages = [
        'Capítulos interactivos', 'Añadir capítulo interactivo', 'Tiempo de inicio',
        'Título del capítulo interactivo',
        'Añade tiempos en formato HH:MM:SS y títulos. Deben estar ordenados y dentro de la duración del episodio.',
        'Cada capítulo interactivo debe tener un título.',
        'Los capítulos interactivos no tienen un formato válido.',
        'Usa tiempos de capítulo válidos, por ejemplo 00:01:30.',
        'Los tiempos de capítulos deben estar ordenados y no pueden repetirse.',
        'El inicio de un capítulo no puede alcanzar ni superar la duración del episodio.',
        'Listar capítulos interactivos', 'Crear capítulo interactivo',
        'Actualizar capítulo interactivo', 'Borrar capítulo interactivo',
    ];
    foreach (glob(__DIR__ . '/../locale/*.po') ?: [] as $localeFile) {
        $translations = i18n_parse_po($localeFile);
        foreach ($messages as $message) {
            assert_true(isset($translations[$message]) && $translations[$message] !== '', basename($localeFile) . ' no traduce: ' . $message);
        }
    }
});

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

test('validateEpisodeChapters admite enlaces e imágenes HTTPS y bloquea esquemas inseguros', function () {
    $valid = validateEpisodeChapters([[
        'startTime' => 12,
        'title' => 'Tema',
        'url' => 'https://example.com/tema',
        'img' => 'https://example.com/tema.jpg',
    ]], '00:01:00');
    assert_eq('https://example.com/tema', $valid[0]['url']);
    assert_eq('https://example.com/tema.jpg', $valid[0]['image_url']);

    foreach (['javascript:alert(1)', 'http://example.com/inseguro'] as $unsafeUrl) {
        $failed = false;
        try {
            validateEpisodeChapters([['startTime' => 0, 'title' => 'Tema', 'url' => $unsafeUrl]]);
        } catch (RuntimeException $e) {
            $failed = true;
        }
        assert_true($failed);
    }
});

test('chapterDocument publica img y url con los nombres del estándar', function () {
    $document = chapterDocument([[
        'startTime' => 12,
        'title' => 'Tema',
        'url' => 'https://example.com/tema',
        'img' => 'https://example.com/tema.jpg',
    ]]);
    assert_eq('https://example.com/tema.jpg', $document['chapters'][0]['img']);
    assert_eq('https://example.com/tema', $document['chapters'][0]['url']);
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
    migration_v32($pdo);
    replaceEpisodeChapters($pdo, 10, 1, [['start_time' => 0.0, 'title' => 'Uno']]);
    replaceEpisodeChapters($pdo, 20, 2, [['start_time' => 5.0, 'title' => 'Dos']]);
    $chapters = loadEpisodeChapters($pdo, 10, 1);
    assert_eq('Uno', $chapters[0]['title']);
    assert_eq('', $chapters[0]['url']);
    assert_eq('', $chapters[0]['img']);
    assert_eq([], loadEpisodeChapters($pdo, 10, 2));
});

test('las imágenes locales respetan pertenencia Multipodcast', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    // El workflow monta el repositorio como solo lectura dentro del contenedor.
    // Se usa una raíz aislada y escribible que se elimina siempre al finalizar.
    $applicationRoot = sys_get_temp_dir() . '/easypodcast-chapter-' . bin2hex(random_bytes(5));
    $imagesDir = $applicationRoot . '/images';
    if (!mkdir($imagesDir, 0777, true) && !is_dir($imagesDir)) {
        throw new RuntimeException('No se pudo crear el directorio temporal de imágenes.');
    }
    $imageName = 'chapter-ownership-' . bin2hex(random_bytes(5)) . '.jpg';
    $imagePath = $imagesDir . '/' . $imageName;
    try {
        if (file_put_contents($imagePath, 'test') === false) {
            throw new RuntimeException('No se pudo crear la imagen temporal del test.');
        }
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
        $pdo->exec("INSERT INTO podcast (id, title, description, link, slug) VALUES (1, 'Uno', '', 'https://example.com/uno', 'uno'), (2, 'Dos', '', 'https://example.com/dos', 'dos')");
        $stmt = $pdo->prepare("INSERT INTO episodes (podcast_id, guid, title, content, audio_url, audio_mime_type, audio_size_bytes, image_url) VALUES (1, 'g1', 'Uno', '', '/audios/uno.mp3', 'audio/mpeg', 1, :image_url)");
        $stmt->execute([':image_url' => '/images/' . $imageName]);
        $chapters = [['image_url' => '/images/' . $imageName]];
        validateChapterImageOwnership($pdo, $chapters, ['id' => 1, 'link' => 'https://example.com/uno'], true, [], $applicationRoot);

        $failed = false;
        try {
            validateChapterImageOwnership($pdo, $chapters, ['id' => 2, 'link' => 'https://example.com/dos'], true, [], $applicationRoot);
        } catch (RuntimeException $e) {
            $failed = true;
        }
        assert_true($failed);
    } finally {
        @unlink($imagePath);
        @rmdir($imagesDir);
        @rmdir($applicationRoot);
    }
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
        'La URL del capítulo no es válida o no es segura.',
        'Las imágenes locales de capítulos deben estar dentro de /images/.',
        'La imagen local del capítulo no pertenece al podcast activo.',
        'Enlace relacionado', 'Imagen del capítulo', 'Subir', 'Bajar',
        'Importar JSON Chapters',
        'El fichero de capítulos no es un JSON Chapters válido.',
        'Capítulos importados. Revisa los datos antes de guardar.',
        'Añade tiempos, títulos, enlaces e imágenes HTTPS opcionales. Usa los controles para reordenar sin perder la secuencia temporal.',
        'Más información sobre %s',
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

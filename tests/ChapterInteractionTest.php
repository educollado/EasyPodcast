<?php

declare(strict_types=1);

test('el editor avanzado permite importar y reordenar capítulos', function () {
    $page = file_get_contents(__DIR__ . '/../add_episode.php');
    $script = file_get_contents(__DIR__ . '/../assets/js/add_episode.js');
    assert_true(is_string($page));
    assert_true(is_string($script));
    assert_contains('id="import_chapters_file"', $page);
    assert_contains("reader.readAsText(file, 'UTF-8');", $script);
    assert_contains('documentData.chapters.forEach', $script);
    assert_contains('function moveRow(direction)', $script);
    assert_contains('siblingStart.value = previousTime;', $script);
    assert_contains("img: row.querySelector('[data-chapter-image]').value.trim()", $script);
    assert_contains("field.className = 'chapter-editor-field';", $script);
    assert_contains('row.append(startField, titleField, linkField, imageField, controls);', $script);

    $style = file_get_contents(__DIR__ . '/../assets/css/admin-common.css');
    assert_true(is_string($style));
    assert_contains('.chapter-editor-field > span', $style);
});

test('el reproductor resalta el capítulo activo y conserva enlaces accesibles', function () {
    $page = file_get_contents(__DIR__ . '/../episode.php');
    $script = file_get_contents(__DIR__ . '/../assets/js/episode_chapters.js');
    $style = file_get_contents(__DIR__ . '/../assets/css/episode.css');
    assert_true(is_string($page));
    assert_true(is_string($script));
    assert_true(is_string($style));
    assert_contains('data-chapter-item', $page);
    assert_contains('class="chapter-image"', $page);
    assert_contains('rel="noopener noreferrer"', $page);
    assert_contains("player.addEventListener('timeupdate', updateActiveChapter);", $script);
    assert_contains("button.setAttribute('aria-current', 'true');", $script);
    assert_contains('.interactive-chapters li.is-active button', $style);
});

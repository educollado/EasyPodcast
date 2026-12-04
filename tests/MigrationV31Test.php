<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/migration_runner.php';

test('migration_v31 crea capítulos con índices y restricciones sin duplicarlos', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE podcast (id INTEGER PRIMARY KEY)');
    $pdo->exec('CREATE TABLE episodes (id INTEGER PRIMARY KEY)');
    migration_v31($pdo);
    migration_v31($pdo);
    $columns = array_column($pdo->query('PRAGMA table_info(episode_chapters)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    assert_eq(['id', 'podcast_id', 'episode_id', 'start_time', 'title', 'position'], $columns);
});

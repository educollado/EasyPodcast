<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/migration_runner.php';

test('migration_v32 añade URL e imagen sin duplicarlas', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE episode_chapters (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
    migration_v32($pdo);
    migration_v32($pdo);
    $columns = array_column($pdo->query('PRAGMA table_info(episode_chapters)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    assert_eq(1, count(array_filter($columns, static fn (string $name): bool => $name === 'url')));
    assert_eq(1, count(array_filter($columns, static fn (string $name): bool => $name === 'image_url')));
});

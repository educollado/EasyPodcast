<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/migration_runner.php';

test('migration_v30 añade las columnas de transcripción sin duplicarlas', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE episodes (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');

    migration_v30($pdo);
    migration_v30($pdo);

    $columns = array_column($pdo->query('PRAGMA table_info(episodes)')->fetchAll(), 'name');
    foreach (['transcript_vtt', 'transcript_text', 'transcript_language'] as $column) {
        assert_eq(1, count(array_filter($columns, static fn (string $name): bool => $name === $column)));
    }
});

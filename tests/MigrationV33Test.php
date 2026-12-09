<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/migration_runner.php';

test('migration_v33 crea enlaces de apoyo aislados por podcast sin duplicarlos', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE podcast (id INTEGER PRIMARY KEY)');
    migration_v33($pdo);
    migration_v33($pdo);

    $tables = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'podcast_funding_links'")->fetchColumn();
    $indexes = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_podcast_funding_links'")->fetchColumn();
    assert_eq(1, $tables);
    assert_eq(1, $indexes);
});

<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/api_podcast_handler.php';

test('validateApiPodcastFundingLinks normaliza la colección JSON', function () {
    $result = validateApiPodcastFundingLinks([
        ['label' => 'Patreon', 'url' => 'https://patreon.example/canal'],
        ['label' => 'Membresía', 'url' => 'https://members.example/canal'],
    ]);

    assert_eq('', $result['error']);
    assert_eq(2, count($result['links']));
    assert_eq('Membresía', $result['links'][1]['label']);
    assert_eq(1, $result['links'][1]['position']);
});

test('validateApiPodcastFundingLinks rechaza formatos y URLs inseguros', function () {
    assert_true(validateApiPodcastFundingLinks('no-es-lista')['error'] !== '');
    assert_true(validateApiPodcastFundingLinks([['label' => 'Sin URL']])['error'] !== '');
    assert_true(validateApiPodcastFundingLinks([
        ['label' => 'Inseguro', 'url' => 'http://example.com/apoyo'],
    ])['error'] !== '');
});

test('apiPodcastResponseData incluye enlaces sin IDs internos', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    $pdo->exec("INSERT INTO podcast (id, title, description, link) VALUES (1, 'Uno', 'D', 'https://one.example')");
    replacePodcastFundingLinks($pdo, 1, [
        ['label' => 'Apoyar', 'url' => 'https://one.example/apoyo'],
    ]);

    $podcast = $pdo->query('SELECT * FROM podcast WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    $response = apiPodcastResponseData($pdo, $podcast ?: []);

    assert_eq([
        ['label' => 'Apoyar', 'url' => 'https://one.example/apoyo'],
    ], $response['funding_links']);
    assert_true(!array_key_exists('id', $response['funding_links'][0]));
    assert_true(!array_key_exists('podcast_id', $response['funding_links'][0]));
});

test('documentación API publica el contrato funding_links', function () {
    $source = (string) file_get_contents(__DIR__ . '/../api_docs.php');
    assert_contains('app_language, funding_links', $source);
    assert_contains('"funding_links":[{"label":"Patreon"', $source);
});

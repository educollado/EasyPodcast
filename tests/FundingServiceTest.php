<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/funding_service.php';

test('validatePodcastFundingLinks acepta varios enlaces HTTPS y conserva el orden', function () {
    $result = validatePodcastFundingLinks(
        ['Donar', 'Hazte miembro'],
        ['https://example.com/donar', 'https://members.example.org/alta']
    );

    assert_eq('', $result['error']);
    assert_eq(2, count($result['links']));
    assert_eq('Hazte miembro', $result['links'][1]['label']);
    assert_eq(1, $result['links'][1]['position']);
});

test('validatePodcastFundingLinks rechaza HTTP, filas incompletas y exceso de enlaces', function () {
    $http = validatePodcastFundingLinks(['Donar'], ['http://example.com']);
    assert_true($http['error'] !== '');

    $incomplete = validatePodcastFundingLinks(['Donar'], ['']);
    assert_true($incomplete['error'] !== '');

    $longLabel = validatePodcastFundingLinks(
        [str_repeat('a', PODCAST_FUNDING_LABEL_MAX_LENGTH + 1)],
        ['https://example.com']
    );
    assert_true($longLabel['error'] !== '');

    $longUrl = validatePodcastFundingLinks(
        ['Donar'],
        ['https://example.com/' . str_repeat('a', PODCAST_FUNDING_URL_MAX_LENGTH)]
    );
    assert_true($longUrl['error'] !== '');

    $labels = array_fill(0, PODCAST_FUNDING_MAX_LINKS + 1, 'Apoyar');
    $urls = [];
    for ($index = 0; $index <= PODCAST_FUNDING_MAX_LINKS; $index++) {
        $urls[] = 'https://example.com/' . $index;
    }
    $excess = validatePodcastFundingLinks($labels, $urls);
    assert_true($excess['error'] !== '');
});

test('replacePodcastFundingLinks mantiene aislamiento por podcast', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    $pdo->exec("INSERT INTO podcast (id, title, description, link) VALUES (1, 'Uno', 'D', 'https://one.example'), (2, 'Dos', 'D', 'https://two.example')");

    replacePodcastFundingLinks($pdo, 1, [['label' => 'Uno', 'url' => 'https://one.example/apoyo']]);
    replacePodcastFundingLinks($pdo, 2, [['label' => 'Dos', 'url' => 'https://two.example/apoyo']]);
    replacePodcastFundingLinks($pdo, 1, [['label' => 'Nuevo', 'url' => 'https://one.example/nuevo']]);

    assert_eq('Nuevo', loadPodcastFundingLinks($pdo, 1)[0]['label'] ?? null);
    assert_eq('Dos', loadPodcastFundingLinks($pdo, 2)[0]['label'] ?? null);
});

test('replacePodcastFundingLinks participa en una transacción existente', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    $pdo->exec("INSERT INTO podcast (id, title, description, link) VALUES (1, 'Uno', 'D', 'https://one.example')");

    $pdo->beginTransaction();
    replacePodcastFundingLinks($pdo, 1, [['label' => 'Apoyar', 'url' => 'https://one.example/apoyo']]);
    assert_true($pdo->inTransaction(), 'El servicio no debe cerrar la transacción del llamador.');
    $pdo->rollBack();

    assert_eq(0, (int) $pdo->query('SELECT COUNT(*) FROM podcast_funding_links')->fetchColumn());
});

test('footer escapa texto y URL de todos los enlaces de apoyo', function () {
    $source = (string) file_get_contents(__DIR__ . '/../footer.php');
    assert_contains("esc((string) \$_fundingLink['url'])", $source);
    assert_contains("esc((string) \$_fundingLink['label'])", $source);
    assert_contains('rel="noopener noreferrer"', $source);
    assert_contains('<?php if ($_footerFundingLinks !== []): ?>', $source);
});

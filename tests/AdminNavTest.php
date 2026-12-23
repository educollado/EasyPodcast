<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/i18n.php';
require_once __DIR__ . '/../lib/view_helpers.php';
require_once __DIR__ . '/../lib/csrf.php';

function renderAdminNavFixture(string $page, ?array $podcast = null): string
{
    $currentAdminPage = $page;
    $dbPath = sys_get_temp_dir() . '/easypodcast-nav-missing/db.sqlite';
    $GLOBALS['_multipodcast_enabled'] = true;
    $GLOBALS['_active_podcast'] = $podcast;
    $_SESSION['csrf_token'] = 'test-token';
    $previousRole = $_SESSION['admin_is_global'] ?? null;
    $_SESSION['admin_is_global'] ??= 1;

    ob_start();
    include __DIR__ . '/../admin_nav.php';
    $content = (string) ob_get_clean();
    if ($previousRole === null) {
        unset($_SESSION['admin_is_global']);
    } else {
        $_SESSION['admin_is_global'] = $previousRole;
    }
    return $content;
}

test('barra multipodcast general oculta las opciones internas y permite elegir podcast', function () {
    $html = renderAdminNavFixture('multipodcast');

    assert_contains('href="multipodcast.php">EasyPodcast', $html);
    assert_contains('class="admin-nav-podcast-selector"', $html);
    assert_contains('name="podcast"', $html);
    assert_contains('data-navigation-url="multipodcast.php" selected>Multipodcast</option>', $html);
    assert_contains('href="update.php"', $html);
    assert_contains('href="backups.php"', $html);
    assert_true(!str_contains($html, 'href="admin_account.php"'));
    assert_true(!str_contains($html, 'href="media_cleanup.php"'));
    assert_true(!str_contains($html, 'href="cache_management.php"'));
    assert_true(!str_contains($html, 'href="change_password.php"'));
    assert_true(!str_contains($html, 'href="twofa_management.php"'));
    assert_true(!str_contains($html, 'href="api_tokens.php"'));
    assert_contains('>Administración<', $html);
    assert_contains('href="podcasts_management.php">Podcasts</a>', $html);
    assert_contains('Ver podcasts ↗', $html);
    assert_true(!str_contains($html, '>Panel<'));
    assert_true(!str_contains($html, '>Capítulos<'));
});

test('Podcasts aparece junto a Administración y se activa en su gestión', function () {
    $html = renderAdminNavFixture('podcasts');

    $administrationPosition = strpos($html, 'href="multipodcast.php">Administración</a>');
    $podcastsPosition = strpos($html, 'href="podcasts_management.php">Podcasts</a>');
    assert_true(is_int($administrationPosition) && is_int($podcastsPosition));
    assert_true($administrationPosition < $podcastsPosition);
    assert_contains('class="admin-nav-link active" href="podcasts_management.php"', $html);
});

test('el selector superior navega a Multipodcast sin enviarlo como podcast', function () {
    $script = file_get_contents(__DIR__ . '/../assets/js/admin.js');

    assert_true(is_string($script));
    assert_contains('selectedOption.dataset.navigationUrl', $script);
    assert_contains('window.location.assign(navigationUrl);', $script);
});

test('barra de un podcast muestra sus opciones de administración', function () {
    $html = renderAdminNavFixture('podcast', ['id' => 2, 'slug' => 'demo']);

    assert_contains('href="multipodcast.php">EasyPodcast', $html);
    assert_contains('>Administración<', $html);
    assert_contains('>Capítulos<', $html);
    assert_contains('href="/demo/"', $html);
    assert_contains('Ver podcast ↗', $html);

    assert_true(!str_contains($html, 'href="cache_management.php"'));
    assert_true(!str_contains($html, 'href="backups.php"'));

    unset($GLOBALS['_multipodcast_enabled'], $GLOBALS['_active_podcast']);
});

test('caché mantiene el selector Multipodcast pero no aparece en el menú superior', function () {
    $html = renderAdminNavFixture('cache', ['id' => 2, 'slug' => 'demo']);

    assert_contains('action="cache_management.php"', $html);
    assert_contains('href="multipodcast.php"', $html);
    assert_true(!str_contains($html, 'href="cache_management.php"'));
    assert_true(!str_contains($html, '>Panel<'));
    assert_true(!str_contains($html, '>Capítulos<'));

    unset($GLOBALS['_multipodcast_enabled'], $GLOBALS['_active_podcast']);
});

test('el panel de podcast no duplica las herramientas globales de Multipodcast', function () {
    $source = file_get_contents(__DIR__ . '/../admin.php');

    assert_true(is_string($source));
    assert_contains('<?php if (!$adminMultipodcastEnabled && adminSessionIsGlobal()): ?>', $source);
    assert_contains('<a class="admin-card" href="backups.php">', $source);
    assert_contains('<a class="admin-card" href="api_tokens.php">', $source);
});

test('los ajustes rápidos conservan el contexto del podcast tras guardar', function () {
    $source = file_get_contents(__DIR__ . '/../admin.php');

    assert_true(is_string($source));
    assert_contains('header(\'Location: \' . $adminDashboardUrl);', $source);
    assert_contains('action="<?= esc($adminDashboardUrl) ?>"', $source);
});

test('los dashboards identifican el ámbito administrado en el encabezado', function () {
    $podcastDashboard = file_get_contents(__DIR__ . '/../admin.php');
    $multipodcastDashboard = file_get_contents(__DIR__ . '/../multipodcast.php');

    assert_true(is_string($podcastDashboard));
    assert_true(is_string($multipodcastDashboard));
    assert_contains('Panel de administración del Podcast %s', $podcastDashboard);
    assert_contains('Panel de administración del Multipodcast', $multipodcastDashboard);
});

test('un usuario de podcast no ve opciones globales de Multipodcast', function () {
    $_SESSION['admin_is_global'] = 0;
    $_SESSION['admin_podcast_ids'] = [2, 3];
    $html = renderAdminNavFixture('podcast', ['id' => 2, 'slug' => 'demo']);

    assert_contains('href="admin.php">EasyPodcast', $html);
    assert_true(!str_contains($html, 'data-navigation-url="multipodcast.php"'));
    assert_true(!str_contains($html, 'href="podcasts_management.php"'));
    assert_true(!str_contains($html, 'href="users_management.php"'));
    assert_true(!str_contains($html, 'href="admin_account.php"'));
    assert_true(!str_contains($html, 'href="media_cleanup.php"'));
    assert_contains('href="api_tokens.php"', $html);
    unset($_SESSION['admin_is_global'], $_SESSION['admin_podcast_ids']);
});

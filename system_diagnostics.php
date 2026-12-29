<?php

declare(strict_types=1);

require_once __DIR__ . '/canonical_redirect.php';
require_once __DIR__ . '/lib/session.php';
require_once __DIR__ . '/lib/csrf.php';
require_once __DIR__ . '/lib/system_diagnostics.php';

startSecureSession();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow, noarchive');

// Revalida el permiso global antes de consultar el sistema o derivar información
// de la instalación. Una base inaccesible impide verificar la sesión.
if (!isset($_SESSION['admin_user'])) {
    header('Location: admin.php');
    exit;
}
$dbPath = getenv('PODCAST_DB_PATH') ?: __DIR__ . '/podcast.sqlite';
try {
    $pdo = openDiagnosticsDatabase($dbPath);
    $validSession = refreshAdminSession($pdo);
} catch (Throwable $e) {
    $validSession = false;
}
if (!$validSession) {
    header('Location: admin.php');
    exit;
}
requireGlobalAdminAccess();

// Usa la configuración global de Multipodcast incluso si el administrador
// llegó desde el panel de un podcast secundario.
try {
    $settings = loadAppSettings($pdo);
    $multipodcast = $settings['multipodcast_enabled'] === 1;
    $primary = primaryPodcast($pdo);
    activatePodcastContext($primary, $multipodcast);
    i18n_load($multipodcast ? $settings['summary_language'] : ($primary['app_language'] ?? 'es_ES'));
    redirectToCanonicalPodcastHost(static fn (): PDO => $pdo);
    activatePodcastContext($multipodcast ? null : $primary, $multipodcast);
    loadAdminTheme($dbPath, $pdo);
} catch (Throwable $e) {
    // Conserva los valores predeterminados del panel si falla la configuración.
}

$checks = loadSystemDiagnostics($pdo, $dbPath, __DIR__);
$statuses = [
    'ok' => __('Correcto'),
    'warning' => __('Aviso'),
    'error' => __('Error'),
    'info' => __('Sin datos'),
];
?>
<!doctype html>
<html lang="<?= esc(i18n_html_lang()) ?>" data-theme="<?= esc(adminTheme()) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= esc(__('Diagnóstico del sistema')) ?></title>
  <link rel="stylesheet" href="/assets/css/admin-common.css?v=<?= (int) filemtime(__DIR__ . '/assets/css/admin-common.css') ?>">
  <link rel="stylesheet" href="/assets/css/themes.css">
</head>
<body>
  <?php
  // La navegación puede listar podcasts con la misma conexión de solo lectura.
  $currentAdminPage = 'diagnostics';
  $navReadOnlyDatabase = $pdo;
  require __DIR__ . '/admin_nav.php';
  ?>
  <div class="admin-wrap">
    <main class="card">
      <h1 id="diagnostics-heading"><?= esc(__('Diagnóstico del sistema')) ?></h1>
      <div class="table-wrap">
        <table class="diagnostics-table" aria-labelledby="diagnostics-heading">
          <thead>
            <tr>
              <th scope="col"><?= esc(__('Comprobación')) ?></th>
              <th scope="col"><?= esc(__('Estado')) ?></th>
              <th scope="col"><?= esc(__('Detalle')) ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($checks as [$label, $state, $detail]): ?>
              <tr>
                <th scope="row"><?= esc($label) ?></th>
                <td><span class="diagnostics-status" data-state="<?= esc($state) ?>"><?= esc($statuses[$state]) ?></span></td>
                <td><?= esc($detail) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </main>
  </div>
</body>
</html>

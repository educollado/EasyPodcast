<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/social_handler.php';
require_once __DIR__ . '/feed_builder.php';
require_once __DIR__ . '/lib/funding_service.php';
$_footerDbPath = isset($dbPath) ? $dbPath : (getenv('PODCAST_DB_PATH') ?: __DIR__ . '/podcast.sqlite');
$_footerSocial = getSocialLinks($_footerDbPath);
$_footerIcons  = getSocialIcons();
$_footerFundingLinks = [];
try {
    $_footerPdo = openPodcastDatabase($_footerDbPath);
    $_footerHomeUrl = resolveApplicationHomeUrl($_footerPdo);
    $_footerShowHomeLink = !(multipodcastEnabled($_footerPdo) && activePodcast($_footerPdo) === null);
    $_footerPodcast = activePodcast($_footerPdo);
    if ($_footerPodcast !== null) {
        $_footerFundingLinks = loadPodcastFundingLinks($_footerPdo, (int) $_footerPodcast['id']);
    }
} catch (Throwable $e) {
    $_footerHomeUrl = runtimeBaseUrl();
    $_footerShowHomeLink = true;
}
?>
<footer class="site-footer">
  <?php if ($_footerFundingLinks !== []): ?>
    <nav class="footer-funding" aria-label="<?= esc(__('Apoya este podcast')) ?>">
      <strong><?= __('Apoya este podcast') ?></strong>
      <div class="footer-funding-links">
        <?php foreach ($_footerFundingLinks as $_fundingLink): ?>
          <a href="<?= esc((string) $_fundingLink['url']) ?>" target="_blank" rel="noopener noreferrer"><?= esc((string) $_fundingLink['label']) ?></a>
        <?php endforeach; ?>
      </div>
    </nav>
  <?php endif; ?>
  <?php
    $_hasSocial = false;
    foreach ($_footerIcons as $_fKey => $_fData) {
        if ((string) ($_footerSocial[$_fKey] ?? '') !== '') { $_hasSocial = true; break; }
    }
  ?>
  <?php if ($_hasSocial): ?>
    <div class="footer-social">
      <?php foreach ($_footerIcons as $_fKey => $_fData): ?>
        <?php $_fUrl = (string) ($_footerSocial[$_fKey] ?? ''); ?>
        <?php if ($_fUrl !== ''): ?>
          <a class="footer-social-link" href="<?= esc($_fUrl) ?>" target="_blank"
             rel="noopener noreferrer me" aria-label="<?= esc($_fData['label']) ?>"><?= $_fData['svg'] ?></a>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <p><?= __('Podcast creado con %s, hecho en %s con ❤️ por %s',
    '<a href="https://www.easypodcast.eu" target="_blank" rel="noopener noreferrer">EasyPodcast</a>',
    '<strong>Europa</strong>',
    '<a href="https://www.eduardocollado.com" target="_blank" rel="noopener noreferrer">Eduardo Collado</a>'
  ) ?></p>
  <?php if ($_footerShowHomeLink): ?>
    <p class="footer-home-link"><?= esc(__('Podcast creado dentro de')) ?> <a href="<?= esc($_footerHomeUrl) ?>"><?= esc($_footerHomeUrl) ?></a></p>
  <?php endif; ?>
</footer>
<script src="/assets/js/public.js"></script>

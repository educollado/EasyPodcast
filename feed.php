<?php

declare(strict_types=1);

// Este endpoint devuelve el RSS XML en vivo generado desde la base de datos.
require_once __DIR__ . '/feed_builder.php';
require_once __DIR__ . '/canonical_redirect.php';
require_once __DIR__ . '/lib/cache_service.php';

$dbPath = getenv('PODCAST_DB_PATH') ?: __DIR__ . '/podcast.sqlite';
enforceCanonicalHostFromPodcastLink($dbPath);

try {
    $pdo = openPodcastDatabase($dbPath);
    $requestedSlug = isset($_GET['podcast_slug']) ? trim((string) $_GET['podcast_slug']) : null;
    $feedPodcast = resolveFeedPodcast($pdo, $requestedSlug);
    activatePodcastContext($feedPodcast, multipodcastEnabled($pdo));
    if (tryServeWebCache($dbPath, 'application/rss+xml; charset=UTF-8')) {
        exit;
    }
    if ($feedPodcast === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo __('No hay un podcast definido para el feed principal.');
        exit;
    }
    // Prioriza la URL principal del podcast para atom:link/self.
    $selfHref = resolveFeedSelfHref($pdo);

    // Genera el XML completo en memoria y lo devuelve en esta request.
    $xml = buildPodcastFeedXml($pdo, $selfHref);

    header('Content-Type: application/rss+xml; charset=UTF-8');
    storeWebCache($dbPath, $xml);
    echo $xml;
} catch (Throwable $e) {
    // Registrar el detalle para diagnóstico sin revelar rutas, consultas ni la
    // traza interna de PHP en un endpoint público.
    error_log('Error generando el feed: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
}

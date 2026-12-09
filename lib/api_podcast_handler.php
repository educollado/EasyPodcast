<?php

declare(strict_types=1);

require_once __DIR__ . '/api_helpers.php';
require_once __DIR__ . '/cache_service.php';
require_once __DIR__ . '/upload_service.php';
require_once __DIR__ . '/episode_helpers.php';
require_once __DIR__ . '/funding_service.php';

/**
 * Prepara los metadatos del podcast para la API sin exponer identificadores
 * internos de la tabla hija de enlaces de apoyo.
 */
function apiPodcastResponseData(PDO $pdo, array $podcast): array
{
    $links = loadPodcastFundingLinks($pdo, (int) ($podcast['id'] ?? 0));
    $podcast['funding_links'] = array_map(
        static fn (array $link): array => [
            'label' => (string) $link['label'],
            'url' => (string) $link['url'],
        ],
        $links
    );
    return $podcast;
}

/**
 * Convierte la colección JSON de la API al formato común del servicio y aplica
 * los mismos límites y requisitos HTTPS que utiliza el panel administrativo.
 *
 * @return array{links:list<array{label:string,url:string,position:int}>,error:string}
 */
function validateApiPodcastFundingLinks(mixed $value): array
{
    if (!is_array($value)) {
        return ['links' => [], 'error' => __('Los enlaces de apoyo enviados no son válidos.')];
    }

    $labels = [];
    $urls = [];
    foreach ($value as $link) {
        if (!is_array($link)
            || !is_scalar($link['label'] ?? null)
            || !is_scalar($link['url'] ?? null)) {
            return ['links' => [], 'error' => __('Los enlaces de apoyo enviados no son válidos.')];
        }
        $labels[] = (string) $link['label'];
        $urls[] = (string) $link['url'];
    }

    return validatePodcastFundingLinks($labels, $urls);
}

/** Regenera salidas públicas tras cambiar metadatos o enlaces mediante la API. */
function apiRefreshPodcastOutputs(PDO $pdo): void
{
    try {
        require_once __DIR__ . '/../feed_builder.php';
        require_once __DIR__ . '/sitemap_builder.php';
        writePodcastFeedFile($pdo, dirname(__DIR__) . '/feed.xml', resolveFeedSelfHref($pdo));
        writePodcastSitemapFile($pdo, dirname(__DIR__) . '/sitemap.xml');
    } catch (Throwable $e) {
        // Los datos ya están guardados; una regeneración posterior reparará
        // cualquier salida que no pudiera escribirse en este momento.
    }
    clearWebCache();
}

/**
 * GET /api/v1/podcast
 * Devuelve los metadatos del canal (fila única de la tabla podcast).
 */
function apiGetPodcast(PDO $pdo): void
{
    $row = activePodcast($pdo);

    if (!$row) {
        apiError('No hay datos de podcast configurados.', 404);
    }

    apiJsonResponse(['success' => true, 'data' => apiPodcastResponseData($pdo, $row)]);
}

/**
 * POST /api/v1/podcast
 * Actualiza los metadatos del canal. Solo los campos enviados se modifican.
 * Para subir imágenes, usa multipart/form-data con image_file y hero_image_file.
 */
function apiUpdatePodcast(PDO $pdo, array $body, array $files): void
{
    $existing = activePodcast($pdo);

    if (!$existing) {
        apiError('No hay datos de podcast configurados. Configúralo primero desde el panel admin.', 404);
    }

    // funding_links es opcional: si no se envía se conserva; una lista vacía
    // elimina todos los enlaces del podcast autenticado.
    $fundingLinksProvided = array_key_exists('funding_links', $body);
    $fundingLinks = [];
    if ($fundingLinksProvided) {
        $fundingResult = validateApiPodcastFundingLinks($body['funding_links']);
        if ($fundingResult['error'] !== '') {
            apiError($fundingResult['error']);
        }
        $fundingLinks = $fundingResult['links'];
    }

    // Columnas actualizables vía API.
    $updatable = [
        'title', 'description', 'link', 'language', 'author',
        'owner_name', 'owner_email', 'category', 'explicit',
        'image_url', 'hero_image_url', 'copyright', 'itunes_type',
        'rss_item_limit', 'home_items_per_page',
        'write_audio_metadata', 'cache_enabled', 'app_language', 'public_theme_mode_auto',
    ];

    $sets   = [];
    $params = [];

    // Subida de imagen si se adjunta fichero.
    $imageFileData = is_array($files['image_file'] ?? null) ? $files['image_file'] : ['error' => UPLOAD_ERR_NO_FILE];
    $baseUrl = resolveBaseUrl($pdo);
    $mediaDir = podcastStorageDirectory(dirname(__DIR__), 'images', $existing, multipodcastEnabled($pdo));
    $imageResult = handleImageUpload($imageFileData, $baseUrl, $mediaDir);

    if ($imageResult['error'] !== null) {
        apiError($imageResult['error']);
    }
    if ($imageResult['url'] !== null) {
        $body['image_url'] = $imageResult['url'];
    }

    $heroFileData = is_array($files['hero_image_file'] ?? null) ? $files['hero_image_file'] : ['error' => UPLOAD_ERR_NO_FILE];
    $heroResult = handleHeroImageUpload($heroFileData, $baseUrl, $mediaDir);

    if ($heroResult['error'] !== null) {
        apiError($heroResult['error']);
    }
    if ($heroResult['url'] !== null) {
        $body['hero_image_url'] = $heroResult['url'];
    }

    foreach ($updatable as $col) {
        if (array_key_exists($col, $body)) {
            $sets[]           = "$col = :$col";
            $params[":$col"]  = $body[$col];
        }
    }

    if (empty($sets) && !$fundingLinksProvided) {
        apiError('No se proporcionaron campos para actualizar.');
    }

    $pdo->beginTransaction();
    try {
        if ($sets !== []) {
            $params[':id'] = (int) $existing['id'];
            $pdo->prepare("UPDATE podcast SET " . implode(', ', $sets) . " WHERE id = :id")
                ->execute($params);
        }
        if ($fundingLinksProvided) {
            replacePodcastFundingLinks($pdo, (int) $existing['id'], $fundingLinks);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        apiError('No se pudo actualizar el podcast.', 500);
    }

    apiRefreshPodcastOutputs($pdo);

    $updated = podcastById($pdo, (int) $existing['id']);
    apiJsonResponse([
        'success' => true,
        'data' => $updated ? apiPodcastResponseData($pdo, $updated) : [],
    ]);
}

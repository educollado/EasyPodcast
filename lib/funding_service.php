<?php

declare(strict_types=1);

require_once __DIR__ . '/i18n.php';

const PODCAST_FUNDING_MAX_LINKS = 5;
const PODCAST_FUNDING_LABEL_MAX_LENGTH = 80;
const PODCAST_FUNDING_URL_MAX_LENGTH = 2048;

/** @return list<array{id:int,podcast_id:int,label:string,url:string,position:int}> */
function loadPodcastFundingLinks(PDO $pdo, int $podcastId): array
{
    if ($podcastId <= 0) {
        return [];
    }

    $stmt = $pdo->prepare(
        'SELECT id, podcast_id, label, url, position
         FROM podcast_funding_links
         WHERE podcast_id = :podcast_id
         ORDER BY position ASC, id ASC'
    );
    $stmt->execute([':podcast_id' => $podcastId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Cuenta caracteres Unicode sin exigir mbstring en instalaciones mínimas. */
function fundingTextLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

/**
 * Normaliza y valida los arrays paralelos enviados por el formulario.
 *
 * @return array{links:list<array{label:string,url:string,position:int}>,error:string}
 */
function validatePodcastFundingLinks(mixed $labels, mixed $urls): array
{
    if (!is_array($labels) || !is_array($urls)) {
        return ['links' => [], 'error' => __('Los enlaces de apoyo enviados no son válidos.')];
    }

    $labels = array_values($labels);
    $urls = array_values($urls);
    $links = [];
    $rowCount = max(count($labels), count($urls));
    for ($index = 0; $index < $rowCount; $index++) {
        if (!is_scalar($labels[$index] ?? '') || !is_scalar($urls[$index] ?? '')) {
            return ['links' => $links, 'error' => __('Los enlaces de apoyo enviados no son válidos.')];
        }
        $label = trim((string) ($labels[$index] ?? ''));
        $url = trim((string) ($urls[$index] ?? ''));
        if ($label === '' && $url === '') {
            continue;
        }
        if ($label === '' || $url === '') {
            return ['links' => $links, 'error' => __('Cada enlace de apoyo necesita texto y URL.')];
        }
        if (fundingTextLength($label) > PODCAST_FUNDING_LABEL_MAX_LENGTH) {
            return [
                'links' => $links,
                'error' => __('El texto de cada enlace de apoyo no puede superar %d caracteres.', PODCAST_FUNDING_LABEL_MAX_LENGTH),
            ];
        }
        $parts = parse_url($url);
        $isHttps = filter_var($url, FILTER_VALIDATE_URL) !== false
            && is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && !empty($parts['host']);
        if (!$isHttps || strlen($url) > PODCAST_FUNDING_URL_MAX_LENGTH) {
            return [
                'links' => $links,
                'error' => __('La URL de cada enlace de apoyo debe ser HTTPS y no superar %d caracteres.', PODCAST_FUNDING_URL_MAX_LENGTH),
            ];
        }

        $links[] = ['label' => $label, 'url' => $url, 'position' => count($links)];
        if (count($links) > PODCAST_FUNDING_MAX_LINKS) {
            return [
                'links' => array_slice($links, 0, PODCAST_FUNDING_MAX_LINKS),
                'error' => __('No se pueden añadir más de %d enlaces de apoyo.', PODCAST_FUNDING_MAX_LINKS),
            ];
        }
    }

    return ['links' => $links, 'error' => ''];
}

/** Sustituye atómicamente los enlaces de un podcast usando consultas preparadas. */
function replacePodcastFundingLinks(PDO $pdo, int $podcastId, array $links): void
{
    // Si el llamador ya agrupa otros cambios en una transacción, esta función
    // participa en ella para que metadatos y enlaces puedan guardarse juntos.
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $delete = $pdo->prepare('DELETE FROM podcast_funding_links WHERE podcast_id = :podcast_id');
        $delete->execute([':podcast_id' => $podcastId]);

        $insert = $pdo->prepare(
            'INSERT INTO podcast_funding_links (podcast_id, label, url, position)
             VALUES (:podcast_id, :label, :url, :position)'
        );
        foreach ($links as $position => $link) {
            $insert->execute([
                ':podcast_id' => $podcastId,
                ':label' => (string) $link['label'],
                ':url' => (string) $link['url'],
                ':position' => $position,
            ]);
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

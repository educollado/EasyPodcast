<?php

declare(strict_types=1);

require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/podcast_context.php';
require_once __DIR__ . '/local_audio.php';

/**
 * Convierte bytes a una cadena legible (KB / MB).
 */
function mediaCleanupFormatBytes(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }
    return number_format($bytes / 1024, 2) . ' KB';
}

/**
 * Extrae los basenames de imágenes locales referenciadas en contenido HTML.
 * Busca atributos src que apunten a /images/.
 */
function extractImageBasenamesFromHtml(string $html): array
{
    $basenames = [];
    // Captura rutas como /images/foto.jpg dentro de src="..." o src='...'
    if (preg_match_all('#/images/([^"\'<>\s?#]+)#', $html, $matches)) {
        foreach ($matches[1] as $filename) {
            $basenames[] = basename(rawurldecode($filename));
        }
    }
    return $basenames;
}

/**
 * Detecta (y opcionalmente borra) archivos huérfanos en audios/ e images/.
 *
 * @return array{
 *   orphanAudios: array<string, int>,
 *   orphanImages: array<string, int>,
 *   error: string,
 *   notice: string
 * }
 */
function loadMediaCleanupData(string $dbPath, string $projectDir): array
{
    $orphanAudios = [];
    $orphanImages = [];
    $error        = '';
    $notice       = '';
    $projectRoot = rtrim($projectDir, '/');
    $audiosBaseDir = $projectRoot . '/audios';
    $imagesBaseDir = $projectRoot . '/images';
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    if ($isPost) {
        csrf_verify();
    }

    $transactionStarted = false;
    try {
        $pdo = openPodcastDatabase($dbPath);
        if ($isPost) {
            // Evita que una edición registre una referencia entre el inventario y el borrado.
            $pdo->exec('BEGIN IMMEDIATE');
            $transactionStarted = true;
        }

        $usedAudios = [];
        $usedImages = [];

        // Audios usados en episodios (acepta URLs relativas /audios/... y absolutas https://.../audios/...)
        $stmt = $pdo->query('SELECT audio_url FROM episodes');
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $url) {
            $key = is_string($url) ? localAudioKey($url) : null;
            if ($key !== null) {
                $usedAudios[] = basename($key);
            }
        }

        // Las imágenes de capítulos enriquecidos también son referencias activas
        // y nunca deben aparecer como huérfanas en la limpieza global.
        $chapterImages = $pdo->query("SELECT image_url FROM episode_chapters WHERE image_url IS NOT NULL AND image_url != ''")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($chapterImages as $url) {
            if (is_string($url) && str_contains($url, '/images/')) {
                $usedImages[] = basename(rawurldecode((string) parse_url($url, PHP_URL_PATH)));
            }
        }

        // Imágenes usadas en episodios (acepta URLs relativas y absolutas)
        $stmt = $pdo->query("SELECT image_url FROM episodes WHERE image_url != ''");
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $url) {
            if (is_string($url) && str_contains($url, '/images/')) {
                $usedImages[] = basename(rawurldecode((string) parse_url($url, PHP_URL_PATH)));
            }
        }

        // Imágenes de portada y hero del canal.
        foreach ($pdo->query('SELECT image_url, hero_image_url FROM podcast')->fetchAll() as $podcastImages) {
            foreach (['image_url', 'hero_image_url'] as $imageColumn) {
                $podcastImage = $podcastImages[$imageColumn] ?? null;
                if (is_string($podcastImage) && str_contains($podcastImage, '/images/')) {
                    $usedImages[] = basename(rawurldecode((string) parse_url($podcastImage, PHP_URL_PATH)));
                }
            }
        }

        // El hero de la portada-resumen es global y también debe conservarse.
        $summaryHeroImage = loadAppSettings($pdo)['summary_hero_image_url'];
        if ($summaryHeroImage !== '' && str_contains($summaryHeroImage, '/images/')) {
            $usedImages[] = basename(rawurldecode((string) parse_url($summaryHeroImage, PHP_URL_PATH)));
        }

        // Imágenes embebidas en el contenido HTML de las páginas
        $pageStmt = $pdo->query('SELECT content FROM pages');
        $pageContents = $pageStmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($pageContents as $html) {
            if (is_string($html) && $html !== '') {
                foreach (extractImageBasenamesFromHtml($html) as $basename) {
                    $usedImages[] = $basename;
                }
            }
        }

        // Imágenes embebidas en el contenido HTML de episodios de cualquier podcast.
        $episodeContents = $pdo->query('SELECT content FROM episodes')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($episodeContents as $html) {
            if (is_string($html) && $html !== '') {
                foreach (extractImageBasenamesFromHtml($html) as $basename) {
                    $usedImages[] = $basename;
                }
            }
        }

        $usedAudios = array_unique($usedAudios);
        $usedImages = array_unique($usedImages);

        // Escanear disco
        $audiosDir = $audiosBaseDir;
        $imagesDir = $imagesBaseDir;

        $skipFiles = ['.', '..', '.htaccess'];

        if (is_dir($audiosDir)) {
            $diskAudios = array_diff((array) scandir($audiosDir), $skipFiles);
            foreach (array_diff($diskAudios, $usedAudios) as $file) {
                $fullPath = $audiosDir . '/' . $file;
                if (is_file($fullPath) && !is_link($fullPath) && !str_starts_with($file, '.')) {
                    $orphanAudios[$file] = (int) filesize($fullPath);
                }
            }
        }

        if (is_dir($imagesDir)) {
            $diskImages = array_diff((array) scandir($imagesDir), $skipFiles);
            foreach (array_diff($diskImages, $usedImages) as $file) {
                $fullPath = $imagesDir . '/' . $file;
                if (is_file($fullPath) && !is_link($fullPath) && !str_starts_with($file, '.')) {
                    $orphanImages[$file] = (int) filesize($fullPath);
                }
            }
        }
        if ($isPost) {
            $deleted = 0;
            $freedBytes = 0;
            $roots = ['audio' => $audiosDir, 'image' => $imagesDir];
            $orphans = ['audio' => $orphanAudios, 'image' => $orphanImages];
            foreach ((array) ($_POST['files'] ?? []) as $item) {
                if (!is_string($item) || !str_contains($item, ':')) {
                    continue;
                }
                [$type, $filename] = explode(':', $item, 2);
                // Las casillas enviadas deben pertenecer al inventario recalculado.
                if (!isset($orphans[$type][$filename])) {
                    continue;
                }
                $path = $roots[$type] . '/' . $filename;
                $root = realpath($projectRoot);
                if ($root === false || realpath($path) !== $root . substr($path, strlen($projectRoot))) {
                    continue;
                }
                if (@unlink($path)) {
                    $freedBytes += $orphans[$type][$filename];
                    $deleted++;
                }
            }
            $pdo->exec('COMMIT');
            header('Location: media_cleanup.php?deleted=' . $deleted . '&freed=' . $freedBytes);
            exit;
        }
    } catch (Throwable $e) {
        if ($transactionStarted) {
            $pdo->exec('ROLLBACK');
        }
        $error = publicAppError($e, basename(__FILE__));
    }

    // Mensaje de confirmación tras borrado (PRG)
    if (isset($_GET['deleted'])) {
        $n = (int) $_GET['deleted'];
        $freed = (int) ($_GET['freed'] ?? 0);
        if ($n > 0) {
            $notice = __('%d archivo(s) eliminado(s), %s liberados.', $n, mediaCleanupFormatBytes($freed));
        } else {
            $notice = __('No se eliminó ningún archivo.');
        }
    }

    return compact('orphanAudios', 'orphanImages', 'error', 'notice');
}

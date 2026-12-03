<?php

declare(strict_types=1);

require_once __DIR__ . '/i18n.php';

// Limita el uso de memoria y el tamaño almacenado en SQLite. Dos megabytes son
// suficientes para transcripciones extensas en texto plano.
const TRANSCRIPT_MAX_BYTES = 2097152;

/** Normaliza y valida una transcripción WebVTT. */
function normalizeWebVtt(string $contents): string
{
    if (strlen($contents) > TRANSCRIPT_MAX_BYTES) {
        throw new RuntimeException(__('La transcripción supera el máximo de 2 MB.'));
    }
    if (str_contains($contents, "\0") || preg_match('//u', $contents) !== 1) {
        throw new RuntimeException(__('La transcripción debe ser un fichero WebVTT UTF-8 válido.'));
    }

    // Se admite el BOM que añaden algunos editores y se unifican los saltos de
    // línea para guardar siempre el mismo formato, independientemente del SO.
    $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
    $contents = str_replace(["\r\n", "\r"], "\n", $contents);
    if (!preg_match('/^WEBVTT(?:[ \t].*)?(?:\n|$)/', $contents)) {
        throw new RuntimeException(__('El fichero de transcripción debe comenzar por WEBVTT.'));
    }
    // Un encabezado WEBVTT por sí solo no constituye una transcripción útil:
    // exigimos al menos una entrada con tiempos válidos HH:MM:SS.mmm o MM:SS.mmm.
    $timestamp = '(?:\d+:)?\d{2}:\d{2}\.\d{3}';
    if (!preg_match('/^' . $timestamp . '[ \t]+-->[ \t]+' . $timestamp . '(?:[ \t].*)?$/m', $contents)) {
        throw new RuntimeException(__('La transcripción debe ser un fichero WebVTT UTF-8 válido.'));
    }

    return rtrim($contents) . "\n";
}

/** Extrae el texto legible de las entradas de un WebVTT para búsqueda y HTML. */
function webVttToPlainText(string $webVtt): string
{
    $blocks = preg_split('/\n{2,}/', normalizeWebVtt($webVtt)) ?: [];
    $cues = [];
    foreach ($blocks as $block) {
        $lines = explode("\n", trim($block));
        $timingIndex = null;
        foreach ($lines as $index => $line) {
            if (str_contains($line, '-->')) {
                $timingIndex = $index;
                break;
            }
        }
        if ($timingIndex === null) {
            continue;
        }
        // El identificador y la línea de tiempos no forman parte del texto. Las
        // etiquetas WebVTT de voz/estilo también se eliminan antes de indexarlo.
        $text = trim(implode(' ', array_slice($lines, $timingIndex + 1)));
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text !== '') {
            $cues[] = $text;
        }
    }

    return implode("\n", $cues);
}

/** Lee una subida WebVTT. Devuelve null cuando no se ha seleccionado fichero. */
function readWebVttUpload(array $file): ?array
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException(__('No se pudo subir la transcripción.'));
    }
    if ((int) ($file['size'] ?? 0) > TRANSCRIPT_MAX_BYTES) {
        throw new RuntimeException(__('La transcripción supera el máximo de 2 MB.'));
    }
    if (strtolower((string) pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'vtt') {
        throw new RuntimeException(__('La transcripción debe tener extensión .vtt.'));
    }

    // is_uploaded_file() impide aceptar una ruta local manipulada como si fuera
    // un archivo recibido realmente mediante una petición multipart/form-data.
    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException(__('La subida de la transcripción no es válida.'));
    }
    $contents = file_get_contents($tmpName);
    if ($contents === false) {
        throw new RuntimeException(__('No se pudo leer la transcripción subida.'));
    }

    $vtt = normalizeWebVtt($contents);
    return ['vtt' => $vtt, 'text' => webVttToPlainText($vtt)];
}

/** Valida el código BCP 47 simplificado que se publica en el RSS. */
function normalizeTranscriptLanguage(string $language): ?string
{
    $language = trim($language);
    if ($language === '') {
        return null;
    }
    if (!preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $language)) {
        throw new RuntimeException(__('El idioma de la transcripción no es válido. Usa un código como es o es-ES.'));
    }
    return $language;
}

/** Construye una URL pública estable, independiente del modo Multipodcast. */
function buildTranscriptUrl(string $baseUrl, int $episodeId): string
{
    // El endpoint permanece en la raíz para que su URL no cambie al activar o
    // desactivar Multipodcast, igual que ocurre con el endpoint de tracking.
    $parts = parse_url($baseUrl);
    $origin = is_array($parts) && isset($parts['host'])
        ? (($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''))
        : rtrim($baseUrl, '/');
    return rtrim($origin, '/') . '/transcript?' . http_build_query(['episode_id' => $episodeId]);
}

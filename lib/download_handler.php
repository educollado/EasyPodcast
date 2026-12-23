<?php

declare(strict_types=1);

require_once __DIR__ . '/podcast_context.php';

/**
 * Activa el contexto del podcast propietario del episodio solicitado.
 * Permite mantener /track en la raíz en modo Multipodcast sin mezclar estadísticas.
 */
function activateEpisodePodcastContext(PDO $pdo, int $episodeId): bool
{
    try {
        // El tracking público solo conoce episodios que ya se han publicado.
        $stmt = $pdo->prepare("SELECT podcast_id FROM episodes WHERE id = :id AND status = 'published' LIMIT 1");
        $stmt->execute([':id' => $episodeId]);
        $podcastId = (int) $stmt->fetchColumn();
        if ($podcastId <= 0) {
            return false;
        }
        $podcast = podcastById($pdo, $podcastId);
        if ($podcast === null) {
            return false;
        }
        activatePodcastContext($podcast, multipodcastEnabled($pdo));
        return true;
    } catch (Throwable $e) {
        error_log('Error al resolver el podcast del episodio: ' . $e->getMessage());
        return false;
    }
}

/**
 * Registra una accion (descarga o reproduccion) de episodio en la base de datos.
 *
 * @param PDO $pdo Conexión a la base de datos
 * @param int $episodeId ID del episodio
 * @param string $episodeGuid GUID del episodio
 * @param string $episodeTitle Título del episodio
 * @param string $ipAddress IP del visitante
 * @param string $actionType Tipo de accion: 'download', 'play' o 'feed'
 * @param string|null $userAgent User-Agent del cliente
 * @param string|null $referer URL de referencia
 * @return bool True si se registró correctamente
 */
function registerDownload(
    PDO $pdo,
    int $episodeId,
    string $episodeGuid,
    string $episodeTitle,
    string $ipAddress,
    string $actionType = 'download',
    ?string $userAgent = null,
    ?string $referer = null
): bool {
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO estadisticas (podcast_id, episode_id, episode_guid, episode_title, ip_address, action_type, user_agent, referer, download_date)
             VALUES (:podcast_id, :episode_id, :episode_guid, :episode_title, :ip_address, :action_type, :user_agent, :referer, datetime('now'))"
        );
        
        $stmt->execute([
            ':podcast_id' => activePodcastId($pdo),
            ':episode_id' => $episodeId,
            ':episode_guid' => $episodeGuid,
            ':episode_title' => $episodeTitle,
            ':ip_address' => $ipAddress,
            ':action_type' => $actionType,
            ':user_agent' => $userAgent,
            ':referer' => $referer,
        ]);

        // Limpiar datos brutos de hace más de 7 días de forma probabilística
        // (1 de cada 100 peticiones) para evitar contención de escritura en picos.
        if (random_int(1, 100) === 1) {
            $cleanup = $pdo->prepare("DELETE FROM estadisticas WHERE podcast_id = :podcast_id AND download_date < datetime('now', '-7 days')");
            $cleanup->execute([':podcast_id' => activePodcastId($pdo)]);
        }

        return true;
    } catch (Throwable $e) {
        error_log("Error al registrar accion: " . $e->getMessage());
        return false;
    }
}

/**
 * Indica si una acción de tracking debe acabar en redirección al audio real.
 * Se usa para descargas web y descargas iniciadas desde lectores RSS.
 */
function isRedirectTrackingAction(string $actionType, bool $isAjax): bool
{
    if ($isAjax) {
        return false;
    }

    return in_array($actionType, ['download', 'feed'], true);
}

/**
 * Indica si la request debe registrarse en estadísticas.
 * Las peticiones HEAD no se cuentan para evitar inflar métricas por validaciones previas.
 */
function shouldRegisterTrackingRequest(string $requestMethod): bool
{
    return strtoupper($requestMethod) !== 'HEAD';
}

/**
 * Registra una reproduccion de episodio.
 *
 * @param PDO $pdo Conexión a la base de datos
 * @param int $episodeId ID del episodio
 * @return bool True si se registró correctamente
 */
function registerPlay(PDO $pdo, int $episodeId): bool
{
    try {
        $episode = getEpisodeInfo($pdo, $episodeId);
        
        if (!$episode) {
            return false;
        }

        $ipAddress = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $referer = $_SERVER['HTTP_REFERER'] ?? null;

        return registerDownload(
            $pdo,
            (int) $episode['id'],
            (string) $episode['guid'],
            (string) $episode['title'],
            $ipAddress,
            'play',
            $userAgent,
            $referer
        );
    } catch (Throwable $e) {
        error_log("Error al registrar reproduccion: " . $e->getMessage());
        return false;
    }
}

/**
 * Obtiene la información de un episodio por su ID.
 *
 * @param PDO $pdo Conexión a la base de datos
 * @param int $episodeId ID del episodio
 * @return array{id:int, guid:string, title:string}|null
 */
function getEpisodeInfo(PDO $pdo, int $episodeId): ?array
{
    try {
        $stmt = $pdo->prepare("SELECT id, guid, title FROM episodes WHERE id = :id AND podcast_id = :podcast_id AND status = 'published' LIMIT 1");
        $stmt->execute([':id' => $episodeId, ':podcast_id' => activePodcastId($pdo)]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($result) {
            return [
                'id' => (int) $result['id'],
                'guid' => (string) $result['guid'],
                'title' => (string) $result['title'],
            ];
        }
        return null;
    } catch (Throwable $e) {
        error_log("Error al obtener info de episodio: " . $e->getMessage());
        return null;
    }
}

/**
 * Obtiene la URL de audio de un episodio.
 *
 * @param PDO $pdo Conexión a la base de datos
 * @param int $episodeId ID del episodio
 * @return string|null
 */
function getEpisodeAudioUrl(PDO $pdo, int $episodeId): ?string
{
    try {
        $stmt = $pdo->prepare("SELECT audio_url FROM episodes WHERE id = :id AND podcast_id = :podcast_id AND status = 'published' LIMIT 1");
        $stmt->execute([':id' => $episodeId, ':podcast_id' => activePodcastId($pdo)]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? (string) $result['audio_url'] : null;
    } catch (Throwable $e) {
        error_log("Error al obtener audio_url: " . $e->getMessage());
        return null;
    }
}

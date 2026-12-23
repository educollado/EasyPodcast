<?php

declare(strict_types=1);

const ADMIN_SETUP_GRANT_FILE = 'admin_setup_grant.local.php';
const ADMIN_SETUP_GRANT_SESSION = 'easyPodcastSetupGrant';

/**
 * Prepara un permiso de alta para un navegador autorizado por el instalador.
 * Guarda la huella y la caducidad en la copia de EasyPodcast que va a instalarse.
 * El secreto se entrega únicamente a la sesión PHP de ese navegador.
 */
function createAdminSetupGrant(string $directory): string
{
    $secret = bin2hex(random_bytes(32));
    $contents = "<?php http_response_code(404); exit;\n// "
        . hash('sha256', $secret) . ' ' . (time() + 1800) . "\n";

    if (@file_put_contents($directory . '/' . ADMIN_SETUP_GRANT_FILE, $contents) !== strlen($contents)) {
        throw new RuntimeException('No se pudo preparar el acceso al alta inicial.');
    }

    return $secret;
}

/** Comprueba la vigencia y la correspondencia con la sesión del instalador. */
function adminSetupGrantIsValid(string $directory = __DIR__): bool
{
    $secret = $_SESSION[ADMIN_SETUP_GRANT_SESSION] ?? null;
    if (!is_string($secret) || $secret === '') {
        return false;
    }

    $record = @file_get_contents($directory . '/' . ADMIN_SETUP_GRANT_FILE);
    return $record !== false
        && preg_match('/^\/\/ ([a-f0-9]{64}) ([0-9]+)$/m', $record, $match) === 1
        && time() < (int) $match[2]
        && hash_equals($match[1], hash('sha256', $secret));
}

/** Invalida el permiso tras crear el primer administrador por cualquier vía. */
function clearAdminSetupGrant(string $directory = __DIR__): void
{
    unset($_SESSION[ADMIN_SETUP_GRANT_SESSION]);
    $path = $directory . '/' . ADMIN_SETUP_GRANT_FILE;
    if (is_file($path)) {
        @unlink($path);
    }
}

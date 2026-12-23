<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/admin_setup_grant.php';

test('el permiso de alta queda ligado al navegador, caduca y se puede retirar', function () {
    $directory = sys_get_temp_dir() . '/ep-grant-test-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $previousSession = $_SESSION ?? [];
    $path = $directory . '/' . ADMIN_SETUP_GRANT_FILE;

    try {
        unset($_SESSION[ADMIN_SETUP_GRANT_SESSION]);
        $secret = createAdminSetupGrant($directory);
        $record = file_get_contents($path);
        assert_true(!str_contains($record, $secret));
        assert_true(!adminSetupGrantIsValid($directory));

        $_SESSION[ADMIN_SETUP_GRANT_SESSION] = 'otra sesión';
        assert_true(!adminSetupGrantIsValid($directory));

        $_SESSION[ADMIN_SETUP_GRANT_SESSION] = $secret;
        assert_true(adminSetupGrantIsValid($directory));

        // Conserva una huella válida y cambia solo la caducidad.
        file_put_contents($path, preg_replace('/ [0-9]+\n$/', " 1\n", $record));
        assert_true(!adminSetupGrantIsValid($directory));

        clearAdminSetupGrant($directory);
        assert_true(!isset($_SESSION[ADMIN_SETUP_GRANT_SESSION]));
        assert_true(!is_file($path));
    } finally {
        clearAdminSetupGrant($directory);
        $_SESSION = $previousSession;
        rmdir($directory);
    }
});

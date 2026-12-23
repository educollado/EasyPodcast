<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/admin_query.php';
require_once __DIR__ . '/../lib/admin_account_handler.php';
require_once __DIR__ . '/../lib/change_password_handler.php';

test('el valor almacenado no sirve para iniciar sesión, cambiar la contraseña ni editar la cuenta', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }

    $dbPath = tempnam(sys_get_temp_dir(), 'ep-password-check-');
    assert_true(is_string($dbPath));
    $username = 'fixture-' . bin2hex(random_bytes(6));
    $previousAddress = $_SERVER['REMOTE_ADDR'] ?? null;
    $_SERVER['REMOTE_ADDR'] = '2001:db8::' . dechex(random_int(1, 65535));
    $userId = random_int(100000, 999999);
    $throttlePaths = [authThrottlePath('login'), authThrottlePath('account', (string) $userId)];
    $previousMethod = $_SERVER['REQUEST_METHOD'] ?? null;
    $previousPost = $_POST;
    $previousSession = $_SESSION ?? [];

    try {
        // Esta base pertenece únicamente a la prueba y contiene una cuenta ficticia.
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec(file_get_contents(__DIR__ . '/../schema.sql'));
        $password = 'contraseña de prueba';
        $stored = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare('INSERT INTO management (id, username, password, is_global) VALUES (?, ?, ?, 1)');
        $stmt->execute([$userId, $username, $stored]);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION = ['csrf_token' => 'fixture-csrf'];
        $_POST = ['username' => $username, 'password' => $stored, 'csrf_token' => 'fixture-csrf'];
        // El login normal termina la petición al autenticar. Un exit anticipado
        // debe marcar el fallo de la prueba aunque PHP termine con código cero.
        $loginReturned = false;
        register_shutdown_function(static function () use (&$loginReturned): void {
            if (!$loginReturned) {
                fwrite(STDERR, "El intento de login terminó antes de devolver el rechazo.\n");
                exit(1);
            }
        });
        $login = loadAdminData($dbPath);
        $loginReturned = true;
        assert_true($login['error'] !== '');
        assert_true(!isset($_SESSION['admin_user']));

        $_SESSION = ['admin_user' => $username, 'admin_user_id' => $userId, 'admin_is_global' => 1, 'csrf_token' => 'fixture-csrf'];
        $_POST = ['csrf_token' => 'fixture-csrf', 'current_password' => $stored, 'new_password' => 'nueva de prueba', 'new_password_confirm' => 'nueva de prueba'];
        assert_true(loadChangePasswordData($dbPath)['error'] !== '');
        $_POST = ['csrf_token' => 'fixture-csrf', 'current_password' => $stored, 'username' => 'otro-fixture'];
        assert_true(loadAdminAccountData($dbPath)['error'] !== '');
        $account = $pdo->query('SELECT username, password FROM management')->fetch(PDO::FETCH_ASSOC);
        assert_eq(['username' => $username, 'password' => $stored], $account);
    } finally {
        if ($previousMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $previousMethod;
        }
        $_POST = $previousPost;
        $_SESSION = $previousSession;
        if ($previousAddress === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $previousAddress;
        }
        foreach ($throttlePaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        unset($pdo);
        unlink($dbPath);
    }
});

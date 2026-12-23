<?php

declare(strict_types=1);

// Lógica de BD y autenticación para admin.php:
// - crea tabla management si no existe
// - gestiona logout, setup inicial y login normal
// - intercepta login si 2FA está habilitado (sesión pendiente → paso TOTP)

require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/auth_security.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/access_control.php';
require_once __DIR__ . '/admin_setup_grant.php';

/**
 * Construye un mensaje uniforme de espera tras bloqueo temporal.
 */
function authThrottleErrorMessage(int $retryAfter): string
{
    $minutes = max(1, (int) ceil($retryAfter / 60));
    return __('Demasiados intentos fallidos. Espera %d minuto(s) antes de volver a intentarlo.', $minutes);
}

/**
 * Atiende el cierre de sesión del panel por POST protegido con CSRF.
 */
function handleAdminLogoutRequest(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (string) ($_POST['action'] ?? '') !== 'logout') {
        return;
    }

    csrf_verify();
    $_SESSION = [];
    session_destroy();
    clearTrustedDeviceCookie();
    header('Location: admin.php');
    exit;
}

/** Lee el código de puesta en marcha para instalaciones manuales. */
function adminSetupToken(): string
{
    return (string) (getenv('PODCAST_SETUP_TOKEN') ?: '');
}

/**
 * Procesa el alta o login y devuelve los datos de la vista. Un login correcto
 * puede regenerar la sesión y redirigir al panel.
 *
 * @return array{adminCount:int, isSetupMode:bool, setupAuthorized:bool, error:string, notice:string}
 */
function loadAdminData(string $dbPath): array
{
    $error = '';
    $notice = '';
    $adminCount = 0;
    $setupAuthorized = false;

    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA busy_timeout = 5000');

        // Mantiene una única tabla de gestión para credenciales admin.
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS management (
              id INTEGER PRIMARY KEY,
              username TEXT NOT NULL UNIQUE,
              password TEXT NOT NULL,
              created_at TEXT DEFAULT (datetime('now')),
              updated_at TEXT DEFAULT (datetime('now'))
            )"
        );

        $adminCount = (int) $pdo->query('SELECT COUNT(*) FROM management')->fetchColumn();
        // La sesión del instalador solo puede autorizar la primera cuenta.
        $setupAuthorized = $adminCount === 0 && isSecureHttpRequest()
            && $dbPath === dirname(__DIR__) . '/podcast.sqlite' && adminSetupGrantIsValid();

        // Un único formulario maneja:
        // - setup inicial (no existe usuario admin)
        // - login normal (ya existe al menos uno)
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_SESSION['totp_pending_user'])) {
            csrf_verify();
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $throttleState = authReserveAttempt('login');

            if ($throttleState['blocked']) {
                $error = authThrottleErrorMessage($throttleState['retry_after']);
                return compact('adminCount', 'setupAuthorized', 'error', 'notice') + ['isSetupMode' => ($adminCount === 0)];
            }

            if ($adminCount === 0) {
                // Modo setup: crea la primera cuenta administradora.
                $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');

                $setupToken = adminSetupToken();
                $submittedToken = $_POST['setup_token'] ?? '';
                if (!$setupAuthorized
                    && ($setupToken === '' || !is_string($submittedToken) || !hash_equals($setupToken, $submittedToken))) {
                    $error = __('Configura e introduce un código de instalación válido.');
                } elseif ($username === '' || $password === '' || $passwordConfirm === '') {
                    $error = __('Completa usuario, contraseña y confirmación.');
                } elseif ($password !== $passwordConfirm) {
                    $error = __('Las contraseñas no coinciden.');
                } elseif (strlen($password) < 8) {
                    $error = __('La contraseña debe tener al menos 8 caracteres.');
                } else {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare('INSERT INTO management (username, email, password, is_global) SELECT :username, :email, :password, 1 WHERE NOT EXISTS (SELECT 1 FROM management)');
                    $stmt->execute([
                        ':username' => $username,
                        ':email' => $username,
                        ':password' => $hash,
                    ]);

                    if ($stmt->rowCount() !== 1) {
                        header('Location: admin.php');
                        exit;
                    }
                    clearAdminSetupGrant();
                    session_regenerate_id(true);
                    establishAdminSession([
                        'password' => $hash,
                        'id' => (int) $pdo->lastInsertId(),
                        'username' => $username,
                        'is_global' => 1,
                        'podcast_ids' => [],
                    ]);
                    authClearThrottle('login');
                    $notice = __('Usuario administrador creado correctamente.');
                    $adminCount = 1;
                }
            } else {
                // Modo normal: autentica un usuario admin existente.
                if ($username === '' || $password === '') {
                    $error = __('Introduce usuario y contraseña.');
                } else {
                    $stmt = $pdo->prepare('SELECT id, username, password, is_global, is_active, totp_enabled, totp_secret, totp_recovery_codes FROM management WHERE username = :username OR email = :email LIMIT 1');
                    $stmt->execute([':username' => $username, ':email' => strtolower($username)]);
                    $row = $stmt->fetch();

                    if (!$row || (int) ($row['is_active'] ?? 1) !== 1) {
                        $error = $throttleState['retry_after'] > 0
                            ? authThrottleErrorMessage($throttleState['retry_after'])
                            : __('Credenciales inválidas.');
                    } else {
                        $stored = (string) $row['password'];
                        // El secreto presentado se verifica contra el hash almacenado.
                        $accountThrottle = authReserveAttempt('account', (string) $row['id']);
                        if ($accountThrottle['blocked'] || !password_verify($password, $stored)) {
                            $retryAfter = max($throttleState['retry_after'], $accountThrottle['retry_after']);
                            if ($retryAfter > 0) {
                                $error = authThrottleErrorMessage($retryAfter);
                            } else {
                                $error = __('Credenciales inválidas.');
                            }
                        } else {
                            $assigned = $pdo->prepare('SELECT podcast_id FROM management_podcasts WHERE management_id = :id ORDER BY podcast_id');
                            $assigned->execute([':id' => (int) $row['id']]);
                            $row['podcast_ids'] = array_map('intval', $assigned->fetchAll(PDO::FETCH_COLUMN));
                            authClearThrottle('login');
                            authClearThrottle('account', (string) $row['id']);
                            if ((int) ($row['totp_enabled'] ?? 0) === 1 && (string) ($row['totp_secret'] ?? '') !== '') {
                                // 2FA activo: comprobar si el dispositivo ya fue marcado como confiado.
                                if (isTrustedDevice((string) $row['username'], (string) $row['totp_secret'], adminCredentialStamp($row))) {
                                    session_regenerate_id(true);
                                    unset($_SESSION['totp_pending_user'], $_SESSION['totp_pending_stamp']);
                                    establishAdminSession($row);
                                    header('Location: admin.php');
                                    exit;
                                }
                                // Sesión pendiente hasta verificar el código TOTP.
                                session_regenerate_id(true);
                                unset($_SESSION['admin_user']);
                                $_SESSION['totp_pending_user'] = (string) $row['username'];
                                $_SESSION['totp_pending_stamp'] = adminCredentialStamp($row);
                                header('Location: admin.php');
                                exit;
                            }

                            session_regenerate_id(true);
                            unset($_SESSION['totp_pending_user'], $_SESSION['totp_pending_stamp']);
                            establishAdminSession($row);
                            header('Location: admin.php');
                            exit;
                        }
                    }
                }
            }
        }
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo publicAppError($e, basename(__FILE__)) . "\n";
        exit;
    }

    $isSetupMode = ($adminCount === 0);

    return compact('adminCount', 'isSetupMode', 'setupAuthorized', 'error', 'notice');
}

/**
 * Procesa la verificación TOTP del paso intermedio de login.
 * Se llama cuando $_SESSION['totp_pending_user'] está presente.
 * Acepta un código TOTP de 6 dígitos o un código de recuperación.
 * En éxito: establece admin_user, limpia la sesión pendiente y redirige.
 * Devuelve el mensaje de error si la verificación falla.
 */
function verifyTotpLogin(string $dbPath): string
{
    $pendingUser = (string) ($_SESSION['totp_pending_user'] ?? '');
    if ($pendingUser === '') {
        return '';
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return '';
    }

    csrf_verify();

    $throttleState = authReserveAttempt('totp', $pendingUser);
    if ($throttleState['blocked']) {
        return authThrottleErrorMessage($throttleState['retry_after']);
    }

    $code = trim((string) ($_POST['totp_code'] ?? ''));
    if ($code === '') {
        return __('Introduce el código de verificación.');
    }

    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare('SELECT id, username, password, is_global, is_active, totp_secret, totp_recovery_codes FROM management WHERE username = :u LIMIT 1');
        $stmt->execute([':u' => $pendingUser]);
        $row = $stmt->fetch();
        if ($row) {
            $assigned = $pdo->prepare('SELECT podcast_id FROM management_podcasts WHERE management_id = :id ORDER BY podcast_id');
            $assigned->execute([':id' => (int) $row['id']]);
            $row['podcast_ids'] = array_map('intval', $assigned->fetchAll(PDO::FETCH_COLUMN));
        }

        if (!$row || (int) ($row['is_active'] ?? 1) !== 1 || (string) ($row['totp_secret'] ?? '') === ''
            || !hash_equals(adminCredentialStamp($row), (string) ($_SESSION['totp_pending_stamp'] ?? ''))) {
            unset($_SESSION['totp_pending_user'], $_SESSION['totp_pending_stamp']);
            return __('Credenciales inválidas.');
        }

        $secret = (string) $row['totp_secret'];

        // Intento 1: código TOTP de 6 dígitos.
        if (totpVerify($secret, $code)) {
            authClearThrottle('totp', $pendingUser);
            unset($_SESSION['totp_pending_user'], $_SESSION['totp_pending_stamp']);
            session_regenerate_id(true);
            establishAdminSession($row);
            if (!empty($_POST['remember_device'])) {
                setTrustedDeviceCookie($pendingUser, $secret, adminCredentialStamp($row));
            }
            header('Location: admin.php');
            exit;
        }

        // Intento 2: código de recuperación (formato XXXX-XXXX, insensible a mayúsculas).
        $storedJson = (string) ($row['totp_recovery_codes'] ?? '[]');
        $updatedJson = totpVerifyRecoveryCode($code, $storedJson);
        if ($updatedJson !== null) {
            // Acepta cada código una sola vez, incluso con peticiones concurrentes.
            $upd = $pdo->prepare(
                'UPDATE management SET totp_recovery_codes = :rc
                 WHERE id = :id AND totp_recovery_codes = :previous AND password = :password AND totp_secret = :secret'
            );
            $upd->execute([
                ':rc' => $updatedJson, ':id' => (int) $row['id'], ':previous' => $storedJson,
                ':password' => $row['password'], ':secret' => $secret,
            ]);
            if ($upd->rowCount() !== 1) {
                return __('Código incorrecto. Inténtalo de nuevo.');
            }
            authClearThrottle('totp', $pendingUser);
            unset($_SESSION['totp_pending_user'], $_SESSION['totp_pending_stamp']);
            session_regenerate_id(true);
            establishAdminSession($row);
            if (!empty($_POST['remember_device'])) {
                setTrustedDeviceCookie($pendingUser, $secret, adminCredentialStamp($row));
            }
            header('Location: admin.php');
            exit;
        }

        $retryAfter = $throttleState['retry_after'];
        if ($retryAfter > 0) {
            return authThrottleErrorMessage($retryAfter);
        }

        return __('Código incorrecto. Inténtalo de nuevo.');
    } catch (Throwable $e) {
        return __('Error interno al verificar el código.');
    }
}

/**
 * Comprueba si la cookie del dispositivo confiado es válida.
 * La cookie tiene el formato: hex_token|expires_unix|hmac
 * El HMAC se calcula sobre el token, su caducidad, el usuario y el estado de sus credenciales usando totp_secret como clave.
 * Si el usuario desactiva o resetea el 2FA, el secreto cambia y la cookie queda invalidada.
 */
function isTrustedDevice(string $username, string $totpSecret, string $credentialStamp): bool
{
    $cookie = (string) ($_COOKIE['easypodcast_trusted'] ?? '');
    if ($cookie === '') {
        return false;
    }

    $parts = explode('|', $cookie, 3);
    if (count($parts) !== 3) {
        return false;
    }

    [$token, $expires, $hmac] = $parts;

    if ((int) $expires <= time()) {
        return false;
    }

    $expected = hash_hmac('sha256', "{$token}|{$expires}|{$username}|{$credentialStamp}", $totpSecret);

    return hash_equals($expected, $hmac);
}

/**
 * Establece la cookie de dispositivo confiado durante 7 días.
 */
function setTrustedDeviceCookie(string $username, string $totpSecret, string $credentialStamp): void
{
    $token   = bin2hex(random_bytes(16));
    $expires = time() + 604800; // 7 días
    $hmac    = hash_hmac('sha256', "{$token}|{$expires}|{$username}|{$credentialStamp}", $totpSecret);
    $value   = "{$token}|{$expires}|{$hmac}";
    $secure  = isSecureHttpRequest();

    setcookie('easypodcast_trusted', $value, [
        'expires'  => $expires,
        'path'     => '/',
        'httponly' => true,
        'secure'   => $secure,
        'samesite' => 'Strict',
    ]);
}

/**
 * Borra la cookie de dispositivo confiado (al hacer logout).
 */
function clearTrustedDeviceCookie(): void
{
    setcookie('easypodcast_trusted', '', [
        'expires'  => 1,
        'path'     => '/',
        'httponly' => true,
        'secure'   => isSecureHttpRequest(),
        'samesite' => 'Strict',
    ]);
}

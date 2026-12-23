<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/access_control.php';
require_once __DIR__ . '/../lib/auth_security.php';
require_once __DIR__ . '/../lib/cache_service.php';
require_once __DIR__ . '/../lib/i18n.php';
require_once __DIR__ . '/../lib/migration_runner.php';
require_once __DIR__ . '/../lib/social_handler.php';

test('el límite por cuenta se comparte aunque se restablezca la IP del visitante', function () {
    $previous = $_SERVER['REMOTE_ADDR'] ?? null;
    try {
        $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
        $account = authThrottlePath('account', '42');
        $source = authThrottlePath('login', 'identidad-uno');
        assert_eq($source, authThrottlePath('login', 'identidad-dos'));
        $_SERVER['REMOTE_ADDR'] = '192.0.2.2';
        assert_eq($account, authThrottlePath('account', '42'));
        assert_true($source !== authThrottlePath('login'));
    } finally {
        if ($previous === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $previous;
        }
    }
});

test('la caché solo guarda páginas con parámetros de paginación admitidos', function () {
    $previous = $_SERVER['REQUEST_URI'] ?? null;
    try {
        foreach (['/podcast/', '/podcast/?page=2'] as $uri) {
            $_SERVER['REQUEST_URI'] = $uri;
            assert_true(webCacheRequestAllowed(), $uri);
        }
        foreach (['/?x=1', '/?page=2&x=3', '/?page=9999999'] as $uri) {
            $_SERVER['REQUEST_URI'] = $uri;
            assert_true(!webCacheRequestAllowed(), $uri);
        }
    } finally {
        if ($previous === null) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $previous;
        }
    }
});

test('los enlaces sociales admiten HTTP y HTTPS y omiten los demás esquemas', function () {
    assert_true(isValidSocialUrl('https://social.example.test/@podcast'));
    assert_true(isValidSocialUrl('http://blog.example.test/'));
    assert_true(!isValidSocialUrl('ftp://example.test/'));
    assert_true(!isValidSocialUrl('https://user@example.test/'));
    assert_true(!isValidSocialUrl('/blog/'));
});

test('cambiar la contraseña invalida las sesiones creadas con la anterior', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec(file_get_contents(__DIR__ . '/../schema.sql'));
    $account = ['id' => 1, 'username' => 'demo', 'password' => 'credencial fixture', 'is_global' => 1];
    $pdo->prepare('INSERT INTO management (id, username, password, is_global) VALUES (:id, :username, :password, :is_global)')
        ->execute($account);

    $previous = $_SESSION ?? [];
    try {
        establishAdminSession($account);
        assert_true(refreshAdminSession($pdo));
        $pdo->prepare('UPDATE management SET password = ? WHERE id = 1')->execute(['otra credencial fixture']);
        assert_true(!refreshAdminSession($pdo));
        assert_eq([], $_SESSION);
    } finally {
        $_SESSION = $previous;
    }
});

test('la migración elimina identificadores de estadísticas y conserva los eventos', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE estadisticas (id INTEGER PRIMARY KEY, ip_address TEXT, user_agent TEXT, referer TEXT)');
    $pdo->prepare('INSERT INTO estadisticas VALUES (?, ?, ?, ?)')->execute([1, '192.0.2.1', 'fixture', 'https://example.test/']);
    migration_v35($pdo);
    assert_eq(['id' => 1, 'ip_address' => '', 'user_agent' => null, 'referer' => null],
        $pdo->query('SELECT * FROM estadisticas')->fetch(PDO::FETCH_ASSOC));
});

test('los nuevos avisos y controles de seguridad tienen traducción en todos los catálogos', function () {
    $labels = ['Código de instalación', 'Configura e introduce un código de instalación válido.', 'Error interno.',
        'Bloqueo por IP del panel y la API'];
    foreach (glob(__DIR__ . '/../locale/*.po') as $path) {
        $messages = i18n_parse_po($path);
        foreach ($labels as $label) {
            assert_true(trim($messages[$label] ?? '') !== '', basename($path) . ' ' . $label);
        }
    }
});

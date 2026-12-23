<?php

declare(strict_types=1);

/** Vincula cada sesión a la contraseña y al segundo factor vigentes. */
function adminCredentialStamp(array $user): string
{
    return hash('sha256', (string) $user['password'] . "\0" . (string) ($user['totp_secret'] ?? ''));
}

/** Guarda en sesión la identidad y el alcance administrativo de una cuenta. */
function establishAdminSession(array $user): void
{
    $_SESSION['admin_credential_stamp'] = adminCredentialStamp($user);
    $_SESSION['admin_user'] = (string) $user['username'];
    $_SESSION['admin_user_id'] = (int) $user['id'];
    $_SESSION['admin_is_global'] = (int) ($user['is_global'] ?? 0);
    $_SESSION['admin_podcast_ids'] = array_values(array_map('intval', $user['podcast_ids'] ?? []));
}

/** Refresca permisos desde BD en cada petición autenticada. */
function refreshAdminSession(PDO $pdo): bool
{
    $username = (string) ($_SESSION['admin_user'] ?? '');
    if ($username === '') {
        return false;
    }
    $stmt = $pdo->prepare('SELECT id, username, password, totp_secret, is_global, is_active FROM management WHERE username = :username LIMIT 1');
    $stmt->execute([':username' => $username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $sessionId = adminSessionUserId();
    if (!$user || (int) ($user['is_active'] ?? 1) !== 1
        || $sessionId !== (int) $user['id']
        || !hash_equals(adminCredentialStamp($user), (string) ($_SESSION['admin_credential_stamp'] ?? ''))) {
        $_SESSION = [];
        return false;
    }
    $assigned = $pdo->prepare('SELECT podcast_id FROM management_podcasts WHERE management_id = :id ORDER BY podcast_id');
    $assigned->execute([':id' => (int) $user['id']]);
    $user['podcast_ids'] = array_map('intval', $assigned->fetchAll(PDO::FETCH_COLUMN));
    establishAdminSession($user);
    return true;
}

function adminSessionIsGlobal(): bool
{
    return (int) ($_SESSION['admin_is_global'] ?? 0) === 1;
}

function adminSessionUserId(): int
{
    return (int) ($_SESSION['admin_user_id'] ?? 0);
}

function adminSessionPodcastIds(): array
{
    return array_values(array_filter(array_map('intval', (array) ($_SESSION['admin_podcast_ids'] ?? [])), static fn (int $id): bool => $id > 0));
}

/** Revalida la identidad y el permiso sobre los podcasts antes de mostrar contenido privado. */
function adminCanPreviewPodcasts(PDO $pdo, array $podcastIds): bool
{
    if (adminSessionUserId() <= 0 || !refreshAdminSession($pdo)) {
        return false;
    }
    return adminSessionIsGlobal() || array_diff($podcastIds, adminSessionPodcastIds()) === [];
}

/** Restringe una página a la cuenta administradora global. */
function requireGlobalAdminAccess(): void
{
    if (adminSessionIsGlobal()) {
        return;
    }
    header('Location: admin.php');
    exit;
}

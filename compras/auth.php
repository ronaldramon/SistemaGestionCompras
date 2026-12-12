<?php
if (PHP_SAPI !== 'cli' && strcasecmp((string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''), (string)realpath(__FILE__)) === 0) {
    http_response_code(403);
    exit('Acceso directo no permitido.');
}
const SESSION_TIMEOUT_SECONDS = 1800;

const ROLE_PERMISSIONS = [
    'Administrador' => ['*'],
    'Compras' => [
        'catalogos.read',
        'catalogos_compras.write',
        'compras.read',
        'compras.write',
        'pagos.read',
        'pagos.write',
        'consultas.read',
        'reportes.read',
    ],
    'Consulta' => [
        'catalogos.read',
        'compras.read',
        'pagos.read',
        'consultas.read',
        'reportes.read',
    ],
];

function initSecureSession(): void {
    if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $isHttps,
    ]);
    session_start();

    if (isset($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity']) > SESSION_TIMEOUT_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    if (isset($_SESSION['user_id'])) {
        $_SESSION['last_activity'] = time();
    }
}

initSecureSession();

function csrfToken(): string {
    if (PHP_SAPI === 'cli') {
        return '';
    }
    if (empty($_SESSION['_csrf']) || !is_string($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function verifyCsrf(): bool {
    if (PHP_SAPI === 'cli') {
        return true;
    }
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
    if (!is_string($sent) || $sent === '') {
        return false;
    }
    return hash_equals(csrfToken(), $sent);
}

function requireCsrf(bool $json = true): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    if (!verifyCsrf()) {
        http_response_code(403);
        if ($json) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'msg' => 'Token CSRF inválido o expirado. Recargue la página e intente de nuevo.']);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="es"><meta charset="utf-8"><body style="font-family:sans-serif;padding:2rem;"><h3>Error 403</h3><p>Token CSRF inválido o expirado. Regrese y recargue la página.</p></body></html>';
        }
        exit;
    }
}

function destroyAuthSession(): void {
    if (PHP_SAPI === 'cli') {
        return;
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function currentUser(PDO $db): ?array {
    static $cached = false;
    static $cachedUser = null;
    if ($cached) {
        return $cachedUser;
    }
    $cached = true;
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($uid <= 0) {
        return null;
    }
    $st = $db->prepare('SELECT id, username, nombre, email, email_verificado, rol, empleado_id, debe_cambiar_password, estado FROM usuarios WHERE id = ?');
    $st->execute([$uid]);
    $u = $st->fetch();
    if (!$u || (int)$u['estado'] !== 1 || (int)$u['email_verificado'] !== 1) {
        $_SESSION = [];
        return null;
    }
    $cachedUser = $u;
    return $cachedUser;
}

function can(string $perm, ?array $user): bool {
    if (!$user) {
        return false;
    }
    $rol = $user['rol'] ?? '';
    $perms = ROLE_PERMISSIONS[$rol] ?? [];
    return in_array('*', $perms, true) || in_array($perm, $perms, true);
}

function canWriteCatalog(string $mod, ?array $user): bool {
    if (can('*', $user) || can('catalogos_admin.write', $user)) {
        return true;
    }
    if (in_array($mod, ['articulos', 'proveedores'], true)) {
        return can('catalogos_compras.write', $user);
    }
    return false;
}

function requireAuth(PDO $db, bool $allowMustChange = false): array {
    $u = currentUser($db);
    if (!$u) {
        header('Location: login.php');
        exit;
    }
    if (!$allowMustChange && (int)$u['debe_cambiar_password'] === 1) {
        header('Location: cambiar_password.php');
        exit;
    }
    return $u;
}

function requireAuthApi(PDO $db, bool $allowMustChange = false): array {
    $u = currentUser($db);
    if (!$u) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'msg' => 'Sesión no iniciada o expirada.']);
        exit;
    }
    if (!$allowMustChange && (int)$u['debe_cambiar_password'] === 1) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'msg' => 'Debe cambiar su contraseña temporal antes de continuar.']);
        exit;
    }
    return $u;
}

function requirePermission(PDO $db, string $perm, bool $json = false): array {
    $u = $json ? requireAuthApi($db) : requireAuth($db);
    if (!can($perm, $u)) {
        http_response_code(403);
        if ($json) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'msg' => 'No tiene permisos suficientes para realizar esta operación.']);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="es"><meta charset="utf-8"><body style="font-family:sans-serif;padding:2rem;"><h3>Acceso denegado (403)</h3><p>No tiene permisos suficientes para acceder a este recurso.</p><p><a href="index.php">Volver al inicio</a></p></body></html>';
        }
        exit;
    }
    return $u;
}

function clientIp(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

function isLoginBlocked(PDO $db, string $username, string $ip): bool {
    $db->exec('DELETE FROM login_intentos WHERE intento_en < DATE_SUB(NOW(), INTERVAL 24 HOUR)');
    $stUser = $db->prepare('SELECT COUNT(*) FROM login_intentos WHERE username = ? AND intento_en >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
    $stUser->execute([strtolower($username)]);
    if ((int)$stUser->fetchColumn() >= 5) {
        return true;
    }
    $stIp = $db->prepare('SELECT COUNT(*) FROM login_intentos WHERE ip_address = ? AND intento_en >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
    $stIp->execute([$ip]);
    return (int)$stIp->fetchColumn() >= 15;
}

function recordLoginFailure(PDO $db, string $username, string $ip): void {
    $st = $db->prepare('INSERT INTO login_intentos (username, ip_address) VALUES (?, ?)');
    $st->execute([substr(strtolower($username), 0, 50), $ip]);
}

function clearLoginFailures(PDO $db, string $username, string $ip): void {
    $st = $db->prepare('DELETE FROM login_intentos WHERE username = ? AND ip_address = ?');
    $st->execute([strtolower($username), $ip]);
}

function validatePasswordStrength(string $pw): ?string {
    if (strlen($pw) < 8) {
        return 'La contraseña debe tener al menos 8 caracteres.';
    }
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
        return 'La contraseña debe incluir al menos una letra y un número.';
    }
    return null;
}

function isRegisterBlocked(PDO $db, string $accion, string $identificador, string $ip): bool {
    $db->exec('DELETE FROM registro_intentos WHERE intento_en < DATE_SUB(NOW(), INTERVAL 24 HOUR)');
    $stId = $db->prepare('SELECT COUNT(*) FROM registro_intentos WHERE accion = ? AND identificador = ? AND intento_en >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
    $stId->execute([$accion, strtolower(substr($identificador, 0, 120))]);
    if ((int)$stId->fetchColumn() >= 5) {
        return true;
    }
    $stIp = $db->prepare('SELECT COUNT(*) FROM registro_intentos WHERE accion = ? AND ip_address = ? AND intento_en >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
    $stIp->execute([$accion, $ip]);
    return (int)$stIp->fetchColumn() >= 10;
}

function recordRegisterAttempt(PDO $db, string $accion, string $identificador, string $ip): void {
    $st = $db->prepare('INSERT INTO registro_intentos (accion, identificador, ip_address) VALUES (?, ?, ?)');
    $st->execute([$accion, strtolower(substr($identificador, 0, 120)), $ip]);
}

function createVerificationToken(PDO $db, int $userId): string {
    $db->prepare('UPDATE email_verificaciones SET usado_en = NOW() WHERE usuario_id = ? AND usado_en IS NULL')
       ->execute([$userId]);
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $db->prepare('INSERT INTO email_verificaciones (usuario_id, token_hash, expira_en) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))')
       ->execute([$userId, $tokenHash]);
    return $rawToken;
}

<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Acceso denegado. Este script solo puede ejecutarse desde la línea de comandos (CLI).\n";
    exit(1);
}

require __DIR__ . '/config.php';

$opts = getopt('', ['username::', 'nombre::', 'email::']);
$username = trim((string)($opts['username'] ?? 'admin'));
$nombre   = trim((string)($opts['nombre'] ?? 'Administrador Principal'));
$email    = trim((string)($opts['email'] ?? ''));

if (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)) {
    fwrite(STDERR, "Error: el nombre de usuario debe tener entre 3 y 50 caracteres alfanuméricos (., _, -).\n");
    exit(1);
}
if ($nombre === '' || mb_strlen($nombre) > 120) {
    fwrite(STDERR, "Error: el nombre completo es obligatorio (máximo 120 caracteres).\n");
    exit(1);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Error: formato de correo electrónico inválido.\n");
    exit(1);
}

$activeAdmins = (int)$db->query("SELECT COUNT(*) FROM usuarios WHERE rol = 'Administrador' AND estado = 1")->fetchColumn();
if ($activeAdmins > 0) {
    echo "Ya existe al menos un Administrador activo. No se realizaron cambios.\n";
    exit(0);
}

$stDup = $db->prepare('SELECT id FROM usuarios WHERE username = ?');
$stDup->execute([$username]);
if ($stDup->fetch()) {
    fwrite(STDERR, "Error: el usuario '$username' ya existe.\n");
    exit(1);
}

function generateTempPassword(int $len = 16): string {
    $sets = [
        'ABCDEFGHJKLMNPQRSTUVWXYZ',
        'abcdefghijkmnopqrstuvwxyz',
        '23456789',
        '!@#$%&*_-',
    ];
    $chars = [];
    foreach ($sets as $set) {
        $chars[] = $set[random_int(0, strlen($set) - 1)];
    }
    $all = implode('', $sets);
    for ($i = count($chars); $i < $len; $i++) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

$tempPass = generateTempPassword(16);
$hash = password_hash($tempPass, PASSWORD_DEFAULT);

$st = $db->prepare('INSERT INTO usuarios (username, nombre, email, password_hash, rol, debe_cambiar_password, estado) VALUES (?, ?, ?, ?, ?, 1, 1)');
$st->execute([$username, $nombre, $email !== '' ? $email : null, $hash, 'Administrador']);

echo "Administrador inicial creado correctamente.\n";
echo "  Usuario:             $username\n";
echo "  Contraseña temporal: $tempPass\n";
echo "IMPORTANTE: Guarde esta contraseña en un lugar seguro. Deberá cambiarla obligatoriamente en el primer inicio de sesión.\n";

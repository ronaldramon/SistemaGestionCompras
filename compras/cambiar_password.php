<?php
require 'config.php';

$user = requireAuth($db, true);
$mustChange = (int)$user['debe_cambiar_password'] === 1;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        http_response_code(403);
        $error = 'Token de seguridad inválido o expirado. Recargue la página e intente de nuevo.';
    } else {
        $curPw = (string)($_POST['current_password'] ?? '');
        $newPw = (string)($_POST['new_password'] ?? '');
        $confPw = (string)($_POST['confirm_password'] ?? '');

        $st = $db->prepare('SELECT password_hash FROM usuarios WHERE id = ?');
        $st->execute([(int)$user['id']]);
        $row = $st->fetch();

        if (!$row || !password_verify($curPw, $row['password_hash'])) {
            http_response_code(400);
            $error = 'La contraseña actual es incorrecta.';
        } elseif ($newPw !== $confPw) {
            http_response_code(400);
            $error = 'La nueva contraseña y su confirmación no coinciden.';
        } elseif ($curPw === $newPw) {
            http_response_code(400);
            $error = 'La nueva contraseña debe ser diferente a la contraseña temporal o actual.';
        } elseif (($pwErr = validatePasswordStrength($newPw)) !== null) {
            http_response_code(400);
            $error = $pwErr;
        } else {
            $newHash = password_hash($newPw, PASSWORD_DEFAULT);
            $db->prepare('UPDATE usuarios SET password_hash = ?, debe_cambiar_password = 0 WHERE id = ?')
               ->execute([$newHash, (int)$user['id']]);
            session_regenerate_id(true);
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
            header('Location: index.php');
            exit;
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Cambio obligatorio de contraseña | Sistema de Compras</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="style.css" rel="stylesheet">
</head>
<body class="auth-page">
<div class="auth-card panel">
  <div class="text-center mb-3">
    <div class="auth-icon mb-2"><i class="bi bi-key-fill"></i></div>
    <h1 class="h4 fw-bold mb-1">Cambiar contraseña</h1>
    <p class="text-muted small mb-0">Usuario: <strong><?= e($user['username']) ?></strong></p>
  </div>

  <?php if ($mustChange): ?>
    <div class="alert alert-info small py-2">
      Por seguridad, debe reemplazar su contraseña temporal antes de acceder al sistema.
    </div>
  <?php endif; ?>

  <?php if ($error !== ''): ?>
    <div class="alert alert-danger small py-2"><?= e($error) ?></div>
  <?php endif; ?>

  <form method="post" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
    <div class="mb-3">
      <label class="form-label fw-semibold" for="curPw">Contraseña actual / temporal</label>
      <input id="curPw" name="current_password" type="password" class="form-control" required autofocus>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="newPw">Nueva contraseña</label>
      <input id="newPw" name="new_password" type="password" class="form-control" minlength="8" required>
      <div class="form-text">Mínimo 8 caracteres, incluyendo al menos una letra y un número.</div>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="confPw">Confirmar nueva contraseña</label>
      <input id="confPw" name="confirm_password" type="password" class="form-control" minlength="8" required>
    </div>
    <button class="btn btn-navy w-100 py-2 mb-2">Actualizar contraseña y entrar</button>
  </form>

  <form method="post" action="logout.php">
    <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
    <button class="btn btn-outline-navy w-100 btn-sm">Cerrar sesión</button>
  </form>
</div>
</body>
</html>

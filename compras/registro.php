<?php
require 'config.php';
require_once __DIR__ . '/mailer.php';

$existingUser = currentUser($db);
if ($existingUser) {
    header('Location: ' . ((int)$existingUser['debe_cambiar_password'] === 1 ? 'cambiar_password.php' : 'index.php'));
    exit;
}

$error = '';
$success = '';
$nombreVal = '';
$usernameVal = '';
$emailVal = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        http_response_code(403);
        $error = 'Token de seguridad inválido o expirado. Recargue la página e intente de nuevo.';
    } else {
        $nombreVal   = trim((string)($_POST['nombre'] ?? ''));
        $usernameVal = trim((string)($_POST['username'] ?? ''));
        $emailVal    = strtolower(trim((string)($_POST['email'] ?? '')));
        $password    = (string)($_POST['password'] ?? '');
        $confirmPw   = (string)($_POST['confirm_password'] ?? '');
        $ip          = clientIp();

        if ($nombreVal === '' || mb_strlen($nombreVal) > 120) {
            http_response_code(400);
            $error = 'El nombre completo es obligatorio (máximo 120 caracteres).';
        } elseif (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $usernameVal)) {
            http_response_code(400);
            $error = 'El usuario debe tener entre 3 y 50 caracteres (letras, números, punto, guion o guion bajo).';
        } elseif (!filter_var($emailVal, FILTER_VALIDATE_EMAIL) || mb_strlen($emailVal) > 120) {
            http_response_code(400);
            $error = 'Ingrese un correo electrónico válido.';
        } elseif ($password !== $confirmPw) {
            http_response_code(400);
            $error = 'Las contraseñas no coinciden.';
        } elseif (($pwErr = validatePasswordStrength($password)) !== null) {
            http_response_code(400);
            $error = $pwErr;
        } elseif (isRegisterBlocked($db, 'registro', $emailVal, $ip)) {
            http_response_code(429);
            $error = 'Demasiados intentos de registro. Espere 15 minutos antes de volver a intentarlo.';
        } elseif (!isMailConfigured($mailCfg)) {
            http_response_code(503);
            $error = 'El servicio de envío de correos de verificación aún no está configurado. Contacte al administrador.';
        } else {
            recordRegisterAttempt($db, 'registro', $emailVal, $ip);

            // Verificación anti-enumeración: no revelar si el usuario o correo ya existen
            $stDup = $db->prepare('SELECT id FROM usuarios WHERE username = ? OR email = ? LIMIT 1');
            $stDup->execute([$usernameVal, $emailVal]);
            if ($stDup->fetch()) {
                $success = 'Si los datos ingresados son válidos y aún no existe una cuenta asociada, hemos enviado un enlace de verificación a su correo electrónico (vigencia: 24 horas).';
                $nombreVal = $usernameVal = $emailVal = '';
            } else {
                $newUserId = null;
                $rawToken = null;
                $tokenHash = null;
                $db->beginTransaction();
                try {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $stIns = $db->prepare("
                        INSERT INTO usuarios (username, nombre, email, email_verificado, password_hash, rol, debe_cambiar_password, estado)
                        VALUES (?, ?, ?, 0, ?, 'Consulta', 0, 0)
                    ");
                    $stIns->execute([$usernameVal, $nombreVal, $emailVal, $hash]);
                    $newUserId = (int)$db->lastInsertId();
                    $rawToken = createVerificationToken($db, $newUserId);
                    $tokenHash = hash('sha256', $rawToken);
                    $db->commit();
                } catch (Throwable $ex) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    http_response_code(500);
                    $error = 'No se pudo completar el registro en este momento. Intente nuevamente.';
                }

                if ($error === '' && $rawToken !== null) {
                    $mailRes = sendVerificationEmail($mailCfg, $emailVal, $nombreVal, $rawToken);
                    if (!$mailRes['ok']) {
                        // Mantener la cuenta inactiva y sin verificar (no eliminar el usuario),
                        // invalidando el token cuyo correo no pudo enviarse.
                        try {
                            $db->prepare('UPDATE email_verificaciones SET usado_en = NOW() WHERE usuario_id = ? AND token_hash = ? AND usado_en IS NULL')
                               ->execute([$newUserId, $tokenHash]);
                        } catch (Throwable $ignore) {
                        }
                        http_response_code(502);
                        $error = $mailRes['msg'] . ' Su cuenta quedó registrada pero inactiva; puede solicitar un nuevo enlace desde "Reenviar correo de verificación".';
                    } else {
                        $success = 'Si los datos ingresados son válidos y aún no existe una cuenta asociada, hemos enviado un enlace de verificación a su correo electrónico (vigencia: 24 horas).';
                        $nombreVal = $usernameVal = $emailVal = '';
                    }
                }
            }
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Registro de usuario | Sistema de Compras</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="style.css" rel="stylesheet">
</head>
<body class="auth-page">
<div class="auth-card panel">
  <div class="text-center mb-3">
    <div class="auth-icon mb-2"><i class="bi bi-person-plus-fill"></i></div>
    <h1 class="h4 fw-bold mb-1">Crear cuenta</h1>
    <p class="text-muted small mb-0">Registro público (rol inicial: Consulta tras verificar su correo)</p>
  </div>

  <?php if ($error !== ''): ?>
    <div class="alert alert-danger small py-2"><?= e($error) ?></div>
  <?php endif; ?>

  <?php if ($success !== ''): ?>
    <div class="alert alert-success small py-2"><?= e($success) ?></div>
    <div class="d-grid gap-2">
      <a href="login.php" class="btn btn-navy">Ir a iniciar sesión</a>
      <a href="reenviar_verificacion.php" class="btn btn-outline-navy btn-sm">Reenviar enlace de verificación</a>
    </div>
  <?php else: ?>
  <form method="post" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
    <div class="mb-2">
      <label class="form-label fw-semibold" for="regNombre">Nombre completo</label>
      <input id="regNombre" name="nombre" type="text" class="form-control" maxlength="120" value="<?= e($nombreVal) ?>" required autofocus>
    </div>
    <div class="mb-2">
      <label class="form-label fw-semibold" for="regUser">Nombre de usuario</label>
      <input id="regUser" name="username" type="text" class="form-control" minlength="3" maxlength="50" pattern="[A-Za-z0-9._-]+" value="<?= e($usernameVal) ?>" required>
      <div class="form-text">De 3 a 50 caracteres (letras, números, punto, guion o guion bajo).</div>
    </div>
    <div class="mb-2">
      <label class="form-label fw-semibold" for="regEmail">Correo electrónico</label>
      <input id="regEmail" name="email" type="email" class="form-control" maxlength="120" value="<?= e($emailVal) ?>" required>
    </div>
    <div class="mb-2">
      <label class="form-label fw-semibold" for="regPass">Contraseña</label>
      <input id="regPass" name="password" type="password" class="form-control" minlength="8" required>
      <div class="form-text">Mínimo 8 caracteres, incluyendo letra y número.</div>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="regPass2">Confirmar contraseña</label>
      <input id="regPass2" name="confirm_password" type="password" class="form-control" minlength="8" required>
    </div>
    <button class="btn btn-navy w-100 py-2">Registrarse</button>
  </form>

  <div class="text-center mt-3 pt-3 border-top small">
    <div class="mb-1"><a href="login.php" class="text-decoration-none fw-semibold">¿Ya tienes cuenta? Inicia sesión</a></div>
    <div><a href="reenviar_verificacion.php" class="text-decoration-none text-muted">Reenviar correo de verificación</a></div>
  </div>
  <?php endif; ?>
</div>
</body>
</html>

<?php
require 'config.php';
require_once __DIR__ . '/mailer.php';

$existingUser = currentUser($db);
if ($existingUser) {
    header('Location: index.php');
    exit;
}

$error = '';
$success = '';
$emailVal = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        http_response_code(403);
        $error = 'Token de seguridad inválido o expirado. Recargue la página e intente de nuevo.';
    } else {
        $emailVal = strtolower(trim((string)($_POST['email'] ?? '')));
        $ip = clientIp();

        if (!filter_var($emailVal, FILTER_VALIDATE_EMAIL) || mb_strlen($emailVal) > 120) {
            http_response_code(400);
            $error = 'Ingrese un correo electrónico válido.';
        } elseif (isRegisterBlocked($db, 'reenvio', $emailVal, $ip)) {
            http_response_code(429);
            $error = 'Demasiados intentos de reenvío. Espere 15 minutos antes de volver a intentarlo.';
        } elseif (!isMailConfigured($mailCfg)) {
            http_response_code(503);
            $error = 'El servicio de envío de correos de verificación aún no está configurado. Contacte al administrador.';
        } else {
            recordRegisterAttempt($db, 'reenvio', $emailVal, $ip);

            $st = $db->prepare('SELECT id, nombre FROM usuarios WHERE email = ? AND email_verificado = 0 AND estado = 0 LIMIT 1');
            $st->execute([$emailVal]);
            $u = $st->fetch();

            if ($u) {
                $rawToken = null;
                $tokenHash = null;
                $db->beginTransaction();
                try {
                    $rawToken = createVerificationToken($db, (int)$u['id']);
                    $tokenHash = hash('sha256', $rawToken);
                    $db->commit();
                } catch (Throwable $ex) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    http_response_code(500);
                    $error = 'No se pudo procesar el reenvío en este momento.';
                }

                if ($error === '' && $rawToken !== null) {
                    $mailRes = sendVerificationEmail($mailCfg, $emailVal, (string)$u['nombre'], $rawToken);
                    if (!$mailRes['ok']) {
                        try {
                            $db->prepare('UPDATE email_verificaciones SET usado_en = NOW() WHERE usuario_id = ? AND token_hash = ? AND usado_en IS NULL')
                               ->execute([(int)$u['id'], $tokenHash]);
                        } catch (Throwable $ignore) {
                        }
                        http_response_code(502);
                        $error = $mailRes['msg'];
                    }
                }
            }

            if ($error === '') {
                $success = 'Si existe una cuenta pendiente de verificación asociada a ese correo electrónico, hemos enviado un nuevo enlace (vigencia: 24 horas).';
                $emailVal = '';
            }
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Reenviar verificación | Sistema de Compras</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="style.css" rel="stylesheet">
</head>
<body class="auth-page">
<div class="auth-card panel">
  <div class="text-center mb-3">
    <div class="auth-icon mb-2"><i class="bi bi-envelope-arrow-up-fill"></i></div>
    <h1 class="h4 fw-bold mb-1">Reenviar verificación</h1>
    <p class="text-muted small mb-0">Ingrese su correo para recibir un nuevo enlace de activación</p>
  </div>

  <?php if ($error !== ''): ?>
    <div class="alert alert-danger small py-2"><?= e($error) ?></div>
  <?php endif; ?>

  <?php if ($success !== ''): ?>
    <div class="alert alert-success small py-2"><?= e($success) ?></div>
    <a href="login.php" class="btn btn-navy w-100">Volver a iniciar sesión</a>
  <?php else: ?>
  <form method="post" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
    <div class="mb-3">
      <label class="form-label fw-semibold" for="resendEmail">Correo electrónico</label>
      <input id="resendEmail" name="email" type="email" class="form-control" maxlength="120" value="<?= e($emailVal) ?>" required autofocus>
    </div>
    <button class="btn btn-navy w-100 py-2">Enviar nuevo enlace</button>
  </form>

  <div class="text-center mt-3 pt-3 border-top small">
    <div class="mb-1"><a href="login.php" class="text-decoration-none fw-semibold">Volver a iniciar sesión</a></div>
    <div><a href="registro.php" class="text-decoration-none text-muted">Crear una cuenta nueva</a></div>
  </div>
  <?php endif; ?>
</div>
</body>
</html>

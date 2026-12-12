<?php
require 'config.php';

$token = trim((string)($_GET['token'] ?? ''));
$ok = false;
$msg = '';

if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
    http_response_code(400);
    $msg = 'El enlace de verificación no es válido o está incompleto.';
} else {
    $tokenHash = hash('sha256', strtolower($token));
    $db->beginTransaction();
    try {
        $st = $db->prepare('
            SELECT ev.id, ev.usuario_id, ev.expira_en, ev.usado_en,
                   (ev.expira_en < NOW()) AS esta_expirado,
                   u.email_verificado
            FROM email_verificaciones ev
            JOIN usuarios u ON u.id = ev.usuario_id
            WHERE ev.token_hash = ?
            FOR UPDATE
        ');
        $st->execute([$tokenHash]);
        $row = $st->fetch();

        if (!$row) {
            $db->rollBack();
            http_response_code(400);
            $msg = 'El enlace de verificación es inválido o ya no existe.';
        } elseif ($row['usado_en'] !== null) {
            $db->rollBack();
            http_response_code(400);
            $msg = 'Este enlace de verificación ya fue utilizado anteriormente.';
        } elseif ((int)$row['esta_expirado'] === 1) {
            $db->rollBack();
            http_response_code(400);
            $msg = 'El enlace de verificación ha expirado (validez máxima: 24 horas). Solicite un nuevo enlace.';
        } else {
            $userId = (int)$row['usuario_id'];
            $db->prepare('UPDATE email_verificaciones SET usado_en = NOW() WHERE usuario_id = ? AND usado_en IS NULL')
               ->execute([$userId]);
            $db->prepare("UPDATE usuarios SET estado = 1, email_verificado = 1, email_verificado_en = NOW(), rol = 'Consulta' WHERE id = ?")
               ->execute([$userId]);
            $db->commit();
            $ok = true;
            $msg = 'Su correo electrónico ha sido verificado correctamente. Su cuenta ya está activa con el rol Consulta y puede iniciar sesión.';
        }
    } catch (Throwable $ex) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(500);
        $msg = 'Ocurrió un error al procesar la verificación. Intente nuevamente.';
    }
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Verificación de correo | Sistema de Compras</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="style.css" rel="stylesheet">
</head>
<body class="auth-page">
<div class="auth-card panel text-center">
  <div class="auth-icon mb-3"><i class="bi <?= $ok ? 'bi-envelope-check-fill' : 'bi-envelope-exclamation-fill' ?>"></i></div>
  <h1 class="h4 fw-bold mb-2"><?= $ok ? 'Cuenta activada' : 'Verificación no completada' ?></h1>
  <div class="alert <?= $ok ? 'alert-success' : 'alert-danger' ?> small text-start py-2"><?= e($msg) ?></div>
  <div class="d-grid gap-2">
    <a href="login.php" class="btn btn-navy">Ir a iniciar sesión</a>
    <?php if (!$ok): ?>
      <a href="reenviar_verificacion.php" class="btn btn-outline-navy btn-sm">Solicitar nuevo enlace de verificación</a>
    <?php endif; ?>
  </div>
</div>
</body>
</html>

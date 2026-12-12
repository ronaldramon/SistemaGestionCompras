<?php
require 'config.php';

$existingUser = currentUser($db);
if ($existingUser) {
    header('Location: ' . ((int)$existingUser['debe_cambiar_password'] === 1 ? 'cambiar_password.php' : 'index.php'));
    exit;
}

$totalUsers = (int)$db->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
$error = '';
$usernameVal = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        http_response_code(403);
        $error = 'Token de seguridad inválido o expirado. Recargue la página e intente de nuevo.';
    } else {
        $usernameVal = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $ip = clientIp();

        if ($usernameVal === '' || $password === '') {
            http_response_code(400);
            $error = 'Debe ingresar su usuario y contraseña.';
        } elseif (isLoginBlocked($db, $usernameVal, $ip)) {
            http_response_code(429);
            $error = 'Demasiados intentos fallidos. Espere 15 minutos antes de volver a intentarlo.';
        } else {
            $st = $db->prepare('SELECT id, username, password_hash, rol, debe_cambiar_password, estado, email_verificado FROM usuarios WHERE username = ?');
            $st->execute([$usernameVal]);
            $u = $st->fetch();

            if ($u && (int)$u['estado'] === 1 && (int)$u['email_verificado'] === 1 && password_verify($password, $u['password_hash'])) {
                clearLoginFailures($db, $usernameVal, $ip);
                if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                    $newHash = password_hash($password, PASSWORD_DEFAULT);
                    $db->prepare('UPDATE usuarios SET password_hash = ? WHERE id = ?')->execute([$newHash, (int)$u['id']]);
                }
                $db->prepare('UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?')->execute([(int)$u['id']]);
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int)$u['id'];
                $_SESSION['last_activity'] = time();
                $_SESSION['_csrf'] = bin2hex(random_bytes(32));

                header('Location: ' . ((int)$u['debe_cambiar_password'] === 1 ? 'cambiar_password.php' : 'index.php'));
                exit;
            } else {
                recordLoginFailure($db, $usernameVal, $ip);
                http_response_code(401);
                $error = 'Usuario o contraseña incorrectos.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Iniciar sesión | Sistema de Compras</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="style.css" rel="stylesheet">
<script src="login_ui.js" defer></script>
</head>
<body class="login-body">
<main class="login-shell">
  <section class="login-visual" aria-label="Información del sistema">
    <div class="login-brand-row">
      <div class="login-brand-badge" aria-hidden="true"><i class="bi bi-bag-check-fill"></i></div>
      <div>
        <span class="login-brand-kicker">Plataforma Corporativa</span>
        <div class="login-brand-name">Sistema de Gestión de Compras</div>
      </div>
    </div>

    <div class="login-visual-copy">
      <h2>Control integral de adquisiciones, proveedores e inventario</h2>
      <p>Centraliza solicitudes departamentales, aprobaciones, órdenes de compra y recepciones verificadas desde un único panel.</p>
    </div>

    <div class="login-visual-grid">
      <div class="login-hero-frame">
        <img src="assets/img/login-hero-procurement.jpg" alt="Ilustración corporativa de órdenes de compra, inventario y red de proveedores" width="960" height="720" loading="eager">
      </div>
      <div class="login-supply-strip">
        <div class="login-supply-thumb">
          <img src="assets/img/login-supply-card.jpg" alt="Ilustración de logística de almacén y recepción de mercancía" width="640" height="360" loading="eager">
        </div>
        <div>
          <div class="login-supply-meta-title">Trazabilidad completa</div>
          <div class="login-supply-meta-sub">Desde la solicitud interna hasta la recepción en almacén.</div>
        </div>
      </div>
    </div>

    <div class="login-pillars" aria-label="Capacidades principales">
      <span class="login-pillar"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> Solicitudes y aprobación</span>
      <span class="login-pillar"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> Órdenes y proveedores</span>
      <span class="login-pillar"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> Inventario actualizado</span>
    </div>
  </section>

  <section class="login-form-panel" aria-label="Formulario de acceso">
    <div class="login-form-header">
      <span class="login-eyebrow"><i class="bi bi-shield-lock-fill" aria-hidden="true"></i> Acceso seguro</span>
      <h1>Iniciar sesión</h1>
      <p>Ingrese sus credenciales corporativas para acceder al sistema.</p>
    </div>

    <?php if ($totalUsers === 0): ?>
      <div class="login-alert login-alert-warning" role="status">
        <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
        <div>
          <strong>Configuración inicial requerida:</strong> Aún no existe un administrador en el sistema.
          Ejecute desde la terminal del servidor:<br>
          <code>php compras/setup_admin.php</code>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
      <div class="login-alert login-alert-danger" role="alert">
        <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>
        <div><?= e($error) ?></div>
      </div>
    <?php endif; ?>

    <form id="loginForm" method="post" autocomplete="off">
      <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">

      <div class="login-field-group">
        <label class="login-field-label" for="loginUser">Usuario</label>
        <div class="login-field">
          <span class="login-field-icon" aria-hidden="true"><i class="bi bi-person"></i></span>
          <input id="loginUser" name="username" type="text" class="form-control" placeholder="Nombre de usuario" value="<?= e($usernameVal) ?>" required autofocus>
        </div>
      </div>

      <div class="login-field-group">
        <label class="login-field-label" for="loginPass">Contraseña</label>
        <div class="login-field">
          <span class="login-field-icon" aria-hidden="true"><i class="bi bi-lock"></i></span>
          <input id="loginPass" name="password" type="password" class="form-control" placeholder="Ingrese su contraseña" required>
          <button id="toggleLoginPass" type="button" class="login-pass-toggle" aria-label="Mostrar contraseña" aria-pressed="false" title="Mostrar u ocultar contraseña">
            <i id="toggleLoginPassIcon" class="bi bi-eye" aria-hidden="true"></i>
          </button>
        </div>
      </div>

      <button id="loginSubmitBtn" type="submit" class="btn login-submit-btn">
        <span>Entrar al sistema</span>
        <i class="bi bi-arrow-right-short fs-5" aria-hidden="true"></i>
      </button>
    </form>

    <div class="login-form-footer">
      <div><a href="registro.php" class="login-link-primary">¿No tienes cuenta? Regístrate aquí</a></div>
      <div><a href="reenviar_verificacion.php" class="login-link-muted">¿No recibiste el correo de verificación? Reenviar</a></div>
    </div>
  </section>
</main>
</body>
</html>

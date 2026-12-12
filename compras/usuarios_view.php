<?php
if (!isset($AUTH_USER) || strcasecmp((string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''), (string)realpath(__FILE__)) === 0) {
    http_response_code(403);
    exit('Acceso directo no permitido.');
}
if (!can('usuarios.manage', $AUTH_USER)) {
    http_response_code(403);
    ?>
    <div class="panel">
      <h2 class="h5 text-danger mb-2"><i class="bi bi-shield-exclamation me-2"></i>Acceso denegado (403)</h2>
      <p class="mb-3 text-muted">No tiene permisos suficientes para administrar usuarios.</p>
      <a class="btn btn-outline-navy btn-sm" href="?m=empleados">Volver al inicio</a>
    </div>
    <?php
    return;
}

$q = trim($_GET['q'] ?? '');
$rolFilter = trim($_GET['rol'] ?? '');
$validRoles = ['Administrador', 'Compras', 'Consulta'];
if (!in_array($rolFilter, $validRoles, true)) $rolFilter = '';

$estFilter = trim($_GET['estado'] ?? '');
if ($estFilter !== '0' && $estFilter !== '1') $estFilter = '';

$where = [];
$params = [];
if ($rolFilter !== '') {
    $where[] = 'u.rol = ?';
    $params[] = $rolFilter;
}
if ($estFilter !== '') {
    $where[] = 'u.estado = ?';
    $params[] = (int)$estFilter;
}
if ($q !== '') {
    $where[] = "CONCAT_WS(' ', u.username, u.nombre, COALESCE(u.email, ''), u.rol) LIKE ?";
    $params[] = "%$q%";
}

$page = getPage();
$perPage = getPerPage();
$fromSql = " FROM usuarios u LEFT JOIN empleados e ON e.id = u.empleado_id" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

$cntSt = $db->prepare("SELECT COUNT(*)$fromSql");
$cntSt->execute($params);
$totalRows = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

$sql = "SELECT u.id, u.username, u.nombre, u.email, u.email_verificado, u.rol, u.empleado_id, u.debe_cambiar_password, u.estado, u.ultimo_acceso,
               CONCAT(e.nombre, ' ', e.apellido) AS empleado_txt
        $fromSql ORDER BY u.id DESC LIMIT $perPage OFFSET $offset";
$st = $db->prepare($sql);
$st->execute($params);
$usuarios = $st->fetchAll();

$empleadosActivos = $db->query("SELECT id, CONCAT(nombre, ' ', apellido) AS nombre FROM empleados WHERE estado=1 ORDER BY nombre, apellido")->fetchAll();
$rolPill = [
    'Administrador' => 'pill-off',
    'Compras'       => 'pill-info',
    'Consulta'      => 'pill-muted',
];
?>
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h1>Gestión de usuarios</h1>
    <div class="no-print">
      <button type="button" class="btn btn-outline-navy" onclick="openHelpModal()"><i class="bi bi-question-circle-fill"></i> Ayuda</button>
      <button type="button" class="btn btn-outline-navy" onclick="openSettingsModal()"><i class="bi bi-gear-fill"></i> Ajustes</button>
    </div>
  </div>

  <div class="panel mb-3">
    <form class="d-flex flex-wrap gap-2 align-items-center" method="get">
      <input type="hidden" name="m" value="usuarios">
      <input class="form-control search" name="q" placeholder="Buscar por usuario, nombre o correo" value="<?= e($q) ?>">
      <select class="form-select" name="rol" style="max-width: 170px;">
        <option value="">Todos los roles</option>
        <?php foreach ($validRoles as $r): ?>
          <option value="<?= e($r) ?>" <?= $rolFilter === $r ? 'selected' : '' ?>><?= e($r) ?></option>
        <?php endforeach; ?>
      </select>
      <select class="form-select" name="estado" style="max-width: 150px;">
        <option value="">Todos</option>
        <option value="1" <?= $estFilter === '1' ? 'selected' : '' ?>>Activos</option>
        <option value="0" <?= $estFilter === '0' ? 'selected' : '' ?>>Inactivos</option>
      </select>
      <button class="btn btn-outline-navy">Buscar</button>
      <a class="btn btn-outline-navy" href="?m=usuarios">Restablecer</a>
      <button type="button" class="btn btn-navy ms-auto" onclick="openUsrForm()">Crear usuario</button>
    </form>
  </div>

  <div class="panel table-responsive">
    <table class="table table-hover align-middle">
      <thead><tr>
        <th>ID</th><th>Usuario</th><th>Nombre</th><th>Correo</th><th>Rol</th><th>Empleado</th><th>Último acceso</th><th>Estado</th><th class="text-end">Acciones</th>
      </tr></thead>
      <tbody>
      <?php foreach ($usuarios as $u): $isSelf = ((int)$u['id'] === (int)$AUTH_USER['id']); ?>
        <tr>
          <td><?= (int)$u['id'] ?></td>
          <td>
            <?= e($u['username']) ?>
            <?php if ((int)$u['debe_cambiar_password'] === 1): ?>
              <span class="pill pill-warn ms-1" title="Debe cambiar contraseña al entrar">Cambio clave</span>
            <?php endif; ?>
          </td>
          <td><?= e($u['nombre']) ?></td>
          <td>
            <?= e($u['email'] ?: '—') ?>
            <?php if ((int)$u['email_verificado'] === 0): ?>
              <span class="pill pill-warn ms-1" title="Correo pendiente de verificación">Pendiente correo</span>
            <?php endif; ?>
          </td>
          <td><span class="pill <?= $rolPill[$u['rol']] ?? '' ?>"><?= e($u['rol']) ?></span></td>
          <td><?= e($u['empleado_txt'] ?: '—') ?></td>
          <td><?= e($u['ultimo_acceso'] ?: 'Nunca') ?></td>
          <td><span class="pill <?= $u['estado'] ? '' : 'pill-off' ?>"><?= $u['estado'] ? 'Activo' : 'Inactivo' ?></span></td>
          <td class="text-end text-nowrap">
            <button type="button" class="btn btn-sm" onclick="openUsrForm(<?= (int)$u['id'] ?>)" title="Editar"><i class="bi bi-pencil-square"></i></button>
            <?php if (!$isSelf): ?>
              <button type="button" class="btn btn-sm text-danger" onclick="delUsr(<?= (int)$u['id'] ?>)" title="Eliminar"><i class="bi bi-trash"></i></button>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; if (!$usuarios): ?>
        <tr><td colspan="9" class="text-center text-muted py-4">Sin usuarios registrados</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
    <?= renderPagination($page, $totalPages, $totalRows, $perPage, ['m' => 'usuarios', 'q' => $q, 'rol' => $rolFilter, 'estado' => $estFilter]) ?>
  </div>

<div class="modal fade" id="usrModal" tabindex="-1"><div class="modal-dialog"><form class="modal-content" id="usrForm">
  <div class="modal-header"><h5 class="modal-title" id="usrModalTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <input type="hidden" name="id">
    <div class="mb-3">
      <label class="form-label fw-semibold">Usuario</label>
      <input name="username" type="text" class="form-control" minlength="3" maxlength="50" pattern="[A-Za-z0-9._-]+" required>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold">Nombre completo</label>
      <input name="nombre" type="text" class="form-control" maxlength="120" required>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold">Correo (opcional)</label>
      <input name="email" type="email" class="form-control" maxlength="120">
    </div>
    <div class="row g-2 mb-3">
      <div class="col-md-6">
        <label class="form-label fw-semibold">Rol</label>
        <select name="rol" class="form-select" required>
          <option value="Administrador">Administrador</option>
          <option value="Compras">Compras</option>
          <option value="Consulta">Consulta</option>
        </select>
      </div>
      <div class="col-md-6">
        <label class="form-label fw-semibold">Estado</label>
        <select name="estado" class="form-select">
          <option value="1">Activo</option>
          <option value="0">Inactivo</option>
        </select>
      </div>
    </div>
    <div id="usrEmailVerifyNotice" class="alert alert-warning small py-2 d-none mb-3">
      <i class="bi bi-envelope-exclamation me-1"></i>
      Este usuario aún no ha verificado su correo electrónico. La cuenta permanecerá inactiva hasta que complete la verificación mediante su enlace (o solicite un reenvío).
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold">Empleado vinculado (opcional)</label>
      <select name="empleado_id" class="form-select">
        <option value="">Ninguno</option>
        <?php foreach ($empleadosActivos as $emp): ?>
          <option value="<?= (int)$emp['id'] ?>"><?= e($emp['nombre']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="mb-2">
      <label class="form-label fw-semibold" id="usrPwdLabel">Contraseña</label>
      <input name="password" type="password" class="form-control" minlength="8" autocomplete="new-password">
      <div class="form-text" id="usrPwdHelp">Mínimo 8 caracteres, incluyendo letra y número.</div>
    </div>
    <div class="form-check mb-2">
      <input class="form-check-input" type="checkbox" name="debe_cambiar_password" id="usrMustChange" value="1">
      <label class="form-check-label small" for="usrMustChange">Exigir cambio de contraseña en el próximo inicio de sesión</label>
    </div>
    <div class="text-danger small" id="usrErr"></div>
  </div>
  <div class="modal-footer">
    <button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn btn-navy">Guardar usuario</button>
  </div>
</form></div></div>

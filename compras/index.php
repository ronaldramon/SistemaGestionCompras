<?php
require 'config.php';
$AUTH_USER = requireAuth($db);
$m = $_GET['m'] ?? 'empleados';
$CUSTOM_MODULES = [
    'solicitudes' => 'Solicitudes de artículos',
    'ordenes' => 'Órdenes de compra',
    'pagos' => 'Pagos a proveedores',
    'consultas' => 'Consultas avanzadas',
    'reportes' => 'Reportes',
    'usuarios' => 'Gestión de usuarios',
];
$isCustom = isset($CUSTOM_MODULES[$m]);
if (!$isCustom && !isset($MODULES[$m])) $m = 'empleados';

$canWriteCurrent = !$isCustom
    ? canWriteCatalog($m, $AUTH_USER)
    : (in_array($m, ['solicitudes', 'ordenes'], true) ? can('compras.write', $AUTH_USER) : ($m === 'pagos' ? can('pagos.write', $AUTH_USER) : ($m === 'usuarios' ? can('usuarios.manage', $AUTH_USER) : false)));

if (!$isCustom) {
    $M = $MODULES[$m]; $T = $M['table']; $q = trim($_GET['q'] ?? '');
    $page = getPage(); $perPage = getPerPage();
    $sel = ['t.*']; $joins = []; $txt = []; $opts = [];
    $ji = 0;
    foreach ($M['f'] as $k => $f) {
        if ($f[1] === 'fk') {
            $alias = "fk$ji"; $ji++;
            $joins[] = "LEFT JOIN {$f[2]} $alias ON $alias.id = t.$k";
            $sel[] = "$alias.nombre AS {$k}_txt";
            $txt[] = "$alias.nombre";
            $opts[$k] = $db->query("SELECT id,nombre FROM {$f[2]} WHERE estado=1 ORDER BY nombre")->fetchAll();
        } elseif ($f[1] !== 'estado') $txt[] = "t.$k";
    }
    $fromSql = " FROM $T t" . ($joins ? ' ' . implode(' ', $joins) : '');
    $whereSql = ''; $p = [];
    if ($q !== '') { $whereSql = " WHERE CONCAT_WS(' '," . implode(',', $txt) . ") LIKE ?"; $p[] = "%$q%"; }

    $cntSt = $db->prepare("SELECT COUNT(*)$fromSql$whereSql");
    $cntSt->execute($p);
    $totalRows = (int)$cntSt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    if ($page > $totalPages) $page = $totalPages;
    $offset = ($page - 1) * $perPage;

    $sql = 'SELECT ' . implode(',', $sel) . "$fromSql$whereSql ORDER BY t.id DESC LIMIT $perPage OFFSET $offset";
    $st = $db->prepare($sql); $st->execute($p); $rows = $st->fetchAll();
    $pageTitle = $M['t'];
} else {
    $pageTitle = $CUSTOM_MODULES[$m];
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrfToken()) ?>">
<title><?= e($pageTitle) ?> | Sistema de Compras</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="style.css" rel="stylesheet">
</head>
<body>
<header class="topbar">
  <i class="bi bi-bag-check-fill logo"></i>
  <nav>
    <a href="?m=empleados">Empleados</a><a href="?m=departamentos">Departamentos</a><a href="?m=articulos">Artículos</a><a href="?m=proveedores">Proveedores</a>
    <a href="?m=solicitudes">Solicitudes</a><a href="?m=ordenes">Órdenes de compra</a><a href="?m=pagos">Pagos</a><a href="?m=consultas">Consultas</a><a href="?m=reportes">Reportes</a>
    <?php if (can('usuarios.manage', $AUTH_USER)): ?>
      <a href="?m=usuarios">Usuarios</a>
    <?php endif; ?>
    <?php if ($canWriteCurrent): ?>
      <a href="?m=<?= e($m) ?>" class="create" onclick="openForm();return false;"><i class="bi bi-plus-lg"></i> Crear nuevo</a>
    <?php endif; ?>
  </nav>
  <div class="user-bar ms-auto d-flex align-items-center gap-2 pe-3 text-nowrap">
    <span class="text-white small d-none d-lg-inline"><?= e($AUTH_USER['nombre']) ?></span>
    <span class="badge bg-light text-dark"><?= e($AUTH_USER['rol']) ?></span>
    <button type="button" class="btn btn-sm btn-outline-light" onclick="openOwnPwdModal()" title="Cambiar mi contraseña"><i class="bi bi-key"></i></button>
    <form method="post" action="logout.php" class="m-0">
      <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
      <button type="submit" class="btn btn-sm btn-outline-light" title="Cerrar sesión"><i class="bi bi-box-arrow-right"></i> Salir</button>
    </form>
  </div>
</header>

<aside class="sidebar">
  <?php foreach ($SIDE as [$k, $ic, $title, $on]): if ($k === 'usuarios' && !can('usuarios.manage', $AUTH_USER)) continue; ?>
    <a <?= $on ? 'href="?m=' . $k . '"' : '' ?> class="<?= $k === $m ? 'active ' : '' ?><?= $on ? '' : 'off' ?>"
       title="<?= e($title . ($on ? '' : ' (próximamente)')) ?>"><i class="bi <?= $ic ?>"></i></a>
  <?php endforeach; ?>
</aside>

<main class="content">
<?php if ($isCustom): ?>
  <?php require $m . '_view.php'; ?>
<?php else: ?>
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1><?= e($M['t']) ?></h1>
    <div class="no-print d-flex flex-wrap gap-2"><button type="button" class="btn btn-outline-navy" onclick="openHelpModal()"><i class="bi bi-question-circle-fill"></i> Ayuda</button>
         <button type="button" class="btn btn-outline-navy" onclick="openSettingsModal()"><i class="bi bi-gear-fill"></i> Ajustes</button></div>
  </div>

  <div class="panel mb-3">
    <form class="d-flex flex-wrap gap-2 align-items-center" method="get">
      <input type="hidden" name="m" value="<?= e($m) ?>">
      <input class="form-control search" name="q" placeholder="Buscar" value="<?= e($q) ?>">
      <button class="btn btn-outline-navy">Buscar</button>
      <a class="btn btn-outline-navy" href="?m=<?= e($m) ?>">Restablecer</a>
      <?php if ($canWriteCurrent): ?>
        <button type="button" class="btn btn-navy ms-auto" onclick="openForm()">Crear nuevo registro</button>
      <?php endif; ?>
    </form>
  </div>

  <?php if ($canWriteCurrent): ?>
  <div class="bulk-bar d-none d-flex flex-wrap align-items-center justify-content-between gap-2" id="bulkBar">
    <span class="small fw-semibold"><span id="bulkCount">0</span> registro(s) seleccionado(s)</span>
    <div class="d-flex gap-2">
      <button type="button" class="btn btn-sm btn-outline-navy" onclick="runBulk('activate')"><i class="bi bi-check-circle"></i> Activar</button>
      <button type="button" class="btn btn-sm btn-outline-navy" onclick="runBulk('deactivate')"><i class="bi bi-slash-circle"></i> Inactivar</button>
      <button type="button" class="btn btn-sm btn-danger" onclick="runBulk('delete')"><i class="bi bi-trash"></i> Eliminar</button>
    </div>
  </div>
  <?php endif; ?>

  <div class="panel table-responsive">
    <table class="table table-hover align-middle">
      <thead><tr>
        <?php if ($canWriteCurrent): ?><th><input type="checkbox" class="form-check-input" id="all"></th><?php endif; ?><th>ID</th>
        <?php foreach ($M['f'] as $f): ?><th><?= e($f[0]) ?></th><?php endforeach; ?><?php if ($canWriteCurrent): ?><th></th><?php endif; ?>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <?php if ($canWriteCurrent): ?><td><input type="checkbox" class="form-check-input row-check" value="<?= (int)$r['id'] ?>"></td><?php endif; ?><td><?= $r['id'] ?></td>
          <?php foreach ($M['f'] as $k => $f): ?>
            <td><?php if ($f[1] === 'estado'): ?>
                  <span class="pill <?= $r[$k] ? '' : 'pill-off' ?>"><?= $r[$k] ? 'Activo' : 'Inactivo' ?></span>
                <?php elseif ($f[1] === 'fk'): ?><?= e($r[$k . '_txt']) ?>
                <?php else: ?><?= e($r[$k]) ?><?php endif; ?></td>
          <?php endforeach; ?>
          <?php if ($canWriteCurrent): ?>
          <td class="text-end text-nowrap">
            <button class="btn btn-sm" onclick="openForm(<?= $r['id'] ?>)" title="Editar"><i class="bi bi-pencil-square"></i></button>
            <button class="btn btn-sm text-danger" onclick="del(<?= $r['id'] ?>)" title="Eliminar"><i class="bi bi-trash"></i></button>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; if (!$rows): ?>
        <tr><td colspan="<?= count($M['f']) + ($canWriteCurrent ? 3 : 1) ?>" class="text-center text-muted py-4">Sin registros</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
    <?= renderPagination($page, $totalPages, $totalRows, $perPage, ['m' => $m, 'q' => $q]) ?>
  </div>
<?php endif; ?>
</main>

<?php if (!$isCustom && $canWriteCurrent): ?>
<div class="modal fade" id="modal" tabindex="-1"><div class="modal-dialog"><form class="modal-content" id="form">
  <div class="modal-header"><h5 class="modal-title" id="mtitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <input type="hidden" name="id">
    <?php foreach ($M['f'] as $k => $f): $req = ($f[3] ?? true) ? 'required' : ''; ?>
      <div class="mb-3"><label class="form-label fw-semibold"><?= e($f[0]) ?></label>
      <?php if ($f[1] === 'fk'): ?>
        <select name="<?= $k ?>" class="form-select" <?= $req ?>><option value="">Seleccione…</option>
          <?php foreach ($opts[$k] as $o): ?><option value="<?= $o['id'] ?>"><?= e($o['nombre']) ?></option><?php endforeach; ?></select>
      <?php elseif ($f[1] === 'select'): ?>
        <select name="<?= $k ?>" class="form-select" <?= $req ?>><option value="">Seleccione…</option>
          <?php foreach ($f[2] as $o): ?><option><?= e($o) ?></option><?php endforeach; ?></select>
      <?php elseif ($f[1] === 'estado'): ?>
        <select name="<?= $k ?>" class="form-select"><option value="1">Activo</option><option value="0">Inactivo</option></select>
      <?php else: ?>
        <?php $ph = $k === 'cedula' ? ' placeholder="11 dígitos (ej. 40212345678)"' : ($k === 'rnc' ? ' placeholder="9 u 11 dígitos"' : ''); ?>
        <input name="<?= $k ?>" type="<?= $f[1] ?>" class="form-control" <?= $f[1] === 'number' ? 'min="0" step="1"' : '' ?><?= $ph ?> <?= $req ?>>
      <?php endif; ?></div>
    <?php endforeach; ?>
    <div class="text-danger small" id="err"></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn btn-navy">Guardar</button></div>
</form></div></div>
<?php endif; ?>

<div class="modal fade" id="ownPwdModal" tabindex="-1"><div class="modal-dialog"><form class="modal-content" id="ownPwdForm">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-key-fill me-2"></i>Cambiar mi contraseña</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="mb-3">
      <label class="form-label fw-semibold" for="ownCurPw">Contraseña actual</label>
      <input id="ownCurPw" name="current_password" type="password" class="form-control" required>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="ownNewPw">Nueva contraseña</label>
      <input id="ownNewPw" name="new_password" type="password" class="form-control" minlength="8" required>
      <div class="form-text">Mínimo 8 caracteres, incluyendo letra y número.</div>
    </div>
    <div class="mb-2">
      <label class="form-label fw-semibold" for="ownConfPw">Confirmar nueva contraseña</label>
      <input id="ownConfPw" name="confirm_password" type="password" class="form-control" minlength="8" required>
    </div>
    <div class="text-danger small" id="ownPwdErr"></div>
  </div>
  <div class="modal-footer">
    <button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn btn-navy">Actualizar contraseña</button>
  </div>
</form></div></div>

<div class="modal fade" id="helpModal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="helpModalTitle"><i class="bi bi-question-circle-fill me-2"></i>Ayuda</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body" id="helpModalBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cerrar</button></div>
</div></div></div>

<div class="modal fade" id="settingsModal" tabindex="-1"><div class="modal-dialog"><form class="modal-content" id="settingsForm">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-gear-fill me-2"></i>Ajustes del sistema</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="mb-3">
      <label class="form-label fw-semibold" for="setPerPage">Registros por página</label>
      <select id="setPerPage" name="per_page" class="form-select">
        <option value="10">10 registros</option>
        <option value="25">25 registros</option>
        <option value="50">50 registros</option>
      </select>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="setStockMin">Umbral de stock bajo (unidades)</label>
      <input id="setStockMin" name="stock_min" type="number" min="0" max="100000" step="1" class="form-control" required>
      <div class="form-text">Se usa en Consultas de inventario y Reportes para resaltar artículos con baja existencia.</div>
    </div>
    <div class="border rounded p-2 bg-light small text-muted">
      <div><strong>Módulo actual:</strong> <?= e($pageTitle) ?></div>
      <div><strong>PHP:</strong> <?= e(PHP_VERSION) ?> | <strong>Base de datos:</strong> compras</div>
    </div>
  </div>
  <div class="modal-footer">
    <button type="button" class="btn btn-outline-secondary me-auto" onclick="resetSettingsDefaults()">Restaurar valores por defecto</button>
    <button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn btn-navy">Guardar ajustes</button>
  </div>
</form></div></div>

<script>
const MOD = <?= json_encode($m) ?>, TITLE = <?= json_encode($pageTitle) ?>;
const DEFAULT_PER_PAGE = <?= (int)getPerPage() ?>, DEFAULT_STOCK_MIN = <?= (int)getStockMin() ?>;
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="ui_common.js"></script>
<?php if (!$isCustom && $canWriteCurrent): ?>
<script src="app.js"></script>
<?php endif; ?>
<?php if (in_array($m, ['solicitudes', 'ordenes', 'consultas'], true)): ?>
<script src="compras.js"></script>
<?php endif; ?>
<?php if (in_array($m, ['pagos', 'consultas'], true)): ?>
<script src="pagos.js"></script>
<?php endif; ?>
</body></html>

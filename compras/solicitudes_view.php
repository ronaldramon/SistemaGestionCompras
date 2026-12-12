<?php
if (!isset($AUTH_USER) || strcasecmp((string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''), (string)realpath(__FILE__)) === 0) {
    http_response_code(403);
    exit('Acceso directo no permitido.');
}
$canWriteCompras = can('compras.write', $AUTH_USER);
$q = trim($_GET['q'] ?? '');
$estFilter = trim($_GET['estado'] ?? '');
$validEstados = ['Pendiente', 'Aprobada', 'Rechazada'];
if (!in_array($estFilter, $validEstados, true)) $estFilter = '';

$where = [];
$params = [];
if ($estFilter !== '') {
    $where[] = 's.estado = ?';
    $params[] = $estFilter;
}
if ($q !== '') {
    $where[] = "(CONCAT_WS(' ', s.numero, s.fecha, e.nombre, e.apellido, e.cedula, d.nombre, s.observaciones) LIKE ? OR EXISTS (SELECT 1 FROM solicitud_detalles sd2 JOIN articulos a2 ON a2.id = sd2.articulo_id WHERE sd2.solicitud_id = s.id AND CONCAT_WS(' ', a2.codigo, a2.nombre) LIKE ?))";
    $params[] = "%$q%";
    $params[] = "%$q%";
}

$page = getPage();
$perPage = getPerPage();

$fromSql = "
    FROM solicitudes s
    JOIN empleados e ON e.id = s.empleado_id
    JOIN departamentos d ON d.id = s.departamento_id
" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

$cntSt = $db->prepare("SELECT COUNT(*)$fromSql");
$cntSt->execute($params);
$totalRows = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

$sql = "
    SELECT s.*,
           CONCAT(e.nombre, ' ', e.apellido) AS empleado_txt,
           d.nombre AS departamento_txt,
           (SELECT COUNT(*) FROM solicitud_detalles sd WHERE sd.solicitud_id = s.id) AS total_items,
           (SELECT COALESCE(SUM(sd.cantidad), 0) FROM solicitud_detalles sd WHERE sd.solicitud_id = s.id) AS total_unidades
    $fromSql ORDER BY s.id DESC LIMIT $perPage OFFSET $offset";

$st = $db->prepare($sql);
$st->execute($params);
$solicitudes = $st->fetchAll();

$empleadosActivos = $db->query("SELECT id, CONCAT(nombre, ' ', apellido) AS nombre, departamento_id FROM empleados WHERE estado=1 ORDER BY nombre, apellido")->fetchAll();
$departamentosActivos = $db->query("SELECT id, nombre FROM departamentos WHERE estado=1 ORDER BY nombre")->fetchAll();
$articulosActivos = $db->query("SELECT id, codigo, nombre, unidad, existencia FROM articulos WHERE estado=1 ORDER BY nombre")->fetchAll();

$solPill = [
    'Pendiente' => 'pill-warn',
    'Aprobada'  => 'pill-ok',
    'Rechazada' => 'pill-off',
];
?>
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h1>Solicitudes de artículos</h1>
    <div class="no-print"><button type="button" class="btn btn-outline-navy" onclick="openHelpModal()"><i class="bi bi-question-circle-fill"></i> Ayuda</button>
         <button type="button" class="btn btn-outline-navy" onclick="openSettingsModal()"><i class="bi bi-gear-fill"></i> Ajustes</button></div>
  </div>

  <div class="panel mb-3">
    <form class="d-flex flex-wrap gap-2 align-items-center" method="get">
      <input type="hidden" name="m" value="solicitudes">
      <input class="form-control search" name="q" placeholder="Buscar solicitud, empleado o artículo" value="<?= e($q) ?>">
      <select class="form-select" name="estado" style="max-width: 180px;">
        <option value="">Todos los estados</option>
        <?php foreach ($validEstados as $es): ?>
          <option value="<?= e($es) ?>" <?= $estFilter === $es ? 'selected' : '' ?>><?= e($es) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-outline-navy">Buscar</button>
      <a class="btn btn-outline-navy" href="?m=solicitudes">Restablecer</a>
      <?php if ($canWriteCompras): ?>
        <button type="button" class="btn btn-navy ms-auto" onclick="openSolForm()">Crear nueva solicitud</button>
      <?php endif; ?>
    </form>
  </div>

  <div class="panel table-responsive">
    <table class="table table-hover align-middle">
      <thead><tr>
        <th>ID</th><th>Número</th><th>Fecha</th><th>Empleado</th><th>Departamento</th><th>Artículos</th><th>Estado</th><th class="text-end">Acciones</th>
      </tr></thead>
      <tbody>
      <?php foreach ($solicitudes as $s): ?>
        <tr>
          <td><?= (int)$s['id'] ?></td>
          <td><?= e($s['numero']) ?></td>
          <td><?= e($s['fecha']) ?></td>
          <td><?= e($s['empleado_txt']) ?></td>
          <td><?= e($s['departamento_txt']) ?></td>
          <td><?= (int)$s['total_items'] ?> artículo(s) / <?= (int)$s['total_unidades'] ?> uds.</td>
          <td><span class="pill <?= $solPill[$s['estado']] ?? '' ?>"><?= e($s['estado']) ?></span></td>
          <td class="text-end text-nowrap">
            <button class="btn btn-sm" onclick="viewSol(<?= (int)$s['id'] ?>)" title="Ver detalle"><i class="bi bi-eye"></i></button>
            <?php if ($canWriteCompras && $s['estado'] === 'Pendiente'): ?>
              <button class="btn btn-sm" onclick="openSolForm(<?= (int)$s['id'] ?>)" title="Editar"><i class="bi bi-pencil-square"></i></button>
              <button class="btn btn-sm text-success" onclick="changeSolEstado(<?= (int)$s['id'] ?>, 'Aprobada')" title="Aprobar"><i class="bi bi-check-circle-fill"></i></button>
              <button class="btn btn-sm text-warning" onclick="changeSolEstado(<?= (int)$s['id'] ?>, 'Rechazada')" title="Rechazar"><i class="bi bi-x-circle-fill"></i></button>
              <button class="btn btn-sm text-danger" onclick="delSol(<?= (int)$s['id'] ?>)" title="Eliminar"><i class="bi bi-trash"></i></button>
            <?php elseif ($canWriteCompras && $s['estado'] === 'Aprobada'): ?>
              <a class="btn btn-sm text-primary" href="?m=ordenes&amp;from_solicitud=<?= (int)$s['id'] ?>" title="Crear orden de compra"><i class="bi bi-file-earmark-plus"></i></a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; if (!$solicitudes): ?>
        <tr><td colspan="8" class="text-center text-muted py-4">Sin solicitudes registradas</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
    <?= renderPagination($page, $totalPages, $totalRows, $perPage, ['m' => 'solicitudes', 'q' => $q, 'estado' => $estFilter]) ?>
  </div>

<div class="modal fade" id="solModal" tabindex="-1"><div class="modal-dialog modal-lg"><form class="modal-content" id="solForm">
  <div class="modal-header"><h5 class="modal-title" id="solModalTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <input type="hidden" name="id">
    <div class="row g-3 mb-3">
      <div class="col-md-4">
        <label class="form-label fw-semibold">Fecha</label>
        <input type="date" name="fecha" class="form-control" required>
      </div>
      <div class="col-md-4">
        <label class="form-label fw-semibold">Empleado</label>
        <select name="empleado_id" class="form-select" required>
          <option value="">Seleccione…</option>
          <?php foreach ($empleadosActivos as $emp): ?>
            <option value="<?= (int)$emp['id'] ?>" data-depto="<?= (int)$emp['departamento_id'] ?>"><?= e($emp['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label fw-semibold">Departamento</label>
        <select name="departamento_id" class="form-select" required>
          <option value="">Seleccione…</option>
          <?php foreach ($departamentosActivos as $dep): ?>
            <option value="<?= (int)$dep['id'] ?>"><?= e($dep['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12">
        <label class="form-label fw-semibold">Observaciones</label>
        <input type="text" name="observaciones" class="form-control" maxlength="255" placeholder="Opcional">
      </div>
    </div>

    <div class="d-flex justify-content-between align-items-center mb-2">
      <span class="fw-semibold">Artículos solicitados</span>
      <button type="button" class="btn btn-sm btn-outline-navy" onclick="addSolItemRow()"><i class="bi bi-plus-lg"></i> Agregar artículo</button>
    </div>
    <div class="table-responsive">
      <table class="table table-sm table-bordered items-table mb-2">
        <thead class="table-light"><tr>
          <th>Artículo</th><th style="width:130px;">Cantidad</th><th style="width:48px;"></th>
        </tr></thead>
        <tbody id="solItemsBody"></tbody>
      </table>
    </div>
    <div class="text-danger small" id="solErr"></div>
  </div>
  <div class="modal-footer">
    <button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn btn-navy">Guardar solicitud</button>
  </div>
</form></div></div>

<div class="modal fade" id="solDetailModal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="solDetailTitle">Detalle de solicitud</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body" id="solDetailBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cerrar</button></div>
</div></div></div>

<script>
const ARTICULOS_CATALOGO = <?= json_encode($articulosActivos, JSON_UNESCAPED_UNICODE) ?>;
</script>

<?php
if (!isset($AUTH_USER) || strcasecmp((string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''), (string)realpath(__FILE__)) === 0) {
    http_response_code(403);
    exit('Acceso directo no permitido.');
}
$canWriteCompras = can('compras.write', $AUTH_USER);
$canWritePagos   = can('pagos.write', $AUTH_USER);
$q = trim($_GET['q'] ?? '');
$estFilter = trim($_GET['estado'] ?? '');
$validEstados = ['Borrador', 'Pendiente', 'Parcialmente recibida', 'Recibida', 'Cancelada'];
if (!in_array($estFilter, $validEstados, true)) $estFilter = '';

$where = [];
$params = [];
if ($estFilter !== '') {
    $where[] = 'oc.estado = ?';
    $params[] = $estFilter;
}
if ($q !== '') {
    $where[] = "(CONCAT_WS(' ', oc.numero, oc.fecha, p.nombre, p.rnc, COALESCE(s.numero, ''), oc.observaciones) LIKE ? OR EXISTS (SELECT 1 FROM orden_detalles od2 JOIN articulos a2 ON a2.id = od2.articulo_id WHERE od2.orden_id = oc.id AND CONCAT_WS(' ', a2.codigo, a2.nombre) LIKE ?))";
    $params[] = "%$q%";
    $params[] = "%$q%";
}

$page = getPage();
$perPage = getPerPage();

$fromSql = "
    FROM ordenes_compra oc
    JOIN proveedores p ON p.id = oc.proveedor_id
    LEFT JOIN solicitudes s ON s.id = oc.solicitud_id
" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

$cntSt = $db->prepare("SELECT COUNT(*)$fromSql");
$cntSt->execute($params);
$totalRows = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

$sql = "
    SELECT oc.*,
           p.nombre AS proveedor_txt,
           s.numero AS solicitud_numero,
           (SELECT COUNT(*) FROM orden_detalles od WHERE od.orden_id = oc.id) AS total_items,
           (SELECT COALESCE(SUM(od.cantidad), 0) FROM orden_detalles od WHERE od.orden_id = oc.id) AS total_unidades,
           (SELECT COALESCE(SUM(od.cantidad_recibida), 0) FROM orden_detalles od WHERE od.orden_id = oc.id) AS unidades_recibidas,
           (SELECT COALESCE(SUM(pp.monto), 0) FROM pagos_proveedores pp WHERE pp.orden_id = oc.id AND pp.estado = 'Registrado') AS monto_pagado
    $fromSql ORDER BY oc.id DESC LIMIT $perPage OFFSET $offset";

$st = $db->prepare($sql);
$st->execute($params);
$ordenes = $st->fetchAll();

$proveedoresActivos = $db->query("SELECT id, rnc, nombre FROM proveedores WHERE estado=1 ORDER BY nombre")->fetchAll();
$articulosActivos = $db->query("SELECT id, codigo, nombre, unidad, existencia FROM articulos WHERE estado=1 ORDER BY nombre")->fetchAll();
$solicitudesAprobadas = $db->query("
    SELECT s.id, s.numero, s.fecha, CONCAT(e.nombre, ' ', e.apellido) AS empleado_txt, d.nombre AS departamento_txt
    FROM solicitudes s
    JOIN empleados e ON e.id = s.empleado_id
    JOIN departamentos d ON d.id = s.departamento_id
    WHERE s.estado = 'Aprobada'
    ORDER BY s.id DESC
")->fetchAll();

$fromSolId = (int)($_GET['from_solicitud'] ?? 0);

$ocPill = [
    'Borrador'              => 'pill-muted',
    'Pendiente'             => 'pill-warn',
    'Parcialmente recibida' => 'pill-info',
    'Recibida'              => 'pill-ok',
    'Cancelada'             => 'pill-off',
];
?>
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h1>Órdenes de compra</h1>
    <div class="no-print"><button type="button" class="btn btn-outline-navy" onclick="openHelpModal()"><i class="bi bi-question-circle-fill"></i> Ayuda</button>
         <button type="button" class="btn btn-outline-navy" onclick="openSettingsModal()"><i class="bi bi-gear-fill"></i> Ajustes</button></div>
  </div>

  <div class="panel mb-3">
    <form class="d-flex flex-wrap gap-2 align-items-center" method="get">
      <input type="hidden" name="m" value="ordenes">
      <input class="form-control search" name="q" placeholder="Buscar orden, proveedor o artículo" value="<?= e($q) ?>">
      <select class="form-select" name="estado" style="max-width: 210px;">
        <option value="">Todos los estados</option>
        <?php foreach ($validEstados as $es): ?>
          <option value="<?= e($es) ?>" <?= $estFilter === $es ? 'selected' : '' ?>><?= e($es) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-outline-navy">Buscar</button>
      <a class="btn btn-outline-navy" href="?m=ordenes">Restablecer</a>
      <?php if ($canWriteCompras): ?>
        <button type="button" class="btn btn-navy ms-auto" onclick="openOcForm()">Crear orden de compra</button>
      <?php endif; ?>
    </form>
  </div>

  <div class="panel table-responsive">
    <table class="table table-hover align-middle">
      <thead><tr>
        <th>ID</th><th>Número</th><th>Fecha</th><th>Proveedor</th><th>Origen</th><th>Recepción</th><th class="text-end">Total</th><th>Estado</th><th class="text-end">Acciones</th>
      </tr></thead>
      <tbody>
      <?php foreach ($ordenes as $oc): ?>
        <tr>
          <td><?= (int)$oc['id'] ?></td>
          <td><?= e($oc['numero']) ?></td>
          <td><?= e($oc['fecha']) ?></td>
          <td><?= e($oc['proveedor_txt']) ?></td>
          <td><?= $oc['solicitud_numero'] ? e($oc['solicitud_numero']) : 'Directa' ?></td>
          <td><?= (int)$oc['unidades_recibidas'] ?> / <?= (int)$oc['total_unidades'] ?> uds. (<?= (int)$oc['total_items'] ?> art.)</td>
          <td class="text-end">RD$ <?= number_format((float)$oc['total'], 2) ?></td>
          <td>
            <span class="pill <?= $ocPill[$oc['estado']] ?? '' ?>"><?= e($oc['estado']) ?></span>
            <?php if ($oc['estado'] === 'Recibida'):
              $paySt = computePaymentStatus((float)$oc['total'], (float)$oc['monto_pagado']);
              $payPill = $paySt === 'Pagada' ? 'pill-ok' : ($paySt === 'Parcialmente pagada' ? 'pill-info' : 'pill-warn');
            ?>
              <div class="mt-1"><span class="pill <?= $payPill ?>"><?= e($paySt) ?></span></div>
            <?php endif; ?>
          </td>
          <td class="text-end text-nowrap">
            <button class="btn btn-sm" onclick="viewOc(<?= (int)$oc['id'] ?>)" title="Ver detalle y recepciones"><i class="bi bi-eye"></i></button>
            <?php if ($canWritePagos && $oc['estado'] === 'Recibida' && ((float)$oc['total'] - (float)$oc['monto_pagado']) > 0.009): ?>
              <a class="btn btn-sm text-success" href="?m=pagos&amp;from_orden=<?= (int)$oc['id'] ?>" title="Registrar pago"><i class="bi bi-cash-coin"></i></a>
            <?php endif; ?>
            <?php if ($canWriteCompras && $oc['estado'] === 'Borrador'): ?>
              <button class="btn btn-sm" onclick="openOcForm(<?= (int)$oc['id'] ?>)" title="Editar"><i class="bi bi-pencil-square"></i></button>
              <button class="btn btn-sm text-primary" onclick="changeOcEstado(<?= (int)$oc['id'] ?>, 'Pendiente')" title="Confirmar / Pasar a Pendiente"><i class="bi bi-send-check-fill"></i></button>
              <button class="btn btn-sm text-warning" onclick="changeOcEstado(<?= (int)$oc['id'] ?>, 'Cancelada')" title="Cancelar orden"><i class="bi bi-x-circle-fill"></i></button>
              <button class="btn btn-sm text-danger" onclick="delOc(<?= (int)$oc['id'] ?>)" title="Eliminar borrador"><i class="bi bi-trash"></i></button>
            <?php elseif ($canWriteCompras && $oc['estado'] === 'Pendiente'): ?>
              <button class="btn btn-sm" onclick="openOcForm(<?= (int)$oc['id'] ?>)" title="Editar"><i class="bi bi-pencil-square"></i></button>
              <button class="btn btn-sm text-success" onclick="openRecModal(<?= (int)$oc['id'] ?>)" title="Registrar recepción"><i class="bi bi-box-arrow-in-down"></i></button>
              <button class="btn btn-sm text-warning" onclick="changeOcEstado(<?= (int)$oc['id'] ?>, 'Cancelada')" title="Cancelar orden"><i class="bi bi-x-circle-fill"></i></button>
            <?php elseif ($canWriteCompras && $oc['estado'] === 'Parcialmente recibida'): ?>
              <button class="btn btn-sm text-success" onclick="openRecModal(<?= (int)$oc['id'] ?>)" title="Registrar recepción pendiente"><i class="bi bi-box-arrow-in-down"></i></button>
            <?php elseif ($canWriteCompras && $oc['estado'] === 'Cancelada'): ?>
              <button class="btn btn-sm text-danger" onclick="delOc(<?= (int)$oc['id'] ?>)" title="Eliminar cancelada"><i class="bi bi-trash"></i></button>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; if (!$ordenes): ?>
        <tr><td colspan="9" class="text-center text-muted py-4">Sin órdenes de compra registradas</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
    <?= renderPagination($page, $totalPages, $totalRows, $perPage, ['m' => 'ordenes', 'q' => $q, 'estado' => $estFilter]) ?>
  </div>

<!-- Modal Crear / Editar Orden -->
<div class="modal fade" id="ocModal" tabindex="-1"><div class="modal-dialog modal-xl"><form class="modal-content" id="ocForm">
  <div class="modal-header"><h5 class="modal-title" id="ocModalTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <input type="hidden" name="id">
    <div class="row g-3 mb-3">
      <div class="col-md-5">
        <label class="form-label fw-semibold">Solicitud aprobada (opcional)</label>
        <select name="solicitud_id" class="form-select" id="ocSolSelect">
          <option value="">Orden directa (sin solicitud)</option>
          <?php foreach ($solicitudesAprobadas as $sa): ?>
            <option value="<?= (int)$sa['id'] ?>"><?= e($sa['numero']) ?> — <?= e($sa['empleado_txt']) ?> (<?= e($sa['departamento_txt']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label fw-semibold">Fecha</label>
        <input type="date" name="fecha" class="form-control" required>
      </div>
      <div class="col-md-4">
        <label class="form-label fw-semibold">Estado inicial</label>
        <select name="estado" class="form-select">
          <option value="Pendiente">Pendiente</option>
          <option value="Borrador">Borrador</option>
        </select>
      </div>
      <div class="col-md-6">
        <label class="form-label fw-semibold">Proveedor</label>
        <select name="proveedor_id" class="form-select" required>
          <option value="">Seleccione…</option>
          <?php foreach ($proveedoresActivos as $pr): ?>
            <option value="<?= (int)$pr['id'] ?>"><?= e($pr['nombre']) ?> (RNC: <?= e($pr['rnc']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-6">
        <label class="form-label fw-semibold">Observaciones</label>
        <input type="text" name="observaciones" class="form-control" maxlength="255" placeholder="Opcional">
      </div>
    </div>

    <div class="d-flex justify-content-between align-items-center mb-2">
      <span class="fw-semibold">Artículos de la orden</span>
      <button type="button" class="btn btn-sm btn-outline-navy" onclick="addOcItemRow()"><i class="bi bi-plus-lg"></i> Agregar artículo</button>
    </div>
    <div class="table-responsive">
      <table class="table table-sm table-bordered items-table mb-2">
        <thead class="table-light"><tr>
          <th>Artículo</th><th style="width:110px;">Cantidad</th><th style="width:150px;">Costo unitario</th><th style="width:150px;" class="text-end">Subtotal</th><th style="width:48px;"></th>
        </tr></thead>
        <tbody id="ocItemsBody"></tbody>
      </table>
    </div>

    <div class="totals-box d-flex justify-content-end gap-4 mb-2">
      <div><span class="text-muted">Subtotal:</span> <strong id="ocSubtotalTxt">RD$ 0.00</strong></div>
      <div><span class="text-muted">Total:</span> <strong class="fs-6" id="ocTotalTxt">RD$ 0.00</strong></div>
    </div>
    <div class="text-danger small" id="ocErr"></div>
  </div>
  <div class="modal-footer">
    <button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn btn-navy">Guardar orden</button>
  </div>
</form></div></div>

<!-- Modal Recepción de mercancía -->
<div class="modal fade" id="recModal" tabindex="-1"><div class="modal-dialog modal-lg"><form class="modal-content" id="recForm">
  <div class="modal-header"><h5 class="modal-title" id="recModalTitle">Registrar recepción</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <input type="hidden" name="orden_id">
    <input type="hidden" name="idempotency_key">
    <div class="d-flex justify-content-between align-items-center mb-2">
      <div class="small text-muted" id="recOrderInfo"></div>
      <button type="button" class="btn btn-sm btn-outline-navy" onclick="fillAllPendingRec()">Completar todo lo pendiente</button>
    </div>
    <div class="table-responsive">
      <table class="table table-sm table-bordered items-table mb-3">
        <thead class="table-light"><tr>
          <th>Artículo</th><th class="text-end" style="width:90px;">Ordenado</th><th class="text-end" style="width:90px;">Recibido</th><th class="text-end" style="width:90px;">Pendiente</th><th style="width:130px;">Recibir ahora</th>
        </tr></thead>
        <tbody id="recItemsBody"></tbody>
      </table>
    </div>
    <div class="mb-2">
      <label class="form-label fw-semibold">Observaciones de recepción</label>
      <input type="text" name="observaciones" class="form-control" maxlength="255" placeholder="Ej. Entrega parcial factura #123 (opcional)">
    </div>
    <div class="text-danger small" id="recErr"></div>
  </div>
  <div class="modal-footer">
    <button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn btn-navy" id="recSubmitBtn">Confirmar recepción</button>
  </div>
</form></div></div>

<!-- Modal Detalle Orden + Historial de Recepciones -->
<div class="modal fade" id="ocDetailModal" tabindex="-1"><div class="modal-dialog modal-xl"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="ocDetailTitle">Detalle de orden</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body" id="ocDetailBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cerrar</button></div>
</div></div></div>

<script>
const ARTICULOS_CATALOGO = <?= json_encode($articulosActivos, JSON_UNESCAPED_UNICODE) ?>;
const FROM_SOLICITUD_ID = <?= json_encode($fromSolId) ?>;
</script>

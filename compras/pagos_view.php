<?php
if (!isset($AUTH_USER) || strcasecmp((string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''), (string)realpath(__FILE__)) === 0) {
    http_response_code(403);
    exit('Acceso directo no permitido.');
}

$canWritePagos  = can('pagos.write', $AUTH_USER);
$canAnularPagos = can('pagos.anular', $AUTH_USER);

$desde  = validDateOrEmpty($_GET['desde'] ?? '');
$hasta  = validDateOrEmpty($_GET['hasta'] ?? '');
$provId = max(0, (int)($_GET['proveedor_id'] ?? 0));
$metodo = trim((string)($_GET['metodo'] ?? ''));
$estado = trim((string)($_GET['estado'] ?? ''));
$q      = trim((string)($_GET['q'] ?? ''));

$dateRangeError = ($desde !== '' && $hasta !== '' && $desde > $hasta);
$metodosList = ['Transferencia bancaria', 'Cheque', 'Efectivo', 'Tarjeta corporativa', 'Otro'];
if (!in_array($metodo, $metodosList, true)) $metodo = '';
if (!in_array($estado, ['Registrado', 'Anulado'], true)) $estado = '';

$where = [];
$params = [];
if ($desde !== '') { $where[] = 'pp.fecha_pago >= ?'; $params[] = $desde; }
if ($hasta !== '') { $where[] = 'pp.fecha_pago <= ?'; $params[] = $hasta; }
if ($provId > 0) { $where[] = 'oc.proveedor_id = ?'; $params[] = $provId; }
if ($metodo !== '') { $where[] = 'pp.metodo_pago = ?'; $params[] = $metodo; }
if ($estado !== '') { $where[] = 'pp.estado = ?'; $params[] = $estado; }
if ($q !== '') {
    $where[] = "CONCAT_WS(' ', pp.numero, pp.fecha_pago, oc.numero, p.nombre, p.rnc, pp.metodo_pago, COALESCE(pp.numero_factura,''), COALESCE(pp.banco,''), COALESCE(pp.referencia_pago,''), COALESCE(pp.observaciones,'')) LIKE ?";
    $params[] = "%$q%";
}

$page = getPage();
$perPage = getPerPage();
$fromSql = "
    FROM pagos_proveedores pp
    JOIN ordenes_compra oc ON oc.id = pp.orden_id
    JOIN proveedores p ON p.id = oc.proveedor_id
    LEFT JOIN usuarios ur ON ur.id = pp.registrado_por
" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

$cntSt = $db->prepare("SELECT COUNT(*) $fromSql");
$cntSt->execute($params);
$totalRows = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

$sql = "
    SELECT pp.*,
           oc.numero AS orden_numero, oc.total AS orden_total,
           p.nombre AS proveedor_txt, p.rnc AS proveedor_rnc,
           COALESCE(ur.nombre, ur.username, 'Sistema') AS registrado_por_txt,
           COALESCE((SELECT SUM(p2.monto) FROM pagos_proveedores p2 WHERE p2.orden_id = oc.id AND p2.estado = 'Registrado'), 0) AS orden_pagado
    $fromSql ORDER BY pp.id DESC LIMIT $perPage OFFSET $offset";
$st = $db->prepare($sql);
$st->execute($params);
$pagos = $st->fetchAll();

// Órdenes en estado Recibida con saldo pendiente (Cuentas por pagar)
$cxpList = $db->query("
    SELECT oc.id, oc.numero, oc.fecha, oc.total,
           p.nombre AS proveedor_txt, p.rnc AS proveedor_rnc,
           COALESCE(SUM(CASE WHEN pp.estado = 'Registrado' THEN pp.monto ELSE 0 END), 0) AS pagado,
           ROUND(GREATEST(0, oc.total - COALESCE(SUM(CASE WHEN pp.estado = 'Registrado' THEN pp.monto ELSE 0 END), 0)), 2) AS saldo_pendiente
    FROM ordenes_compra oc
    JOIN proveedores p ON p.id = oc.proveedor_id
    LEFT JOIN pagos_proveedores pp ON pp.orden_id = oc.id
    WHERE oc.estado = 'Recibida'
    GROUP BY oc.id, oc.numero, oc.fecha, oc.total, p.nombre, p.rnc
    HAVING saldo_pendiente > 0.009
    ORDER BY oc.fecha ASC, oc.id ASC
")->fetchAll();

$totalCxpMonto = 0.0;
foreach ($cxpList as &$cx) {
    $cx['estado_pago'] = computePaymentStatus((float)$cx['total'], (float)$cx['pagado']);
    $totalCxpMonto = round($totalCxpMonto + (float)$cx['saldo_pendiente'], 2);
}
unset($cx);

$kpiPag = $db->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(monto), 0) AS monto FROM pagos_proveedores WHERE estado = 'Registrado'")->fetch() ?: ['cnt' => 0, 'monto' => 0];
$proveedoresList = $db->query("SELECT id, nombre FROM proveedores ORDER BY nombre")->fetchAll();
$fromOrdenId = (int)($_GET['from_orden'] ?? 0);

$csvPagosUrl = 'export_csv.php?' . http_build_query(array_filter([
    'tipo' => 'consultas_pagos',
    'desde' => $desde,
    'hasta' => $hasta,
    'proveedor_id' => $provId ?: '',
    'estado' => $estado,
    'q' => $q,
], fn($v) => $v !== '' && $v !== null));

$pagoEstadoPill = [
    'Registrado' => 'pill-ok',
    'Anulado'    => 'pill-off',
];
$ordenPagoPill = [
    'Pendiente de pago'    => 'pill-warn',
    'Parcialmente pagada'  => 'pill-info',
    'Pagada'               => 'pill-ok',
];
?>
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1>Pagos a proveedores</h1>
    <div class="no-print d-flex flex-wrap gap-2">
      <button type="button" class="btn btn-outline-navy" onclick="openHelpModal()"><i class="bi bi-question-circle-fill"></i> Ayuda</button>
      <button type="button" class="btn btn-outline-navy" onclick="openSettingsModal()"><i class="bi bi-gear-fill"></i> Ajustes</button>
    </div>
  </div>

  <div class="row g-3 mb-3">
    <div class="col-md-4">
      <div class="kpi-card">
        <div class="kpi-label">Cuentas por pagar (Órdenes recibidas)</div>
        <div class="kpi-val">RD$ <?= number_format($totalCxpMonto, 2) ?></div>
        <div class="kpi-sub"><?= count($cxpList) ?> orden(es) recibida(s) con saldo pendiente</div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="kpi-card">
        <div class="kpi-label">Total pagado registrado</div>
        <div class="kpi-val">RD$ <?= number_format((float)$kpiPag['monto'], 2) ?></div>
        <div class="kpi-sub"><?= (int)$kpiPag['cnt'] ?> pago(s) vigente(s) acumulado(s)</div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="kpi-card d-flex flex-column justify-content-between">
        <div>
          <div class="kpi-label">Acciones rápidas</div>
          <div class="kpi-sub mt-1">Solo órdenes en estado <strong>Recibida</strong> admiten pagos.</div>
        </div>
        <div class="mt-2 d-flex flex-wrap gap-2">
          <?php if ($canWritePagos): ?>
            <button type="button" class="btn btn-sm btn-navy" onclick="openPagoForm()"><i class="bi bi-plus-lg"></i> Registrar pago</button>
          <?php endif; ?>
          <a class="btn btn-sm btn-outline-navy" href="export_csv.php?tipo=cuentas_por_pagar"><i class="bi bi-filetype-csv"></i> Cuentas por pagar CSV</a>
        </div>
      </div>
    </div>
  </div>

  <div class="panel mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
      <h6 class="fw-bold mb-0"><i class="bi bi-receipt-cutoff me-1"></i> Órdenes recibidas pendientes de pago</h6>
      <span class="small text-muted">Se permiten abonos parciales hasta completar el saldo</span>
    </div>
    <div class="table-responsive">
      <table class="table table-sm table-hover align-middle mb-0">
        <thead><tr>
          <th>Orden</th><th>Fecha</th><th>Proveedor</th><th class="text-end">Total orden</th><th class="text-end">Pagado</th><th class="text-end">Saldo pendiente</th><th>Estado de pago</th><?php if ($canWritePagos): ?><th class="text-end">Acción</th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($cxpList as $cx): ?>
          <tr>
            <td><?= e($cx['numero']) ?></td>
            <td><?= e($cx['fecha']) ?></td>
            <td><?= e($cx['proveedor_txt']) ?> (RNC: <?= e($cx['proveedor_rnc']) ?>)</td>
            <td class="text-end">RD$ <?= number_format((float)$cx['total'], 2) ?></td>
            <td class="text-end">RD$ <?= number_format((float)$cx['pagado'], 2) ?></td>
            <td class="text-end fw-bold">RD$ <?= number_format((float)$cx['saldo_pendiente'], 2) ?></td>
            <td><span class="pill <?= $ordenPagoPill[$cx['estado_pago']] ?? '' ?>"><?= e($cx['estado_pago']) ?></span></td>
            <?php if ($canWritePagos): ?>
              <td class="text-end">
                <button type="button" class="btn btn-sm btn-outline-navy" onclick="openPagoForm(<?= (int)$cx['id'] ?>)"><i class="bi bi-cash"></i> Pagar</button>
              </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; if (!$cxpList): ?>
          <tr><td colspan="<?= $canWritePagos ? 8 : 7 ?>" class="text-center text-muted py-3">No hay órdenes recibidas con saldo pendiente de pago</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="panel mb-3">
    <form class="row g-2 align-items-end" method="get">
      <input type="hidden" name="m" value="pagos">
      <div class="col-md-2">
        <label class="form-label fw-semibold small mb-1">Desde</label>
        <input type="date" name="desde" class="form-control form-control-sm" value="<?= e($desde) ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small mb-1">Hasta</label>
        <input type="date" name="hasta" class="form-control form-control-sm" value="<?= e($hasta) ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small mb-1">Proveedor</label>
        <select name="proveedor_id" class="form-select form-select-sm">
          <option value="">Todos</option>
          <?php foreach ($proveedoresList as $pr): ?>
            <option value="<?= (int)$pr['id'] ?>" <?= $provId === (int)$pr['id'] ? 'selected' : '' ?>><?= e($pr['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small mb-1">Método</label>
        <select name="metodo" class="form-select form-select-sm">
          <option value="">Todos</option>
          <?php foreach ($metodosList as $mt): ?>
            <option value="<?= e($mt) ?>" <?= $metodo === $mt ? 'selected' : '' ?>><?= e($mt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small mb-1">Estado</label>
        <select name="estado" class="form-select form-select-sm">
          <option value="">Todos</option>
          <option value="Registrado" <?= $estado === 'Registrado' ? 'selected' : '' ?>>Registrado</option>
          <option value="Anulado" <?= $estado === 'Anulado' ? 'selected' : '' ?>>Anulado</option>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small mb-1">Búsqueda</label>
        <input type="text" name="q" class="form-control form-control-sm" placeholder="Pago, orden, factura, ref." value="<?= e($q) ?>">
      </div>
      <div class="col-12 d-flex flex-wrap gap-2 pt-1">
        <button class="btn btn-outline-navy"><i class="bi bi-search"></i> Filtrar</button>
        <a class="btn btn-outline-navy" href="?m=pagos">Restablecer</a>
        <a class="btn btn-outline-navy" href="<?= e($csvPagosUrl) ?>"><i class="bi bi-filetype-csv"></i> Exportar historial CSV</a>
        <?php if ($canWritePagos): ?>
          <button type="button" class="btn btn-navy ms-auto" onclick="openPagoForm()">Registrar pago</button>
        <?php endif; ?>
      </div>
    </form>
  </div>

  <?php if ($dateRangeError): ?>
    <div class="alert alert-warning small py-2 mb-3" role="alert">
      <i class="bi bi-exclamation-triangle-fill me-1"></i>
      El rango de fechas no es válido: la fecha <strong>Desde</strong> no puede ser posterior a la fecha <strong>Hasta</strong>.
    </div>
  <?php endif; ?>

  <div class="panel table-responsive">
    <h6 class="fw-bold mb-2">Historial de pagos registrados</h6>
    <table class="table table-hover align-middle">
      <thead><tr>
        <th>Pago #</th><th>Fecha</th><th>Orden</th><th>Proveedor</th><th>Método / Ref.</th><th>Factura</th><th class="text-end">Monto</th><th>Estado pago</th><th>Estado orden</th><th class="text-end">Acciones</th>
      </tr></thead>
      <tbody>
      <?php foreach ($pagos as $pg):
        $ordPayState = computePaymentStatus((float)$pg['orden_total'], (float)$pg['orden_pagado']);
      ?>
        <tr>
          <td><?= e($pg['numero']) ?></td>
          <td><?= e($pg['fecha_pago']) ?></td>
          <td><?= e($pg['orden_numero']) ?></td>
          <td><?= e($pg['proveedor_txt']) ?></td>
          <td>
            <?= e($pg['metodo_pago']) ?>
            <?php if ($pg['referencia_pago']): ?>
              <div class="small text-muted">Ref: <?= e($pg['referencia_pago']) ?></div>
            <?php endif; ?>
          </td>
          <td><?= e($pg['numero_factura'] ?: '—') ?></td>
          <td class="text-end">RD$ <?= number_format((float)$pg['monto'], 2) ?></td>
          <td><span class="pill <?= $pagoEstadoPill[$pg['estado']] ?? '' ?>"><?= e($pg['estado']) ?></span></td>
          <td><span class="pill <?= $ordenPagoPill[$ordPayState] ?? '' ?>"><?= e($ordPayState) ?></span></td>
          <td class="text-end text-nowrap">
            <button type="button" class="btn btn-sm" onclick="viewPago(<?= (int)$pg['id'] ?>)" title="Ver detalle"><i class="bi bi-eye"></i></button>
            <?php if ($canAnularPagos && $pg['estado'] === 'Registrado'): ?>
              <button type="button" class="btn btn-sm text-danger" onclick="openAnularPago(<?= (int)$pg['id'] ?>, <?= e(json_encode($pg['numero'])) ?>)" title="Anular pago"><i class="bi bi-x-circle-fill"></i></button>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; if (!$pagos): ?>
        <tr><td colspan="10" class="text-center text-muted py-4">Sin pagos registrados</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
    <?= renderPagination($page, $totalPages, $totalRows, $perPage, ['m' => 'pagos', 'desde' => $desde, 'hasta' => $hasta, 'proveedor_id' => $provId ?: '', 'metodo' => $metodo, 'estado' => $estado, 'q' => $q]) ?>
  </div>

<?php if ($canWritePagos): ?>
<div class="modal fade" id="pagoModal" tabindex="-1"><div class="modal-dialog modal-lg"><form class="modal-content" id="pagoForm">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-cash-coin me-2"></i>Registrar pago a proveedor</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <input type="hidden" name="idempotency_key">
    <div class="row g-3 mb-3">
      <div class="col-md-12">
        <label class="form-label fw-semibold" for="pagoOrdenSel">Orden de compra recibida</label>
        <select id="pagoOrdenSel" name="orden_id" class="form-select" required>
          <option value="">Seleccione una orden recibida con saldo pendiente…</option>
          <?php foreach ($cxpList as $cx): ?>
            <option value="<?= (int)$cx['id'] ?>"
                    data-total="<?= number_format((float)$cx['total'], 2, '.', '') ?>"
                    data-pagado="<?= number_format((float)$cx['pagado'], 2, '.', '') ?>"
                    data-saldo="<?= number_format((float)$cx['saldo_pendiente'], 2, '.', '') ?>"
                    data-prov="<?= e($cx['proveedor_txt']) ?>">
              <?= e($cx['numero']) ?> — <?= e($cx['proveedor_txt']) ?> (Saldo: RD$ <?= number_format((float)$cx['saldo_pendiente'], 2) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div class="totals-box d-flex flex-wrap justify-content-between gap-2 mb-3 small" id="pagoOrdenSummary">
      <div><span class="text-muted">Total orden:</span> <strong id="pagoOrdTotal">RD$ 0.00</strong></div>
      <div><span class="text-muted">Ya pagado:</span> <strong id="pagoOrdPagado">RD$ 0.00</strong></div>
      <div><span class="text-muted">Saldo pendiente:</span> <strong class="text-primary" id="pagoOrdSaldo">RD$ 0.00</strong></div>
      <div><span class="text-muted">Saldo restante tras pago:</span> <strong id="pagoOrdRestante">RD$ 0.00</strong></div>
    </div>

    <div class="row g-3">
      <div class="col-md-4">
        <label class="form-label fw-semibold" for="pagoFecha">Fecha de pago</label>
        <input id="pagoFecha" type="date" name="fecha_pago" class="form-control" required>
      </div>
      <div class="col-md-4">
        <label class="form-label fw-semibold" for="pagoMonto">Monto a pagar (RD$)</label>
        <div class="input-group">
          <input id="pagoMonto" type="number" name="monto" class="form-control" min="0.01" step="0.01" required>
          <button type="button" class="btn btn-outline-navy btn-sm" onclick="fillPendingPago()" title="Completar saldo pendiente">Saldo</button>
        </div>
      </div>
      <div class="col-md-4">
        <label class="form-label fw-semibold" for="pagoMetodo">Método de pago</label>
        <select id="pagoMetodo" name="metodo_pago" class="form-select" required>
          <?php foreach ($metodosList as $mt): ?>
            <option value="<?= e($mt) ?>"><?= e($mt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label fw-semibold" for="pagoFactura">Número de factura (opcional)</label>
        <input id="pagoFactura" type="text" name="numero_factura" class="form-control" maxlength="60" placeholder="Ej. B0100001452">
      </div>
      <div class="col-md-4">
        <label class="form-label fw-semibold" for="pagoBanco">Banco (opcional)</label>
        <input id="pagoBanco" type="text" name="banco" class="form-control" maxlength="80" placeholder="Ej. Banreservas">
      </div>
      <div class="col-md-4">
        <label class="form-label fw-semibold" for="pagoRef">Referencia / No. Cheque (opcional)</label>
        <input id="pagoRef" type="text" name="referencia_pago" class="form-control" maxlength="100" placeholder="Ej. TRF-984512">
      </div>
      <div class="col-12">
        <label class="form-label fw-semibold" for="pagoObs">Observaciones (opcional)</label>
        <input id="pagoObs" type="text" name="observaciones" class="form-control" maxlength="255">
      </div>
    </div>
    <div class="text-danger small mt-2" id="pagoErr"></div>
  </div>
  <div class="modal-footer">
    <button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn btn-navy" id="pagoSubmitBtn">Confirmar pago</button>
  </div>
</form></div></div>
<?php endif; ?>

<?php if ($canAnularPagos): ?>
<div class="modal fade" id="pagoAnularModal" tabindex="-1"><div class="modal-dialog"><form class="modal-content" id="pagoAnularForm">
  <div class="modal-header"><h5 class="modal-title text-danger"><i class="bi bi-x-circle-fill me-2"></i>Anular pago <span id="anularPagoNum"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <input type="hidden" name="id">
    <p class="small text-muted mb-2">El registro se conservará en el historial como <strong>Anulado</strong> y el monto volverá a quedar pendiente en la orden correspondiente.</p>
    <div class="mb-2">
      <label class="form-label fw-semibold" for="anularMotivo">Motivo de anulación (obligatorio)</label>
      <textarea id="anularMotivo" name="motivo_anulacion" class="form-control" rows="3" minlength="5" maxlength="255" required placeholder="Indique el motivo de la anulación..."></textarea>
    </div>
    <div class="text-danger small" id="pagoAnularErr"></div>
  </div>
  <div class="modal-footer">
    <button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn btn-danger" id="pagoAnularBtn">Confirmar anulación</button>
  </div>
</form></div></div>
<?php endif; ?>

<div class="modal fade" id="pagoDetailModal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="pagoDetailTitle">Detalle de pago</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body" id="pagoDetailBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cerrar</button></div>
</div></div></div>

<script>
const FROM_ORDEN_ID = <?= json_encode($fromOrdenId) ?>;
</script>

<?php
if (!isset($AUTH_USER) || strcasecmp((string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''), (string)realpath(__FILE__)) === 0) {
    http_response_code(403);
    exit('Acceso directo no permitido.');
}
$desde = validDateOrEmpty($_GET['desde'] ?? '');
$hasta = validDateOrEmpty($_GET['hasta'] ?? '');
$dateRangeError = ($desde !== '' && $hasta !== '' && $desde > $hasta);
$stockMin = getStockMin();

$rep = queryReportes($db, $desde, $hasta, $stockMin);
$kpis = $rep['kpis'];

$baseExport = array_filter([
    'desde' => $desde,
    'hasta' => $hasta,
    'stock_min' => $stockMin,
], fn($v) => $v !== '' && $v !== null);

$csvLink = fn($tipo) => 'export_csv.php?' . http_build_query(array_merge(['tipo' => $tipo], $baseExport));
?>
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1>Reportes</h1>
    <div class="no-print d-flex gap-2">
      <button type="button" class="btn btn-navy" onclick="window.print()"><i class="bi bi-printer-fill"></i> Imprimir / PDF</button>
      <button type="button" class="btn btn-outline-navy" onclick="openHelpModal()"><i class="bi bi-question-circle-fill"></i> Ayuda</button>
      <button type="button" class="btn btn-outline-navy" onclick="openSettingsModal()"><i class="bi bi-gear-fill"></i> Ajustes</button>
    </div>
  </div>

  <div class="panel mb-3 no-print">
    <form class="row g-2 align-items-end" method="get">
      <input type="hidden" name="m" value="reportes">
      <div class="col-md-3">
        <label class="form-label fw-semibold small mb-1">Desde</label>
        <input type="date" name="desde" class="form-control form-control-sm" value="<?= e($desde) ?>">
      </div>
      <div class="col-md-3">
        <label class="form-label fw-semibold small mb-1">Hasta</label>
        <input type="date" name="hasta" class="form-control form-control-sm" value="<?= e($hasta) ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small mb-1">Umbral stock bajo</label>
        <input type="number" name="stock_min" min="0" step="1" class="form-control form-control-sm" value="<?= (int)$stockMin ?>">
      </div>
      <div class="col-md-4 d-flex gap-2">
        <button class="btn btn-navy">Aplicar</button>
        <a class="btn btn-outline-navy" href="?m=reportes">Restablecer</a>
      </div>
    </form>
  </div>

  <?php if ($dateRangeError): ?>
    <div class="alert alert-warning small py-2 mb-3 no-print" role="alert">
      <i class="bi bi-exclamation-triangle-fill me-1"></i>
      El rango de fechas no es válido: la fecha <strong>Desde</strong> no puede ser posterior a la fecha <strong>Hasta</strong>.
    </div>
  <?php endif; ?>

  <div class="row g-3 mb-3">
    <div class="col-md-3">
      <div class="kpi-card">
        <div class="kpi-label">Total en órdenes activas</div>
        <div class="kpi-val">RD$ <?= number_format($kpis['monto_total'], 2) ?></div>
        <div class="kpi-sub"><?= (int)$kpis['ordenes_activas'] ?> orden(es) no canceladas</div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="kpi-card">
        <div class="kpi-label">Solicitudes en período</div>
        <div class="kpi-val"><?= (int)$kpis['sol_total'] ?></div>
        <div class="kpi-sub">Pend: <?= (int)$kpis['sol_pendientes'] ?> | Aprob: <?= (int)$kpis['sol_aprobadas'] ?> | Rech: <?= (int)$kpis['sol_rechazadas'] ?></div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="kpi-card">
        <div class="kpi-label">Órdenes por recibir</div>
        <div class="kpi-val"><?= (int)$kpis['ordenes_pendientes'] ?></div>
        <div class="kpi-sub"><?= (int)$kpis['unidades_pendientes'] ?> unidad(es) pendientes</div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="kpi-card">
        <div class="kpi-label">Artículos con stock bajo</div>
        <div class="kpi-val"><?= (int)$kpis['stock_bajo_count'] ?></div>
        <div class="kpi-sub">Existencia &le; <?= (int)$stockMin ?> unidades</div>
      </div>
    </div>
    <div class="col-md-6">
      <div class="kpi-card">
        <div class="kpi-label">Cuentas por pagar (Órdenes recibidas)</div>
        <div class="kpi-val">RD$ <?= number_format($kpis['cxp_monto'], 2) ?></div>
        <div class="kpi-sub"><?= (int)$kpis['cxp_ordenes'] ?> orden(es) recibida(s) con saldo pendiente</div>
      </div>
    </div>
    <div class="col-md-6">
      <div class="kpi-card">
        <div class="kpi-label">Pagos a proveedores en período</div>
        <div class="kpi-val">RD$ <?= number_format($kpis['pagos_monto'], 2) ?></div>
        <div class="kpi-sub"><?= (int)$kpis['pagos_count'] ?> pago(s) registrado(s)</div>
      </div>
    </div>
  </div>

  <div class="row g-3">
    <div class="col-lg-6">
      <div class="panel table-responsive h-100">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="fw-bold mb-0">Compras por proveedor</h6>
          <a class="btn btn-sm btn-outline-navy no-print" href="<?= e($csvLink('proveedores')) ?>"><i class="bi bi-filetype-csv"></i> CSV</a>
        </div>
        <table class="table table-sm table-hover align-middle mb-0">
          <thead><tr><th>Proveedor</th><th>RNC</th><th class="text-end">Órdenes</th><th class="text-end">Uds. Rec./Ord.</th><th class="text-end">Total</th></tr></thead>
          <tbody>
          <?php foreach ($rep['proveedores'] as $p): ?>
            <tr>
              <td><?= e($p['nombre']) ?></td>
              <td><?= e($p['rnc']) ?></td>
              <td class="text-end"><?= (int)$p['ordenes'] ?></td>
              <td class="text-end"><?= (int)$p['unidades_recibidas'] ?> / <?= (int)$p['unidades_ordenadas'] ?></td>
              <td class="text-end">RD$ <?= number_format((float)$p['monto_total'], 2) ?></td>
            </tr>
          <?php endforeach; if (!$rep['proveedores']): ?>
            <tr><td colspan="5" class="text-center text-muted py-3">Sin proveedores registrados</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="col-lg-6">
      <div class="panel table-responsive h-100">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="fw-bold mb-0">Solicitudes por departamento</h6>
          <a class="btn btn-sm btn-outline-navy no-print" href="<?= e($csvLink('departamentos')) ?>"><i class="bi bi-filetype-csv"></i> CSV</a>
        </div>
        <table class="table table-sm table-hover align-middle mb-0">
          <thead><tr><th>Departamento</th><th class="text-end">Total</th><th class="text-end">Pend.</th><th class="text-end">Aprob.</th><th class="text-end">Rech.</th><th class="text-end">Uds.</th></tr></thead>
          <tbody>
          <?php foreach ($rep['departamentos'] as $d): ?>
            <tr>
              <td><?= e($d['nombre']) ?></td>
              <td class="text-end"><?= (int)$d['total_solicitudes'] ?></td>
              <td class="text-end"><?= (int)$d['pendientes'] ?></td>
              <td class="text-end"><?= (int)$d['aprobadas'] ?></td>
              <td class="text-end"><?= (int)$d['rechazadas'] ?></td>
              <td class="text-end"><?= (int)$d['unidades_solicitadas'] ?></td>
            </tr>
          <?php endforeach; if (!$rep['departamentos']): ?>
            <tr><td colspan="6" class="text-center text-muted py-3">Sin departamentos registrados</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="col-lg-5">
      <div class="panel table-responsive h-100">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="fw-bold mb-0">Órdenes por estado</h6>
          <a class="btn btn-sm btn-outline-navy no-print" href="<?= e($csvLink('estados')) ?>"><i class="bi bi-filetype-csv"></i> CSV</a>
        </div>
        <table class="table table-sm table-hover align-middle mb-0">
          <thead><tr><th>Estado</th><th class="text-end">Órdenes</th><th class="text-end">Monto total</th></tr></thead>
          <tbody>
          <?php foreach ($rep['estados'] as $es): ?>
            <tr>
              <td><?= e($es['estado']) ?></td>
              <td class="text-end"><?= (int)$es['cantidad'] ?></td>
              <td class="text-end">RD$ <?= number_format((float)$es['monto_total'], 2) ?></td>
            </tr>
          <?php endforeach; if (!$rep['estados']): ?>
            <tr><td colspan="3" class="text-center text-muted py-3">Sin órdenes en el período</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="col-lg-7">
      <div class="panel table-responsive h-100">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="fw-bold mb-0">Artículos con existencia baja (&le; <?= (int)$stockMin ?>)</h6>
          <a class="btn btn-sm btn-outline-navy no-print" href="<?= e($csvLink('stock_bajo')) ?>"><i class="bi bi-filetype-csv"></i> CSV</a>
        </div>
        <table class="table table-sm table-hover align-middle mb-0">
          <thead><tr><th>Código</th><th>Artículo</th><th>Marca</th><th>Unidad</th><th class="text-end">Existencia</th></tr></thead>
          <tbody>
          <?php foreach ($rep['stock_bajo'] as $a): ?>
            <tr>
              <td><?= e($a['codigo']) ?></td>
              <td><?= e($a['nombre']) ?></td>
              <td><?= e($a['marca'] ?: '—') ?></td>
              <td><?= e($a['unidad']) ?></td>
              <td class="text-end"><span class="pill <?= (int)$a['existencia'] === 0 ? 'pill-off' : 'pill-warn' ?>"><?= (int)$a['existencia'] ?></span></td>
            </tr>
          <?php endforeach; if (!$rep['stock_bajo']): ?>
            <tr><td colspan="5" class="text-center text-muted py-3">Ningún artículo por debajo del umbral configurado</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="col-lg-6">
      <div class="panel table-responsive h-100">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="fw-bold mb-0">Cuentas por pagar (Órdenes recibidas)</h6>
          <a class="btn btn-sm btn-outline-navy no-print" href="<?= e($csvLink('cuentas_por_pagar')) ?>"><i class="bi bi-filetype-csv"></i> CSV</a>
        </div>
        <table class="table table-sm table-hover align-middle mb-0">
          <thead><tr><th>Orden</th><th>Fecha</th><th>Proveedor</th><th class="text-end">Total</th><th class="text-end">Pagado</th><th class="text-end">Saldo</th><th>Estado</th></tr></thead>
          <tbody>
          <?php foreach ($rep['cuentas_por_pagar'] as $cx): ?>
            <tr>
              <td><?= e($cx['numero']) ?></td>
              <td><?= e($cx['fecha']) ?></td>
              <td><?= e($cx['proveedor_txt']) ?></td>
              <td class="text-end">RD$ <?= number_format((float)$cx['total'], 2) ?></td>
              <td class="text-end">RD$ <?= number_format((float)$cx['pagado'], 2) ?></td>
              <td class="text-end">RD$ <?= number_format((float)$cx['saldo_pendiente'], 2) ?></td>
              <td><span class="pill <?= $cx['estado_pago'] === 'Parcialmente pagada' ? 'pill-info' : 'pill-warn' ?>"><?= e($cx['estado_pago']) ?></span></td>
            </tr>
          <?php endforeach; if (!$rep['cuentas_por_pagar']): ?>
            <tr><td colspan="7" class="text-center text-muted py-3">Sin saldos pendientes en órdenes recibidas</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="col-lg-6">
      <div class="panel table-responsive h-100">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="fw-bold mb-0">Pagos y saldos por proveedor</h6>
          <a class="btn btn-sm btn-outline-navy no-print" href="<?= e($csvLink('pagos_proveedores')) ?>"><i class="bi bi-filetype-csv"></i> CSV</a>
        </div>
        <table class="table table-sm table-hover align-middle mb-0">
          <thead><tr><th>Proveedor</th><th>RNC</th><th class="text-end">Pagos</th><th class="text-end">Pagado</th><th class="text-end">Por pagar</th></tr></thead>
          <tbody>
          <?php foreach ($rep['pagos_proveedores'] as $pp): ?>
            <tr>
              <td><?= e($pp['nombre']) ?></td>
              <td><?= e($pp['rnc']) ?></td>
              <td class="text-end"><?= (int)$pp['pagos_registrados'] ?></td>
              <td class="text-end">RD$ <?= number_format((float)$pp['monto_pagado'], 2) ?></td>
              <td class="text-end">RD$ <?= number_format((float)$pp['saldo_por_pagar'], 2) ?></td>
            </tr>
          <?php endforeach; if (!$rep['pagos_proveedores']): ?>
            <tr><td colspan="5" class="text-center text-muted py-3">Sin movimientos de pagos registrados</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

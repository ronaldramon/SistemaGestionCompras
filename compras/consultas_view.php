<?php
if (!isset($AUTH_USER) || strcasecmp((string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''), (string)realpath(__FILE__)) === 0) {
    http_response_code(403);
    exit('Acceso directo no permitido.');
}
$tipo = $_GET['tipo'] ?? 'solicitudes';
if (!in_array($tipo, ['solicitudes', 'ordenes', 'recepciones', 'inventario', 'pagos'], true)) {
    $tipo = 'solicitudes';
}
$desde = validDateOrEmpty($_GET['desde'] ?? '');
$hasta = validDateOrEmpty($_GET['hasta'] ?? '');
$dateRangeError = ($desde !== '' && $hasta !== '' && $desde > $hasta);
$depId = max(0, (int)($_GET['departamento_id'] ?? 0));
$empId = max(0, (int)($_GET['empleado_id'] ?? 0));
$provId = max(0, (int)($_GET['proveedor_id'] ?? 0));
$artId = max(0, (int)($_GET['articulo_id'] ?? 0));
$estado = trim((string)($_GET['estado'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));

$page = getPage();
$perPage = getPerPage();
$stockMin = getStockMin();

$filters = [
    'tipo' => $tipo,
    'desde' => $desde,
    'hasta' => $hasta,
    'departamento_id' => $depId,
    'empleado_id' => $empId,
    'proveedor_id' => $provId,
    'articulo_id' => $artId,
    'estado' => $estado,
    'q' => $q,
];

$probe = queryConsultas($db, $filters, 1, 0);
$totalRows = $probe['total'];
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;
$result = queryConsultas($db, $filters, $perPage, $offset);
$rows = $result['rows'];

$departamentos = $db->query("SELECT id, nombre FROM departamentos ORDER BY nombre")->fetchAll();
$empleados = $db->query("SELECT id, CONCAT(nombre, ' ', apellido) AS nombre FROM empleados ORDER BY nombre, apellido")->fetchAll();
$proveedores = $db->query("SELECT id, nombre FROM proveedores ORDER BY nombre")->fetchAll();
$articulos = $db->query("SELECT id, codigo, nombre FROM articulos ORDER BY nombre")->fetchAll();

$estadosPorTipo = [
    'solicitudes' => ['Pendiente', 'Aprobada', 'Rechazada'],
    'ordenes' => ['Borrador', 'Pendiente', 'Parcialmente recibida', 'Recibida', 'Cancelada'],
    'recepciones' => ['Parcialmente recibida', 'Recibida'],
    'inventario' => ['Activo', 'Inactivo'],
    'pagos' => ['Registrado', 'Anulado'],
];

$pillMap = [
    'Pendiente' => 'pill-warn',
    'Aprobada' => 'pill-ok',
    'Rechazada' => 'pill-off',
    'Borrador' => 'pill-muted',
    'Parcialmente recibida' => 'pill-info',
    'Recibida' => 'pill-ok',
    'Cancelada' => 'pill-off',
    'Registrado' => 'pill-ok',
    'Anulado' => 'pill-off',
];

$csvUrl = 'export_csv.php?' . http_build_query(array_filter([
    'tipo' => 'consultas_' . $tipo,
    'desde' => $desde,
    'hasta' => $hasta,
    'departamento_id' => $depId ?: '',
    'empleado_id' => $empId ?: '',
    'proveedor_id' => $provId ?: '',
    'articulo_id' => $artId ?: '',
    'estado' => $estado,
    'q' => $q,
], fn($v) => $v !== '' && $v !== null));
?>
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h1>Consultas avanzadas</h1>
    <div class="no-print">
      <button type="button" class="btn btn-outline-navy" onclick="openHelpModal()"><i class="bi bi-question-circle-fill"></i> Ayuda</button>
      <button type="button" class="btn btn-outline-navy" onclick="openSettingsModal()"><i class="bi bi-gear-fill"></i> Ajustes</button>
    </div>
  </div>

  <div class="panel mb-3 no-print">
    <form class="row g-2 align-items-end" method="get">
      <input type="hidden" name="m" value="consultas">
      <div class="col-md-3">
        <label class="form-label fw-semibold small mb-1">Tipo de consulta</label>
        <select name="tipo" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="solicitudes" <?= $tipo === 'solicitudes' ? 'selected' : '' ?>>Solicitudes de artículos</option>
          <option value="ordenes" <?= $tipo === 'ordenes' ? 'selected' : '' ?>>Órdenes de compra</option>
          <option value="recepciones" <?= $tipo === 'recepciones' ? 'selected' : '' ?>>Recepciones de mercancía</option>
          <option value="inventario" <?= $tipo === 'inventario' ? 'selected' : '' ?>>Inventario de artículos</option>
          <option value="pagos" <?= $tipo === 'pagos' ? 'selected' : '' ?>>Pagos a proveedores</option>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small mb-1">Desde</label>
        <input type="date" name="desde" class="form-control form-control-sm" value="<?= e($desde) ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small mb-1">Hasta</label>
        <input type="date" name="hasta" class="form-control form-control-sm" value="<?= e($hasta) ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small mb-1">Estado</label>
        <select name="estado" class="form-select form-select-sm">
          <option value="">Todos</option>
          <?php foreach ($estadosPorTipo[$tipo] as $op): ?>
            <option value="<?= e($op) ?>" <?= $estado === $op ? 'selected' : '' ?>><?= e($op) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label fw-semibold small mb-1">Búsqueda libre</label>
        <input type="text" name="q" class="form-control form-control-sm" placeholder="Número, nombre, código o nota" value="<?= e($q) ?>">
      </div>

      <div class="col-md-3">
        <label class="form-label fw-semibold small mb-1">Departamento</label>
        <select name="departamento_id" class="form-select form-select-sm" <?= ($tipo === 'inventario' || $tipo === 'pagos') ? 'disabled' : '' ?>>
          <option value="">Todos</option>
          <?php foreach ($departamentos as $d): ?>
            <option value="<?= (int)$d['id'] ?>" <?= $depId === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label fw-semibold small mb-1">Empleado</label>
        <select name="empleado_id" class="form-select form-select-sm" <?= ($tipo === 'inventario' || $tipo === 'pagos') ? 'disabled' : '' ?>>
          <option value="">Todos</option>
          <?php foreach ($empleados as $emp): ?>
            <option value="<?= (int)$emp['id'] ?>" <?= $empId === (int)$emp['id'] ? 'selected' : '' ?>><?= e($emp['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label fw-semibold small mb-1">Proveedor</label>
        <select name="proveedor_id" class="form-select form-select-sm" <?= ($tipo === 'solicitudes' || $tipo === 'inventario') ? 'disabled' : '' ?>>
          <option value="">Todos</option>
          <?php foreach ($proveedores as $pr): ?>
            <option value="<?= (int)$pr['id'] ?>" <?= $provId === (int)$pr['id'] ? 'selected' : '' ?>><?= e($pr['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label fw-semibold small mb-1">Artículo</label>
        <select name="articulo_id" class="form-select form-select-sm" <?= $tipo === 'pagos' ? 'disabled' : '' ?>>
          <option value="">Todos</option>
          <?php foreach ($articulos as $ar): ?>
            <option value="<?= (int)$ar['id'] ?>" <?= $artId === (int)$ar['id'] ? 'selected' : '' ?>><?= e($ar['codigo'] . ' - ' . $ar['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-12 d-flex flex-wrap gap-2 pt-1">
        <button class="btn btn-navy"><i class="bi bi-search"></i> Consultar</button>
        <a class="btn btn-outline-navy" href="?m=consultas&amp;tipo=<?= e($tipo) ?>">Restablecer</a>
        <a class="btn btn-outline-navy ms-auto" href="<?= e($csvUrl) ?>"><i class="bi bi-filetype-csv"></i> Exportar CSV</a>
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
    <?php if ($tipo === 'solicitudes'): ?>
      <table class="table table-hover align-middle">
        <thead><tr>
          <th>ID</th><th>Número</th><th>Fecha</th><th>Empleado</th><th>Departamento</th><th>Artículos</th><th>Estado</th><th class="text-end">Detalle</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><?= (int)$r['id'] ?></td>
            <td><?= e($r['numero']) ?></td>
            <td><?= e($r['fecha']) ?></td>
            <td><?= e($r['empleado_txt']) ?></td>
            <td><?= e($r['departamento_txt']) ?></td>
            <td><?= (int)$r['total_items'] ?> art. / <?= (int)$r['total_unidades'] ?> uds.</td>
            <td><span class="pill <?= $pillMap[$r['estado']] ?? '' ?>"><?= e($r['estado']) ?></span></td>
            <td class="text-end"><button type="button" class="btn btn-sm" onclick="viewSol(<?= (int)$r['id'] ?>)" title="Ver detalle"><i class="bi bi-eye"></i></button></td>
          </tr>
        <?php endforeach; if (!$rows): ?>
          <tr><td colspan="8" class="text-center text-muted py-4">Sin resultados para los filtros seleccionados</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    <?php elseif ($tipo === 'ordenes'): ?>
      <table class="table table-hover align-middle">
        <thead><tr>
          <th>ID</th><th>Número</th><th>Fecha</th><th>Proveedor</th><th>Origen</th><th>Recepción</th><th class="text-end">Total</th><th>Estado</th><th class="text-end">Detalle</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><?= (int)$r['id'] ?></td>
            <td><?= e($r['numero']) ?></td>
            <td><?= e($r['fecha']) ?></td>
            <td><?= e($r['proveedor_txt']) ?></td>
            <td><?= e($r['origen_txt']) ?></td>
            <td><?= (int)$r['unidades_recibidas'] ?> / <?= (int)$r['total_unidades'] ?> uds.</td>
            <td class="text-end">RD$ <?= number_format((float)$r['total'], 2) ?></td>
            <td><span class="pill <?= $pillMap[$r['estado']] ?? '' ?>"><?= e($r['estado']) ?></span></td>
            <td class="text-end"><button type="button" class="btn btn-sm" onclick="viewOc(<?= (int)$r['id'] ?>)" title="Ver detalle"><i class="bi bi-eye"></i></button></td>
          </tr>
        <?php endforeach; if (!$rows): ?>
          <tr><td colspan="9" class="text-center text-muted py-4">Sin resultados para los filtros seleccionados</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    <?php elseif ($tipo === 'recepciones'): ?>
      <table class="table table-hover align-middle">
        <thead><tr>
          <th>Recep. #</th><th>Fecha / Hora</th><th>Orden</th><th>Proveedor</th><th>Artículo</th><th class="text-end">Recibido</th><th>Observaciones</th><th class="text-end">Orden</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><?= (int)$r['recepcion_id'] ?></td>
            <td><?= e($r['fecha']) ?></td>
            <td><?= e($r['orden_numero']) ?></td>
            <td><?= e($r['proveedor_txt']) ?></td>
            <td><?= e($r['articulo_codigo'] . ' - ' . $r['articulo_nombre']) ?></td>
            <td class="text-end">+<?= (int)$r['cantidad_recibida'] ?> <?= e($r['unidad']) ?></td>
            <td><?= e($r['observaciones'] ?: '—') ?></td>
            <td class="text-end"><button type="button" class="btn btn-sm" onclick="viewOc(<?= (int)$r['orden_id'] ?>)" title="Ver orden y recepciones"><i class="bi bi-eye"></i></button></td>
          </tr>
        <?php endforeach; if (!$rows): ?>
          <tr><td colspan="8" class="text-center text-muted py-4">Sin recepciones registradas para los filtros seleccionados</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    <?php elseif ($tipo === 'pagos'): ?>
      <table class="table table-hover align-middle">
        <thead><tr>
          <th>Pago #</th><th>Fecha</th><th>Orden</th><th>Proveedor</th><th>Método / Ref.</th><th>Factura</th><th class="text-end">Monto</th><th>Estado</th><th class="text-end">Detalle</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><?= e($r['numero']) ?></td>
            <td><?= e($r['fecha_pago']) ?></td>
            <td><?= e($r['orden_numero']) ?></td>
            <td><?= e($r['proveedor_txt']) ?></td>
            <td><?= e($r['metodo_pago']) ?><?= $r['referencia_pago'] ? ' (' . e($r['referencia_pago']) . ')' : '' ?></td>
            <td><?= e($r['numero_factura'] ?: '—') ?></td>
            <td class="text-end">RD$ <?= number_format((float)$r['monto'], 2) ?></td>
            <td><span class="pill <?= $pillMap[$r['estado']] ?? '' ?>"><?= e($r['estado']) ?></span></td>
            <td class="text-end"><button type="button" class="btn btn-sm" onclick="viewPago(<?= (int)$r['id'] ?>)" title="Ver detalle del pago"><i class="bi bi-eye"></i></button></td>
          </tr>
        <?php endforeach; if (!$rows): ?>
          <tr><td colspan="9" class="text-center text-muted py-4">Sin pagos registrados para los filtros seleccionados</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    <?php else: ?>
      <table class="table table-hover align-middle">
        <thead><tr>
          <th>Código</th><th>Artículo</th><th>Marca</th><th>Unidad</th><th class="text-end">Existencia</th><th class="text-end">Solicitado (Aprob.)</th><th class="text-end">Ordenado</th><th class="text-end">Recibido</th><th>Estado</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $bajo = ((int)$r['existencia'] <= $stockMin && (int)$r['estado'] === 1); ?>
          <tr>
            <td><?= e($r['codigo']) ?></td>
            <td><?= e($r['nombre']) ?></td>
            <td><?= e($r['marca'] ?: '—') ?></td>
            <td><?= e($r['unidad']) ?></td>
            <td class="text-end">
              <?= (int)$r['existencia'] ?>
              <?php if ($bajo): ?><span class="pill pill-warn ms-1">Stock bajo</span><?php endif; ?>
            </td>
            <td class="text-end"><?= (int)$r['total_solicitado'] ?></td>
            <td class="text-end"><?= (int)$r['total_ordenado'] ?></td>
            <td class="text-end"><?= (int)$r['total_recibido'] ?></td>
            <td><span class="pill <?= $r['estado'] ? '' : 'pill-off' ?>"><?= $r['estado'] ? 'Activo' : 'Inactivo' ?></span></td>
          </tr>
        <?php endforeach; if (!$rows): ?>
          <tr><td colspan="9" class="text-center text-muted py-4">Sin artículos para los filtros seleccionados</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    <?php endif; ?>
    <?= renderPagination($page, $totalPages, $totalRows, $perPage, array_merge(['m' => 'consultas'], $filters)) ?>
  </div>

<div class="modal fade" id="solDetailModal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="solDetailTitle">Detalle de solicitud</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body" id="solDetailBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cerrar</button></div>
</div></div></div>

<div class="modal fade" id="ocDetailModal" tabindex="-1"><div class="modal-dialog modal-xl"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="ocDetailTitle">Detalle de orden</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body" id="ocDetailBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cerrar</button></div>
</div></div></div>

<div class="modal fade" id="pagoDetailModal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="pagoDetailTitle">Detalle de pago</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body" id="pagoDetailBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-navy" data-bs-dismiss="modal">Cerrar</button></div>
</div></div></div>

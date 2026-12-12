<?php
require 'config.php';
header('Content-Type: application/json; charset=utf-8');

$AUTH_USER = requireAuthApi($db);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    requireCsrf(true);
}

$m = $_GET['m'] ?? '';
$a = $_GET['a'] ?? '';

function fail($msg, int $code = 200) {
    if ($code !== 200) http_response_code($code);
    echo json_encode(['ok' => false, 'msg' => $msg]);
    exit;
}

if (in_array($a, ['get', 'aprobadas'], true) && !can('compras.read', $AUTH_USER)) {
    fail('No tiene permisos para consultar operaciones de compra.', 403);
}
if (in_array($a, ['save', 'set_estado', 'delete', 'receive'], true) && !can('compras.write', $AUTH_USER)) {
    fail('No tiene permisos suficientes para modificar solicitudes u órdenes de compra.', 403);
}
if (in_array($a, ['save', 'set_estado', 'delete', 'receive'], true) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    fail('Método no permitido.', 405);
}

function parseDate($val, $label = 'Fecha') {
    $v = trim((string)$val);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) fail("El campo $label debe tener formato AAAA-MM-DD.");
    [$y, $mo, $d] = array_map('intval', explode('-', $v));
    if (!checkdate($mo, $d, $y)) fail("El campo $label no es una fecha válida.");
    return $v;
}

function parseItemsJson($raw) {
    if (is_array($raw)) return $raw;
    $decoded = json_decode((string)$raw, true);
    if (!is_array($decoded)) fail('Debe especificar una lista válida de artículos.');
    return $decoded;
}

function checkEntityExists(PDO $db, $table, $id, $label, $allowInactiveId = null) {
    if ($id <= 0) fail("Seleccione un valor válido en $label.");
    $st = $db->prepare("SELECT estado FROM $table WHERE id=?");
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) fail("El registro seleccionado en $label no existe.");
    if ((int)$row['estado'] !== 1 && $allowInactiveId !== $id) {
        fail("El registro seleccionado en $label está inactivo.");
    }
}

try {
    if ($m === 'solicitudes') {
        if ($a === 'get') {
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) fail('ID de solicitud inválido.');
            $st = $db->prepare("
                SELECT s.*,
                       CONCAT(e.nombre, ' ', e.apellido) AS empleado_txt,
                       e.cedula AS empleado_cedula,
                       d.nombre AS departamento_txt
                FROM solicitudes s
                JOIN empleados e ON e.id = s.empleado_id
                JOIN departamentos d ON d.id = s.departamento_id
                WHERE s.id = ?
            ");
            $st->execute([$id]);
            $row = $st->fetch();
            if (!$row) fail('Solicitud no encontrada.');

            $stDet = $db->prepare("
                SELECT sd.id, sd.articulo_id, sd.cantidad,
                       a.codigo, a.nombre, a.unidad, a.existencia, a.estado AS articulo_estado
                FROM solicitud_detalles sd
                JOIN articulos a ON a.id = sd.articulo_id
                WHERE sd.solicitud_id = ?
                ORDER BY sd.id ASC
            ");
            $stDet->execute([$id]);
            $row['items'] = $stDet->fetchAll();

            echo json_encode(['ok' => true, 'data' => $row]);
            exit;
        }

        if ($a === 'aprobadas') {
            $rows = $db->query("
                SELECT s.id, s.numero, s.fecha,
                       CONCAT(e.nombre, ' ', e.apellido) AS empleado_txt,
                       d.nombre AS departamento_txt,
                       (SELECT COUNT(*) FROM ordenes_compra oc WHERE oc.solicitud_id = s.id AND oc.estado <> 'Cancelada') AS ordenes_activas
                FROM solicitudes s
                JOIN empleados e ON e.id = s.empleado_id
                JOIN departamentos d ON d.id = s.departamento_id
                WHERE s.estado = 'Aprobada'
                ORDER BY s.id DESC
            ")->fetchAll();
            echo json_encode(['ok' => true, 'data' => $rows]);
            exit;
        }

        if ($a === 'save') {
            $id = (int)($_POST['id'] ?? 0);
            $fecha = parseDate($_POST['fecha'] ?? '', 'Fecha');
            $empId = (int)($_POST['empleado_id'] ?? 0);
            $depId = (int)($_POST['departamento_id'] ?? 0);
            $obs = trim((string)($_POST['observaciones'] ?? ''));
            if (mb_strlen($obs) > 255) fail('Las observaciones no pueden exceder 255 caracteres.');
            $obs = ($obs === '' ? null : $obs);

            $rawItems = parseItemsJson($_POST['items'] ?? '');
            if (count($rawItems) === 0) fail('Debe agregar al menos un artículo a la solicitud.');

            $db->beginTransaction();
            $current = null;
            $existingArtIds = [];
            if ($id > 0) {
                $stCur = $db->prepare('SELECT * FROM solicitudes WHERE id=? FOR UPDATE');
                $stCur->execute([$id]);
                $current = $stCur->fetch();
                if (!$current) { $db->rollBack(); fail('La solicitud que intenta editar no existe.'); }
                if ($current['estado'] !== 'Pendiente') {
                    $db->rollBack();
                    fail("No se puede editar la solicitud porque su estado es {$current['estado']}.");
                }
                $stOldArt = $db->prepare('SELECT articulo_id FROM solicitud_detalles WHERE solicitud_id=?');
                $stOldArt->execute([$id]);
                $existingArtIds = array_map('intval', $stOldArt->fetchAll(PDO::FETCH_COLUMN));
            }

            checkEntityExists($db, 'empleados', $empId, 'Empleado', $current ? (int)$current['empleado_id'] : null);
            checkEntityExists($db, 'departamentos', $depId, 'Departamento', $current ? (int)$current['departamento_id'] : null);

            $items = [];
            $seen = [];
            foreach ($rawItems as $idx => $it) {
                $artId = (int)($it['articulo_id'] ?? 0);
                $cantRaw = trim((string)($it['cantidad'] ?? ''));
                if ($artId <= 0) { $db->rollBack(); fail('Seleccione un artículo válido en la línea ' . ($idx + 1) . '.'); }
                if (isset($seen[$artId])) { $db->rollBack(); fail('No se puede repetir el mismo artículo en la misma solicitud.'); }
                if (!preg_match('/^[1-9]\d*$/', $cantRaw)) { $db->rollBack(); fail('La cantidad en la línea ' . ($idx + 1) . ' debe ser un entero mayor que 0.'); }
                $allowInactive = in_array($artId, $existingArtIds, true) ? $artId : null;
                checkEntityExists($db, 'articulos', $artId, 'Artículo (línea ' . ($idx + 1) . ')', $allowInactive);
                $seen[$artId] = true;
                $items[] = ['articulo_id' => $artId, 'cantidad' => (int)$cantRaw];
            }

            if ($id > 0) {
                $db->prepare('UPDATE solicitudes SET fecha=?, empleado_id=?, departamento_id=?, observaciones=? WHERE id=?')
                   ->execute([$fecha, $empId, $depId, $obs, $id]);
                $db->prepare('DELETE FROM solicitud_detalles WHERE solicitud_id=?')->execute([$id]);
                $numero = $current['numero'];
            } else {
                $tmpNum = 'TMP-' . bin2hex(random_bytes(8));
                $db->prepare('INSERT INTO solicitudes (numero, fecha, empleado_id, departamento_id, observaciones, estado) VALUES (?, ?, ?, ?, ?, ?)')
                   ->execute([$tmpNum, $fecha, $empId, $depId, $obs, 'Pendiente']);
                $id = (int)$db->lastInsertId();
                $numero = sprintf('SOL-%04d', $id);
                $db->prepare('UPDATE solicitudes SET numero=? WHERE id=?')->execute([$numero, $id]);
            }

            $insDet = $db->prepare('INSERT INTO solicitud_detalles (solicitud_id, articulo_id, cantidad) VALUES (?, ?, ?)');
            foreach ($items as $it) {
                $insDet->execute([$id, $it['articulo_id'], $it['cantidad']]);
            }

            $db->commit();
            echo json_encode(['ok' => true, 'id' => $id, 'numero' => $numero]);
            exit;
        }

        if ($a === 'set_estado') {
            $id = (int)($_POST['id'] ?? 0);
            $nuevo = trim((string)($_POST['estado'] ?? ''));
            if ($id <= 0) fail('ID de solicitud inválido.');
            if (!in_array($nuevo, ['Aprobada', 'Rechazada'], true)) fail('Estado de destino inválido. Solo puede aprobar o rechazar.');

            $db->beginTransaction();
            $st = $db->prepare('SELECT estado FROM solicitudes WHERE id=? FOR UPDATE');
            $st->execute([$id]);
            $cur = $st->fetch();
            if (!$cur) { $db->rollBack(); fail('Solicitud no encontrada.'); }
            if ($cur['estado'] !== 'Pendiente') {
                $db->rollBack();
                fail("La solicitud ya está {$cur['estado']} y no puede cambiar de estado.");
            }
            $db->prepare('UPDATE solicitudes SET estado=? WHERE id=?')->execute([$nuevo, $id]);
            $db->commit();
            echo json_encode(['ok' => true, 'estado' => $nuevo]);
            exit;
        }

        if ($a === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) fail('ID de solicitud inválido.');

            $db->beginTransaction();
            $st = $db->prepare('SELECT estado FROM solicitudes WHERE id=? FOR UPDATE');
            $st->execute([$id]);
            $cur = $st->fetch();
            if (!$cur) { $db->rollBack(); fail('Solicitud no encontrada.'); }
            if ($cur['estado'] !== 'Pendiente') {
                $db->rollBack();
                fail("No se puede eliminar una solicitud en estado {$cur['estado']}.");
            }
            $db->prepare('DELETE FROM solicitudes WHERE id=?')->execute([$id]);
            $db->commit();
            echo json_encode(['ok' => true]);
            exit;
        }

        fail('Acción inválida.');
    }

    if ($m === 'ordenes') {
        if ($a === 'get') {
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) fail('ID de orden inválido.');
            $st = $db->prepare("
                SELECT oc.*,
                       p.nombre AS proveedor_txt,
                       p.rnc AS proveedor_rnc,
                       s.numero AS solicitud_numero
                FROM ordenes_compra oc
                JOIN proveedores p ON p.id = oc.proveedor_id
                LEFT JOIN solicitudes s ON s.id = oc.solicitud_id
                WHERE oc.id = ?
            ");
            $st->execute([$id]);
            $row = $st->fetch();
            if (!$row) fail('Orden de compra no encontrada.');

            $stDet = $db->prepare("
                SELECT od.id, od.articulo_id, od.cantidad, od.cantidad_recibida,
                       (od.cantidad - od.cantidad_recibida) AS pendiente,
                       od.costo_unitario, od.subtotal,
                       a.codigo, a.nombre, a.unidad, a.existencia
                FROM orden_detalles od
                JOIN articulos a ON a.id = od.articulo_id
                WHERE od.orden_id = ?
                ORDER BY od.id ASC
            ");
            $stDet->execute([$id]);
            $row['items'] = $stDet->fetchAll();

            $stRec = $db->prepare("
                SELECT r.id, r.fecha, r.observaciones, r.idempotency_key
                FROM recepciones r
                WHERE r.orden_id = ?
                ORDER BY r.id DESC
            ");
            $stRec->execute([$id]);
            $recs = $stRec->fetchAll();

            $stRecDet = $db->prepare("
                SELECT rd.cantidad_recibida, a.codigo, a.nombre, a.unidad
                FROM recepcion_detalles rd
                JOIN articulos a ON a.id = rd.articulo_id
                WHERE rd.recepcion_id = ?
                ORDER BY rd.id ASC
            ");
            foreach ($recs as &$rec) {
                $stRecDet->execute([$rec['id']]);
                $rec['items'] = $stRecDet->fetchAll();
            }
            unset($rec);
            $row['recepciones'] = $recs;

            echo json_encode(['ok' => true, 'data' => $row]);
            exit;
        }

        if ($a === 'save') {
            $id = (int)($_POST['id'] ?? 0);
            $fecha = parseDate($_POST['fecha'] ?? '', 'Fecha');
            $provId = (int)($_POST['proveedor_id'] ?? 0);
            $solIdRaw = trim((string)($_POST['solicitud_id'] ?? ''));
            $solId = $solIdRaw === '' ? null : (int)$solIdRaw;
            $obs = trim((string)($_POST['observaciones'] ?? ''));
            if (mb_strlen($obs) > 255) fail('Las observaciones no pueden exceder 255 caracteres.');
            $obs = ($obs === '' ? null : $obs);

            $estadoReq = trim((string)($_POST['estado'] ?? 'Pendiente'));
            if (!in_array($estadoReq, ['Borrador', 'Pendiente'], true)) {
                fail('Al crear o editar, el estado de la orden solo puede ser Borrador o Pendiente.');
            }

            $rawItems = parseItemsJson($_POST['items'] ?? '');
            if (count($rawItems) === 0) fail('Debe agregar al menos un artículo a la orden de compra.');

            $db->beginTransaction();
            $current = null;
            $existingArtIds = [];
            if ($id > 0) {
                $stCur = $db->prepare('SELECT * FROM ordenes_compra WHERE id=? FOR UPDATE');
                $stCur->execute([$id]);
                $current = $stCur->fetch();
                if (!$current) { $db->rollBack(); fail('La orden de compra que intenta editar no existe.'); }
                if (!in_array($current['estado'], ['Borrador', 'Pendiente'], true)) {
                    $db->rollBack();
                    fail("No se puede editar la orden porque su estado es {$current['estado']}.");
                }
                $stRecCnt = $db->prepare('SELECT COUNT(*) FROM recepciones WHERE orden_id=?');
                $stRecCnt->execute([$id]);
                if ((int)$stRecCnt->fetchColumn() > 0) {
                    $db->rollBack();
                    fail('No se puede editar una orden que ya tiene recepciones registradas.');
                }
                $stOldArt = $db->prepare('SELECT articulo_id FROM orden_detalles WHERE orden_id=?');
                $stOldArt->execute([$id]);
                $existingArtIds = array_map('intval', $stOldArt->fetchAll(PDO::FETCH_COLUMN));
            }

            checkEntityExists($db, 'proveedores', $provId, 'Proveedor', $current ? (int)$current['proveedor_id'] : null);

            if ($solId !== null) {
                if ($solId <= 0) { $db->rollBack(); fail('La solicitud seleccionada es inválida.'); }
                $stSol = $db->prepare('SELECT estado FROM solicitudes WHERE id=?');
                $stSol->execute([$solId]);
                $solRow = $stSol->fetch();
                if (!$solRow) { $db->rollBack(); fail('La solicitud seleccionada no existe.'); }
                if ($solRow['estado'] !== 'Aprobada') {
                    $db->rollBack();
                    fail("Solo se pueden crear órdenes desde solicitudes en estado Aprobada (actual: {$solRow['estado']}).");
                }
            }

            $items = [];
            $seen = [];
            $subtotalOrden = 0.0;
            foreach ($rawItems as $idx => $it) {
                $artId = (int)($it['articulo_id'] ?? 0);
                $cantRaw = trim((string)($it['cantidad'] ?? ''));
                $costoRaw = trim((string)($it['costo_unitario'] ?? ''));
                if ($artId <= 0) { $db->rollBack(); fail('Seleccione un artículo válido en la línea ' . ($idx + 1) . '.'); }
                if (isset($seen[$artId])) { $db->rollBack(); fail('No se puede repetir el mismo artículo en la misma orden.'); }
                if (!preg_match('/^[1-9]\d*$/', $cantRaw)) { $db->rollBack(); fail('La cantidad en la línea ' . ($idx + 1) . ' debe ser un entero mayor que 0.'); }
                if (!preg_match('/^\d+(\.\d{1,2})?$/', $costoRaw)) { $db->rollBack(); fail('El costo unitario en la línea ' . ($idx + 1) . ' debe ser un monto válido mayor o igual a 0 (máximo 2 decimales).'); }

                $allowInactive = in_array($artId, $existingArtIds, true) ? $artId : null;
                checkEntityExists($db, 'articulos', $artId, 'Artículo (línea ' . ($idx + 1) . ')', $allowInactive);

                $cant = (int)$cantRaw;
                $costo = round((float)$costoRaw, 2);
                $sub = round($cant * $costo, 2);
                $subtotalOrden = round($subtotalOrden + $sub, 2);
                $seen[$artId] = true;
                $items[] = ['articulo_id' => $artId, 'cantidad' => $cant, 'costo_unitario' => $costo, 'subtotal' => $sub];
            }
            $totalOrden = $subtotalOrden;

            if ($id > 0) {
                $db->prepare('UPDATE ordenes_compra SET fecha=?, proveedor_id=?, solicitud_id=?, observaciones=?, subtotal=?, total=?, estado=? WHERE id=?')
                   ->execute([$fecha, $provId, $solId, $obs, $subtotalOrden, $totalOrden, $estadoReq, $id]);
                $db->prepare('DELETE FROM orden_detalles WHERE orden_id=?')->execute([$id]);
                $numero = $current['numero'];
            } else {
                $tmpNum = 'TMP-' . bin2hex(random_bytes(8));
                $db->prepare('INSERT INTO ordenes_compra (numero, fecha, proveedor_id, solicitud_id, observaciones, subtotal, total, estado) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                   ->execute([$tmpNum, $fecha, $provId, $solId, $obs, $subtotalOrden, $totalOrden, $estadoReq]);
                $id = (int)$db->lastInsertId();
                $numero = sprintf('OC-%04d', $id);
                $db->prepare('UPDATE ordenes_compra SET numero=? WHERE id=?')->execute([$numero, $id]);
            }

            $insDet = $db->prepare('INSERT INTO orden_detalles (orden_id, articulo_id, cantidad, cantidad_recibida, costo_unitario, subtotal) VALUES (?, ?, ?, 0, ?, ?)');
            foreach ($items as $it) {
                $insDet->execute([$id, $it['articulo_id'], $it['cantidad'], $it['costo_unitario'], $it['subtotal']]);
            }

            $db->commit();
            echo json_encode(['ok' => true, 'id' => $id, 'numero' => $numero, 'subtotal' => $subtotalOrden, 'total' => $totalOrden]);
            exit;
        }

        if ($a === 'set_estado') {
            $id = (int)($_POST['id'] ?? 0);
            $nuevo = trim((string)($_POST['estado'] ?? ''));
            if ($id <= 0) fail('ID de orden inválido.');
            if (!in_array($nuevo, ['Pendiente', 'Cancelada'], true)) {
                fail('Transición de estado inválida. Use recepción de mercancía para marcar recibida.');
            }

            $db->beginTransaction();
            $st = $db->prepare('SELECT estado FROM ordenes_compra WHERE id=? FOR UPDATE');
            $st->execute([$id]);
            $cur = $st->fetch();
            if (!$cur) { $db->rollBack(); fail('Orden no encontrada.'); }

            $estadoActual = $cur['estado'];
            if ($nuevo === 'Pendiente' && $estadoActual !== 'Borrador') {
                $db->rollBack();
                fail("Solo las órdenes en Borrador pueden pasar a Pendiente (actual: $estadoActual).");
            }
            if ($nuevo === 'Cancelada') {
                if (!in_array($estadoActual, ['Borrador', 'Pendiente'], true)) {
                    $db->rollBack();
                    fail("No se puede cancelar una orden en estado $estadoActual.");
                }
                $stRec = $db->prepare('SELECT COUNT(*) FROM recepciones WHERE orden_id=?');
                $stRec->execute([$id]);
                if ((int)$stRec->fetchColumn() > 0) {
                    $db->rollBack();
                    fail('No se puede cancelar una orden con recepciones registradas.');
                }
            }

            $db->prepare('UPDATE ordenes_compra SET estado=? WHERE id=?')->execute([$nuevo, $id]);
            $db->commit();
            echo json_encode(['ok' => true, 'estado' => $nuevo]);
            exit;
        }

        if ($a === 'receive') {
            $ordenId = (int)($_POST['orden_id'] ?? 0);
            $idempKey = trim((string)($_POST['idempotency_key'] ?? ''));
            $obs = trim((string)($_POST['observaciones'] ?? ''));
            if ($ordenId <= 0) fail('ID de orden inválido.');
            if ($idempKey === '' || mb_strlen($idempKey) > 64) fail('Token de recepción inválido o ausente.');
            if (mb_strlen($obs) > 255) fail('Las observaciones no pueden exceder 255 caracteres.');
            $obs = ($obs === '' ? null : $obs);

            $rawItems = parseItemsJson($_POST['items'] ?? '');
            if (count($rawItems) === 0) fail('Debe especificar las cantidades a recibir.');

            $db->beginTransaction();

            // 1. Verificar idempotencia antes de tocar inventario
            $stDup = $db->prepare('SELECT id FROM recepciones WHERE idempotency_key=? FOR UPDATE');
            $stDup->execute([$idempKey]);
            if ($stDup->fetch()) {
                $db->rollBack();
                fail('Esta recepción ya fue procesada anteriormente (duplicado bloqueado).');
            }

            // 2. Bloquear cabecera de orden
            $stOrd = $db->prepare('SELECT * FROM ordenes_compra WHERE id=? FOR UPDATE');
            $stOrd->execute([$ordenId]);
            $orden = $stOrd->fetch();
            if (!$orden) { $db->rollBack(); fail('Orden de compra no encontrada.'); }
            if (!in_array($orden['estado'], ['Pendiente', 'Parcialmente recibida'], true)) {
                $db->rollBack();
                fail("No se puede registrar recepción para una orden en estado {$orden['estado']}.");
            }

            // 3. Bloquear líneas de detalle de la orden
            $stDet = $db->prepare('SELECT od.*, a.nombre AS art_nombre FROM orden_detalles od JOIN articulos a ON a.id = od.articulo_id WHERE od.orden_id=? FOR UPDATE');
            $stDet->execute([$ordenId]);
            $detMap = [];
            foreach ($stDet->fetchAll() as $d) {
                $detMap[(int)$d['id']] = $d;
            }

            // 4. Validar cantidades contra pendientes
            $toReceive = [];
            $seenDet = [];
            $totalRecibidoAhora = 0;
            foreach ($rawItems as $it) {
                $detId = (int)($it['orden_detalle_id'] ?? 0);
                $cantRaw = trim((string)($it['cantidad_recibir'] ?? '0'));
                if ($detId <= 0 || !isset($detMap[$detId])) {
                    $db->rollBack();
                    fail('Línea de orden inválida en la recepción.');
                }
                if (isset($seenDet[$detId])) {
                    $db->rollBack();
                    fail('Línea duplicada en la solicitud de recepción.');
                }
                if (!preg_match('/^\d+$/', $cantRaw)) {
                    $db->rollBack();
                    fail('Las cantidades a recibir deben ser enteros mayores o iguales a 0.');
                }
                $seenDet[$detId] = true;
                $cantRec = (int)$cantRaw;
                if ($cantRec === 0) continue;

                $line = $detMap[$detId];
                $pendiente = (int)$line['cantidad'] - (int)$line['cantidad_recibida'];
                if ($cantRec > $pendiente) {
                    $db->rollBack();
                    fail("No puede recibir $cantRec unidades de {$line['art_nombre']}; solo quedan $pendiente pendientes.");
                }
                $toReceive[] = ['orden_detalle_id' => $detId, 'articulo_id' => (int)$line['articulo_id'], 'cantidad' => $cantRec];
                $totalRecibidoAhora += $cantRec;
            }

            if ($totalRecibidoAhora <= 0) {
                $db->rollBack();
                fail('Debe ingresar al menos 1 unidad a recibir.');
            }

            // 5. Registrar cabecera de recepción (UNIQUE idempotency_key protege ante concurrencia)
            $db->prepare('INSERT INTO recepciones (orden_id, idempotency_key, observaciones) VALUES (?, ?, ?)')
               ->execute([$ordenId, $idempKey, $obs]);
            $recId = (int)$db->lastInsertId();

            // 6. Registrar detalles, actualizar orden_detalles y sumar existencia en articulos
            $insRecDet = $db->prepare('INSERT INTO recepcion_detalles (recepcion_id, orden_detalle_id, articulo_id, cantidad_recibida) VALUES (?, ?, ?, ?)');
            $updOrdDet = $db->prepare('UPDATE orden_detalles SET cantidad_recibida = cantidad_recibida + ? WHERE id = ?');
            $updArt    = $db->prepare('UPDATE articulos SET existencia = existencia + ? WHERE id = ?');

            foreach ($toReceive as $item) {
                $insRecDet->execute([$recId, $item['orden_detalle_id'], $item['articulo_id'], $item['cantidad']]);
                $updOrdDet->execute([$item['cantidad'], $item['orden_detalle_id']]);
                $updArt->execute([$item['cantidad'], $item['articulo_id']]);
            }

            // 7. Recalcular estado de la orden (Parcialmente recibida vs Recibida)
            $stPend = $db->prepare('SELECT COALESCE(SUM(cantidad - cantidad_recibida), 0) FROM orden_detalles WHERE orden_id=?');
            $stPend->execute([$ordenId]);
            $totalPendiente = (int)$stPend->fetchColumn();
            $nuevoEstado = ($totalPendiente === 0) ? 'Recibida' : 'Parcialmente recibida';
            $db->prepare('UPDATE ordenes_compra SET estado=? WHERE id=?')->execute([$nuevoEstado, $ordenId]);

            $db->commit();
            echo json_encode(['ok' => true, 'recepcion_id' => $recId, 'estado' => $nuevoEstado, 'pendiente_total' => $totalPendiente]);
            exit;
        }

        if ($a === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) fail('ID de orden inválido.');

            $db->beginTransaction();
            $st = $db->prepare('SELECT estado FROM ordenes_compra WHERE id=? FOR UPDATE');
            $st->execute([$id]);
            $cur = $st->fetch();
            if (!$cur) { $db->rollBack(); fail('Orden no encontrada.'); }
            if (!in_array($cur['estado'], ['Borrador', 'Cancelada'], true)) {
                $db->rollBack();
                fail("Solo se pueden eliminar órdenes en estado Borrador o Cancelada (actual: {$cur['estado']}).");
            }
            $stRec = $db->prepare('SELECT COUNT(*) FROM recepciones WHERE orden_id=?');
            $stRec->execute([$id]);
            if ((int)$stRec->fetchColumn() > 0) {
                $db->rollBack();
                fail('No se puede eliminar una orden que tiene recepciones registradas.');
            }
            $db->prepare('DELETE FROM ordenes_compra WHERE id=?')->execute([$id]);
            $db->commit();
            echo json_encode(['ok' => true]);
            exit;
        }

        fail('Acción inválida.');
    }

    fail('Módulo inválido.');
} catch (PDOException $ex) {
    if ($db->inTransaction()) $db->rollBack();
    $code = $ex->errorInfo[1] ?? 0;
    $msg = $code == 1062 ? 'Registro duplicado.'
         : ($code == 1451 ? 'No se puede eliminar: el registro está vinculado a otro documento.' : 'Error de base de datos.');
    echo json_encode(['ok' => false, 'msg' => $msg]);
}

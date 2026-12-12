<?php
require 'config.php';
header('Content-Type: application/json; charset=utf-8');

$AUTH_USER = requireAuthApi($db);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    requireCsrf(true);
}

$a = $_GET['a'] ?? '';

function failPago(string $msg, int $code = 200): void {
    if ($code !== 200) {
        http_response_code($code);
    }
    echo json_encode(['ok' => false, 'msg' => $msg]);
    exit;
}

if (in_array($a, ['get', 'ordenes_pagables'], true) && !can('pagos.read', $AUTH_USER)) {
    failPago('No tiene permisos para consultar pagos a proveedores.', 403);
}
if ($a === 'save') {
    if (!can('pagos.write', $AUTH_USER)) {
        failPago('No tiene permisos suficientes para registrar pagos a proveedores.', 403);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        header('Allow: POST');
        failPago('Método no permitido.', 405);
    }
}
if ($a === 'anular') {
    if (!can('pagos.anular', $AUTH_USER)) {
        failPago('Solo un Administrador puede anular pagos registrados.', 403);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        header('Allow: POST');
        failPago('Método no permitido.', 405);
    }
}

function parseDatePago($val, string $label = 'Fecha de pago'): string {
    $v = trim((string)$val);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        failPago("El campo $label debe tener formato AAAA-MM-DD.");
    }
    [$y, $mo, $d] = array_map('intval', explode('-', $v));
    if (!checkdate($mo, $d, $y)) {
        failPago("El campo $label no es una fecha válida.");
    }
    return $v;
}

$metodosPermitidos = ['Transferencia bancaria', 'Cheque', 'Efectivo', 'Tarjeta corporativa', 'Otro'];

try {
    if ($a === 'get') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            failPago('ID de pago inválido.');
        }
        $st = $db->prepare("
            SELECT pp.*,
                   oc.numero AS orden_numero, oc.fecha AS orden_fecha, oc.total AS orden_total, oc.estado AS orden_estado,
                   p.nombre AS proveedor_txt, p.rnc AS proveedor_rnc,
                   COALESCE(ur.nombre, ur.username, 'Sistema') AS registrado_por_txt,
                   COALESCE(ua.nombre, ua.username, '') AS anulado_por_txt
            FROM pagos_proveedores pp
            JOIN ordenes_compra oc ON oc.id = pp.orden_id
            JOIN proveedores p ON p.id = oc.proveedor_id
            LEFT JOIN usuarios ur ON ur.id = pp.registrado_por
            LEFT JOIN usuarios ua ON ua.id = pp.anulado_por
            WHERE pp.id = ?
        ");
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) {
            failPago('Pago no encontrado.');
        }

        $stSum = $db->prepare("SELECT COALESCE(SUM(monto), 0) FROM pagos_proveedores WHERE orden_id = ? AND estado = 'Registrado'");
        $stSum->execute([(int)$row['orden_id']]);
        $pagado = round((float)$stSum->fetchColumn(), 2);
        $totalOrd = round((float)$row['orden_total'], 2);
        $saldo = round(max(0.0, $totalOrd - $pagado), 2);
        $row['orden_pagado'] = $pagado;
        $row['orden_saldo'] = $saldo;
        $row['orden_estado_pago'] = computePaymentStatus($totalOrd, $pagado);

        echo json_encode(['ok' => true, 'data' => $row]);
        exit;
    }

    if ($a === 'ordenes_pagables') {
        $rows = $db->query("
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
            ORDER BY oc.id DESC
        ")->fetchAll();
        foreach ($rows as &$r) {
            $r['estado_pago'] = computePaymentStatus((float)$r['total'], (float)$r['pagado']);
        }
        unset($r);
        echo json_encode(['ok' => true, 'data' => $rows]);
        exit;
    }

    if ($a === 'save') {
        $ordenId = (int)($_POST['orden_id'] ?? 0);
        $fechaPago = parseDatePago($_POST['fecha_pago'] ?? '', 'Fecha de pago');
        $montoRaw = trim((string)($_POST['monto'] ?? ''));
        $metodo = trim((string)($_POST['metodo_pago'] ?? ''));
        $factura = trim((string)($_POST['numero_factura'] ?? ''));
        $banco = trim((string)($_POST['banco'] ?? ''));
        $ref = trim((string)($_POST['referencia_pago'] ?? ''));
        $obs = trim((string)($_POST['observaciones'] ?? ''));
        $idempKey = trim((string)($_POST['idempotency_key'] ?? ''));

        if ($ordenId <= 0) {
            failPago('Debe seleccionar una orden de compra válida.');
        }
        if ($idempKey === '' || mb_strlen($idempKey) > 64) {
            failPago('Token de idempotencia del pago inválido o ausente.');
        }
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $montoRaw)) {
            failPago('El monto debe ser numérico positivo con máximo 2 decimales.');
        }
        $monto = round((float)$montoRaw, 2);
        if ($monto <= 0.0) {
            failPago('El monto del pago debe ser mayor a 0.00.');
        }
        if (!in_array($metodo, $metodosPermitidos, true)) {
            failPago('Seleccione un método de pago válido.');
        }
        if (mb_strlen($factura) > 60) {
            failPago('El número de factura no puede exceder 60 caracteres.');
        }
        if (mb_strlen($banco) > 80) {
            failPago('El campo Banco no puede exceder 80 caracteres.');
        }
        if (mb_strlen($ref) > 100) {
            failPago('La referencia de pago no puede exceder 100 caracteres.');
        }
        if (mb_strlen($obs) > 255) {
            failPago('Las observaciones no pueden exceder 255 caracteres.');
        }

        $facturaVal = ($factura === '' ? null : $factura);
        $bancoVal   = ($banco === '' ? null : $banco);
        $refVal     = ($ref === '' ? null : $ref);
        $obsVal     = ($obs === '' ? null : $obs);

        $db->beginTransaction();

        // 1. Verificar idempotencia antes de operar
        $stDup = $db->prepare('SELECT id FROM pagos_proveedores WHERE idempotency_key = ? FOR UPDATE');
        $stDup->execute([$idempKey]);
        if ($stDup->fetch()) {
            $db->rollBack();
            failPago('Este pago ya fue procesado anteriormente (duplicado bloqueado).');
        }

        // 2. Bloquear orden de compra y validar estado === Recibida
        $stOrd = $db->prepare('SELECT id, numero, total, estado FROM ordenes_compra WHERE id = ? FOR UPDATE');
        $stOrd->execute([$ordenId]);
        $orden = $stOrd->fetch();
        if (!$orden) {
            $db->rollBack();
            failPago('La orden de compra seleccionada no existe.');
        }
        if ($orden['estado'] !== 'Recibida') {
            $db->rollBack();
            failPago("Solo se pueden registrar pagos para órdenes en estado Recibida (estado actual: {$orden['estado']}).");
        }

        // 3. Bloquear pagos existentes de la orden y verificar saldo pendiente
        $stPagos = $db->prepare("SELECT id, monto FROM pagos_proveedores WHERE orden_id = ? AND estado = 'Registrado' FOR UPDATE");
        $stPagos->execute([$ordenId]);
        $pagadoActual = 0.0;
        foreach ($stPagos->fetchAll() as $pRow) {
            $pagadoActual = round($pagadoActual + (float)$pRow['monto'], 2);
        }

        $totalOrden = round((float)$orden['total'], 2);
        $saldoPendiente = round(max(0.0, $totalOrden - $pagadoActual), 2);
        if ($saldoPendiente <= 0.0) {
            $db->rollBack();
            failPago("La orden {$orden['numero']} ya está pagada en su totalidad.");
        }
        if ($monto > $saldoPendiente) {
            $db->rollBack();
            failPago(sprintf('El monto (RD$ %.2f) supera el saldo pendiente de la orden (RD$ %.2f).', $monto, $saldoPendiente));
        }

        $tmpNum = 'TMP-' . bin2hex(random_bytes(8));
        $db->prepare("
            INSERT INTO pagos_proveedores (numero, orden_id, fecha_pago, monto, metodo_pago, numero_factura, banco, referencia_pago, observaciones, estado, idempotency_key, registrado_por)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Registrado', ?, ?)
        ")->execute([$tmpNum, $ordenId, $fechaPago, $monto, $metodo, $facturaVal, $bancoVal, $refVal, $obsVal, $idempKey, (int)$AUTH_USER['id']]);

        $newId = (int)$db->lastInsertId();
        $numero = sprintf('PAG-%04d', $newId);
        $db->prepare('UPDATE pagos_proveedores SET numero = ? WHERE id = ?')->execute([$numero, $newId]);

        $db->commit();

        $nuevoPagado = round($pagadoActual + $monto, 2);
        $nuevoSaldo = round(max(0.0, $totalOrden - $nuevoPagado), 2);
        echo json_encode([
            'ok' => true,
            'id' => $newId,
            'numero' => $numero,
            'pagado' => $nuevoPagado,
            'saldo_pendiente' => $nuevoSaldo,
            'estado_pago' => computePaymentStatus($totalOrden, $nuevoPagado),
        ]);
        exit;
    }

    if ($a === 'anular') {
        $id = (int)($_POST['id'] ?? 0);
        $motivo = trim((string)($_POST['motivo_anulacion'] ?? ''));
        if ($id <= 0) {
            failPago('ID de pago inválido.');
        }
        if (mb_strlen($motivo) < 5 || mb_strlen($motivo) > 255) {
            failPago('Debe especificar el motivo de anulación (entre 5 y 255 caracteres).');
        }

        $db->beginTransaction();
        $st = $db->prepare('SELECT id, orden_id, numero, estado FROM pagos_proveedores WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $cur = $st->fetch();
        if (!$cur) {
            $db->rollBack();
            failPago('Pago no encontrado.');
        }
        if ($cur['estado'] !== 'Registrado') {
            $db->rollBack();
            failPago("El pago {$cur['numero']} ya se encuentra en estado {$cur['estado']}.");
        }

        $db->prepare("UPDATE pagos_proveedores SET estado = 'Anulado', motivo_anulacion = ?, anulado_por = ?, anulado_en = NOW() WHERE id = ?")
           ->execute([$motivo, (int)$AUTH_USER['id'], $id]);

        $db->commit();
        echo json_encode(['ok' => true, 'estado' => 'Anulado']);
        exit;
    }

    failPago('Acción inválida.');
} catch (PDOException $ex) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $code = $ex->errorInfo[1] ?? 0;
    $msg = $code == 1062 ? 'Pago duplicado (clave de idempotencia o número ya registrado).' : 'Error de base de datos al procesar el pago.';
    echo json_encode(['ok' => false, 'msg' => $msg]);
}

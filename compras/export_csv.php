<?php
require 'config.php';

$AUTH_USER = requireAuth($db);
if (!can('reportes.read', $AUTH_USER) && !can('consultas.read', $AUTH_USER)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'No tiene permisos para exportar reportes.';
    exit;
}

$tipo = $_GET['tipo'] ?? '';
$allowed = [
    'proveedores',
    'departamentos',
    'estados',
    'stock_bajo',
    'cuentas_por_pagar',
    'pagos_proveedores',
    'consultas_solicitudes',
    'consultas_ordenes',
    'consultas_recepciones',
    'consultas_inventario',
    'consultas_pagos',
];

if (!in_array($tipo, $allowed, true)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Tipo de exportación inválido.';
    exit;
}

$desde = validDateOrEmpty($_GET['desde'] ?? '');
$hasta = validDateOrEmpty($_GET['hasta'] ?? '');
$stockMin = getStockMin();

$filename = 'reporte_' . $tipo . '_' . date('Y-m-d') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

function csvSafeCell($val) {
    if ($val === null || is_int($val) || is_float($val)) {
        return $val;
    }
    $s = (string)$val;
    if ($s === '' || is_numeric($s)) {
        return $s;
    }
    if (preg_match('/^[\s]*[=+\-@\t\r]/', $s)) {
        return "'" . $s;
    }
    return $s;
}

function csvPutSafe($out, array $row): void {
    fputcsv($out, array_map('csvSafeCell', $row));
}

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");

if (in_array($tipo, ['proveedores', 'departamentos', 'estados', 'stock_bajo', 'cuentas_por_pagar', 'pagos_proveedores'], true)) {
    $rep = queryReportes($db, $desde, $hasta, $stockMin);
    if ($tipo === 'proveedores') {
        fputcsv($out, ['ID', 'RNC', 'Proveedor', 'Órdenes', 'Unidades ordenadas', 'Unidades recibidas', 'Monto total (RD$)']);
        foreach ($rep['proveedores'] as $r) {
            csvPutSafe($out, [$r['id'], $r['rnc'], $r['nombre'], $r['ordenes'], $r['unidades_ordenadas'], $r['unidades_recibidas'], number_format((float)$r['monto_total'], 2, '.', '')]);
        }
    } elseif ($tipo === 'departamentos') {
        fputcsv($out, ['ID', 'Departamento', 'Total solicitudes', 'Pendientes', 'Aprobadas', 'Rechazadas', 'Unidades solicitadas']);
        foreach ($rep['departamentos'] as $r) {
            csvPutSafe($out, [$r['id'], $r['nombre'], $r['total_solicitudes'], $r['pendientes'], $r['aprobadas'], $r['rechazadas'], $r['unidades_solicitadas']]);
        }
    } elseif ($tipo === 'estados') {
        fputcsv($out, ['Estado', 'Cantidad de órdenes', 'Monto total (RD$)']);
        foreach ($rep['estados'] as $r) {
            csvPutSafe($out, [$r['estado'], $r['cantidad'], number_format((float)$r['monto_total'], 2, '.', '')]);
        }
    } elseif ($tipo === 'cuentas_por_pagar') {
        fputcsv($out, ['Orden ID', 'Número orden', 'Fecha', 'RNC', 'Proveedor', 'Total orden (RD$)', 'Pagado (RD$)', 'Saldo pendiente (RD$)', 'Estado pago']);
        foreach ($rep['cuentas_por_pagar'] as $r) {
            csvPutSafe($out, [$r['id'], $r['numero'], $r['fecha'], $r['rnc'], $r['proveedor_txt'], number_format((float)$r['total'], 2, '.', ''), number_format((float)$r['pagado'], 2, '.', ''), number_format((float)$r['saldo_pendiente'], 2, '.', ''), $r['estado_pago']]);
        }
    } elseif ($tipo === 'pagos_proveedores') {
        fputcsv($out, ['Proveedor ID', 'RNC', 'Proveedor', 'Pagos registrados', 'Monto pagado (RD$)', 'Saldo por pagar (RD$)']);
        foreach ($rep['pagos_proveedores'] as $r) {
            csvPutSafe($out, [$r['id'], $r['rnc'], $r['nombre'], $r['pagos_registrados'], number_format((float)$r['monto_pagado'], 2, '.', ''), number_format((float)$r['saldo_por_pagar'], 2, '.', '')]);
        }
    } else {
        fputcsv($out, ['ID', 'Código', 'Artículo', 'Marca', 'Unidad', 'Existencia']);
        foreach ($rep['stock_bajo'] as $r) {
            csvPutSafe($out, [$r['id'], $r['codigo'], $r['nombre'], $r['marca'], $r['unidad'], $r['existencia']]);
        }
    }
} else {
    $subTipo = substr($tipo, strlen('consultas_'));
    $res = queryConsultas($db, [
        'tipo' => $subTipo,
        'desde' => $desde,
        'hasta' => $hasta,
        'departamento_id' => $_GET['departamento_id'] ?? 0,
        'empleado_id' => $_GET['empleado_id'] ?? 0,
        'proveedor_id' => $_GET['proveedor_id'] ?? 0,
        'articulo_id' => $_GET['articulo_id'] ?? 0,
        'estado' => $_GET['estado'] ?? '',
        'q' => $_GET['q'] ?? '',
    ], null, 0);

    if ($subTipo === 'solicitudes') {
        fputcsv($out, ['ID', 'Número', 'Fecha', 'Empleado', 'Departamento', 'Artículos', 'Unidades', 'Estado', 'Observaciones']);
        foreach ($res['rows'] as $r) {
            csvPutSafe($out, [$r['id'], $r['numero'], $r['fecha'], $r['empleado_txt'], $r['departamento_txt'], $r['total_items'], $r['total_unidades'], $r['estado'], $r['observaciones']]);
        }
    } elseif ($subTipo === 'ordenes') {
        fputcsv($out, ['ID', 'Número', 'Fecha', 'Proveedor', 'Origen', 'Unidades recibidas', 'Unidades ordenadas', 'Total (RD$)', 'Estado', 'Observaciones']);
        foreach ($res['rows'] as $r) {
            csvPutSafe($out, [$r['id'], $r['numero'], $r['fecha'], $r['proveedor_txt'], $r['origen_txt'], $r['unidades_recibidas'], $r['total_unidades'], number_format((float)$r['total'], 2, '.', ''), $r['estado'], $r['observaciones']]);
        }
    } elseif ($subTipo === 'recepciones') {
        fputcsv($out, ['Recepción ID', 'Fecha/Hora', 'Orden', 'Estado orden', 'Proveedor', 'Código artículo', 'Artículo', 'Unidad', 'Cantidad recibida', 'Observaciones']);
        foreach ($res['rows'] as $r) {
            csvPutSafe($out, [$r['recepcion_id'], $r['fecha'], $r['orden_numero'], $r['orden_estado'], $r['proveedor_txt'], $r['articulo_codigo'], $r['articulo_nombre'], $r['unidad'], $r['cantidad_recibida'], $r['observaciones']]);
        }
    } elseif ($subTipo === 'pagos') {
        fputcsv($out, ['Pago ID', 'Número pago', 'Fecha pago', 'Orden', 'RNC', 'Proveedor', 'Método', 'Factura', 'Banco', 'Referencia', 'Monto (RD$)', 'Estado pago', 'Estado orden', 'Motivo anulación', 'Observaciones']);
        foreach ($res['rows'] as $r) {
            $ordPaySt = computePaymentStatus((float)$r['orden_total'], (float)$r['orden_pagado']);
            csvPutSafe($out, [$r['id'], $r['numero'], $r['fecha_pago'], $r['orden_numero'], $r['proveedor_rnc'], $r['proveedor_txt'], $r['metodo_pago'], $r['numero_factura'], $r['banco'], $r['referencia_pago'], number_format((float)$r['monto'], 2, '.', ''), $r['estado'], $ordPaySt, $r['motivo_anulacion'], $r['observaciones']]);
        }
    } else {
        fputcsv($out, ['ID', 'Código', 'Artículo', 'Marca', 'Unidad', 'Existencia', 'Solicitado (Aprob.)', 'Ordenado', 'Recibido', 'Estado']);
        foreach ($res['rows'] as $r) {
            csvPutSafe($out, [$r['id'], $r['codigo'], $r['nombre'], $r['marca'], $r['unidad'], $r['existencia'], $r['total_solicitado'], $r['total_ordenado'], $r['total_recibido'], $r['estado'] ? 'Activo' : 'Inactivo']);
        }
    }
}

fclose($out);

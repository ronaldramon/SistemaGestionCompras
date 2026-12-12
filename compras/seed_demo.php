<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Acceso denegado. Este script solo puede ejecutarse desde la línea de comandos (CLI).\n";
    exit(1);
}

require __DIR__ . '/config.php';

/**
 * Pobla la base de datos local `compras` con un conjunto completo, realista e
 * idempotente de datos de demostración para una empresa dominicana (en RD$).
 * No modifica ni elimina registros previos ni credenciales de usuarios.
 */
function seedRecord(array &$stats, string $group, callable $findFn, callable $insertFn): int
{
    $existingId = $findFn();
    if ($existingId !== null) {
        $stats[$group]['skipped']++;
        return $existingId;
    }
    $newId = (int)$insertFn();
    $stats[$group]['inserted']++;
    return $newId;
}

$stats = [];
foreach (['departamentos', 'empleados', 'proveedores', 'articulos', 'solicitudes', 'ordenes_compra', 'recepciones', 'pagos_proveedores'] as $g) {
    $stats[$g] = ['inserted' => 0, 'skipped' => 0];
}

try {
    $adminId = $db->query("SELECT id FROM usuarios WHERE rol = 'Administrador' AND estado = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();
    $adminId = $adminId !== false ? (int)$adminId : null;
    if ($adminId === null) {
        throw new RuntimeException('No se encontró un usuario Administrador activo para registrar/anular pagos de demostración.');
    }

    $db->beginTransaction();

    // 1. Departamentos (se conservan intactos los existentes)
    $departamentosData = [
        ['Compras y Suministros', 1],
        ['Logística y Almacén', 1],
        ['Mantenimiento General', 1],
        ['Administración y Finanzas', 1],
        ['Mercadeo y Ventas', 1],
        ['Servicios Generales', 0],
    ];
    $stFindDepto = $db->prepare('SELECT id FROM departamentos WHERE nombre = ? LIMIT 1');
    $stInsDepto  = $db->prepare('INSERT INTO departamentos (nombre, estado) VALUES (?, ?)');
    foreach ($departamentosData as [$nombre, $estado]) {
        seedRecord(
            $stats,
            'departamentos',
            function () use ($stFindDepto, $nombre): ?int {
                $stFindDepto->execute([$nombre]);
                $id = $stFindDepto->fetchColumn();
                return $id !== false ? (int)$id : null;
            },
            function () use ($db, $stInsDepto, $nombre, $estado): int {
                $stInsDepto->execute([$nombre, $estado]);
                return (int)$db->lastInsertId();
            }
        );
    }

    $deptoIds = [];
    foreach ($db->query('SELECT id, nombre FROM departamentos')->fetchAll() as $row) {
        $deptoIds[$row['nombre']] = (int)$row['id'];
    }

    // 2. Empleados (cédula dominicana de 11 dígitos)
    $empleadosData = [
        ['00114829310', 'Carlos', 'Méndez Rosario', 'cmendez@quisqueyacorp.do', 'Tecnología', 1],
        ['00116294025', 'Laura', 'Peralta Jiménez', 'lperalta@quisqueyacorp.do', 'Compras y Suministros', 1],
        ['00113958214', 'Miguel', 'Santana Peña', 'msantana@quisqueyacorp.do', 'Logística y Almacén', 1],
        ['00117540982', 'Ana María', 'Guzmán Polanco', 'aguzman@quisqueyacorp.do', 'Contabilidad', 1],
        ['00115102847', 'José Luis', 'Almonte Vargas', 'jalmonte@quisqueyacorp.do', 'Operaciones', 1],
        ['00118423196', 'Paola', 'Castillo Núñez', 'pcastillo@quisqueyacorp.do', 'Recursos Humanos', 1],
        ['00112984751', 'Ramón', 'Bautista Cruz', 'rbautista@quisqueyacorp.do', 'Mantenimiento General', 1],
        ['00119034562', 'Yadira', 'Taveras Cabrera', 'ytaveras@quisqueyacorp.do', 'Administración y Finanzas', 1],
        ['00116782349', 'Héctor', 'Domínguez Reyes', 'hdominguez@quisqueyacorp.do', 'Mercadeo y Ventas', 1],
        ['00114309876', 'Sofía', 'Abreu Martínez', 'sabreu@quisqueyacorp.do', 'Compras y Suministros', 1],
        ['00117890123', 'Daniel', 'Pichardo Mejía', 'dpichardo@quisqueyacorp.do', 'Tecnología', 1],
        ['00113456780', 'Kenia', 'Valdez Santos', 'kvaldez@quisqueyacorp.do', 'Operaciones', 0],
    ];
    $stFindEmp = $db->prepare('SELECT id FROM empleados WHERE cedula = ? LIMIT 1');
    $stInsEmp  = $db->prepare('INSERT INTO empleados (cedula, nombre, apellido, email, departamento_id, estado) VALUES (?, ?, ?, ?, ?, ?)');
    $empIds = [];
    foreach ($empleadosData as [$cedula, $nombre, $apellido, $email, $deptoNombre, $estado]) {
        if (!isset($deptoIds[$deptoNombre])) {
            throw new RuntimeException("Departamento faltante: $deptoNombre");
        }
        $deptoId = $deptoIds[$deptoNombre];
        $empIds[$cedula] = seedRecord(
            $stats,
            'empleados',
            function () use ($stFindEmp, $cedula): ?int {
                $stFindEmp->execute([$cedula]);
                $id = $stFindEmp->fetchColumn();
                return $id !== false ? (int)$id : null;
            },
            function () use ($db, $stInsEmp, $cedula, $nombre, $apellido, $email, $deptoId, $estado): int {
                $stInsEmp->execute([$cedula, $nombre, $apellido, $email, $deptoId, $estado]);
                return (int)$db->lastInsertId();
            }
        );
    }

    // 3. Proveedores (RNC de 9 dígitos)
    $proveedoresData = [
        ['101548291', 'Papelería Nacional del Caribe SRL', '809-555-0101', 'ventas@papeleriacaribe.do', 1],
        ['101892345', 'Tecnología Empresarial Dominicana SRL', '809-555-0102', 'corporativo@tecdom.do', 1],
        ['130456789', 'Ferretería Industrial Ozama EIRL', '809-555-0103', 'pedidos@ferreteriaozama.do', 1],
        ['131209874', 'Suministros de Oficina Quisqueya SRL', '809-555-0104', 'cotizaciones@suministrosquisqueya.do', 1],
        ['102678901', 'Soluciones de Limpieza Antillana SRL', '809-555-0105', 'clientes@limpiezaantillana.do', 1],
        ['131987654', 'Mobiliario Corporativo del Este SRL', '809-555-0106', 'ventas@mobiliarioeste.do', 1],
        ['132112233', 'Distribuidora Eléctrica Cibao SRL', '809-555-0107', 'contacto@electricacibao.do', 1],
        ['101998877', 'Importadora Logística del Sur SRL', '809-555-0108', 'info@logisticasur.do', 0],
    ];
    $stFindProv = $db->prepare('SELECT id FROM proveedores WHERE rnc = ? LIMIT 1');
    $stInsProv  = $db->prepare('INSERT INTO proveedores (rnc, nombre, telefono, email, estado) VALUES (?, ?, ?, ?, ?)');
    $provIds = [];
    foreach ($proveedoresData as [$rnc, $nombre, $tel, $email, $estado]) {
        $provIds[$rnc] = seedRecord(
            $stats,
            'proveedores',
            function () use ($stFindProv, $rnc): ?int {
                $stFindProv->execute([$rnc]);
                $id = $stFindProv->fetchColumn();
                return $id !== false ? (int)$id : null;
            },
            function () use ($db, $stInsProv, $rnc, $nombre, $tel, $email, $estado): int {
                $stInsProv->execute([$rnc, $nombre, $tel, $email, $estado]);
                return (int)$db->lastInsertId();
            }
        );
    }

    // 4. Artículos (sin alterar PAP-001, TEC-001 ni HER-001 existentes)
    $articulosData = [
        ['PAP-002', 'Resma de papel legal 8.5x14', 'Xerox', 'Resma', 12, 1],
        ['PAP-003', 'Caja de bolígrafos azules (12 uds)', 'BIC', 'Caja', 10, 1],
        ['PAP-004', 'Tóner láser negro 85A', 'HP', 'Unidad', 4, 1],
        ['TEC-002', 'Mouse óptico inalámbrico', 'Logitech', 'Unidad', 8, 1],
        ['TEC-003', 'Monitor LED 24 pulgadas Full HD', 'Dell', 'Unidad', 3, 1],
        ['TEC-004', 'UPS interactivo 1000VA', 'APC', 'Unidad', 2, 1],
        ['TEC-005', 'Cable de red UTP Cat6', 'Panduit', 'Metro', 120, 1],
        ['MOB-001', 'Silla ergonómica ejecutiva', 'ErgoPro', 'Unidad', 5, 1],
        ['MOB-002', 'Archivo metálico de 4 gavetas', 'OfficeLine', 'Unidad', 2, 1],
        ['LIM-001', 'Desinfectante multiusos concentrado', 'Mistolin', 'Litro', 15, 1],
        ['LIM-002', 'Caja de papel toalla intercalado', 'Scott', 'Caja', 6, 1],
        ['HER-002', 'Taladro percutor inalámbrico 20V', 'DeWalt', 'Unidad', 2, 1],
        ['ELE-001', 'Lámpara panel LED 60x60 48W', 'Philips', 'Unidad', 10, 1],
        ['PAP-005', 'Carpeta colgante tamaño carta', 'Pendaflex', 'Caja', 0, 0],
    ];
    $stFindArt = $db->prepare('SELECT id FROM articulos WHERE codigo = ? LIMIT 1');
    $stInsArt  = $db->prepare('INSERT INTO articulos (codigo, nombre, marca, unidad, existencia, estado) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($articulosData as [$codigo, $nombre, $marca, $unidad, $existenciaBase, $estado]) {
        seedRecord(
            $stats,
            'articulos',
            function () use ($stFindArt, $codigo): ?int {
                $stFindArt->execute([$codigo]);
                $id = $stFindArt->fetchColumn();
                return $id !== false ? (int)$id : null;
            },
            function () use ($db, $stInsArt, $codigo, $nombre, $marca, $unidad, $existenciaBase, $estado): int {
                $stInsArt->execute([$codigo, $nombre, $marca, $unidad, $existenciaBase, $estado]);
                return (int)$db->lastInsertId();
            }
        );
    }

    $artIds = [];
    foreach ($db->query('SELECT id, codigo FROM articulos')->fetchAll() as $row) {
        $artIds[$row['codigo']] = (int)$row['id'];
    }

    // 5. Solicitudes de artículos y sus detalles
    $solicitudesData = [
        [
            'numero' => 'SOL-1001',
            'fecha' => '2026-11-04',
            'cedula' => '00114829310',
            'depto' => 'Tecnología',
            'obs' => 'Renovación de monitores y respaldo eléctrico para área de desarrollo.',
            'estado' => 'Aprobada',
            'items' => [['TEC-003', 5], ['TEC-004', 4]],
        ],
        [
            'numero' => 'SOL-1002',
            'fecha' => '2026-11-08',
            'cedula' => '00117540982',
            'depto' => 'Contabilidad',
            'obs' => 'Reposición mensual de papelería e insumos de impresión.',
            'estado' => 'Aprobada',
            'items' => [['PAP-002', 20], ['PAP-003', 15], ['PAP-004', 6]],
        ],
        [
            'numero' => 'SOL-1003',
            'fecha' => '2026-11-12',
            'cedula' => '00115102847',
            'depto' => 'Operaciones',
            'obs' => 'Insumos de higienización y limpieza para oficinas centrales.',
            'estado' => 'Aprobada',
            'items' => [['LIM-001', 30], ['LIM-002', 12]],
        ],
        [
            'numero' => 'SOL-1004',
            'fecha' => '2026-11-18',
            'cedula' => '00119034562',
            'depto' => 'Administración y Finanzas',
            'obs' => 'Mobiliario ergonómico y archivo documental para nueva unidad financiera.',
            'estado' => 'Aprobada',
            'items' => [['MOB-001', 6], ['MOB-002', 2]],
        ],
        [
            'numero' => 'SOL-1005',
            'fecha' => '2026-11-24',
            'cedula' => '00112984751',
            'depto' => 'Mantenimiento General',
            'obs' => 'Herramientas y luminarias LED para adecuación del edificio.',
            'estado' => 'Aprobada',
            'items' => [['HER-002', 4], ['ELE-001', 20]],
        ],
        [
            'numero' => 'SOL-1006',
            'fecha' => '2026-12-02',
            'cedula' => '00117890123',
            'depto' => 'Tecnología',
            'obs' => 'Ampliación de red estructurada y periféricos para nuevos puestos.',
            'estado' => 'Aprobada',
            'items' => [['TEC-002', 20], ['TEC-005', 200]],
        ],
        [
            'numero' => 'SOL-1007',
            'fecha' => '2026-12-08',
            'cedula' => '00118423196',
            'depto' => 'Recursos Humanos',
            'obs' => 'Material gastable para jornadas de inducción de personal.',
            'estado' => 'Pendiente',
            'items' => [['PAP-001', 10], ['PAP-003', 8]],
        ],
        [
            'numero' => 'SOL-1008',
            'fecha' => '2026-12-05',
            'cedula' => '00116782349',
            'depto' => 'Mercadeo y Ventas',
            'obs' => 'Presupuesto trimestral agotado para mobiliario adicional.',
            'estado' => 'Rechazada',
            'items' => [['MOB-001', 4]],
        ],
    ];
    $stFindSol   = $db->prepare('SELECT id FROM solicitudes WHERE numero = ? LIMIT 1');
    $stInsSol    = $db->prepare('INSERT INTO solicitudes (numero, fecha, empleado_id, departamento_id, observaciones, estado) VALUES (?, ?, ?, ?, ?, ?)');
    $stInsSolDet = $db->prepare('INSERT INTO solicitud_detalles (solicitud_id, articulo_id, cantidad) VALUES (?, ?, ?)');
    $solIds = [];
    foreach ($solicitudesData as $sol) {
        $empId   = $empIds[$sol['cedula']];
        $deptoId = $deptoIds[$sol['depto']];
        $solIds[$sol['numero']] = seedRecord(
            $stats,
            'solicitudes',
            function () use ($stFindSol, $sol): ?int {
                $stFindSol->execute([$sol['numero']]);
                $id = $stFindSol->fetchColumn();
                return $id !== false ? (int)$id : null;
            },
            function () use ($db, $stInsSol, $stInsSolDet, $sol, $empId, $deptoId, $artIds): int {
                $stInsSol->execute([$sol['numero'], $sol['fecha'], $empId, $deptoId, $sol['obs'], $sol['estado']]);
                $solId = (int)$db->lastInsertId();
                foreach ($sol['items'] as [$codigoArt, $cant]) {
                    if (!isset($artIds[$codigoArt])) {
                        throw new RuntimeException("Artículo faltante en solicitud {$sol['numero']}: $codigoArt");
                    }
                    $stInsSolDet->execute([$solId, $artIds[$codigoArt], $cant]);
                }
                return $solId;
            }
        );
    }

    // 6. Órdenes de compra (se crean en su estado inicial; las recepciones actualizan cantidades y estados)
    $ordenesData = [
        [
            'numero' => 'OC-1001',
            'fecha' => '2026-11-05',
            'prov_rnc' => '101892345',
            'sol_num' => 'SOL-1001',
            'obs' => 'Compra de monitores y UPS generada desde SOL-1001.',
            'estado' => 'Pendiente',
            'items' => [['TEC-003', 5, 11500.00], ['TEC-004', 4, 6250.00]],
        ],
        [
            'numero' => 'OC-1002',
            'fecha' => '2026-11-09',
            'prov_rnc' => '101548291',
            'sol_num' => 'SOL-1002',
            'obs' => 'Adquisición de papelería y tóner según SOL-1002.',
            'estado' => 'Pendiente',
            'items' => [['PAP-002', 20, 425.00], ['PAP-003', 15, 280.00], ['PAP-004', 6, 3450.00]],
        ],
        [
            'numero' => 'OC-1003',
            'fecha' => '2026-11-14',
            'prov_rnc' => '102678901',
            'sol_num' => 'SOL-1003',
            'obs' => 'Suministros de higiene institucional según SOL-1003.',
            'estado' => 'Pendiente',
            'items' => [['LIM-001', 30, 310.00], ['LIM-002', 12, 1450.00]],
        ],
        [
            'numero' => 'OC-1004',
            'fecha' => '2026-11-20',
            'prov_rnc' => '131987654',
            'sol_num' => 'SOL-1004',
            'obs' => 'Mobiliario corporativo aprobado en SOL-1004.',
            'estado' => 'Pendiente',
            'items' => [['MOB-001', 6, 9800.00], ['MOB-002', 2, 14600.00]],
        ],
        [
            'numero' => 'OC-1005',
            'fecha' => '2026-11-26',
            'prov_rnc' => '130456789',
            'sol_num' => 'SOL-1005',
            'obs' => 'Compra de taladros y paneles LED para mantenimiento.',
            'estado' => 'Pendiente',
            'items' => [['HER-002', 4, 7900.00], ['ELE-001', 20, 1350.00]],
        ],
        [
            'numero' => 'OC-1006',
            'fecha' => '2026-12-04',
            'prov_rnc' => '101892345',
            'sol_num' => 'SOL-1006',
            'obs' => 'Orden emitida al proveedor, pendiente de despacho.',
            'estado' => 'Pendiente',
            'items' => [['TEC-002', 20, 1150.00], ['TEC-005', 200, 45.00]],
        ],
        [
            'numero' => 'OC-1007',
            'fecha' => '2026-12-01',
            'prov_rnc' => '132112233',
            'sol_num' => null,
            'obs' => 'Compra directa urgente de periféricos y cableado de red.',
            'estado' => 'Pendiente',
            'items' => [['TEC-002', 10, 1120.00], ['TEC-005', 150, 44.00]],
        ],
        [
            'numero' => 'OC-1008',
            'fecha' => '2026-12-09',
            'prov_rnc' => '131209874',
            'sol_num' => null,
            'obs' => 'Borrador de reposición trimestral sujeto a revisión de almacén.',
            'estado' => 'Borrador',
            'items' => [['PAP-002', 15, 415.00], ['PAP-003', 10, 275.00]],
        ],
        [
            'numero' => 'OC-1009',
            'fecha' => '2026-11-29',
            'prov_rnc' => '131209874',
            'sol_num' => null,
            'obs' => 'Cancelada por variación de precio del proveedor.',
            'estado' => 'Cancelada',
            'items' => [['PAP-004', 4, 3600.00]],
        ],
    ];
    $stFindOc   = $db->prepare('SELECT id FROM ordenes_compra WHERE numero = ? LIMIT 1');
    $stInsOc    = $db->prepare('INSERT INTO ordenes_compra (numero, fecha, proveedor_id, solicitud_id, observaciones, subtotal, total, estado) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $stInsOcDet = $db->prepare('INSERT INTO orden_detalles (orden_id, articulo_id, cantidad, cantidad_recibida, costo_unitario, subtotal) VALUES (?, ?, ?, 0, ?, ?)');
    $ocIds = [];
    foreach ($ordenesData as $oc) {
        $provId = $provIds[$oc['prov_rnc']];
        $solId  = $oc['sol_num'] !== null ? $solIds[$oc['sol_num']] : null;
        $ocIds[$oc['numero']] = seedRecord(
            $stats,
            'ordenes_compra',
            function () use ($stFindOc, $oc): ?int {
                $stFindOc->execute([$oc['numero']]);
                $id = $stFindOc->fetchColumn();
                return $id !== false ? (int)$id : null;
            },
            function () use ($db, $stInsOc, $stInsOcDet, $oc, $provId, $solId, $artIds): int {
                $total = 0.0;
                $lines = [];
                foreach ($oc['items'] as [$codigoArt, $cant, $costo]) {
                    $sub = round($cant * $costo, 2);
                    $total = round($total + $sub, 2);
                    $lines[] = [$artIds[$codigoArt], $cant, round($costo, 2), $sub];
                }
                $stInsOc->execute([$oc['numero'], $oc['fecha'], $provId, $solId, $oc['obs'], $total, $total, $oc['estado']]);
                $ocId = (int)$db->lastInsertId();
                foreach ($lines as [$artId, $cant, $costo, $sub]) {
                    $stInsOcDet->execute([$ocId, $artId, $cant, $costo, $sub]);
                }
                return $ocId;
            }
        );
    }

    // 7. Recepciones parciales y completas (misma lógica transaccional que api_compras.php)
    $recepcionesData = [
        [
            'key' => 'SEED-REC-OC1001-01',
            'oc_num' => 'OC-1001',
            'fecha' => '2026-11-10 10:15:00',
            'obs' => 'Recepción completa conforme a factura y prueba de equipos.',
            'items' => ['TEC-003' => 5, 'TEC-004' => 4],
        ],
        [
            'key' => 'SEED-REC-OC1002-01',
            'oc_num' => 'OC-1002',
            'fecha' => '2026-11-13 09:30:00',
            'obs' => 'Primera entrega parcial: resmas de papel y cajas de bolígrafos.',
            'items' => ['PAP-002' => 20, 'PAP-003' => 15],
        ],
        [
            'key' => 'SEED-REC-OC1002-02',
            'oc_num' => 'OC-1002',
            'fecha' => '2026-11-15 14:20:00',
            'obs' => 'Segunda entrega completando los tóners HP 85A pendientes.',
            'items' => ['PAP-004' => 6],
        ],
        [
            'key' => 'SEED-REC-OC1003-01',
            'oc_num' => 'OC-1003',
            'fecha' => '2026-11-19 11:00:00',
            'obs' => 'Recepción total de insumos de limpieza en almacén.',
            'items' => ['LIM-001' => 30, 'LIM-002' => 12],
        ],
        [
            'key' => 'SEED-REC-OC1004-01',
            'oc_num' => 'OC-1004',
            'fecha' => '2026-11-28 15:45:00',
            'obs' => 'Mobiliario armado, verificado y recibido en su totalidad.',
            'items' => ['MOB-001' => 6, 'MOB-002' => 2],
        ],
        [
            'key' => 'SEED-REC-OC1005-01',
            'oc_num' => 'OC-1005',
            'fecha' => '2026-12-03 10:10:00',
            'obs' => 'Recepción parcial de ferretería; restante en tránsito del proveedor.',
            'items' => ['HER-002' => 2, 'ELE-001' => 12],
        ],
        [
            'key' => 'SEED-REC-OC1007-01',
            'oc_num' => 'OC-1007',
            'fecha' => '2026-12-06 16:00:00',
            'obs' => 'Recepción total de compra directa en almacén central.',
            'items' => ['TEC-002' => 10, 'TEC-005' => 150],
        ],
    ];
    $stFindRec    = $db->prepare('SELECT id FROM recepciones WHERE idempotency_key = ? LIMIT 1');
    $stLockOrd    = $db->prepare('SELECT id, estado FROM ordenes_compra WHERE id = ? FOR UPDATE');
    $stLockOrdDet = $db->prepare('
        SELECT od.id, od.articulo_id, od.cantidad, od.cantidad_recibida, a.codigo
        FROM orden_detalles od
        JOIN articulos a ON a.id = od.articulo_id
        WHERE od.orden_id = ?
        FOR UPDATE
    ');
    $stInsRec     = $db->prepare('INSERT INTO recepciones (orden_id, idempotency_key, fecha, observaciones) VALUES (?, ?, ?, ?)');
    $stInsRecDet  = $db->prepare('INSERT INTO recepcion_detalles (recepcion_id, orden_detalle_id, articulo_id, cantidad_recibida) VALUES (?, ?, ?, ?)');
    $stUpdOrdDet  = $db->prepare('UPDATE orden_detalles SET cantidad_recibida = cantidad_recibida + ? WHERE id = ?');
    $stUpdArtEx   = $db->prepare('UPDATE articulos SET existencia = existencia + ? WHERE id = ?');
    $stSumPend    = $db->prepare('SELECT COALESCE(SUM(cantidad - cantidad_recibida), 0) FROM orden_detalles WHERE orden_id = ?');
    $stUpdOrdEst  = $db->prepare('UPDATE ordenes_compra SET estado = ? WHERE id = ?');

    foreach ($recepcionesData as $rec) {
        $ordenId = $ocIds[$rec['oc_num']];
        seedRecord(
            $stats,
            'recepciones',
            function () use ($stFindRec, $rec): ?int {
                $stFindRec->execute([$rec['key']]);
                $id = $stFindRec->fetchColumn();
                return $id !== false ? (int)$id : null;
            },
            function () use (
                $db,
                $rec,
                $ordenId,
                $stLockOrd,
                $stLockOrdDet,
                $stInsRec,
                $stInsRecDet,
                $stUpdOrdDet,
                $stUpdArtEx,
                $stSumPend,
                $stUpdOrdEst
            ): int {
                $stLockOrd->execute([$ordenId]);
                $ordRow = $stLockOrd->fetch();
                if (!$ordRow || !in_array($ordRow['estado'], ['Pendiente', 'Parcialmente recibida'], true)) {
                    throw new RuntimeException("La orden {$rec['oc_num']} no admite recepciones en estado {$ordRow['estado']}.");
                }
                $stLockOrdDet->execute([$ordenId]);
                $detByCode = [];
                foreach ($stLockOrdDet->fetchAll() as $d) {
                    $detByCode[$d['codigo']] = $d;
                }

                $toApply = [];
                foreach ($rec['items'] as $codigo => $qty) {
                    if (!isset($detByCode[$codigo])) {
                        throw new RuntimeException("Artículo $codigo no pertenece a {$rec['oc_num']}.");
                    }
                    $line = $detByCode[$codigo];
                    $pendiente = (int)$line['cantidad'] - (int)$line['cantidad_recibida'];
                    if ($qty <= 0 || $qty > $pendiente) {
                        throw new RuntimeException("Cantidad inválida ($qty) para $codigo en {$rec['oc_num']} (pendiente: $pendiente).");
                    }
                    $toApply[] = [$line['id'], (int)$line['articulo_id'], $qty];
                }

                $stInsRec->execute([$ordenId, $rec['key'], $rec['fecha'], $rec['obs']]);
                $recId = (int)$db->lastInsertId();

                foreach ($toApply as [$detId, $artId, $qty]) {
                    $stInsRecDet->execute([$recId, $detId, $artId, $qty]);
                    $stUpdOrdDet->execute([$qty, $detId]);
                    $stUpdArtEx->execute([$qty, $artId]);
                }

                $stSumPend->execute([$ordenId]);
                $pendienteTotal = (int)$stSumPend->fetchColumn();
                $nuevoEstado = ($pendienteTotal === 0) ? 'Recibida' : 'Parcialmente recibida';
                $stUpdOrdEst->execute([$nuevoEstado, $ordenId]);

                return $recId;
            }
        );
    }

    // 8. Pagos a proveedores (solo sobre órdenes en estado 'Recibida')
    $pagosData = [
        [
            'numero' => 'PAG-1001',
            'key' => 'SEED-PAG-1001',
            'oc_num' => 'OC-1001',
            'fecha' => '2026-11-12',
            'monto' => 40000.00,
            'metodo' => 'Transferencia bancaria',
            'factura' => 'B0100001421',
            'banco' => 'Banco Popular Dominicano',
            'ref' => 'TRF-20261112-8841',
            'obs' => 'Primer abono correspondiente a monitores y UPS.',
            'estado' => 'Registrado',
            'motivo' => null,
            'anulado_en' => null,
        ],
        [
            'numero' => 'PAG-1002',
            'key' => 'SEED-PAG-1002',
            'oc_num' => 'OC-1001',
            'fecha' => '2026-11-15',
            'monto' => 45000.00,
            'metodo' => 'Cheque',
            'factura' => 'B0100001421',
            'banco' => 'Banco Popular Dominicano',
            'ref' => 'CHQ-004120',
            'obs' => 'Cheque emitido por saldo restante.',
            'estado' => 'Anulado',
            'motivo' => 'Error en el monto del cheque emitido; sustituido por transferencia exacta.',
            'anulado_en' => '2026-11-15 16:30:00',
        ],
        [
            'numero' => 'PAG-1003',
            'key' => 'SEED-PAG-1003',
            'oc_num' => 'OC-1001',
            'fecha' => '2026-11-16',
            'monto' => 42500.00,
            'metodo' => 'Transferencia bancaria',
            'factura' => 'B0100001421',
            'banco' => 'Banco Popular Dominicano',
            'ref' => 'TRF-20261116-9012',
            'obs' => 'Saldo final de OC-1001 tras anulación del cheque CHQ-004120.',
            'estado' => 'Registrado',
            'motivo' => null,
            'anulado_en' => null,
        ],
        [
            'numero' => 'PAG-1004',
            'key' => 'SEED-PAG-1004',
            'oc_num' => 'OC-1002',
            'fecha' => '2026-11-18',
            'monto' => 33400.00,
            'metodo' => 'Cheque',
            'factura' => 'B0100002875',
            'banco' => 'Banreservas',
            'ref' => 'CHQ-005519',
            'obs' => 'Pago total contra entrega de papelería y tóners.',
            'estado' => 'Registrado',
            'motivo' => null,
            'anulado_en' => null,
        ],
        [
            'numero' => 'PAG-1005',
            'key' => 'SEED-PAG-1005',
            'oc_num' => 'OC-1003',
            'fecha' => '2026-11-22',
            'monto' => 15000.00,
            'metodo' => 'Transferencia bancaria',
            'factura' => 'B0100003310',
            'banco' => 'Banco BHD',
            'ref' => 'TRF-20261122-4410',
            'obs' => 'Abono inicial acordado a 30 días por insumos de limpieza.',
            'estado' => 'Registrado',
            'motivo' => null,
            'anulado_en' => null,
        ],
        [
            'numero' => 'PAG-1006',
            'key' => 'SEED-PAG-1006',
            'oc_num' => 'OC-1004',
            'fecha' => '2026-12-01',
            'monto' => 38000.00,
            'metodo' => 'Tarjeta corporativa',
            'factura' => 'B0100004902',
            'banco' => 'Banco Popular Dominicano',
            'ref' => 'TC-4815-9920',
            'obs' => 'Primer pago de mobiliario corporativo con tarjeta empresarial.',
            'estado' => 'Registrado',
            'motivo' => null,
            'anulado_en' => null,
        ],
        [
            'numero' => 'PAG-1007',
            'key' => 'SEED-PAG-1007',
            'oc_num' => 'OC-1004',
            'fecha' => '2026-12-03',
            'monto' => 5000.00,
            'metodo' => 'Efectivo',
            'factura' => 'B0100004902',
            'banco' => 'Caja Chica',
            'ref' => 'REC-EF-0109',
            'obs' => 'Abono parcial complementario por armado e instalación.',
            'estado' => 'Registrado',
            'motivo' => null,
            'anulado_en' => null,
        ],
    ];
    $stFindPago = $db->prepare('SELECT id FROM pagos_proveedores WHERE idempotency_key = ? OR numero = ? LIMIT 1');
    $stOrdPay   = $db->prepare('SELECT id, total, estado FROM ordenes_compra WHERE id = ? FOR UPDATE');
    $stSumPag   = $db->prepare("SELECT COALESCE(SUM(monto), 0) FROM pagos_proveedores WHERE orden_id = ? AND estado = 'Registrado'");
    $stInsPago  = $db->prepare("
        INSERT INTO pagos_proveedores (
            numero, orden_id, fecha_pago, monto, metodo_pago, numero_factura,
            banco, referencia_pago, observaciones, estado, motivo_anulacion,
            anulado_por, anulado_en, idempotency_key, registrado_por
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    foreach ($pagosData as $pg) {
        $ordenId = $ocIds[$pg['oc_num']];
        seedRecord(
            $stats,
            'pagos_proveedores',
            function () use ($stFindPago, $pg): ?int {
                $stFindPago->execute([$pg['key'], $pg['numero']]);
                $id = $stFindPago->fetchColumn();
                return $id !== false ? (int)$id : null;
            },
            function () use ($db, $pg, $ordenId, $adminId, $stOrdPay, $stSumPag, $stInsPago): int {
                $stOrdPay->execute([$ordenId]);
                $ord = $stOrdPay->fetch();
                if (!$ord || $ord['estado'] !== 'Recibida') {
                    throw new RuntimeException("Solo se permiten pagos sobre órdenes en estado Recibida ({$pg['oc_num']} está en {$ord['estado']}).");
                }
                if ($pg['estado'] === 'Registrado') {
                    $stSumPag->execute([$ordenId]);
                    $pagadoActual = round((float)$stSumPag->fetchColumn(), 2);
                    $saldo = round((float)$ord['total'] - $pagadoActual, 2);
                    if (round($pg['monto'], 2) > $saldo) {
                        throw new RuntimeException("El pago {$pg['numero']} excede el saldo pendiente de {$pg['oc_num']} ($saldo).");
                    }
                }
                $anuladoPor = $pg['estado'] === 'Anulado' ? $adminId : null;
                $stInsPago->execute([
                    $pg['numero'],
                    $ordenId,
                    $pg['fecha'],
                    $pg['monto'],
                    $pg['metodo'],
                    $pg['factura'],
                    $pg['banco'],
                    $pg['ref'],
                    $pg['obs'],
                    $pg['estado'],
                    $pg['motivo'],
                    $anuladoPor,
                    $pg['anulado_en'],
                    $pg['key'],
                    $adminId,
                ]);
                return (int)$db->lastInsertId();
            }
        );
    }

    $db->commit();

    echo "=== POBLADO DE DEMOSTRACION COMPLETADO ===\n";
    foreach ($stats as $tbl => $cnt) {
        printf("%-20s insertados=%2d | omitidos=%2d\n", $tbl, $cnt['inserted'], $cnt['skipped']);
    }
    exit(0);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "ERROR en seed_demo.php: " . $e->getMessage() . "\n");
    exit(1);
}

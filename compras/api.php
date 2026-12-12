<?php
require 'config.php';
header('Content-Type: application/json; charset=utf-8');
$AUTH_USER = requireAuthApi($db);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    requireCsrf(true);
}

$m = $_GET['m'] ?? '';
if (!isset($MODULES[$m])) { echo json_encode(['ok' => false, 'msg' => 'Módulo inválido']); exit; }
$M = $MODULES[$m]; $T = $M['table']; $F = array_keys($M['f']); $a = $_GET['a'] ?? '';

function fail($msg, int $code = 200) {
    if ($code !== 200) http_response_code($code);
    echo json_encode(['ok' => false, 'msg' => $msg]);
    exit;
}

if ($a === 'get' && !can('catalogos.read', $AUTH_USER)) {
    fail('No tiene permisos para consultar este módulo.', 403);
}
if (in_array($a, ['save', 'delete', 'bulk'], true) && !canWriteCatalog($m, $AUTH_USER)) {
    fail('No tiene permisos suficientes para modificar registros en ' . $M['t'] . '.', 403);
}
if (in_array($a, ['save', 'delete', 'bulk'], true) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    fail('Método no permitido.', 405);
}

try {
    if ($a === 'get') {
        $sel = ['t.*']; $joins = []; $ji = 0;
        foreach ($M['f'] as $k => $f) {
            if ($f[1] === 'fk') {
                $alias = "fk$ji"; $ji++;
                $joins[] = "LEFT JOIN {$f[2]} $alias ON $alias.id = t.$k";
                $sel[] = "$alias.nombre AS {$k}_txt";
            }
        }
        $sql = 'SELECT ' . implode(',', $sel) . " FROM $T t" . ($joins ? ' ' . implode(' ', $joins) : '') . ' WHERE t.id=?';
        $s = $db->prepare($sql); $s->execute([(int)($_GET['id'] ?? 0)]);
        echo json_encode(['ok' => true, 'data' => $s->fetch()]);
    } elseif ($a === 'save') {
        $id = (int)($_POST['id'] ?? 0); $vals = [];
        $current = null;
        if ($id) {
            $stCur = $db->prepare("SELECT * FROM $T WHERE id=?");
            $stCur->execute([$id]);
            $current = $stCur->fetch();
            if (!$current) fail('El registro que intenta editar no existe.');
        }

        foreach ($M['f'] as $k => $f) {
            $label = $f[0]; $type = $f[1]; $extra = $f[2] ?? null; $required = $f[3] ?? true;
            $v = trim((string)($_POST[$k] ?? ''));
            if ($v === '') {
                if ($required) fail("El campo $label es obligatorio.");
                $vals[$k] = null;
                continue;
            }

            if ($type === 'email' && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
                fail("El campo $label no tiene un formato de correo válido.");
            }
            if ($type === 'number') {
                if (!preg_match('/^\d+$/', $v)) fail("El campo $label debe ser un número entero mayor o igual a 0.");
                $v = (int)$v;
            }
            if ($type === 'select' && !in_array($v, $extra, true)) {
                fail("Seleccione una opción válida en $label.");
            }
            if ($type === 'estado') {
                if ($v !== '0' && $v !== '1') fail("El campo $label debe ser Activo o Inactivo.");
                $v = (int)$v;
            }
            if ($type === 'fk') {
                if (!preg_match('/^[1-9]\d*$/', $v)) fail("Seleccione un valor válido en $label.");
                $fkId = (int)$v;
                $stFk = $db->prepare("SELECT estado FROM $extra WHERE id=?");
                $stFk->execute([$fkId]);
                $fkRow = $stFk->fetch();
                if (!$fkRow) fail("El registro seleccionado en $label no existe.");
                $isUnchanged = $current && (int)$current[$k] === $fkId;
                if ((int)$fkRow['estado'] !== 1 && !$isUnchanged) {
                    fail("El registro seleccionado en $label está inactivo.");
                }
                $v = $fkId;
            }
            if ($k === 'cedula') {
                if (!preg_match('/^[\d\s-]+$/', $v)) fail('La cédula solo puede contener dígitos y guiones.');
                $digits = preg_replace('/[\s-]+/', '', $v);
                if (!preg_match('/^\d{11}$/', $digits)) fail('La cédula debe tener exactamente 11 dígitos.');
                $v = $digits;
            }
            if ($k === 'rnc') {
                if (!preg_match('/^[\d\s-]+$/', $v)) fail('El RNC solo puede contener dígitos y guiones.');
                $digits = preg_replace('/[\s-]+/', '', $v);
                if (!preg_match('/^(\d{9}|\d{11})$/', $digits)) fail('El RNC debe tener 9 u 11 dígitos.');
                $v = $digits;
            }

            $vals[$k] = $v;
        }

        if ($id) {
            $set = implode(',', array_map(fn($k) => "$k=:$k", $F)); $vals['id'] = $id;
            $db->prepare("UPDATE $T SET $set WHERE id=:id")->execute($vals);
        } else {
            $db->prepare("INSERT INTO $T (" . implode(',', $F) . ') VALUES (:' . implode(',:', $F) . ')')->execute($vals);
        }
        echo json_encode(['ok' => true]);
    } elseif ($a === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) fail('ID inválido.');
        $db->prepare("DELETE FROM $T WHERE id=?")->execute([$id]);
        echo json_encode(['ok' => true]);
    } elseif ($a === 'bulk') {
        $op = trim((string)($_POST['op'] ?? ''));
        if (!in_array($op, ['activate', 'deactivate', 'delete'], true)) fail('Operación masiva inválida.');

        $rawIds = $_POST['ids'] ?? '';
        if (is_string($rawIds)) {
            $decoded = json_decode($rawIds, true);
            $rawIds = is_array($decoded) ? $decoded : explode(',', $rawIds);
        }
        if (!is_array($rawIds)) fail('Lista de registros inválida.');

        $ids = [];
        foreach ($rawIds as $val) {
            if (preg_match('/^[1-9]\d*$/', trim((string)$val))) {
                $ids[(int)$val] = (int)$val;
            }
        }
        $ids = array_values($ids);
        if (!$ids) fail('Seleccione al menos un registro válido.');

        $ph = implode(',', array_fill(0, count($ids), '?'));
        $db->beginTransaction();
        if ($op === 'activate' || $op === 'deactivate') {
            $estadoVal = $op === 'activate' ? 1 : 0;
            $st = $db->prepare("UPDATE $T SET estado = ? WHERE id IN ($ph)");
            $st->execute(array_merge([$estadoVal], $ids));
        } else {
            $st = $db->prepare("DELETE FROM $T WHERE id IN ($ph)");
            $st->execute($ids);
        }
        $affected = $st->rowCount();
        $db->commit();
        echo json_encode(['ok' => true, 'affected' => $affected, 'requested' => count($ids)]);
    } else {
        fail('Acción inválida.');
    }
} catch (PDOException $ex) {
    if ($db->inTransaction()) $db->rollBack();
    $code = $ex->errorInfo[1] ?? 0;
    if ($a === 'bulk' && $code == 1451) {
        $msg = 'No se eliminó ningún registro porque uno o más están en uso por otros módulos. Márquelos como Inactivo.';
    } else {
        $msg = $code == 1062 ? 'Ya existe un registro con ese valor único (cédula, RNC, código o nombre).'
             : ($code == 1451 ? 'No se puede eliminar: el registro está en uso. Márquelo como Inactivo.' : 'Error de base de datos.');
    }
    echo json_encode(['ok' => false, 'msg' => $msg]);
}

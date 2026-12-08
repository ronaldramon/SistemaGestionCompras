<?php
require 'config.php';
header('Content-Type: application/json; charset=utf-8');
$m = $_GET['m'] ?? '';
if (!isset($MODULES[$m])) { echo json_encode(['ok' => false, 'msg' => 'Módulo inválido']); exit; }
$M = $MODULES[$m]; $T = $M['table']; $F = array_keys($M['f']); $a = $_GET['a'] ?? '';

function fail($msg) { echo json_encode(['ok' => false, 'msg' => $msg]); exit; }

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
    } else {
        fail('Acción inválida.');
    }
} catch (PDOException $ex) {
    $msg = $ex->errorInfo[1] == 1062 ? 'Ya existe un registro con ese valor único (cédula, RNC, código o nombre).'
         : ($ex->errorInfo[1] == 1451 ? 'No se puede eliminar: el registro está en uso. Márquelo como Inactivo.' : 'Error de base de datos.');
    echo json_encode(['ok' => false, 'msg' => $msg]);
}

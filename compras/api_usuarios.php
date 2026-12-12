<?php
require 'config.php';
header('Content-Type: application/json; charset=utf-8');

$AUTH_USER = requireAuthApi($db, true);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    requireCsrf(true);
}

$a = $_GET['a'] ?? '';

function failUsr(string $msg, int $code = 200): void {
    if ($code !== 200) {
        http_response_code($code);
    }
    echo json_encode(['ok' => false, 'msg' => $msg]);
    exit;
}

if ($a === 'change_own_password') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        failUsr('Método no permitido.', 405);
    }
    $curPw = (string)($_POST['current_password'] ?? '');
    $newPw = (string)($_POST['new_password'] ?? '');
    $confPw = (string)($_POST['confirm_password'] ?? '');

    $st = $db->prepare('SELECT password_hash FROM usuarios WHERE id = ?');
    $st->execute([(int)$AUTH_USER['id']]);
    $row = $st->fetch();
    if (!$row || !password_verify($curPw, $row['password_hash'])) {
        failUsr('La contraseña actual es incorrecta.');
    }
    if ($newPw !== $confPw) {
        failUsr('La nueva contraseña y su confirmación no coinciden.');
    }
    if ($curPw === $newPw) {
        failUsr('La nueva contraseña debe ser diferente a la actual.');
    }
    if (($pwErr = validatePasswordStrength($newPw)) !== null) {
        failUsr($pwErr);
    }

    $newHash = password_hash($newPw, PASSWORD_DEFAULT);
    $db->prepare('UPDATE usuarios SET password_hash = ?, debe_cambiar_password = 0 WHERE id = ?')
       ->execute([$newHash, (int)$AUTH_USER['id']]);
    session_regenerate_id(true);
    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    echo json_encode(['ok' => true, 'csrf' => $_SESSION['_csrf']]);
    exit;
}

if ((int)$AUTH_USER['debe_cambiar_password'] === 1) {
    failUsr('Debe cambiar su contraseña temporal antes de continuar.', 403);
}
if (!can('usuarios.manage', $AUTH_USER)) {
    failUsr('No tiene permisos para administrar usuarios.', 403);
}

try {
    if ($a === 'get') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            failUsr('ID de usuario inválido.');
        }
        $st = $db->prepare("
            SELECT u.id, u.username, u.nombre, u.email, u.email_verificado, u.email_verificado_en,
                   u.rol, u.empleado_id, u.debe_cambiar_password, u.estado, u.ultimo_acceso,
                   CONCAT(e.nombre, ' ', e.apellido) AS empleado_txt
            FROM usuarios u
            LEFT JOIN empleados e ON e.id = u.empleado_id
            WHERE u.id = ?
        ");
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) {
            failUsr('Usuario no encontrado.');
        }
        echo json_encode(['ok' => true, 'data' => $row]);
        exit;
    }

    if ($a === 'save') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            failUsr('Método no permitido.', 405);
        }
        $id = (int)($_POST['id'] ?? 0);
        $username = trim((string)($_POST['username'] ?? ''));
        $nombre = trim((string)($_POST['nombre'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $rol = trim((string)($_POST['rol'] ?? ''));
        $empRaw = trim((string)($_POST['empleado_id'] ?? ''));
        $empId = $empRaw === '' ? null : (int)$empRaw;
        $estadoRaw = trim((string)($_POST['estado'] ?? '1'));
        $mustChange = !empty($_POST['debe_cambiar_password']) ? 1 : 0;
        $password = (string)($_POST['password'] ?? '');

        if (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)) {
            failUsr('El usuario debe tener entre 3 y 50 caracteres (letras, números, punto, guion o guion bajo).');
        }
        if ($nombre === '' || mb_strlen($nombre) > 120) {
            failUsr('El nombre completo es obligatorio (máximo 120 caracteres).');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            failUsr('El correo electrónico no tiene un formato válido.');
        }
        if (!in_array($rol, ['Administrador', 'Compras', 'Consulta'], true)) {
            failUsr('Seleccione un rol válido.');
        }
        if ($estadoRaw !== '0' && $estadoRaw !== '1') {
            failUsr('El estado debe ser Activo o Inactivo.');
        }
        $estado = (int)$estadoRaw;

        if ($id === 0 && $password === '') {
            failUsr('Debe asignar una contraseña para el nuevo usuario.');
        }
        if ($password !== '') {
            if (($pwErr = validatePasswordStrength($password)) !== null) {
                failUsr($pwErr);
            }
        }

        $db->beginTransaction();
        $current = null;
        if ($id > 0) {
            $stCur = $db->prepare('SELECT * FROM usuarios WHERE id = ? FOR UPDATE');
            $stCur->execute([$id]);
            $current = $stCur->fetch();
            if (!$current) {
                $db->rollBack();
                failUsr('El usuario que intenta editar no existe.');
            }
            if ($id === (int)$AUTH_USER['id'] && $rol !== $current['rol']) {
                $db->rollBack();
                failUsr('No puede modificar su propio rol.');
            }
            if ((int)$current['email_verificado'] === 0 && $estado === 1) {
                $db->rollBack();
                failUsr('No se puede activar esta cuenta mientras el correo electrónico esté pendiente de verificación. El usuario debe verificar su correo mediante el enlace enviado o solicitar un reenvío.');
            }

            $wasActiveAdmin = ($current['rol'] === 'Administrador' && (int)$current['estado'] === 1);
            $staysActiveAdmin = ($rol === 'Administrador' && $estado === 1);
            if ($wasActiveAdmin && !$staysActiveAdmin) {
                $admins = $db->query("SELECT id FROM usuarios WHERE rol = 'Administrador' AND estado = 1 FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
                if (count($admins) <= 1) {
                    $db->rollBack();
                    failUsr('No se puede desactivar ni cambiar el rol del último Administrador activo.');
                }
            }
        }

        if ($empId !== null) {
            if ($empId <= 0) {
                $db->rollBack();
                failUsr('El empleado seleccionado es inválido.');
            }
            $stEmp = $db->prepare('SELECT estado FROM empleados WHERE id = ?');
            $stEmp->execute([$empId]);
            $empRow = $stEmp->fetch();
            if (!$empRow) {
                $db->rollBack();
                failUsr('El empleado seleccionado no existe.');
            }
            $unchangedEmp = $current && (int)$current['empleado_id'] === $empId;
            if ((int)$empRow['estado'] !== 1 && !$unchangedEmp) {
                $db->rollBack();
                failUsr('El empleado seleccionado está inactivo.');
            }
        }

        $emailVal = $email !== '' ? $email : null;
        if ($id > 0) {
            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $db->prepare('UPDATE usuarios SET username=?, nombre=?, email=?, password_hash=?, rol=?, empleado_id=?, debe_cambiar_password=?, estado=? WHERE id=?')
                   ->execute([$username, $nombre, $emailVal, $hash, $rol, $empId, $mustChange, $estado, $id]);
            } else {
                $db->prepare('UPDATE usuarios SET username=?, nombre=?, email=?, rol=?, empleado_id=?, debe_cambiar_password=?, estado=? WHERE id=?')
                   ->execute([$username, $nombre, $emailVal, $rol, $empId, $mustChange, $estado, $id]);
            }
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $db->prepare('INSERT INTO usuarios (username, nombre, email, password_hash, rol, empleado_id, debe_cambiar_password, estado) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
               ->execute([$username, $nombre, $emailVal, $hash, $rol, $empId, $mustChange, $estado]);
        }

        $db->commit();
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($a === 'delete') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            failUsr('Método no permitido.', 405);
        }
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            failUsr('ID de usuario inválido.');
        }
        if ($id === (int)$AUTH_USER['id']) {
            failUsr('No puede eliminar su propia cuenta mientras tiene la sesión iniciada.');
        }

        $db->beginTransaction();
        $stCur = $db->prepare('SELECT id, rol, estado FROM usuarios WHERE id = ? FOR UPDATE');
        $stCur->execute([$id]);
        $target = $stCur->fetch();
        if (!$target) {
            $db->rollBack();
            failUsr('Usuario no encontrado.');
        }
        if ($target['rol'] === 'Administrador' && (int)$target['estado'] === 1) {
            $admins = $db->query("SELECT id FROM usuarios WHERE rol = 'Administrador' AND estado = 1 FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
            if (count($admins) <= 1) {
                $db->rollBack();
                failUsr('No se puede eliminar al último Administrador activo.');
            }
        }

        $db->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
        $db->commit();
        echo json_encode(['ok' => true]);
        exit;
    }

    failUsr('Acción inválida.');
} catch (PDOException $ex) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $code = $ex->errorInfo[1] ?? 0;
    $msg = $code == 1062 ? 'Ya existe un usuario con ese nombre de usuario o correo electrónico.' : 'Error de base de datos.';
    echo json_encode(['ok' => false, 'msg' => $msg]);
}

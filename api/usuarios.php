<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$method = $_SERVER['REQUEST_METHOD'];
$pdo = getDBConnection();

// Solo accesible para Administrador
$currentAdminId = requireAdmin($pdo);

try {
    switch ($method) {
        case 'GET':
            handleGetUsuarios($pdo);
            break;
        case 'POST':
            handleCreateUsuario($pdo);
            break;
        case 'PUT':
            handleUpdateUsuario($pdo);
            break;
        case 'DELETE':
            handleDeleteUsuario($pdo, $currentAdminId);
            break;
        default:
            sendJson(['success' => false, 'message' => 'Método no permitido.'], 405);
    }
} catch (Throwable $e) {
    sendJson([
        'success' => false,
        'message' => 'Error en el servidor: ' . $e->getMessage(),
    ], 500);
}

function handleGetUsuarios(PDO $pdo): void
{
    $stmt = $pdo->prepare('
        SELECT
            u.id_usuario,
            u.nombre_completo,
            u.usuario,
            u.id_rol,
            r.nombre_rol AS rol,
            u.estado
        FROM usuarios u
        INNER JOIN roles r ON u.id_rol = r.id_rol
        ORDER BY u.estado DESC, u.id_rol ASC, u.id_usuario ASC
    ');
    $stmt->execute();
    $rows = $stmt->fetchAll();

    foreach ($rows as &$row) {
        $row['id_usuario'] = (int) $row['id_usuario'];
        $row['id_rol']     = (int) $row['id_rol'];
        $row['estado']     = (int) $row['estado'];
    }
    unset($row);

    $rolesStmt = $pdo->prepare('SELECT id_rol, nombre_rol FROM roles ORDER BY id_rol ASC');
    $rolesStmt->execute();
    $roles = $rolesStmt->fetchAll();
    foreach ($roles as &$role) {
        $role['id_rol'] = (int) $role['id_rol'];
    }
    unset($role);

    sendJson([
        'success' => true,
        'data'    => $rows,
        'roles'   => $roles,
    ]);
}

function handleCreateUsuario(PDO $pdo): void
{
    $input = getJsonInput();
    $nombre   = trim((string) ($input['nombre_completo'] ?? ''));
    $usuario  = trim((string) ($input['usuario'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $idRol    = isset($input['id_rol']) ? (int) $input['id_rol'] : 2;
    $estado   = isset($input['estado']) ? (int) $input['estado'] : 1;

    if ($nombre === '' || $usuario === '' || $password === '' || $idRol <= 0) {
        sendJson([
            'success' => false,
            'message' => 'Completa nombre completo, usuario, contraseña y rol.',
        ], 400);
    }

    $dupStmt = $pdo->prepare('SELECT id_usuario FROM usuarios WHERE usuario = :usuario LIMIT 1');
    $dupStmt->execute([':usuario' => $usuario]);
    if ($dupStmt->fetch()) {
        sendJson([
            'success' => false,
            'message' => "El nombre de usuario '{$usuario}' ya está registrado.",
        ], 409);
    }

    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

    $stmt = $pdo->prepare('
        INSERT INTO usuarios (nombre_completo, usuario, password, id_rol, estado)
        VALUES (:nombre, :usuario, :password, :id_rol, :estado)
    ');
    $stmt->execute([
        ':nombre'   => $nombre,
        ':usuario'  => $usuario,
        ':password' => $hashedPassword,
        ':id_rol'   => $idRol,
        ':estado'   => $estado ? 1 : 0,
    ]);

    sendJson([
        'success' => true,
        'message' => 'Usuario creado correctamente.',
        'data'    => [
            'id_usuario'      => (int) $pdo->lastInsertId(),
            'nombre_completo' => $nombre,
            'usuario'         => $usuario,
            'id_rol'          => $idRol,
            'estado'          => $estado ? 1 : 0,
        ],
    ], 201);
}

function handleUpdateUsuario(PDO $pdo): void
{
    $input = getJsonInput();
    $idUsuario = isset($input['id_usuario']) ? (int) $input['id_usuario'] : 0;
    $nombre    = trim((string) ($input['nombre_completo'] ?? ''));
    $usuario   = trim((string) ($input['usuario'] ?? ''));
    $password  = (string) ($input['password'] ?? '');
    $idRol     = isset($input['id_rol']) ? (int) $input['id_rol'] : 2;
    $estado    = isset($input['estado']) ? (int) $input['estado'] : 1;

    if ($idUsuario <= 0 || $nombre === '' || $usuario === '' || $idRol <= 0) {
        sendJson([
            'success' => false,
            'message' => 'Datos inválidos para actualizar el usuario.',
        ], 400);
    }

    $dupStmt = $pdo->prepare('SELECT id_usuario FROM usuarios WHERE usuario = :usuario AND id_usuario <> :id LIMIT 1');
    $dupStmt->execute([':usuario' => $usuario, ':id' => $idUsuario]);
    if ($dupStmt->fetch()) {
        sendJson([
            'success' => false,
            'message' => "El nombre de usuario '{$usuario}' ya pertenece a otra cuenta.",
        ], 409);
    }

    if (trim($password) !== '') {
        $stmt = $pdo->prepare('
            UPDATE usuarios
            SET nombre_completo = :nombre,
                usuario = :usuario,
                password = :password,
                id_rol = :id_rol,
                estado = :estado
            WHERE id_usuario = :id
        ');
        $stmt->execute([
            ':nombre'   => $nombre,
            ':usuario'  => $usuario,
            ':password' => password_hash($password, PASSWORD_DEFAULT),
            ':id_rol'   => $idRol,
            ':estado'   => $estado ? 1 : 0,
            ':id'       => $idUsuario,
        ]);
    } else {
        $stmt = $pdo->prepare('
            UPDATE usuarios
            SET nombre_completo = :nombre,
                usuario = :usuario,
                id_rol = :id_rol,
                estado = :estado
            WHERE id_usuario = :id
        ');
        $stmt->execute([
            ':nombre'  => $nombre,
            ':usuario' => $usuario,
            ':id_rol'  => $idRol,
            ':estado'  => $estado ? 1 : 0,
            ':id'      => $idUsuario,
        ]);
    }

    sendJson([
        'success' => true,
        'message' => 'Usuario actualizado correctamente.',
    ]);
}

function handleDeleteUsuario(PDO $pdo, int $currentAdminId): void
{
    $input = getJsonInput();
    $idUsuario = isset($_GET['id_usuario'])
        ? (int) $_GET['id_usuario']
        : (isset($input['id_usuario']) ? (int) $input['id_usuario'] : 0);

    if ($idUsuario <= 0) {
        sendJson(['success' => false, 'message' => 'Se requiere id_usuario válido.'], 400);
    }

    if ($currentAdminId > 0 && $idUsuario === $currentAdminId) {
        sendJson([
            'success' => false,
            'message' => 'No puedes eliminar o desactivar tu propia cuenta de Administrador activa.',
        ], 400);
    }

    $refStmt = $pdo->prepare('SELECT COUNT(*) AS total FROM pedidos WHERE id_usuario = :id');
    $refStmt->execute([':id' => $idUsuario]);
    $refCount = (int) ($refStmt->fetch()['total'] ?? 0);

    if ($refCount > 0) {
        $stmt = $pdo->prepare('UPDATE usuarios SET estado = 0 WHERE id_usuario = :id');
        $stmt->execute([':id' => $idUsuario]);
        sendJson([
            'success'      => true,
            'soft_deleted' => true,
            'message'      => 'El usuario tiene pedidos registrados, por lo que fue desactivado.',
        ]);
    }

    $stmt = $pdo->prepare('DELETE FROM usuarios WHERE id_usuario = :id');
    $stmt->execute([':id' => $idUsuario]);

    sendJson([
        'success'      => true,
        'soft_deleted' => false,
        'message'      => 'Usuario eliminado correctamente.',
    ]);
}

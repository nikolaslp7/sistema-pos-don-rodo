<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(['success' => false, 'message' => 'Método no permitido. Usa POST.'], 405);
}

$input = getJsonInput();
$usuario = trim((string) ($input['usuario'] ?? ''));
$password = (string) ($input['password'] ?? '');

if ($usuario === '' || $password === '') {
    sendJson([
        'success' => false,
        'message' => 'Debes ingresar usuario y contraseña.',
    ], 400);
}

try {
    $pdo = getDBConnection();
    $stmt = $pdo->prepare('
        SELECT
            u.id_usuario,
            u.nombre_completo,
            u.usuario,
            u.password,
            u.id_rol,
            r.nombre_rol AS rol
        FROM usuarios u
        INNER JOIN roles r ON u.id_rol = r.id_rol
        WHERE u.usuario = :usuario AND u.estado = 1
        LIMIT 1
    ');
    $stmt->execute([':usuario' => $usuario]);
    $user = $stmt->fetch();

    if (!$user) {
        sendJson([
            'success' => false,
            'message' => 'Usuario o contraseña incorrectos, o cuenta inactiva.',
        ], 401);
    }

    $storedPassword = (string) $user['password'];
    $valid = password_verify($password, $storedPassword) || hash_equals($storedPassword, $password);

    if (!$valid) {
        sendJson([
            'success' => false,
            'message' => 'Usuario o contraseña incorrectos.',
        ], 401);
    }

    sendJson([
        'success' => true,
        'user' => [
            'id_usuario'      => (int) $user['id_usuario'],
            'nombre_completo' => $user['nombre_completo'],
            'usuario'         => $user['usuario'],
            'id_rol'          => (int) $user['id_rol'],
            'rol'             => $user['rol'],
        ],
    ]);
} catch (Throwable $e) {
    sendJson([
        'success' => false,
        'message' => 'Error al iniciar sesión: ' . $e->getMessage(),
    ], 500);
}

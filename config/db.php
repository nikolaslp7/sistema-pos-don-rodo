<?php
declare(strict_types=1);

date_default_timezone_set('America/Lima');

// Cabeceras CORS completas
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-User-Id, X-User-Role');
header('Access-Control-Expose-Headers: Content-Disposition');

// Manejo de peticiones preflight OPTIONS
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if (!defined('SKIP_JSON_HEADER')) {
    header('Content-Type: application/json; charset=UTF-8');
}

function getDBConnection(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $host = 'localhost';
    $db   = 'bd_donrodo';
    $user = 'root';
    $pass = '';
    $dsn  = "mysql:host={$host};dbname={$db};charset=utf8mb4";

    try {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET NAMES utf8mb4");
        return $pdo;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Error de conexión a la base de datos: ' . $e->getMessage(),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

function sendJson(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function getJsonInput(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function requireAdmin(PDO $pdo): int
{
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $normalized = [];
    foreach ($headers as $k => $v) {
        $normalized[strtolower($k)] = $v;
    }

    $userId = $normalized['x-user-id'] ?? ($_GET['admin_id'] ?? null);
    $userRole = $normalized['x-user-role'] ?? null;

    if ($userId !== null && is_numeric($userId)) {
        $stmt = $pdo->prepare('
            SELECT u.id_usuario, r.nombre_rol
            FROM usuarios u
            INNER JOIN roles r ON u.id_rol = r.id_rol
            WHERE u.id_usuario = :id AND u.estado = 1
            LIMIT 1
        ');
        $stmt->execute([':id' => (int) $userId]);
        $row = $stmt->fetch();
        if ($row && strtolower($row['nombre_rol']) === 'administrador') {
            return (int) $row['id_usuario'];
        }
        sendJson([
            'success' => false,
            'message' => 'Acceso denegado: se requiere rol de Administrador.',
        ], 403);
    }

    if ($userRole !== null && strtolower(trim((string) $userRole)) === 'administrador') {
        return 0;
    }

    sendJson([
        'success' => false,
        'message' => 'Acceso restringido solo para usuarios con rol Administrador.',
    ], 403);
}

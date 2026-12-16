<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$method = $_SERVER['REQUEST_METHOD'];
$pdo = getDBConnection();

try {
    switch ($method) {
        case 'GET':
            handleGetPlatos($pdo);
            break;
        case 'POST':
            handleCreatePlato($pdo);
            break;
        case 'PUT':
            handleUpdatePlato($pdo);
            break;
        case 'DELETE':
            handleDeletePlato($pdo);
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

function handleGetPlatos(PDO $pdo): void
{
    $soloActivos = isset($_GET['activos']) && (string) $_GET['activos'] === '1';

    $sql = 'SELECT id_plato, nombre_plato, categoria, precio, stock, estado FROM platos';
    if ($soloActivos) {
        $sql .= ' WHERE estado = 1';
    }
    $sql .= ' ORDER BY estado DESC, categoria ASC, nombre_plato ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    foreach ($rows as &$row) {
        $row['id_plato'] = (int) $row['id_plato'];
        $row['precio']   = (float) $row['precio'];
        $row['stock']    = (int) $row['stock'];
        $row['estado']   = (int) $row['estado'];
    }
    unset($row);

    sendJson(['success' => true, 'data' => $rows]);
}

function handleCreatePlato(PDO $pdo): void
{
    $input = getJsonInput();
    $nombre    = trim((string) ($input['nombre_plato'] ?? ''));
    $categoria = trim((string) ($input['categoria'] ?? ''));
    $precio    = isset($input['precio']) ? (float) $input['precio'] : -1;
    $stock     = isset($input['stock']) ? (int) $input['stock'] : 0;
    $estado    = isset($input['estado']) ? (int) $input['estado'] : 1;

    if ($nombre === '' || $categoria === '' || $precio <= 0 || $stock < 0) {
        sendJson([
            'success' => false,
            'message' => 'Datos inválidos. Verifica nombre, categoría, precio (> 0) y stock (>= 0).',
        ], 400);
    }

    $stmt = $pdo->prepare('
        INSERT INTO platos (nombre_plato, categoria, precio, stock, estado)
        VALUES (:nombre, :categoria, :precio, :stock, :estado)
    ');
    $stmt->execute([
        ':nombre'    => $nombre,
        ':categoria' => $categoria,
        ':precio'    => round($precio, 2),
        ':stock'     => $stock,
        ':estado'    => $estado ? 1 : 0,
    ]);

    sendJson([
        'success' => true,
        'message' => 'Plato registrado correctamente en la carta.',
        'data'    => [
            'id_plato'     => (int) $pdo->lastInsertId(),
            'nombre_plato' => $nombre,
            'categoria'    => $categoria,
            'precio'       => round($precio, 2),
            'stock'        => $stock,
            'estado'       => $estado ? 1 : 0,
        ],
    ], 201);
}

function handleUpdatePlato(PDO $pdo): void
{
    $input = getJsonInput();
    $idPlato   = isset($input['id_plato']) ? (int) $input['id_plato'] : 0;
    $nombre    = trim((string) ($input['nombre_plato'] ?? ''));
    $categoria = trim((string) ($input['categoria'] ?? ''));
    $precio    = isset($input['precio']) ? (float) $input['precio'] : -1;
    $stock     = isset($input['stock']) ? (int) $input['stock'] : -1;
    $estado    = isset($input['estado']) ? (int) $input['estado'] : 1;

    if ($idPlato <= 0 || $nombre === '' || $categoria === '' || $precio <= 0 || $stock < 0) {
        sendJson([
            'success' => false,
            'message' => 'Datos inválidos para actualizar el plato.',
        ], 400);
    }

    $stmt = $pdo->prepare('
        UPDATE platos
        SET nombre_plato = :nombre,
            categoria = :categoria,
            precio = :precio,
            stock = :stock,
            estado = :estado
        WHERE id_plato = :id
    ');
    $stmt->execute([
        ':nombre'    => $nombre,
        ':categoria' => $categoria,
        ':precio'    => round($precio, 2),
        ':stock'     => $stock,
        ':estado'    => $estado ? 1 : 0,
        ':id'        => $idPlato,
    ]);

    sendJson([
        'success' => true,
        'message' => 'Plato actualizado correctamente.',
    ]);
}

function handleDeletePlato(PDO $pdo): void
{
    $input = getJsonInput();
    $idPlato = isset($_GET['id_plato'])
        ? (int) $_GET['id_plato']
        : (isset($input['id_plato']) ? (int) $input['id_plato'] : 0);

    if ($idPlato <= 0) {
        sendJson(['success' => false, 'message' => 'Se requiere id_plato válido.'], 400);
    }

    $refStmt = $pdo->prepare('SELECT COUNT(*) AS total FROM pedidos WHERE id_plato = :id');
    $refStmt->execute([':id' => $idPlato]);
    $refCount = (int) ($refStmt->fetch()['total'] ?? 0);

    if ($refCount > 0) {
        $stmt = $pdo->prepare('UPDATE platos SET estado = 0 WHERE id_plato = :id');
        $stmt->execute([':id' => $idPlato]);
        sendJson([
            'success'      => true,
            'soft_deleted' => true,
            'message'      => 'El plato tiene pedidos históricos, por lo que fue desactivado de la carta.',
        ]);
    }

    $stmt = $pdo->prepare('DELETE FROM platos WHERE id_plato = :id');
    $stmt->execute([':id' => $idPlato]);

    sendJson([
        'success'      => true,
        'soft_deleted' => false,
        'message'      => 'Plato eliminado correctamente de la carta.',
    ]);
}

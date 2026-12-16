<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$method = $_SERVER['REQUEST_METHOD'];
$pdo = getDBConnection();

try {
    switch ($method) {
        case 'GET':
            handleGetPedidos($pdo);
            break;
        case 'POST':
            handleCreatePedido($pdo);
            break;
        case 'PUT':
            handleUpdatePedido($pdo);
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

function handleGetPedidos(PDO $pdo): void
{
    $where = [];
    $params = [];

    if (!empty($_GET['fecha'])) {
        $where[] = 'p.fecha = :fecha';
        $params[':fecha'] = trim((string) $_GET['fecha']);
    } elseif (!empty($_GET['mes'])) {
        $where[] = "DATE_FORMAT(p.fecha, '%Y-%m') = :mes";
        $params[':mes'] = trim((string) $_GET['mes']);
    }

    if (!empty($_GET['id_usuario']) && is_numeric($_GET['id_usuario'])) {
        $where[] = 'p.id_usuario = :id_usuario';
        $params[':id_usuario'] = (int) $_GET['id_usuario'];
    }

    if (!empty($_GET['estado'])) {
        $where[] = 'p.estado_pedido = :estado';
        $params[':estado'] = trim((string) $_GET['estado']);
    }

    $sql = '
        SELECT
            p.id_pedido,
            p.mesa,
            p.id_usuario,
            u.nombre_completo AS mesero,
            p.id_plato,
            pl.nombre_plato,
            pl.categoria,
            pl.precio,
            p.cantidad,
            p.subtotal,
            p.fecha,
            p.hora,
            p.estado_pedido
        FROM pedidos p
        INNER JOIN usuarios u ON p.id_usuario = u.id_usuario
        INNER JOIN platos pl ON p.id_plato = pl.id_plato
    ';

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $sql .= ' ORDER BY p.fecha DESC, p.hora DESC, p.id_pedido DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    foreach ($rows as &$row) {
        $row['id_pedido']  = (int) $row['id_pedido'];
        $row['id_usuario'] = (int) $row['id_usuario'];
        $row['id_plato']   = (int) $row['id_plato'];
        $row['cantidad']   = (int) $row['cantidad'];
        $row['precio']     = (float) $row['precio'];
        $row['subtotal']   = (float) $row['subtotal'];
    }
    unset($row);

    sendJson([
        'success'      => true,
        'data'         => $rows,
        'server_date'  => date('Y-m-d'),
        'server_month' => date('Y-m'),
    ]);
}

function handleCreatePedido(PDO $pdo): void
{
    $input = getJsonInput();
    $mesa = trim((string) ($input['mesa'] ?? ''));
    $idUsuario = isset($input['id_usuario']) ? (int) $input['id_usuario'] : 0;
    $items = $input['items'] ?? null;

    // Compatibilidad si se envía un solo plato sin array items
    if ($items === null && isset($input['id_plato'])) {
        $items = [[
            'id_plato' => $input['id_plato'],
            'cantidad' => $input['cantidad'] ?? 1,
            'subtotal' => $input['subtotal'] ?? null,
        ]];
    }

    if ($mesa === '' || $idUsuario <= 0 || !is_array($items) || count($items) === 0) {
        sendJson([
            'success' => false,
            'message' => 'Datos incompletos. Se requiere mesa, id_usuario y al menos un plato en items.',
        ], 400);
    }

    // Validar que el usuario exista y esté activo
    $userStmt = $pdo->prepare('SELECT id_usuario, nombre_completo FROM usuarios WHERE id_usuario = :id AND estado = 1 LIMIT 1');
    $userStmt->execute([':id' => $idUsuario]);
    $usuario = $userStmt->fetch();
    if (!$usuario) {
        sendJson(['success' => false, 'message' => 'El mesero/usuario especificado no existe o está inactivo.'], 400);
    }

    $fecha = date('Y-m-d');
    $hora  = date('H:i:s');
    $estado = 'En Cocina';

    $pdo->beginTransaction();
    try {
        $platoStmt = $pdo->prepare('SELECT id_plato, nombre_plato, precio, stock FROM platos WHERE id_plato = :id AND estado = 1 LIMIT 1');
        $insertStmt = $pdo->prepare('
            INSERT INTO pedidos (mesa, id_usuario, id_plato, cantidad, subtotal, fecha, hora, estado_pedido)
            VALUES (:mesa, :id_usuario, :id_plato, :cantidad, :subtotal, :fecha, :hora, :estado_pedido)
        ');
        $stockStmt = $pdo->prepare('
            UPDATE platos SET stock = GREATEST(stock - :cantidad, 0) WHERE id_plato = :id_plato
        ');

        $createdItems = [];
        $total = 0.0;

        foreach ($items as $item) {
            $idPlato  = isset($item['id_plato']) ? (int) $item['id_plato'] : 0;
            $cantidad = isset($item['cantidad']) ? (int) $item['cantidad'] : 0;

            if ($idPlato <= 0 || $cantidad <= 0) {
                throw new InvalidArgumentException('Cada plato debe tener un id_plato válido y cantidad mayor a 0.');
            }

            $platoStmt->execute([':id' => $idPlato]);
            $plato = $platoStmt->fetch();
            if (!$plato) {
                throw new InvalidArgumentException("El plato con ID {$idPlato} no existe o no está disponible.");
            }

            if ((int) $plato['stock'] < $cantidad) {
                throw new InvalidArgumentException("Stock insuficiente para {$plato['nombre_plato']} (disponible: {$plato['stock']}).");
            }

            $precioUnitario = (float) $plato['precio'];
            $subtotal = isset($item['subtotal']) && is_numeric($item['subtotal']) && (float) $item['subtotal'] > 0
                ? round((float) $item['subtotal'], 2)
                : round($precioUnitario * $cantidad, 2);

            $insertStmt->execute([
                ':mesa'          => $mesa,
                ':id_usuario'    => $idUsuario,
                ':id_plato'      => $idPlato,
                ':cantidad'      => $cantidad,
                ':subtotal'      => $subtotal,
                ':fecha'         => $fecha,
                ':hora'          => $hora,
                ':estado_pedido' => $estado,
            ]);

            $idPedido = (int) $pdo->lastInsertId();

            $stockStmt->execute([
                ':cantidad' => $cantidad,
                ':id_plato' => $idPlato,
            ]);

            $total += $subtotal;
            $createdItems[] = [
                'id_pedido'    => $idPedido,
                'id_plato'     => $idPlato,
                'nombre_plato' => $plato['nombre_plato'],
                'precio'       => $precioUnitario,
                'cantidad'     => $cantidad,
                'subtotal'     => $subtotal,
            ];
        }

        $pdo->commit();

        sendJson([
            'success' => true,
            'message' => 'Pedido registrado correctamente y enviado a cocina.',
            'data'    => [
                'mesa'          => $mesa,
                'id_usuario'    => $idUsuario,
                'mesero'        => $usuario['nombre_completo'],
                'fecha'         => $fecha,
                'hora'          => $hora,
                'estado_pedido' => $estado,
                'total'         => round($total, 2),
                'items'         => $createdItems,
            ],
        ], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $code = $e instanceof InvalidArgumentException ? 400 : 500;
        sendJson([
            'success' => false,
            'message' => $e->getMessage(),
        ], $code);
    }
}

function handleUpdatePedido(PDO $pdo): void
{
    $input = getJsonInput();
    $estado = trim((string) ($input['estado_pedido'] ?? ''));
    $allowedStates = ['En Cocina', 'Pagado', 'Anulado', 'Cancelado'];

    if (!in_array($estado, $allowedStates, true)) {
        sendJson([
            'success' => false,
            'message' => 'Estado inválido. Valores permitidos: En Cocina, Pagado, Anulado, Cancelado.',
        ], 400);
    }

    if (isset($input['ids']) && is_array($input['ids']) && count($input['ids']) > 0) {
        $ids = array_values(array_filter(array_map('intval', $input['ids']), fn($v) => $v > 0));
        if (count($ids) === 0) {
            sendJson(['success' => false, 'message' => 'IDs de pedidos inválidos.'], 400);
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("UPDATE pedidos SET estado_pedido = ? WHERE id_pedido IN ({$placeholders})");
        $stmt->execute(array_merge([$estado], $ids));

        sendJson([
            'success' => true,
            'message' => 'Pedidos actualizados correctamente.',
            'updated' => $stmt->rowCount(),
        ]);
    }

    $idPedido = isset($input['id_pedido']) ? (int) $input['id_pedido'] : 0;
    if ($idPedido <= 0) {
        sendJson(['success' => false, 'message' => 'Se requiere id_pedido válido.'], 400);
    }

    $stmt = $pdo->prepare('UPDATE pedidos SET estado_pedido = :estado WHERE id_pedido = :id');
    $stmt->execute([
        ':estado' => $estado,
        ':id'     => $idPedido,
    ]);

    if ($stmt->rowCount() === 0) {
        $check = $pdo->prepare('SELECT id_pedido FROM pedidos WHERE id_pedido = :id');
        $check->execute([':id' => $idPedido]);
        if (!$check->fetch()) {
            sendJson(['success' => false, 'message' => 'Pedido no encontrado.'], 404);
        }
    }

    sendJson([
        'success' => true,
        'message' => "Pedido #{$idPedido} marcado como {$estado}.",
    ]);
}

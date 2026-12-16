<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$method = $_SERVER['REQUEST_METHOD'];
$pdo = getDBConnection();

try {
    switch ($method) {
        case 'GET':
            handleGetIncidencias($pdo);
            break;
        case 'POST':
            handleCreateIncidencia($pdo);
            break;
        default:
            sendJson(['success' => false, 'message' => 'Método no permitido. Usa GET o POST.'], 405);
    }
} catch (Throwable $e) {
    sendJson([
        'success' => false,
        'message' => 'Error en el servidor: ' . $e->getMessage(),
    ], 500);
}

function handleGetIncidencias(PDO $pdo): void
{
    $where = [];
    $params = [];

    if (!empty($_GET['fecha'])) {
        $where[] = 'i.fecha = :fecha';
        $params[':fecha'] = trim((string) $_GET['fecha']);
    } elseif (!empty($_GET['mes'])) {
        $where[] = "DATE_FORMAT(i.fecha, '%Y-%m') = :mes";
        $params[':mes'] = trim((string) $_GET['mes']);
    }

    if (!empty($_GET['id_usuario']) && is_numeric($_GET['id_usuario'])) {
        $where[] = 'i.id_usuario = :id_usuario';
        $params[':id_usuario'] = (int) $_GET['id_usuario'];
    }

    $sql = '
        SELECT
            i.id_incidencia,
            i.id_pedido,
            i.id_usuario,
            i.tipo_incidencia,
            i.motivo_detalle,
            i.monto_afectado,
            i.fecha,
            i.hora,
            p.mesa,
            p.cantidad,
            p.subtotal,
            p.estado_pedido,
            pl.nombre_plato,
            u.nombre_completo AS reportado_por
        FROM incidencias i
        INNER JOIN pedidos p ON i.id_pedido = p.id_pedido
        INNER JOIN platos pl ON p.id_plato = pl.id_plato
        INNER JOIN usuarios u ON i.id_usuario = u.id_usuario
    ';

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $sql .= ' ORDER BY i.fecha DESC, i.hora DESC, i.id_incidencia DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    foreach ($rows as &$row) {
        $row['id_incidencia']  = (int) $row['id_incidencia'];
        $row['id_pedido']      = (int) $row['id_pedido'];
        $row['id_usuario']     = (int) $row['id_usuario'];
        $row['cantidad']       = (int) $row['cantidad'];
        $row['subtotal']       = (float) $row['subtotal'];
        $row['monto_afectado'] = (float) $row['monto_afectado'];
    }
    unset($row);

    sendJson([
        'success'      => true,
        'data'         => $rows,
        'server_date'  => date('Y-m-d'),
        'server_month' => date('Y-m'),
    ]);
}

function handleCreateIncidencia(PDO $pdo): void
{
    $input = getJsonInput();

    $idPedido       = isset($input['id_pedido']) ? (int) $input['id_pedido'] : 0;
    $idUsuario      = isset($input['id_usuario']) ? (int) $input['id_usuario'] : 0;
    $tipoIncidencia = trim((string) ($input['tipo_incidencia'] ?? ''));
    $motivoDetalle  = trim((string) ($input['motivo_detalle'] ?? ''));
    $montoAfectado  = isset($input['monto_afectado']) && is_numeric($input['monto_afectado'])
        ? round((float) $input['monto_afectado'], 2)
        : null;

    // Fallback a cabecera X-User-Id si no llegó id_usuario en el body
    if ($idUsuario <= 0 && isset($_SERVER['HTTP_X_USER_ID']) && is_numeric($_SERVER['HTTP_X_USER_ID'])) {
        $idUsuario = (int) $_SERVER['HTTP_X_USER_ID'];
    }

    if ($idPedido <= 0 || $idUsuario <= 0 || $tipoIncidencia === '' || $motivoDetalle === '') {
        sendJson([
            'success' => false,
            'message' => 'Datos incompletos. Se requiere pedido, usuario, tipo de incidencia y motivo detallado.',
        ], 400);
    }

    if (mb_strlen($tipoIncidencia) > 60) {
        $tipoIncidencia = mb_substr($tipoIncidencia, 0, 60);
    }
    if (mb_strlen($motivoDetalle) > 255) {
        $motivoDetalle = mb_substr($motivoDetalle, 0, 255);
    }

    $fecha = date('Y-m-d');
    $hora  = date('H:i:s');

    $pdo->beginTransaction();
    try {
        // Verificar pedido y bloquear fila durante la transacción
        $pedidoStmt = $pdo->prepare('
            SELECT p.id_pedido, p.mesa, p.cantidad, p.subtotal, p.estado_pedido, pl.nombre_plato
            FROM pedidos p
            INNER JOIN platos pl ON p.id_plato = pl.id_plato
            WHERE p.id_pedido = :id_pedido
            LIMIT 1
            FOR UPDATE
        ');
        $pedidoStmt->execute([':id_pedido' => $idPedido]);
        $pedido = $pedidoStmt->fetch();

        if (!$pedido) {
            throw new InvalidArgumentException("El pedido #{$idPedido} no existe.");
        }

        if ($pedido['estado_pedido'] === 'Anulado') {
            throw new InvalidArgumentException("El pedido #{$idPedido} ya se encuentra anulado.");
        }

        // Verificar usuario activo
        $userStmt = $pdo->prepare('
            SELECT id_usuario, nombre_completo
            FROM usuarios
            WHERE id_usuario = :id_usuario AND estado = 1
            LIMIT 1
        ');
        $userStmt->execute([':id_usuario' => $idUsuario]);
        $usuario = $userStmt->fetch();

        if (!$usuario) {
            throw new InvalidArgumentException('El usuario que reporta la incidencia no existe o está inactivo.');
        }

        $montoFinal = ($montoAfectado !== null && $montoAfectado >= 0)
            ? $montoAfectado
            : round((float) $pedido['subtotal'], 2);

        // 1. Insertar registro en incidencias
        $insertStmt = $pdo->prepare('
            INSERT INTO incidencias (id_pedido, id_usuario, tipo_incidencia, motivo_detalle, monto_afectado, fecha, hora)
            VALUES (:id_pedido, :id_usuario, :tipo_incidencia, :motivo_detalle, :monto_afectado, :fecha, :hora)
        ');
        $insertStmt->execute([
            ':id_pedido'       => $idPedido,
            ':id_usuario'      => $idUsuario,
            ':tipo_incidencia' => $tipoIncidencia,
            ':motivo_detalle'  => $motivoDetalle,
            ':monto_afectado'  => $montoFinal,
            ':fecha'           => $fecha,
            ':hora'            => $hora,
        ]);

        $idIncidencia = (int) $pdo->lastInsertId();

        // 2. Actualizar estado del pedido a 'Anulado'
        $updateStmt = $pdo->prepare("
            UPDATE pedidos
            SET estado_pedido = 'Anulado'
            WHERE id_pedido = :id_pedido
        ");
        $updateStmt->execute([':id_pedido' => $idPedido]);

        $pdo->commit();

        sendJson([
            'success' => true,
            'message' => "Incidencia #{$idIncidencia} registrada y pedido #{$idPedido} marcado como Anulado.",
            'data'    => [
                'id_incidencia'   => $idIncidencia,
                'id_pedido'       => $idPedido,
                'id_usuario'      => $idUsuario,
                'reportado_por'   => $usuario['nombre_completo'],
                'mesa'            => $pedido['mesa'],
                'nombre_plato'    => $pedido['nombre_plato'],
                'cantidad'        => (int) $pedido['cantidad'],
                'subtotal'        => (float) $pedido['subtotal'],
                'tipo_incidencia' => $tipoIncidencia,
                'motivo_detalle'  => $motivoDetalle,
                'monto_afectado'  => $montoFinal,
                'fecha'           => $fecha,
                'hora'            => $hora,
                'estado_pedido'   => 'Anulado',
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

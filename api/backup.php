<?php
declare(strict_types=1);

define('SKIP_JSON_HEADER', true);
require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Content-Type: application/json; charset=UTF-8');
    sendJson(['success' => false, 'message' => 'Método no permitido. Usa GET.'], 405);
}

$pdo = getDBConnection();

// Validar permisos de administrador si se proporcionan cabeceras o parámetro
if (isset($_GET['admin_id']) || isset($_SERVER['HTTP_X_USER_ID']) || isset($_SERVER['HTTP_X_USER_ROLE'])) {
    requireAdmin($pdo);
}

try {
    $tables = ['roles', 'usuarios', 'platos', 'pedidos', 'incidencias'];
    $timestamp = date('Y-m-d_H-i-s');
    $filename = "backup_bd_donrodo_{$timestamp}.sql";

    $sqlDump  = "-- ============================================================\n";
    $sqlDump .= "-- Respaldo de Base de Datos: bd_donrodo\n";
    $sqlDump .= "-- Restaurante Don Rodo - Sabor Criollo & Brasas (SJM)\n";
    $sqlDump .= "-- Generado: " . date('Y-m-d H:i:s') . " (America/Lima)\n";
    $sqlDump .= "-- ============================================================\n\n";
    $sqlDump .= "CREATE DATABASE IF NOT EXISTS `bd_donrodo` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n";
    $sqlDump .= "USE `bd_donrodo`;\n\n";
    $sqlDump .= "SET FOREIGN_KEY_CHECKS = 0;\n";
    $sqlDump .= "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n";

    foreach ($tables as $table) {
        $createStmt = $pdo->query("SHOW CREATE TABLE `{$table}`");
        $createRow = $createStmt->fetch(PDO::FETCH_ASSOC);
        if (!$createRow) {
            continue;
        }

        $sqlDump .= "-- ------------------------------------------------------------\n";
        $sqlDump .= "-- Estructura de tabla para `{$table}`\n";
        $sqlDump .= "-- ------------------------------------------------------------\n";
        $sqlDump .= "DROP TABLE IF EXISTS `{$table}`;\n";
        $sqlDump .= $createRow['Create Table'] . ";\n\n";

        $rowsStmt = $pdo->query("SELECT * FROM `{$table}`");
        $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($rows) > 0) {
            $sqlDump .= "-- Datos de la tabla `{$table}`\n";
            $columns = array_keys($rows[0]);
            $colList = '`' . implode('`, `', $columns) . '`';

            foreach ($rows as $row) {
                $values = [];
                foreach ($columns as $col) {
                    $val = $row[$col];
                    if ($val === null) {
                        $values[] = 'NULL';
                    } else {
                        $values[] = $pdo->quote((string) $val);
                    }
                }
                $sqlDump .= "INSERT INTO `{$table}` ({$colList}) VALUES (" . implode(', ', $values) . ");\n";
            }
            $sqlDump .= "\n";
        }
    }

    $sqlDump .= "SET FOREIGN_KEY_CHECKS = 1;\n";

    header('Content-Type: application/sql; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($sqlDump));
    echo $sqlDump;
    exit;
} catch (Throwable $e) {
    header('Content-Type: application/json; charset=UTF-8');
    sendJson([
        'success' => false,
        'message' => 'Error al generar el respaldo SQL: ' . $e->getMessage(),
    ], 500);
}

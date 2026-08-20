<?php
/**
 * API: Listar movimientos de un cliente O buscar uno por ID
 * GET: cliente_id  → lista los últimos 50 movimientos del cliente
 * GET: movimiento_id + cliente_id → busca uno específico
 */
ob_start(); // Capturar cualquier output accidental antes del JSON

require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';

ob_clean(); // Descartar cualquier output de auth/db

header('Content-Type: application/json');

if (!is_logged_in()) {
    echo json_encode(['ok' => false, 'error' => 'Sesión no iniciada.']);
    exit;
}

$movimiento_id = intval($_GET['movimiento_id'] ?? 0);
$cliente_id    = intval($_GET['cliente_id'] ?? 0);

// Query base compartida
$sql_base = "
    SELECT 
        m.id,
        m.tipo,
        m.cantidad,
        m.cantidad_revisada,
        m.estado,
        m.observaciones,
        m.fecha,
        m.fecha_creacion,
        m.stock_id,
        m.lugar_id,
        m.lote AS lote_movimiento,
        m.fecha_ingreso AS f_ingreso_movimiento,
        m.fecha_vencimiento AS f_vencimiento_movimiento,
        m.fecha_proxima_llegada AS f_llegada_movimiento,
        m.numero_documento_cliente,
        p.descripcion AS producto,
        COALESCE(m.producto_id, s.producto_id) AS producto_id,
        c.razon_social AS cliente,
        COALESCE(m.cliente_id, s.cliente_id) AS cliente_id_db,
        l.codigo AS lugar,
        d.nombre AS deposito,
        s.lote,
        s.fecha_vencimiento,
        u.username AS usuario
    FROM movimientos_stock m
    LEFT JOIN stock s ON m.stock_id = s.id
    LEFT JOIN productos p ON COALESCE(s.producto_id, m.producto_id) = p.id
    LEFT JOIN clientes c ON COALESCE(s.cliente_id, m.cliente_id) = c.id
    LEFT JOIN lugares l ON COALESCE(s.lugar_id, m.lugar_id) = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    LEFT JOIN usuarios u ON m.usuario_id = u.id
";

try {

    // Modo 1: Buscar movimiento específico por ID
    if ($movimiento_id > 0) {
        $stmt = $pdo->prepare($sql_base . " WHERE m.id = ?");
        $stmt->execute([$movimiento_id]);
        $mov = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$mov) {
            echo json_encode(['ok' => false, 'error' => "Movimiento #$movimiento_id no encontrado."]);
            exit;
        }

        // Validar pertenencia al cliente si se proporcionó
        if ($cliente_id > 0 && $mov['cliente_id_db'] != $cliente_id) {
            echo json_encode(['ok' => false, 'error' => 'El movimiento no pertenece al cliente indicado.']);
            exit;
        }

        // Historial de ediciones
        $stmt_hist = $pdo->prepare("
            SELECT e.*, u2.username AS admin_nombre
            FROM ediciones_movimiento e
            LEFT JOIN usuarios u2 ON e.admin_id = u2.id
            WHERE e.movimiento_id = ?
            ORDER BY e.fecha_edicion DESC
            LIMIT 10
        ");
        $stmt_hist->execute([$movimiento_id]);
        $historial = $stmt_hist->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['ok' => true, 'movimiento' => $mov, 'historial' => $historial]);
        exit;
    }

    // Modo 2: Listar movimientos del cliente (para armar el selector)
    if ($cliente_id > 0) {
        $stmt = $pdo->prepare($sql_base . "
            WHERE COALESCE(s.cliente_id, m.cliente_id) = ?
            ORDER BY m.fecha DESC, m.id DESC
            LIMIT 100
        ");
        $stmt->execute([$cliente_id]);
        $movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['ok' => true, 'movimientos' => $movimientos]);
        exit;
    }

    echo json_encode(['ok' => false, 'error' => 'Parámetros insuficientes.']);

} catch (PDOException $e) {
    echo json_encode(['ok' => false, 'error' => 'Error BD: ' . $e->getMessage()]);
}

<?php
header('Content-Type: application/json');
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';

// Esta API requiere una sesión activa de operador o admin
require_operador();

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'get_product':
        getProductByCode($pdo);
        break;
    case 'get_location':
        getLocationByCode($pdo);
        break;
    case 'get_stock_disponible':
        getStockDisponible($pdo);
        break;
    default:
        echo json_encode(['success' => false, 'error' => 'Acción no válida.']);
        break;
}

function getProductByCode($pdo) {
    $codigo = trim($_GET['codigo'] ?? '');

    if (empty($codigo)) {
        echo json_encode(['success' => false, 'error' => 'Código no proporcionado.']);
        return;
    }

    $stmt = $pdo->prepare("
        SELECT p.id, p.codigo, p.descripcion, p.cliente_id, c.razon_social AS cliente_nombre
        FROM productos p
        LEFT JOIN clientes c ON p.cliente_id = c.id
        WHERE p.codigo = ? OR (p.referencia_fabrica IS NOT NULL AND p.referencia_fabrica != '' AND p.referencia_fabrica = ?)
        ORDER BY CASE WHEN p.codigo = ? THEN 0 ELSE 1 END
        LIMIT 1
    ");
    $stmt->execute([$codigo, $codigo, $codigo]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$product) {
        echo json_encode(['success' => false, 'error' => 'Producto no encontrado.']);
        return;
    }

    if (empty($product['cliente_nombre'])) {
        echo json_encode([
            'success' => false,
            'error' => "El producto '{$product['descripcion']}' no tiene un cliente válido asociado."
        ]);
        return;
    }

    echo json_encode(['success' => true, 'product' => $product]);
}

function getLocationByCode($pdo) {
    $codigo = trim($_GET['codigo'] ?? '');

    if (empty($codigo)) {
        echo json_encode(['success' => false, 'error' => 'Código de ubicación no proporcionado.']);
        return;
    }

    $stmt = $pdo->prepare("
        SELECT l.id, l.codigo, l.descripcion, d.nombre AS deposito_nombre
        FROM lugares l
        JOIN depositos d ON l.deposito_id = d.id
        WHERE l.codigo = ?
    ");
    $stmt->execute([$codigo]);
    $location = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($location) {
        echo json_encode(['success' => true, 'location' => $location]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Ubicación no encontrada.']);
    }
}

function getStockDisponible($pdo) {
    $producto_id = intval($_GET['producto_id'] ?? 0);
    $lugar_id = intval($_GET['lugar_id'] ?? 0);

    if ($producto_id <= 0 || $lugar_id <= 0) {
        echo json_encode(['success' => false, 'error' => 'ID de producto y lugar son requeridos.']);
        return;
    }

    // Fecha de salida: por defecto hoy. Solo se ofrecen lotes ingresados hasta esa fecha.
    $fecha_error = null;
    $fecha_salida = normalizar_fecha_salida($_GET['fecha_salida'] ?? date('Y-m-d'), $fecha_error);
    if ($fecha_salida === null) {
        echo json_encode(['success' => false, 'error' => $fecha_error, 'stock_disponible' => 0]);
        return;
    }

    // Suma el stock físico de todos los lotes a la fecha de salida (descontando entregas parciales posteriores)
    $ep_sql_api = movimientos_entradas_posteriores_sql('s.id', 'ep');
    $stmt_fisico = $pdo->prepare("
        SELECT COALESCE(SUM(GREATEST(0, s.cantidad - COALESCE(({$ep_sql_api}), 0))), 0)
        FROM stock s
        WHERE s.producto_id = ? AND s.lugar_id = ? AND s.fecha_ingreso <= ?
    ");
    $stmt_fisico->execute([$fecha_salida, $producto_id, $lugar_id, $fecha_salida]);
    $stock_fisico = $stmt_fisico->fetchColumn() ?: 0;

    // Suma todas las reservas pendientes con signo real para esos lotes
    $signo_rsv = "(CASE WHEN m.tipo='salida' THEN -1 WHEN m.tipo='ajuste' AND m.observaciones LIKE '%(Ajuste -)%' THEN -1 WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Salida de origen%' OR m.observaciones LIKE '%Traslado Origen%') THEN -1 ELSE 0 END)";
    $stmt_pendientes = $pdo->prepare("
        SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad)) 
        FROM movimientos_stock m
        JOIN stock s ON m.stock_id = s.id
        WHERE s.producto_id = ? AND s.lugar_id = ?
        AND s.fecha_ingreso <= ?
        AND m.estado IN ('pendiente', 'revisado_operario')
        AND {$signo_rsv} = -1
    ");
    $stmt_pendientes->execute([$producto_id, $lugar_id, $fecha_salida]);
    $salidas_pendientes = $stmt_pendientes->fetchColumn() ?: 0;

    $stock_disponible = $stock_fisico - $salidas_pendientes;

    echo json_encode([
        'success' => true,
        'stock_fisico' => $stock_fisico,
        'stock_disponible' => $stock_disponible,
        'fecha_salida' => $fecha_salida
    ]);
}
?>
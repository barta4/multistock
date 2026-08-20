<?php
header('Content-Type: application/json');
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';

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
        SELECT p.id, p.descripcion, c.razon_social AS cliente_nombre
        FROM productos p
        JOIN clientes c ON p.cliente_id = c.id
        WHERE p.codigo = ?
    ");
    $stmt->execute([$codigo]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($product) {
        echo json_encode(['success' => true, 'product' => $product]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Producto no encontrado.']);
    }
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

    // Suma el stock físico de todos los lotes para ese producto y lugar
    $stmt_fisico = $pdo->prepare("SELECT SUM(cantidad) FROM stock WHERE producto_id = ? AND lugar_id = ?");
    $stmt_fisico->execute([$producto_id, $lugar_id]);
    $stock_fisico = $stmt_fisico->fetchColumn() ?: 0;

    // Suma todas las salidas pendientes para esos lotes
    $stmt_pendientes = $pdo->prepare("
        SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad)) 
        FROM movimientos_stock m
        JOIN stock s ON m.stock_id = s.id
        WHERE s.producto_id = ? AND s.lugar_id = ?
        AND m.tipo = 'salida' AND m.estado IN ('pendiente', 'revisado_operario')
    ");
    $stmt_pendientes->execute([$producto_id, $lugar_id]);
    $salidas_pendientes = $stmt_pendientes->fetchColumn() ?: 0;

    $stock_disponible = $stock_fisico - $salidas_pendientes;

    echo json_encode([
        'success' => true,
        'stock_fisico' => $stock_fisico,
        'stock_disponible' => $stock_disponible
    ]);
}
?>
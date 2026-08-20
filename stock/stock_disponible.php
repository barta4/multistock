<?php
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-cache, must-revalidate');

require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

// Verificar que sea una petición AJAX
if (!isset($_SERVER['HTTP_X_REQUESTED_WITH']) || strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) !== 'xmlhttprequest') {
    http_response_code(403); // Forbidden
    echo json_encode([
        'success' => false, 
        'error' => 'Acceso denegado. Este endpoint solo acepta peticiones AJAX.'
    ]);
    exit;
}

// Obtener y validar parámetros
$producto_id = isset($_GET['producto_id']) ? intval($_GET['producto_id']) : 0;
$cliente_id = isset($_GET['cliente_id']) ? intval($_GET['cliente_id']) : 0;
$lugar_id = isset($_GET['lugar_id']) ? intval($_GET['lugar_id']) : 0;

// Array para guardar toda la información de depuración
$debug_info = [
    'params_recibidos' => "producto_id=$producto_id, cliente_id=$cliente_id, lugar_id=$lugar_id",
    'pasos' => []
];

// Validar parámetros
if ($producto_id <= 0 || $cliente_id <= 0 || $lugar_id <= 0) {
    http_response_code(400); // Bad Request
    echo json_encode([
        'success' => false, 
        'error' => 'Parámetros inválidos',
        'stock_disponible' => 0, // Mantener consistencia en la respuesta
        'debug' => $debug_info
    ]);
    exit;
}

try {
    // --- PASO 1: Validar que el producto existe y pertenece al cliente ---
    // Primero verificar que el producto existe y pertenece al cliente
    $stmt_validacion = $pdo->prepare("
        SELECT id, descripcion, unidad, cliente_id
        FROM productos 
        WHERE id = ? AND cliente_id = ?
    ");
    $stmt_validacion->execute([$producto_id, $cliente_id]);
    $debug_info['pasos'][] = [
        'paso' => 'Validación Producto-Cliente',
        'sql' => $stmt_validacion->queryString,
        'params' => [$producto_id, $cliente_id]
    ];

    $producto_info = $stmt_validacion->fetch(PDO::FETCH_ASSOC);
    
    if (!$producto_info) {
        $debug_info['error_fatal'] = 'Producto no encontrado o no pertenece al cliente especificado.';
        echo json_encode([
            'success' => false, 
            'error' => 'Producto no encontrado o no pertenece al cliente',
            'stock_disponible' => 0,
            'debug' => $debug_info
        ]);
        exit;
    }

    // Consultar stock físico disponible
    $stmt_stock = $pdo->prepare("
        SELECT
            COALESCE(SUM(cantidad), 0) as stock_total,
            COUNT(*) as num_lotes
        FROM stock
        WHERE producto_id = ?
        AND cliente_id = ?
        AND lugar_id = ?
        AND cantidad > 0
    ");
    $stmt_stock->execute([$producto_id, $cliente_id, $lugar_id]);
    $debug_info['pasos'][] = [
        'paso' => 'Consulta Stock Físico',
        'sql' => $stmt_stock->queryString,
        'params' => [$producto_id, $cliente_id, $lugar_id]
    ];

    $resultado = $stmt_stock->fetch(PDO::FETCH_ASSOC);
    $stock_fisico = floatval($resultado['stock_total'] ?? 0);
    $num_lotes = intval($resultado['num_lotes'] ?? 0);
    $debug_info['resultado_stock_fisico'] = "Físico: $stock_fisico, Lotes: $num_lotes";

    // --- PASO 3: Consultar salidas pendientes de aprobación ---
    // Consultar salidas pendientes de aprobación (estados: pendiente, revisado_operario)
    $stmt_pendientes = $pdo->prepare("
        SELECT COALESCE(SUM(COALESCE(m.cantidad_revisada, m.cantidad)), 0) as salidas_pendientes
        FROM movimientos_stock m
        INNER JOIN stock s ON m.stock_id = s.id
        WHERE s.producto_id = ?
        AND s.cliente_id = ?
        AND s.lugar_id = ?
        AND m.tipo = 'salida'
        AND m.estado IN ('pendiente', 'revisado_operario')
    ");
    $stmt_pendientes->execute([$producto_id, $cliente_id, $lugar_id]);
    $debug_info['pasos'][] = [
        'paso' => 'Consulta Salidas Pendientes',
        'sql' => $stmt_pendientes->queryString,
        'params' => [$producto_id, $cliente_id, $lugar_id]
    ];

    $salidas_pendientes = floatval($stmt_pendientes->fetchColumn() ?? 0);
    $debug_info['resultado_salidas_pendientes'] = "Pendientes: $salidas_pendientes";

    // --- PASO 4: Calcular stock disponible REAL ---
    // Stock disponible REAL = Stock físico - Salidas pendientes
    $stock_disponible = $stock_fisico - $salidas_pendientes;
    $debug_info['calculo_final'] = "Disponible = $stock_fisico - $salidas_pendientes = $stock_disponible";

    // --- PASO 5: Obtener detalle de lotes con stock físico > 0 ---
    $stmt_lotes = $pdo->prepare("
        SELECT id, cantidad, lote, fecha_vencimiento, fecha_ingreso
        FROM stock 
        WHERE producto_id = ? 
        AND cliente_id = ? 
        AND lugar_id = ? 
        AND cantidad > 0
        ORDER BY 
            CASE WHEN fecha_vencimiento IS NULL THEN 1 ELSE 0 END,
            fecha_vencimiento ASC,
            fecha_ingreso ASC
    ");
    $stmt_lotes->execute([$producto_id, $cliente_id, $lugar_id]);
    $debug_info['pasos'][] = [
        'paso' => 'Consulta Detalle de Lotes',
        'sql' => $stmt_lotes->queryString,
        'params' => [$producto_id, $cliente_id, $lugar_id]
    ];
    $lotes_detalle = $stmt_lotes->fetchAll(PDO::FETCH_ASSOC);
    
    // --- PASO 6: Enviar respuesta JSON completa ---
    // Respuesta exitosa con información completa
    echo json_encode([
        'success' => true,
        'stock_disponible' => $stock_disponible,
        'stock_fisico' => $stock_fisico,
        'salidas_pendientes' => $salidas_pendientes,
        'producto' => $producto_info['descripcion'],
        'unidad' => $producto_info['unidad'] ?? 'unidades',
        'num_lotes' => $num_lotes,
        'lotes' => $lotes_detalle,
        'debug' => $debug_info // Incluir la traza de depuración
    ]);
    
} catch (PDOException $e) {
    http_response_code(500);
    $debug_info['error_fatal'] = "Error de base de datos: " . $e->getMessage();
    echo json_encode([
        'success' => false,
        'error' => 'Error de base de datos',
        'stock_disponible' => 0,
        'debug' => $debug_info
    ]);
} catch (Exception $e) {
    http_response_code(500);
    $debug_info['error_fatal'] = "Error interno: " . $e->getMessage();
    echo json_encode([
        'success' => false,
        'error' => 'Error interno del servidor',
        'stock_disponible' => 0,
        'debug' => $debug_info
    ]);
}
?>
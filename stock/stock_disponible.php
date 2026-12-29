<?php
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-cache, must-revalidate');

require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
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

// Fecha de salida: por defecto hoy. Solo se ofrecen lotes ingresados hasta esa fecha.
$fecha_error = null;
$fecha_salida = normalizar_fecha_salida($_GET['fecha_salida'] ?? date('Y-m-d'), $fecha_error);

// Array para guardar toda la información de depuración
$debug_info = [
    'params_recibidos' => "producto_id=$producto_id, cliente_id=$cliente_id, lugar_id=$lugar_id",
    'pasos' => []
];

// Validar fecha
if ($fecha_salida === null) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $fecha_error,
        'stock_disponible' => 0,
        'debug' => $debug_info
    ]);
    exit;
}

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

    // Consultar stock físico disponible a la fecha de salida (descontando entregas parciales posteriores)
    $ep_sql_disp = movimientos_entradas_posteriores_sql('s.id', 'ep');
    $stmt_stock = $pdo->prepare("
        SELECT
            COALESCE(SUM(GREATEST(0, s.cantidad - COALESCE(({$ep_sql_disp}), 0))), 0) as stock_total,
            COUNT(*) as num_lotes
        FROM stock s
        WHERE s.producto_id = ?
        AND s.cliente_id = ?
        AND s.lugar_id = ?
        AND s.cantidad > 0
        AND s.fecha_ingreso <= ?
    ");
    $stmt_stock->execute([$fecha_salida, $producto_id, $cliente_id, $lugar_id, $fecha_salida]);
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
    // Consultar reservas pendientes con signo real (estados: pendiente, revisado_operario)
    $signo_rsv = "(CASE WHEN m.tipo='salida' THEN -1 WHEN m.tipo='ajuste' AND m.observaciones LIKE '%(Ajuste -)%' THEN -1 WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Salida de origen%' OR m.observaciones LIKE '%Traslado Origen%') THEN -1 ELSE 0 END)";
    $stmt_pendientes = $pdo->prepare("
        SELECT COALESCE(SUM(COALESCE(m.cantidad_revisada, m.cantidad)), 0) as salidas_pendientes
        FROM movimientos_stock m
        INNER JOIN stock s ON m.stock_id = s.id
        WHERE s.producto_id = ?
        AND s.cliente_id = ?
        AND s.lugar_id = ?
        AND s.fecha_ingreso <= ?
        AND m.estado IN ('pendiente', 'revisado_operario')
        AND {$signo_rsv} = -1
    ");
    $stmt_pendientes->execute([$producto_id, $cliente_id, $lugar_id, $fecha_salida]);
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

    // --- PASO 5: Obtener detalle de lotes con stock físico > 0 a la fecha de salida ---
    $stmt_lotes = $pdo->prepare("
        SELECT s.id,
               GREATEST(0, s.cantidad - COALESCE(({$ep_sql_disp}), 0)) AS cantidad,
               s.lote, s.fecha_vencimiento, s.fecha_ingreso
        FROM stock s
        WHERE s.producto_id = ? 
        AND s.cliente_id = ? 
        AND s.lugar_id = ? 
        AND s.cantidad > 0
        AND s.fecha_ingreso <= ?
        HAVING cantidad > 0
        ORDER BY 
            CASE WHEN s.fecha_vencimiento IS NULL THEN 1 ELSE 0 END,
            s.fecha_vencimiento ASC,
            s.fecha_ingreso ASC
    ");
    $stmt_lotes->execute([$fecha_salida, $producto_id, $cliente_id, $lugar_id, $fecha_salida]);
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
        'fecha_salida' => $fecha_salida,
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
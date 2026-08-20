<?php
header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__.'/../config/db.php';

// Simulación de autenticación (en un sistema real, usar tokens como en mcp.php)
require_once __DIR__.'/../includes/auth.php';
if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'No autorizado']);
    exit;
}

$producto_id = intval($_GET['producto_id'] ?? 0);
$lote_code = trim($_GET['lote'] ?? '');

if ($producto_id <= 0 || empty($lote_code)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Faltan parámetros: producto_id y lote son requeridos.']);
    exit;
}

try {
    // Buscar si ya existe un lote para ese producto y lugar
    $stmt = $pdo->prepare(
        "SELECT id, fecha_vencimiento 
         FROM stock 
         WHERE producto_id = ? AND lote = ?
         LIMIT 1"
    );
    $stmt->execute([$producto_id, $lote_code]);
    $lote = $stmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'lote_existente' => (bool)$lote,
        'fecha_vencimiento' => $lote ? $lote['fecha_vencimiento'] : null
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Error en la base de datos: ' . $e->getMessage()]);
}
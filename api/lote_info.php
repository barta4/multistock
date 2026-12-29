<?php
header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/lotes_helpers.php';

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'No autorizado']);
    exit;
}

asegurar_esquema_lotes($pdo);

$action = trim($_GET['action'] ?? '');
$producto_id = intval($_GET['producto_id'] ?? 0);

if ($action === 'listar') {
    if ($producto_id <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Se requiere producto_id.']);
        exit;
    }
    try {
        // Combinar maestro `lotes` con lotes activos en `stock` o pendientes para ese producto
        $stmt = $pdo->prepare("
            SELECT codigo, fecha_vencimiento, fecha_fabricacion
            FROM (
                SELECT TRIM(codigo) AS codigo, fecha_vencimiento, fecha_fabricacion
                FROM lotes
                WHERE producto_id = ? AND TRIM(codigo) <> ''
                UNION
                SELECT TRIM(lote) AS codigo, fecha_vencimiento, fecha_fabricacion
                FROM stock
                WHERE producto_id = ? AND lote IS NOT NULL AND TRIM(lote) <> ''
                UNION
                SELECT TRIM(lote) AS codigo, fecha_vencimiento, fecha_fabricacion
                FROM movimientos_stock
                WHERE producto_id = ? AND lote IS NOT NULL AND TRIM(lote) <> ''
                  AND estado IN ('pendiente', 'revisado_operario')
            ) u
            GROUP BY codigo
            ORDER BY CASE WHEN fecha_vencimiento IS NULL THEN 1 ELSE 0 END, fecha_vencimiento ASC, codigo ASC
            LIMIT 150
        ");
        $stmt->execute([$producto_id, $producto_id, $producto_id]);
        $lotes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'lotes'   => $lotes,
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Error al listar lotes: ' . $e->getMessage()]);
    }
    exit;
}

$lote_code = lote_normalizar_codigo($_GET['lote'] ?? '');

if ($producto_id <= 0 || $lote_code === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Faltan parámetros: producto_id y lote son requeridos.']);
    exit;
}

try {
    // Buscar referencia canónica en maestro `lotes`, `stock` o recepciones pendientes
    $ref = lote_buscar_referencia($pdo, $producto_id, $lote_code);

    echo json_encode([
        'success'           => true,
        'lote_existente'    => (bool)$ref,
        'lote_id'           => $ref ? $ref['lote_id'] : null,
        'origen'            => $ref ? $ref['origen'] : null,
        'inmutable'         => (bool)$ref,
        'fecha_vencimiento' => $ref ? $ref['fecha_vencimiento'] : null,
        'fecha_fabricacion' => $ref ? $ref['fecha_fabricacion'] : null,
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Error en la base de datos: ' . $e->getMessage()]);
}

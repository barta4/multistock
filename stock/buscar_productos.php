<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

header('Content-Type: application/json');

$query = isset($_GET['q']) ? trim($_GET['q']) : '';
$cliente_id = isset($_GET['cliente_id']) ? intval($_GET['cliente_id']) : 0;

$productos = [];

if (strlen($query) >= 2 && $cliente_id > 0) {
    try {
        $stmt = $pdo->prepare("
            SELECT id, descripcion, cliente_id 
            FROM productos 
            WHERE cliente_id = ? AND descripcion LIKE ? 
            ORDER BY descripcion 
            LIMIT 20
        ");
        
        $stmt->execute([$cliente_id, '%' . $query . '%']);
        $productos = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
    } catch (Exception $e) {
        error_log("Error en búsqueda de productos: " . $e->getMessage());
    }
}

echo json_encode($productos);
?>
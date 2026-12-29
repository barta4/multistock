<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();
require_admin();

// Establecer headers de respuesta JSON
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

// Verificar m�todo POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'ok' => false, 
        'error' => 'M�todo no permitido. Use POST.'
    ]);
    exit;
}

// Validar CSRF
$csrf_token = $_POST['csrf_token'] ?? ($_GET['csrf_token'] ?? '');
if (!validate_csrf_token($csrf_token)) {
    http_response_code(403);
    echo json_encode([
        'ok' => false, 
        'error' => 'Token CSRF inválido.'
    ]);
    exit;
}

// Obtener y validar ID
$id = intval($_POST['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    echo json_encode([
        'ok' => false, 
        'error' => 'ID inv�lido. Debe ser un n�mero positivo.'
    ]);
    exit;
}

try {
    // Verificar que la marca existe
    $stmt = $pdo->prepare("SELECT nombre FROM marcas WHERE id = ?");
    $stmt->execute([$id]);
    $marca = $stmt->fetch();
    
    if (!$marca) {
        http_response_code(404);
        echo json_encode([
            'ok' => false, 
            'error' => 'Marca no encontrada.'
        ]);
        exit;
    }
    
    // Verificar si la marca est� siendo usada por productos
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM productos WHERE marca_id = ?");
    $stmt->execute([$id]);
    $productosCount = $stmt->fetchColumn();
    
    if ($productosCount > 0) {
        http_response_code(409);
        echo json_encode([
            'ok' => false, 
            'error' => "No se puede eliminar la marca '{$marca['nombre']}' porque est� siendo utilizada por {$productosCount} producto(s)."
        ]);
        exit;
    }
    
    // Eliminar la marca
    $stmt = $pdo->prepare("DELETE FROM marcas WHERE id = ?");
    $result = $stmt->execute([$id]);
    
    if ($result && $stmt->rowCount() > 0) {
        echo json_encode([
            'ok' => true, 
            'message' => "Marca '{$marca['nombre']}' eliminada correctamente.",
            'id' => $id
        ]);
    } else {
        http_response_code(500);
        echo json_encode([
            'ok' => false, 
            'error' => 'No se pudo eliminar la marca. Intente nuevamente.'
        ]);
    }
    
} catch (PDOException $e) {
    error_log("Error al eliminar marca ID {$id}: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok' => false, 
        'error' => 'Error de base de datos. Contacte al administrador.'
    ]);
} catch (Exception $e) {
    error_log("Error general al eliminar marca ID {$id}: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok' => false, 
        'error' => 'Error interno del servidor. Contacte al administrador.'
    ]);
}
?>
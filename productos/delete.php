<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php'; // ¡FALTABA INCLUIR LA CONEXIÓN A LA BD!
require_login();
require_permission('productos.eliminar', $pdo);

// Establecer header para JSON
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['id']) && isset($_POST['ajax'])) {
    $csrf_token = $_POST['csrf_token'] ?? ($_GET['csrf_token'] ?? '');
    if (!validate_csrf_token($csrf_token)) {
        echo json_encode([
            'success' => false,
            'ok' => false,
            'error' => 'Token CSRF inválido'
        ]);
        exit;
    }

    $id = intval($_POST['id']);
    
    if ($id > 0) {
        // Contar referencias ANTES de eliminar
        $stmt_ref = $pdo->prepare("SELECT COUNT(*) FROM stock WHERE producto_id = ?");
        $stmt_ref->execute([$id]);
        $ref_stock = (int) $stmt_ref->fetchColumn();

        $stmt_ref = $pdo->prepare("SELECT COUNT(*) FROM movimientos_stock WHERE producto_id = ?");
        $stmt_ref->execute([$id]);
        $ref_movs = (int) $stmt_ref->fetchColumn();

        if ($ref_stock > 0 || $ref_movs > 0) {
            echo json_encode([
                'success' => false,
                'ok' => false,
                'error' => 'No se puede eliminar: el producto tiene stock/movimientos asociados'
            ]);
            exit;
        }

        try {
            // CAMBIÉ "clientes" por "productos" - ese era el error principal
            $stmt = $pdo->prepare("DELETE FROM productos WHERE id = ?");
            $resultado = $stmt->execute([$id]);
            
            if ($resultado) {
                echo json_encode([
                    'success' => true,
                    'ok' => true,
                    'message' => 'Producto eliminado correctamente'
                ]);
            } else {
                echo json_encode([
                    'success' => false,
                    'ok' => false,
                    'error' => 'No se pudo eliminar el producto'
                ]);
            }
        } catch (PDOException $e) {
            echo json_encode([
                'success' => false,
                'ok' => false,
                'error' => 'Error en la base de datos: ' . $e->getMessage()
            ]);
        }
    } else {
        echo json_encode([
            'success' => false,
            'ok' => false,
            'error' => 'ID de producto inválido'
        ]);
    }
} else {
    echo json_encode([
        'success' => false,
        'ok' => false,
        'error' => 'Solicitud inválida'
    ]);
}
exit;
?>

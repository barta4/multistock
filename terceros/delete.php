<?php
require_once __DIR__.'/../includes/auth.php';
require_login();
require_admin();

// Verificar que sea una petición POST con AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    
    $csrf_token = $_POST['csrf_token'] ?? ($_GET['csrf_token'] ?? '');
    if (!validate_csrf_token($csrf_token)) {
        echo json_encode(['ok' => false, 'error' => 'Token CSRF inválido']);
        exit;
    }
    
    $id = $_POST['id'] ?? '';
    
    if (empty($id)) {
        echo json_encode(['ok' => false, 'error' => 'ID inválido']);
        exit;
    }

    try {
        // Verificar si el tercero existe
        $stmt = $pdo->prepare("SELECT * FROM terceros WHERE id = ?");
        $stmt->execute([$id]);
        $tercero = $stmt->fetch();

        if (!$tercero) {
            echo json_encode(['ok' => false, 'error' => 'Tercero no encontrado']);
            exit;
        }

        // Verificar si tiene movimientos asociados
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM movimientos_stock WHERE tercero_id = ?");
        $stmt->execute([$id]);
        $movimientos_count = $stmt->fetchColumn();

        if ($movimientos_count > 0) {
            echo json_encode([
                'ok' => false, 
                'error' => "No se puede eliminar este tercero porque tiene $movimientos_count movimiento(s) de stock asociado(s)."
            ]);
            exit;
        }

        // Eliminar el tercero
        $stmt = $pdo->prepare("DELETE FROM terceros WHERE id = ?");
        $result = $stmt->execute([$id]);

        if ($result) {
            echo json_encode(['ok' => true]);
        } else {
            echo json_encode(['ok' => false, 'error' => 'Error al eliminar el tercero']);
        }

    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'error' => 'Error: ' . $e->getMessage()]);
    }
    
    exit;
}

// Si no es AJAX, redirigir al listado
header("Location: list.php");
exit;
?>
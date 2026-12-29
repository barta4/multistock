<?php
/**
 * Endpoint AJAX para marcar notificaciones como leídas.
 */

header('Content-Type: application/json');
header('Cache-Control: no-cache, must-revalidate');

function responder_con_error($mensaje, $codigo_http = 400) {
    http_response_code($codigo_http);
    echo json_encode(['success' => false, 'error' => $mensaje]);
    exit;
}

try {
    require_once __DIR__.'/../includes/auth.php';
    require_once __DIR__.'/../config/db.php';

    require_login();

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responder_con_error('Método no permitido.', 403);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    $notification_id = $input['id'] ?? null; // 'all' o un ID numérico
    $usuario_id = $_SESSION['user_id'];

    // Validar CSRF
    if (!validate_csrf_token($input['csrf_token'] ?? '')) {
        responder_con_error('Token CSRF inválido.', 403);
    }

    if (is_null($notification_id)) {
        responder_con_error('ID de notificación no proporcionado.');
    }

    if ($notification_id === 'all') {
        // Marcar todas como leídas
        $stmt = $pdo->prepare("UPDATE notificaciones SET leido = 1 WHERE usuario_id = ? AND leido = 0");
        $stmt->execute([$usuario_id]);
    } else {
        // Marcar una específica como leída
        $id = intval($notification_id);
        if ($id <= 0) {
            responder_con_error('ID de notificación inválido.');
        }
        $stmt = $pdo->prepare("UPDATE notificaciones SET leido = 1 WHERE id = ? AND usuario_id = ?");
        $stmt->execute([$id, $usuario_id]);
    }

    echo json_encode(['success' => true, 'message' => 'Notificación(es) marcada(s) como leída(s).']);

} catch (Exception $e) {
    error_log('Error en /ajax/marcar_notificacion.php: ' . $e->getMessage());
    responder_con_error('Error interno del servidor.', 500);
}
?>
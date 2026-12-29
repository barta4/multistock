<?php
/**
 * Endpoint AJAX para marcar notificaciones como leídas.
 * Acepta un JSON con el ID de la notificación o 'all' para marcar todas.
 */

header('Content-Type: application/json');
header('Cache-Control: no-cache, must-revalidate');

function responder_con_error($mensaje, $codigo_http = 500) {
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

    $usuario_id = $_SESSION['user_id'] ?? 0;
    if ($usuario_id <= 0) {
        responder_con_error('ID de usuario no válido en la sesión.', 401);
    }

    // Obtener el cuerpo de la solicitud JSON
    $json_data = file_get_contents('php://input');
    $data = json_decode($json_data, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        responder_con_error('JSON inválido.', 400);
    }

    // Validar CSRF
    if (!validate_csrf_token($data['csrf_token'] ?? '')) {
        responder_con_error('Token CSRF inválido.', 403);
    }

    $notif_id = $data['id'] ?? null;

    if ($notif_id === 'all') {
        // Marcar todas como leídas
        $stmt = $pdo->prepare("UPDATE notificaciones SET leido = 1 WHERE usuario_id = ? AND leido = 0");
        $stmt->execute([$usuario_id]);
    } elseif (is_numeric($notif_id) && $notif_id > 0) {
        // Marcar una específica como leída
        $stmt = $pdo->prepare("UPDATE notificaciones SET leido = 1 WHERE id = ? AND usuario_id = ?");
        $stmt->execute([$notif_id, $usuario_id]);
    } else {
        responder_con_error('ID de notificación no válido.', 400);
    }

    echo json_encode(['success' => true]);

} catch (Exception $e) {
    error_log('Error en /ajax/marcar_leido.php: ' . $e->getMessage());
    responder_con_error('Error interno del servidor.');
}
?>
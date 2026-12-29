<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';

header('Content-Type: application/json');

if (!is_logged_in() || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Acceso denegado']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true) ?: [];
if (!validate_csrf_token($data['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Token CSRF inválido']);
    exit;
}
$notification_id = $data['id'] ?? 0;
$usuario_id = $_SESSION['user_id'];

if ($notification_id) {
    try {
        if ($notification_id === 'all') {
            $stmt = $pdo->prepare("UPDATE notificaciones SET leido = 1 WHERE usuario_id = ? AND leido = 0");
            $stmt->execute([$usuario_id]);
        } else {
            $stmt = $pdo->prepare("UPDATE notificaciones SET leido = 1 WHERE id = ? AND usuario_id = ?");
            $stmt->execute([intval($notification_id), $usuario_id]);
        }
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
} else {
    echo json_encode(['success' => false, 'error' => 'ID de notificación inválido']);
}
?>
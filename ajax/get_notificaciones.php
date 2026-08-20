<?php
/**
 * Endpoint AJAX para obtener las notificaciones del usuario.
 * Devuelve un JSON con las notificaciones y el conteo de no leídas.
 */

// Headers para asegurar que la respuesta sea JSON y no se guarde en caché.
header('Content-Type: application/json');
header('Cache-Control: no-cache, must-revalidate');

// Función para manejar errores y devolver una respuesta JSON consistente.
function responder_con_error($mensaje, $codigo_http = 500) {
    http_response_code($codigo_http);
    echo json_encode([
        'success' => false,
        'error' => $mensaje,
        'notifications' => [],
        'unread_count' => 0
    ]);
    exit;
}

// Envolver toda la lógica en un bloque try-catch para capturar cualquier error.
try {
    // Incluir dependencias de autenticación y base de datos.
    // Usamos @ para suprimir warnings que podrían corromper el JSON.
    @require_once __DIR__.'/../includes/auth.php';
    @require_once __DIR__.'/../config/db.php';

    // Iniciar sesión y verificar que el usuario esté logueado.
    // La función require_login() ya maneja la redirección si no hay sesión.
    require_login();

    $usuario_id = $_SESSION['user_id'] ?? 0;

    if ($usuario_id <= 0) {
        responder_con_error('ID de usuario no válido en la sesión.', 401);
    }

    // Contar notificaciones no leídas.
    $stmt_count = $pdo->prepare("SELECT COUNT(*) FROM notificaciones WHERE usuario_id = ? AND leido = 0");
    $stmt_count->execute([$usuario_id]);
    $unread_count = $stmt_count->fetchColumn();

    // Obtener las últimas 10 notificaciones.
    $stmt_notif = $pdo->prepare("
        SELECT id, mensaje, url, tipo, leido, fecha_creacion
        FROM notificaciones
        WHERE usuario_id = ?
        ORDER BY fecha_creacion DESC
        LIMIT 10
    ");
    $stmt_notif->execute([$usuario_id]);
    $notifications = $stmt_notif->fetchAll(PDO::FETCH_ASSOC);

    // Enviar la respuesta JSON exitosa.
    echo json_encode([
        'success' => true,
        'notifications' => $notifications,
        'unread_count' => (int) $unread_count
    ]);

} catch (Exception $e) {
    // En caso de cualquier excepción, registrar el error y devolver un JSON de error.
    error_log('Error en /ajax/get_notificaciones.php: ' . $e->getMessage());
    responder_con_error('Error interno del servidor al obtener notificaciones.');
}
?>
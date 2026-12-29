<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/audit.php';
require_permission('usuarios.eliminar', $pdo); // Solo admins pueden eliminar usuarios

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['id'])) {
    $is_ajax = isset($_POST['ajax']) && $_POST['ajax'] == '1';

    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Token CSRF inválido']);
        } else {
            http_response_code(403);
            echo 'Token CSRF inválido.';
        }
        exit;
    }

    $id = intval($_POST['id']);

    if ($id > 0) {
        // No permitir eliminarse a sí mismo
        if ($_SESSION['user_id'] == $id) {
            if ($is_ajax) {
                echo json_encode(['ok' => false, 'error' => 'No puedes eliminarte a ti mismo.']);
            }
            // Para peticiones no-ajax, podrías redirigir con un mensaje de error.
            exit;
        }

        try {
            $pdo->beginTransaction();

            // Antes de eliminar, obtener el nombre del usuario para el log
            $stmt_get_user = $pdo->prepare("SELECT username FROM usuarios WHERE id = ?");
            $stmt_get_user->execute([$id]);
            $username_eliminado = $stmt_get_user->fetchColumn();

            // 1. Eliminar notificaciones asociadas (reemplaza ON DELETE CASCADE)
            $stmt_notif = $pdo->prepare("DELETE FROM notificaciones WHERE usuario_id = ?"); // reemplaza ON DELETE CASCADE si no está en la BD
            $stmt_notif->execute([$id]);

            // 2. Eliminar el usuario
            $stmt_user = $pdo->prepare("DELETE FROM usuarios WHERE id = ?");
            $stmt_user->execute([$id]);

            $pdo->commit();

            // Invalidar caché de permisos del usuario eliminado
            invalidate_permission_cache($id);

            // Registrar la acción en la auditoría
            registrar_auditoria($pdo, 'USUARIO_ELIMINADO', "El usuario {$_SESSION['username']} (ID: {$_SESSION['user_id']}) eliminó al usuario '{$username_eliminado}' (ID: {$id}).");

            if ($is_ajax) {
                echo json_encode(['ok' => true]);
            }

        } catch (Exception $e) {
            $pdo->rollBack();
            if ($is_ajax) {
                echo json_encode(['ok' => false, 'error' => 'Error en la base de datos al intentar eliminar el usuario.']);
            }
        }
        exit;
    }
}
echo json_encode(['ok' => false, 'error' => 'Petición inválida.']);

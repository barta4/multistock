<?php
/**
 * Función para registrar eventos de auditoría en el sistema.
 */

/**
 * Registra una acción en la tabla de auditoría.
 *
 * @param PDO $pdo La conexión a la base de datos.
 * @param string $accion El tipo de acción (ej: 'LOGIN_EXITOSO', 'USUARIO_ELIMINADO').
 * @param string $descripcion Un detalle de la acción (ej: "El usuario 'admin' eliminó al usuario 'juan' (ID: 5)").
 * @param int|null $usuario_id El ID del usuario que realiza la acción. Si es null, se intenta obtener de la sesión.
 */
function registrar_auditoria($pdo, $accion, $descripcion, $usuario_id = null) {
    if ($usuario_id === null && isset($_SESSION['user_id'])) {
        $usuario_id = $_SESSION['user_id'];
    }

    $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'CLI';

    try {
        $stmt = $pdo->prepare(
            "INSERT INTO auditoria (usuario_id, accion, descripcion, ip_address) VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$usuario_id, $accion, $descripcion, $ip_address]);
    } catch (Exception $e) {
        // Falla silenciosamente para no interrumpir la acción principal del usuario.
        error_log("Error al registrar auditoría: " . $e->getMessage());
    }
}
?>
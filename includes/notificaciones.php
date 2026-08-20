<?php
/**
 * Funciones para el sistema de notificaciones.
 */

/**
 * Crea una notificación para uno o varios usuarios.
 *
 * @param PDO $pdo Conexión a la base de datos.
 * @param int|array $usuarios_ids ID de usuario o array de IDs de usuarios a notificar.
 * @param string $mensaje El mensaje de la notificación.
 * @param string|null $url URL a la que redirigir al hacer clic.
 * @param string $tipo Tipo de notificación (info, warning, danger).
 * @return bool True si se creó al menos una notificación, false en caso contrario.
 */
function crear_notificacion($pdo, $usuarios_ids, $mensaje, $url = null, $tipo = 'info') {
    if (empty($usuarios_ids) || empty($mensaje)) {
        return false;
    }

    if (!is_array($usuarios_ids)) {
        $usuarios_ids = [$usuarios_ids];
    }

    $sql = "INSERT INTO notificaciones (usuario_id, mensaje, url, tipo) VALUES (?, ?, ?, ?)";
    $stmt = $pdo->prepare($sql);

    $success = false;
    foreach ($usuarios_ids as $usuario_id) {
        if ($stmt->execute([$usuario_id, $mensaje, $url, $tipo])) {
            $success = true;
        }
    }

    return $success;
}

?>
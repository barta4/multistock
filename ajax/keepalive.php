<?php
/**
 * Endpoint de Keep-Alive para mantener viva la sesión PHP del usuario
 * mientras trabaja en formularios de alta duración (Entradas, Salidas, etc.).
 */
header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

require_once __DIR__ . '/../includes/auth.php';

if (is_logged_in()) {
    echo json_encode([
        'success'   => true,
        'logged_in' => true,
        'user_id'   => (int)($_SESSION['user_id'] ?? 0),
        'username'  => $_SESSION['username'] ?? '',
        'time'      => time()
    ]);
} else {
    echo json_encode([
        'success'   => false,
        'logged_in' => false,
        'message'   => 'La sesión ha expirado.'
    ]);
}

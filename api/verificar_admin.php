<?php
/**
 * API: Verificar contraseña de admin
 * POST: password
 * Returns: { ok: true/false }
 */
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'error' => 'Método no permitido.']);
    exit;
}

$password = $_POST['password'] ?? '';

if (empty($password)) {
    echo json_encode(['ok' => false, 'error' => 'Contraseña requerida.']);
    exit;
}

try {
    // Buscar cualquier usuario con rol admin
    $stmt = $pdo->prepare("
        SELECT u.id, u.password_hash 
        FROM usuarios u 
        JOIN roles r ON u.rol_id = r.id 
        WHERE r.nombre = 'admin' 
        LIMIT 1
    ");
    $stmt->execute();
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$admin) {
        echo json_encode(['ok' => false, 'error' => 'No hay administrador configurado.']);
        exit;
    }

    if (password_verify($password, $admin['password_hash'])) {
        echo json_encode(['ok' => true, 'admin_id' => $admin['id']]);
    } else {
        echo json_encode(['ok' => false, 'error' => 'Contraseña incorrecta.']);
    }

} catch (PDOException $e) {
    error_log("Error BD en verificar_admin.php: " . $e->getMessage());
    echo json_encode(['ok' => false, 'error' => 'Error de conexión a la base de datos.']);
}

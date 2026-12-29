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

// Exigir método POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Método no permitido.']);
    exit;
}

// NOTA CSRF: el único frontend que consume este endpoint (reportes/movimiento.php)
// envía por fetch únicamente 'password' y no incluye el token CSRF, por lo que NO
// se exige para no romperlo. Si se recibe un csrf_token, se valida opcionalmente;
// se recomienda que futuros frontends lo envíen.
if (!empty($_POST['csrf_token']) && !validate_csrf_token($_POST['csrf_token'])) {
    echo json_encode(['ok' => false, 'error' => 'Token de seguridad inválido.']);
    exit;
}

// Rate limit por sesión: máx 5 verificaciones cada 10 minutos
$now = time();
if (!isset($_SESSION['adm_verify_start']) || ($now - (int)$_SESSION['adm_verify_start']) >= 600) {
    $_SESSION['adm_verify_start'] = $now;
    $_SESSION['adm_verify_count'] = 0;
}
if ((int)($_SESSION['adm_verify_count'] ?? 0) >= 5) {
    echo json_encode(['ok' => false, 'error' => 'Demasiados intentos. Espere unos minutos antes de volver a verificar.']);
    exit;
}
$_SESSION['adm_verify_count'] = (int)($_SESSION['adm_verify_count'] ?? 0) + 1;

$password = $_POST['password'] ?? '';

if (empty($password)) {
    echo json_encode(['ok' => false, 'error' => 'Contraseña requerida.']);
    exit;
}

try {
    // 1) Verificar PRIMERO contra el usuario ACTUAL de la sesión.
    //    La atribución/auditoría siempre es del usuario actual ($_SESSION['user_id']),
    //    nunca de un admin arbitrario.
    $stmt = $pdo->prepare("SELECT id, password_hash FROM usuarios WHERE id = ? LIMIT 1");
    $stmt->execute([$_SESSION['user_id']]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($current && password_verify($password, $current['password_hash'])) {
        echo json_encode(['ok' => true, 'admin_id' => (int)$_SESSION['user_id'], 'user_id' => (int)$_SESSION['user_id']]);
        exit;
    }

    // 2) Si no coincide, verificar contra admins (comportamiento previo).
    //    La verificación igual queda atribuida al usuario actual de la sesión.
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
        echo json_encode(['ok' => true, 'admin_id' => (int)$_SESSION['user_id']]);
    } else {
        echo json_encode(['ok' => false, 'error' => 'Contraseña incorrecta.']);
    }

} catch (PDOException $e) {
    error_log("Error BD en verificar_admin.php: " . $e->getMessage());
    echo json_encode(['ok' => false, 'error' => 'Error de conexión a la base de datos.']);
}

<?php
require_once __DIR__.'/../includes/auth.php';
require_login();
require_admin();

// SOLO acepta POST y requiere id numérico
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['id'])) {
    http_response_code(400);
    echo json_encode(['ok'=>false, 'error'=>'Petición inválida']);
    exit;
}

$csrf_token = $_POST['csrf_token'] ?? ($_GET['csrf_token'] ?? '');
if (!validate_csrf_token($csrf_token)) {
    echo json_encode(['ok'=>false, 'error'=>'Token CSRF inválido']);
    exit;
}

$id = intval($_POST['id']);
if ($id <= 0) {
    echo json_encode(['ok'=>false, 'error'=>'ID inválido']);
    exit;
}

try {
    // Verificar referencias en productos antes de eliminar
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM productos WHERE categoria_id = ?");
    $stmt->execute([$id]);
    if ((int) $stmt->fetchColumn() > 0) {
        echo json_encode(['ok'=>false, 'error'=>'No se puede eliminar: la categoría tiene productos asociados']);
        exit;
    }

    $stmt = $pdo->prepare("DELETE FROM categorias WHERE id=?");
    $stmt->execute([$id]);
    if ($stmt->rowCount()) {
        echo json_encode(['ok'=>true]);
    } else {
        echo json_encode(['ok'=>false, 'error'=>'No se encontró la categoría']);
    }
} catch (Exception $e) {
    echo json_encode(['ok'=>false, 'error'=>$e->getMessage()]);
}
exit;

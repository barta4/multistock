<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();
require_admin();

header('Content-Type: application/json');

$csrf_token = $_POST['csrf_token'] ?? ($_GET['csrf_token'] ?? '');
if (!validate_csrf_token($csrf_token)) {
    echo json_encode(['ok'=>false, 'error'=>'Token CSRF inválido']);
    exit;
}

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) { echo json_encode(['ok'=>false, 'error'=>'ID inválido']); exit; }

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM stock WHERE lugar_id = ?");
    $stmt->execute([$id]);
    $stock_count = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM movimientos_stock WHERE lugar_id = ?");
    $stmt->execute([$id]);
    $movs_count = (int) $stmt->fetchColumn();

    if ($stock_count > 0 || $movs_count > 0) {
        echo json_encode(['ok'=>false, 'error'=>'No se puede eliminar: el lugar tiene stock/movimientos asociados']);
        exit;
    }

    $stmt = $pdo->prepare("DELETE FROM lugares WHERE id=?");
    $stmt->execute([$id]);
    echo json_encode(['ok'=>true]);
} catch (Exception $e) {
    echo json_encode(['ok'=>false, 'error'=>$e->getMessage()]);
}
exit;

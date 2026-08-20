<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

header('Content-Type: application/json');

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) { echo json_encode(['ok'=>false, 'error'=>'ID inválido']); exit; }

try {
    $stmt = $pdo->prepare("DELETE FROM lugares WHERE id=?");
    $stmt->execute([$id]);
    echo json_encode(['ok'=>true]);
} catch (Exception $e) {
    echo json_encode(['ok'=>false, 'error'=>$e->getMessage()]);
}
exit;

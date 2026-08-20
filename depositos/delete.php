<?php
require_once __DIR__.'/../includes/auth.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['id']) && isset($_POST['ajax'])) {
    $id = intval($_POST['id']);
    if ($id > 0) {
        $stmt = $pdo->prepare("DELETE FROM depositos WHERE id=?");
        $ok = $stmt->execute([$id]);
        echo json_encode(['ok' => $ok]);
        exit;
    }
}
echo json_encode(['ok' => false]);


<?php
require_once __DIR__.'/../includes/auth.php';
require_login();
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['id']) && isset($_POST['ajax'])) {
    $csrf_token = $_POST['csrf_token'] ?? ($_GET['csrf_token'] ?? '');
    if (!validate_csrf_token($csrf_token)) {
        echo json_encode(['ok' => false, 'error' => 'Token CSRF inválido']);
        exit;
    }

    $id = intval($_POST['id']);
    if ($id > 0) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM lugares WHERE deposito_id = ?");
        $stmt->execute([$id]);
        $ref_lugares = (int) $stmt->fetchColumn();

        if ($ref_lugares > 0) {
            echo json_encode(['ok' => false, 'error' => 'No se puede eliminar: el depósito tiene lugares asociados']);
            exit;
        }

        $stmt = $pdo->prepare("DELETE FROM depositos WHERE id=?");
        $ok = $stmt->execute([$id]);
        echo json_encode(['ok' => $ok]);
        exit;
    }
}
echo json_encode(['ok' => false]);


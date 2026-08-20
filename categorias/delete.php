<?php
require_once __DIR__.'/../includes/auth.php';
require_login();

// SOLO acepta POST y requiere id numérico
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['id'])) {
    http_response_code(400);
    echo json_encode(['ok'=>false, 'error'=>'Petición inválida']);
    exit;
}

$id = intval($_POST['id']);
if ($id <= 0) {
    echo json_encode(['ok'=>false, 'error'=>'ID inválido']);
    exit;
}

try {
    // Puedes validar permisos aquí si quieres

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

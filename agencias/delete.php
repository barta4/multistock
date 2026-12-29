<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_login();
require_permission('agencias.eliminar', $pdo);

asegurar_permisos_movimientos($pdo);

// La baja se ejecuta solo por POST y con token CSRF (evita borrados por enlace)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('Método no permitido.');
}
if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    die('Token CSRF inválido.');
}

$id = isset($_POST['id']) ? intval($_POST['id']) : 0;
if ($id <= 0) {
    header("Location: list.php");
    exit;
}

// Verificar existencia
$stmt = $pdo->prepare("SELECT * FROM agencias WHERE id = ?");
$stmt->execute([$id]);
$agencia = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$agencia) {
    header("Location: list.php");
    exit;
}

// Verificar si tiene remitos o movimientos asociados
$stmt_remitos = $pdo->prepare("SELECT COUNT(*) FROM remitos WHERE agencia_id = ?");
$stmt_remitos->execute([$id]);
$conteo_remitos = (int)$stmt_remitos->fetchColumn();

$stmt_mov = $pdo->prepare("SELECT COUNT(*) FROM movimientos_stock WHERE agencia_id = ?");
$stmt_mov->execute([$id]);
$conteo_mov = (int)$stmt_mov->fetchColumn();

if ($conteo_remitos > 0 || $conteo_mov > 0) {
    // Si tiene referencias, desactivar para preservar trazabilidad
    $stmt_deact = $pdo->prepare("UPDATE agencias SET activo = 0 WHERE id = ?");
    $stmt_deact->execute([$id]);
    header("Location: list.php?status=deactivated");
    exit;
} else {
    // Si no tiene referencias, eliminar físicamente
    $stmt_del = $pdo->prepare("DELETE FROM agencias WHERE id = ?");
    $stmt_del->execute([$id]);
    header("Location: list.php?status=deleted");
    exit;
}

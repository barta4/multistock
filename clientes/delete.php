<?php
require_once __DIR__.'/../includes/auth.php';
require_login();
require_permission('clientes.eliminar', $pdo);

$id = intval($_GET['id'] ?? 0);
if ($id <= 0) { echo "ID inválido."; exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf_token = $_POST['csrf_token'] ?? ($_GET['csrf_token'] ?? '');
    if (!validate_csrf_token($csrf_token)) {
        http_response_code(403);
        echo "Token CSRF inválido.";
        exit;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM stock WHERE cliente_id = ?");
    $stmt->execute([$id]);
    $stock_count = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM movimientos_stock WHERE cliente_id = ?");
    $stmt->execute([$id]);
    $movs_count = (int) $stmt->fetchColumn();

    if ($stock_count > 0 || $movs_count > 0) {
        echo "No se puede eliminar: el cliente tiene stock/movimientos asociados";
        exit;
    }

    $stmt = $pdo->prepare("DELETE FROM clientes WHERE id=?");
    $stmt->execute([$id]);
    header("Location: list.php");
    exit;
}

$stmt = $pdo->prepare("SELECT razon_social FROM clientes WHERE id=?");
$stmt->execute([$id]);
$cliente = $stmt->fetch();
if (!$cliente) { echo "Cliente no encontrado."; exit; }
?>
<!DOCTYPE html>
<html>
<head><title>Eliminar Cliente</title></head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'maestros'); ?>

<h2>Eliminar Cliente</h2>
<p>¿Seguro que deseas eliminar el cliente <b><?= htmlspecialchars($cliente['razon_social']) ?></b>?</p>
<form method="post">
    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
    <button type="submit">Sí, eliminar</button>
    <a href="list.php">Cancelar</a>
</form>
</body>
</html>

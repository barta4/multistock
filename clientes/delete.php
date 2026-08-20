<?php
require_once __DIR__.'/../includes/auth.php';
require_login();

$id = intval($_GET['id'] ?? 0);
if ($id <= 0) { echo "ID inválido."; exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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
<h2>Eliminar Cliente</h2>
<p>¿Seguro que deseas eliminar el cliente <b><?= htmlspecialchars($cliente['razon_social']) ?></b>?</p>
<form method="post">
    <button type="submit">Sí, eliminar</button>
    <a href="list.php">Cancelar</a>
</form>
</body>
</html>

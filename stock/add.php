<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

$productos = $pdo->query("SELECT id, descripcion FROM productos ORDER BY descripcion")->fetchAll();
$clientes  = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();
$lugares   = $pdo->query("
    SELECT l.id, CONCAT(d.nombre,' - ',l.codigo) as nombre
    FROM lugares l
    LEFT JOIN depositos d ON l.deposito_id = d.id
    ORDER BY d.nombre, l.codigo
")->fetchAll();

$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $producto_id = intval($_POST['producto_id']);
    $cliente_id = intval($_POST['cliente_id']);
    $lugar_id = intval($_POST['lugar_id']);
    $cantidad = floatval($_POST['cantidad']);
    $fecha_ingreso = $_POST['fecha_ingreso'];
    $fecha_vencimiento = $_POST['fecha_vencimiento'] ?? null;
    $lote = trim($_POST['lote']);

    if (!$producto_id || !$cliente_id || !$lugar_id || $cantidad <= 0 || empty($fecha_ingreso)) {
        $error = "Todos los campos obligatorios.";
    } else {
        $stmt = $pdo->prepare("INSERT INTO stock 
            (producto_id, cliente_id, lugar_id, cantidad, fecha_ingreso, fecha_vencimiento, lote) 
            VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$producto_id, $cliente_id, $lugar_id, $cantidad, $fecha_ingreso, $fecha_vencimiento, $lote]);
        header("Location: list.php");
        exit;
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Registrar Entrada de Stock</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        body { background: #f8fafb; }
        .card { max-width: 540px; margin: 40px auto; box-shadow: 0 3px 15px #0001; }
    </style>
</head>
<body>
<div class="container">
    <div class="card p-4">
        <h3 class="mb-4 text-primary"><i class="bi bi-box-arrow-in-down"></i> Registrar entrada de stock</h3>
        <?php if($error): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <form method="post" autocomplete="off">
            <div class="mb-3">
                <label class="form-label">Producto <span class="text-danger">*</span></label>
                <select name="producto_id" class="form-select" required>
                    <option value="">Seleccione...</option>
                    <?php foreach($productos as $p): ?>
                        <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['descripcion']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3">
                <label class="form-label">Cliente <span class="text-danger">*</span></label>
                <select name="cliente_id" class="form-select" required>
                    <option value="">Seleccione...</option>
                    <?php foreach($clientes as $c): ?>
                        <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['razon_social']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3">
                <label class="form-label">Lugar <span class="text-danger">*</span></label>
                <select name="lugar_id" class="form-select" required>
                    <option value="">Seleccione...</option>
                    <?php foreach($lugares as $l): ?>
                        <option value="<?= $l['id'] ?>"><?= htmlspecialchars($l['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3">
                <label class="form-label">Cantidad <span class="text-danger">*</span></label>
                <input type="number" step="0.001" name="cantidad" class="form-control" required>
            </div>
            <div class="mb-3">
                <label class="form-label">Fecha ingreso <span class="text-danger">*</span></label>
                <input type="date" name="fecha_ingreso" class="form-control" required>
            </div>
            <div class="mb-3">
                <label class="form-label">Fecha vencimiento</label>
                <input type="date" name="fecha_vencimiento" class="form-control">
            </div>
            <div class="mb-3">
                <label class="form-label">Lote</label>
                <input type="text" name="lote" class="form-control">
            </div>
            <div class="d-flex justify-content-between mt-4">
                <a href="list.php" class="btn btn-secondary"><i class="bi bi-arrow-left-circle"></i> Volver</a>
                <button type="submit" class="btn btn-success"><i class="bi bi-check-circle"></i> Registrar</button>
            </div>
        </form>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

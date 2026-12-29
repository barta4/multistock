<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
require_login();
require_permission('stock.entrada.crear', $pdo);
asegurar_esquema_lotes($pdo);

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
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF).";
    } else {
        generate_csrf_token();
        $producto_id = intval($_POST['producto_id']);
        $cliente_id = intval($_POST['cliente_id']);
        $lugar_id = intval($_POST['lugar_id']);
        $cantidad = floatval($_POST['cantidad']);
        $fecha_ingreso = trim($_POST['fecha_ingreso'] ?? '');
        $fecha_vencimiento_raw = $_POST['fecha_vencimiento'] ?? null;
        $fecha_fabricacion_raw = $_POST['fecha_fabricacion'] ?? null;
        $lote = lote_normalizar_codigo($_POST['lote'] ?? '');

        // Validar que el producto pertenece al cliente
        $stmt_val = $pdo->prepare("SELECT cliente_id FROM productos WHERE id = ?");
        $stmt_val->execute([$producto_id]);
        $producto_cliente = $stmt_val->fetchColumn();

        if (!$producto_id || !$cliente_id || !$lugar_id || $cantidad <= 0 || empty($fecha_ingreso)) {
            $error = "Todos los campos obligatorios.";
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_ingreso)) {
            $error = "La fecha de ingreso no es válida.";
        } elseif ($producto_cliente === false || $producto_cliente != $cliente_id) {
            $error = "El producto no pertenece al cliente seleccionado.";
        } else {
            try {
                [$fecha_vencimiento, $fecha_fabricacion] = lote_validar_fechas($fecha_vencimiento_raw, $fecha_fabricacion_raw);
                $ref_lote = lote_validar_consistencia($pdo, $producto_id, $lote, $fecha_vencimiento, $fecha_fabricacion);
                $lote_id_ref = $ref_lote['lote_id'] ?? null;

                // Se registra como movimiento PENDIENTE de aprobación (nunca stock directo):
                // el stock se crea/actualiza solo cuando un supervisor aprueba.
                $usuario_id = $_SESSION['user_id'];
                $grupo_operacion = date('Ymd_His') . '_' . $usuario_id . '_' . uniqid();
                $stmt = $pdo->prepare("
                    INSERT INTO movimientos_stock
                        (producto_id, cliente_id, lugar_id, lote, lote_id, fecha_ingreso, fecha_vencimiento, fecha_fabricacion,
                         fecha, tipo, cantidad, usuario_id, observaciones, estado, fecha_creacion, grupo_operacion)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'entrada', ?, ?, 'Alta manual directa de stock', 'pendiente', NOW(), ?)
                ");
                $stmt->execute([
                    $producto_id, $cliente_id, $lugar_id, $lote, $lote_id_ref,
                    $fecha_ingreso, $fecha_vencimiento, $fecha_fabricacion,
                    fecha_movimiento_sql($fecha_ingreso),
                    $cantidad, $usuario_id, $grupo_operacion
                ]);
                header("Location: pendientes_operario.php?ok=1");
                exit;
            } catch (Exception $e) {
                $error = $e->getMessage();
            }
        }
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
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'almacen'); ?>

<div class="container">
    <div class="card p-4">
        <h3 class="mb-4 text-primary"><i class="bi bi-box-arrow-in-down"></i> Registrar entrada de stock</h3>
        <?php if($error): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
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
                <label class="form-label">Fecha fabricación</label>
                <input type="date" name="fecha_fabricacion" class="form-control">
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

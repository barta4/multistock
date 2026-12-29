<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/remito_helpers.php';
require_operador();

$lugares = $pdo->query("SELECT l.id, CONCAT(d.nombre,' - ',l.codigo) as nombre FROM lugares l JOIN depositos d ON l.deposito_id = d.id ORDER BY d.nombre, l.codigo")->fetchAll();
$terceros = $pdo->query("SELECT id, CONCAT(nombre, ' ', apellido) as nombre_completo FROM terceros ORDER BY nombre, apellido")->fetchAll();

$error = "";
$success = "";
// Fecha de salida elegida por el operador (hoy por defecto)
$fecha_salida_form = trim((string)($_POST['fecha_salida'] ?? '')) ?: date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usuario_id = $_SESSION['user_id'];
    $lugar_id = intval($_POST['lugar_id'] ?? 0);
    $tercero_id = !empty($_POST['tercero_id']) ? trim((string)$_POST['tercero_id']) : null;

    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF). Por favor reintente.";
    } elseif ($lugar_id <= 0 || empty($productos_ids = $_POST['producto_id'] ?? []) || empty($cantidades = $_POST['cantidad'] ?? [])) {
        $error = "Debe seleccionar una ubicación y agregar al menos un producto.";
    } else {
        $pdo->beginTransaction();
        try {
            // Fecha de salida: obligatoria, válida y no futura
            $fecha_error = null;
            $fecha_salida = normalizar_fecha_salida($_POST['fecha_salida'] ?? null, $fecha_error);
            if ($fecha_salida === null) {
                throw new Exception($fecha_error);
            }
            $fecha_movimiento = fecha_movimiento_sql($fecha_salida);

            $salidas_registradas = 0;
            $grupo_operacion = date('Ymd_His') . '_' . $usuario_id . '_' . uniqid();

            for ($i = 0; $i < count($productos_ids); $i++) {
                $producto_id = intval($productos_ids[$i]);
                $cantidad_solicitada = floatval($cantidades[$i] ?? 0);

                if ($producto_id > 0 && $cantidad_solicitada > 0) {
                    // Validar stock disponible (físico - reservas pendientes con signo real).
                    // FOR UPDATE serializa salidas concurrentes sobre los mismos lotes.
                    // FEFO: lotes sin vencimiento al FINAL (NULLS LAST explícito).
                    $signo_rsv_op = movimientos_signo_sql('m');
                    $ep_sql_op = movimientos_entradas_posteriores_sql('s.id', 'ep');
                    $stmt_stock = $pdo->prepare("
                        SELECT s.id,
                               GREATEST(0, s.cantidad - COALESCE(({$ep_sql_op}), 0)) - COALESCE((
                                   SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
                                   FROM movimientos_stock m
                                   WHERE m.stock_id = s.id AND m.estado IN ('pendiente', 'revisado_operario')
                                     AND {$signo_rsv_op} = -1
                               ), 0) as stock_disponible
                        FROM stock s
                        WHERE s.producto_id = ? AND s.lugar_id = ? AND s.cantidad > 0
                          AND s.fecha_ingreso <= ?
                        ORDER BY CASE WHEN s.fecha_vencimiento IS NULL THEN 1 ELSE 0 END, s.fecha_vencimiento ASC, s.fecha_ingreso ASC, s.id ASC
                        FOR UPDATE
                    ");
                    $stmt_stock->execute([$fecha_salida, $producto_id, $lugar_id, $fecha_salida]);
                    $lotes_disponibles = $stmt_stock->fetchAll();

                    // Filtrar lotes con disponible real (> 0) para el FEFO
                    $lotes_disponibles = array_values(array_filter($lotes_disponibles, function ($l) {
                        return floatval($l['stock_disponible']) > 0;
                    }));

                    $stock_total_disponible = array_sum(array_column($lotes_disponibles, 'stock_disponible'));

                    if ($stock_total_disponible < $cantidad_solicitada) {
                        throw new Exception("Stock insuficiente para el producto en la fila " . ($i + 1) . ". Disponible: {$stock_total_disponible}, Solicitado: {$cantidad_solicitada}");
                    }

                    // Distribuir la salida entre los lotes (FEFO)
                    $cantidad_restante = $cantidad_solicitada;
                    foreach ($lotes_disponibles as $lote) {
                        if ($cantidad_restante <= 0) break;

                        $cantidad_a_retirar = min($cantidad_restante, floatval($lote['stock_disponible']));

                        $stmt_mov = $pdo->prepare("INSERT INTO movimientos_stock (stock_id, producto_id, cliente_id, lugar_id, tipo, cantidad, usuario_id, tercero_id, estado, fecha, fecha_creacion, grupo_operacion) VALUES (?, ?, (SELECT cliente_id FROM productos WHERE id=?), ?, 'salida', ?, ?, ?, 'pendiente', ?, NOW(), ?)");
                        $stmt_mov->execute([$lote['id'], $producto_id, $producto_id, $lugar_id, $cantidad_a_retirar, $usuario_id, $tercero_id, $fecha_movimiento, $grupo_operacion]);

                        $cantidad_restante -= $cantidad_a_retirar;
                    }
                    $salidas_registradas++;
                }
            }

            if ($salidas_registradas > 0) {
                $numero_remito = generarNumeroRemito($pdo);
                if ($numero_remito) {
                    $stmt_rem = $pdo->prepare("
                        INSERT INTO remitos (numero_remito, grupo_operacion, tercero_id, fecha_emision, condiciones_entrega, estado)
                        VALUES (?, ?, ?, ?, '', 'borrador')
                    ");
                    $stmt_rem->execute([$numero_remito, $grupo_operacion, $tercero_id, $fecha_movimiento]);
                }
            }

            $pdo->commit();
            $success = "¡Se registraron {$salidas_registradas} salidas con fecha " . date('d/m/Y', strtotime($fecha_salida)) . "! Quedan pendientes de aprobación.";
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = "Error al registrar la salida: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Salida de Stock - WMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/operador.css">
</head>
<body>
    <div class="container-fluid">
        <header class="operator-header" style="background: linear-gradient(135deg, #dc3545 0%, #c32a3a 100%);">
            <div class="d-flex justify-content-between align-items-center">
                <a href="dashboard.php" class="btn btn-sm btn-outline-light"><i class="bi bi-arrow-left"></i> Volver</a>
                <h1 class="h4 mb-0"><i class="bi bi-box-arrow-up"></i> Salida de Stock</h1>
                <div style="width: 60px;"></div>
            </div>
        </header>

        <main class="mt-4">
            <?php if ($success): ?>
                <div class="alert alert-success text-center"><i class="bi bi-check-circle-fill"></i> <?= htmlspecialchars($success) ?></div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-danger text-center"><i class="bi bi-exclamation-triangle-fill"></i> <?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form id="salidaForm" method="POST" class="needs-validation" novalidate>
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label for="lugar_id" class="form-label fw-bold">Ubicación de Origen</label>
                        <select class="form-select form-select-lg" id="lugar_id" name="lugar_id" required>
                            <option value="" disabled selected>Seleccionar ubicación...</option>
                            <?php foreach ($lugares as $lugar): ?>
                                <option value="<?= $lugar['id'] ?>"><?= htmlspecialchars($lugar['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="fecha_salida" class="form-label fw-bold">Fecha de Salida</label>
                        <input type="date" class="form-select form-select-lg" id="fecha_salida" name="fecha_salida"
                               required max="<?= date('Y-m-d') ?>"
                               value="<?= htmlspecialchars($fecha_salida_form, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-md-4">
                        <label for="tercero_id" class="form-label fw-bold">Destinatario (Opcional)</label>
                        <select class="form-select form-select-lg" id="tercero_id" name="tercero_id">
                            <option value="">Sin destinatario</option>
                            <?php foreach ($terceros as $tercero): ?>
                                <option value="<?= $tercero['id'] ?>"><?= htmlspecialchars($tercero['nombre_completo']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-mobile" id="salidaTable">
                        <thead>
                            <tr>
                                <th>Producto</th>
                                <th>Cant. a Retirar</th>
                                <th>Stock Disponible</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="product-row">
                                <td data-label="Producto">
                                    <div class="input-group">
                                        <input type="text" class="form-control product-code" placeholder="Escanear o buscar..." required>
                                        <button class="btn btn-secondary scan-btn" type="button"><i class="bi bi-upc-scan"></i></button>
                                    </div>
                                    <input type="hidden" name="producto_id[]" class="product-id">
                                    <div class="product-info small text-muted mt-1"></div>
                                </td>
                                <td data-label="Cant. a Retirar">
                                    <input type="number" step="any" class="form-control quantity-input" name="cantidad[]" placeholder="0" required>
                                </td>
                                <td data-label="Stock Disponible">
                                    <div class="stock-info-display">--</div>
                                </td>
                                <td>
                                    <button type="button" class="btn btn-sm btn-outline-danger remove-row-btn"><i class="bi bi-trash"></i></button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="d-flex justify-content-between mt-3">
                    <button type="button" id="addRowBtn" class="btn btn-info"><i class="bi bi-plus-circle"></i> Agregar Fila</button>
                    <button type="submit" class="btn btn-danger btn-lg"><i class="bi bi-check-circle-fill"></i> Registrar Salida</button>
                </div>
            </form>
        </main>
    </div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('salidaForm');
    const tableBody = document.querySelector('#salidaTable tbody');
    const addRowBtn = document.getElementById('addRowBtn');
    const lugarSelect = document.getElementById('lugar_id');
    const fechaSalidaInput = document.getElementById('fecha_salida');

    let searchTimeout;

    function initializeRowEvents(row) {
        const codigoInput = row.querySelector('.product-code');
        const scanButton = row.querySelector('.scan-btn');
        const removeButton = row.querySelector('.remove-row-btn');
        const quantityInput = row.querySelector('.quantity-input');

        codigoInput.addEventListener('input', () => handleProductSearch(codigoInput));
        scanButton.addEventListener('click', () => { /* Lógica de escáner aquí */ });
        removeButton.addEventListener('click', () => {
            if (tableBody.rows.length > 1) row.remove();
            else alert('Debe haber al menos una fila.');
        });
        quantityInput.addEventListener('input', () => checkStock(quantityInput));
    }

    function handleProductSearch(inputElement) {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(() => fetchProductData(inputElement), 500);
    }

    function fetchProductData(inputElement) {
        const codigo = inputElement.value.trim();
        if (codigo.length < 3) return;

        fetch(`api.php?action=get_product&codigo=${encodeURIComponent(codigo)}`)
            .then(response => response.json())
            .then(data => {
                const row = inputElement.closest('tr');
                if (data.success && data.product) {
                    row.querySelector('.product-id').value = data.product.id;
                    row.querySelector('.product-info').innerHTML = `<strong>${data.product.descripcion}</strong><br>${data.product.cliente_nombre}`;
                    inputElement.classList.add('is-valid');
                    inputElement.classList.remove('is-invalid');
                    updateStockInfo(row);
                } else {
                    resetProductInfo(row);
                    inputElement.classList.add('is-invalid');
                }
            });
    }

    function updateStockInfo(row) {
        const productoId = row.querySelector('.product-id').value;
        const lugarId = lugarSelect.value;
        const stockDisplay = row.querySelector('.stock-info-display');

        if (!productoId || !lugarId) {
            stockDisplay.innerHTML = '--';
            stockDisplay.dataset.available = '0';
            return;
        }

        stockDisplay.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
        const fechaSalida = fechaSalidaInput ? fechaSalidaInput.value : '';
        fetch(`api.php?action=get_stock_disponible&producto_id=${productoId}&lugar_id=${lugarId}&fecha_salida=${encodeURIComponent(fechaSalida)}`)
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const stock = parseFloat(data.stock_disponible).toFixed(2);
                    stockDisplay.innerHTML = `<strong>${stock}</strong> unid.`;
                    stockDisplay.dataset.available = stock;
                    checkStock(row.querySelector('.quantity-input'));
                } else {
                    stockDisplay.innerHTML = '<span class="text-danger">Error</span>';
                    stockDisplay.dataset.available = '0';
                }
            });
    }

    function checkStock(quantityInput) {
        const row = quantityInput.closest('tr');
        const stockDisplay = row.querySelector('.stock-info-display');
        const available = parseFloat(stockDisplay.dataset.available || '0');
        const requested = parseFloat(quantityInput.value || '0');

        if (requested > 0 && requested > available) {
            quantityInput.classList.add('is-invalid');
            quantityInput.classList.remove('is-valid');
        } else if (requested > 0) {
            quantityInput.classList.add('is-valid');
            quantityInput.classList.remove('is-invalid');
        } else {
            quantityInput.classList.remove('is-valid', 'is-invalid');
        }
    }

    function resetProductInfo(row) {
        row.querySelector('.product-id').value = '';
        row.querySelector('.product-info').textContent = '';
        row.querySelector('.product-code').classList.remove('is-valid', 'is-invalid');
        row.querySelector('.stock-info-display').innerHTML = '--';
        row.querySelector('.stock-info-display').dataset.available = '0';
    }

    lugarSelect.addEventListener('change', () => {
        tableBody.querySelectorAll('.product-row').forEach(row => updateStockInfo(row));
    });

    if (fechaSalidaInput) {
        fechaSalidaInput.addEventListener('change', () => {
            tableBody.querySelectorAll('.product-row').forEach(row => updateStockInfo(row));
        });
    }

    addRowBtn.addEventListener('click', () => {
        const newRow = tableBody.rows[0].cloneNode(true);
        newRow.querySelectorAll('input').forEach(input => input.value = '');
        resetProductInfo(newRow);
        tableBody.appendChild(newRow);
        initializeRowEvents(newRow);
    });

    initializeRowEvents(tableBody.rows[0]);

    <?php if ($success): ?>
        form.reset();
        while (tableBody.rows.length > 1) tableBody.deleteRow(1);
        resetProductInfo(tableBody.rows[0]);
    <?php endif; ?>
});
</script>
</body>
</html>

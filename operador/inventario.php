<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_operador();

$error = "";
$success = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usuario_id = $_SESSION['user_id'];
    $lugar_id = intval($_POST['lugar_id'] ?? 0);

    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF). Por favor reintente.";
    } else {
        generate_csrf_token();

        $productos_ids = $_POST['producto_id'] ?? [];
        $cantidades_contadas = $_POST['cantidad_contada'] ?? [];

        if ($lugar_id <= 0 || empty($productos_ids)) {
            $error = "Debe seleccionar una ubicación y contar al menos un producto.";
        } else {
            $pdo->beginTransaction();
            try {
                $grupo_operacion = date('Ymd_His') . '_AJUSTE_' . $usuario_id;
                $ajustes_registrados = 0;

                for ($i = 0; $i < count($productos_ids); $i++) {
                    $producto_id = intval($productos_ids[$i]);
                    $cantidad_contada = floatval($cantidades_contadas[$i] ?? -1);

                    if ($producto_id <= 0 || $cantidad_contada < 0) continue;

                    // Validar que el producto existe y pertenece a un cliente válido
                    $stmt_prod = $pdo->prepare("
                        SELECT p.cliente_id
                        FROM productos p
                        JOIN clientes c ON p.cliente_id = c.id
                        WHERE p.id = ?
                    ");
                    $stmt_prod->execute([$producto_id]);
                    $cliente_id = $stmt_prod->fetchColumn();
                    if ($cliente_id === false) continue;

                    // Stock del sistema SIEMPRE recalculado en el servidor
                    // (físico actual del producto en la ubicación)
                    $stmt_sys = $pdo->prepare("
                        SELECT COALESCE(SUM(cantidad), 0) FROM stock
                        WHERE producto_id = ? AND lugar_id = ?
                    ");
                    $stmt_sys->execute([$producto_id, $lugar_id]);
                    $cantidad_sistema = floatval($stmt_sys->fetchColumn());

                    // Comparación con tolerancia para evitar falsos positivos por redondeo
                    if (abs($cantidad_contada - $cantidad_sistema) < 0.0001) continue;

                    $diferencia = $cantidad_contada - $cantidad_sistema;
                    $es_negativo = $diferencia < 0;
                    $magnitud = abs($diferencia);
                    $marcador = $es_negativo ? '(Ajuste -)' : '(Ajuste +)';

                    $stmt = $pdo->prepare(
                        "INSERT INTO movimientos_stock (producto_id, cliente_id, lugar_id, tipo, cantidad, usuario_id, estado, fecha, fecha_creacion, grupo_operacion, observaciones)
                         VALUES (?, ?, ?, 'ajuste', ?, ?, 'pendiente', NOW(), NOW(), ?, ?)"
                    );
                    $observacion = "Conteo de inventario. Sistema: {$cantidad_sistema}, Contado: {$cantidad_contada}. {$marcador}";
                    $stmt->execute([$producto_id, $cliente_id, $lugar_id, $magnitud, $usuario_id, $grupo_operacion, $observacion]);
                    $ajustes_registrados++;
                }

                $pdo->commit();
                if ($ajustes_registrados > 0) {
                    $success = "¡Conteo finalizado! Se registraron {$ajustes_registrados} ajustes pendientes de aprobación.";
                } else {
                    $success = "¡Conteo finalizado! No se encontraron discrepancias en el stock.";
                }
            } catch (Exception $e) {
                $pdo->rollBack();
                $error = "Error al registrar el conteo: " . $e->getMessage();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Conteo de Inventario - WMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/operador.css">
</head>
<body>
    <div class="container-fluid">
        <header class="operator-header" style="background: linear-gradient(135deg, #ffc107 0%, #ff9800 100%);">
            <div class="d-flex justify-content-between align-items-center">
                <a href="dashboard.php" class="btn btn-sm btn-outline-dark"><i class="bi bi-arrow-left"></i> Volver</a>
                <h1 class="h4 mb-0 text-dark"><i class="bi bi-clipboard-check"></i> Conteo de Inventario</h1>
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

            <!-- PASO 1: SELECCIONAR UBICACIÓN -->
            <div id="location-step">
                <div class="card p-4 text-center">
                    <h4 class="mb-3"><i class="bi bi-geo-alt-fill"></i> Paso 1: Escanear Ubicación</h4>
                    <div class="input-group input-group-lg">
                        <input type="text" id="location-code-input" class="form-control" placeholder="Escanear o escribir código de ubicación...">
                        <button class="btn btn-success" type="button" id="validate-location-btn"><i class="bi bi-check-lg"></i> Validar</button>
                        <button class="btn btn-primary" type="button" id="scan-location-btn" title="Escanear con cámara"><i class="bi bi-upc-scan"></i></button>
                    </div>
                    <div id="location-error" class="text-danger mt-2"></div>
                </div>
            </div>

            <!-- PASO 2: CONTAR PRODUCTOS -->
            <div id="products-step" style="display: none;">
                <div class="card mb-3">
                    <div class="card-body d-flex justify-content-between align-items-center">
                        <div>
                            <h5 class="mb-0">Ubicación: <strong id="locked-location-name"></strong></h5>
                            <small class="text-muted" id="locked-location-depot"></small>
                        </div>
                        <button id="change-location-btn" class="btn btn-sm btn-outline-secondary"><i class="bi bi-pencil"></i> Cambiar</button>
                    </div>
                </div>

                <form id="inventoryForm" method="POST">
                    <input type="hidden" id="lugar_id" name="lugar_id">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                    <div class="table-responsive">
                        <table class="table table-mobile" id="inventoryTable">
                            <thead>
                                <tr>
                                    <th>Producto</th>
                                    <th>Stock Sistema</th>
                                    <th>Stock Contado</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <!-- Fila de plantilla -->
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex justify-content-between mt-3">
                        <button type="button" id="addRowBtn" class="btn btn-info"><i class="bi bi-plus-circle"></i> Agregar Fila</button>
                        <button type="submit" class="btn btn-warning btn-lg text-dark"><i class="bi bi-check-all"></i> Finalizar Conteo</button>
                    </div>
                </form>
            </div>
        </main>
    </div>

    <!-- Modal para el escáner -->
    <div class="modal fade" id="scannerModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h5 class="modal-title">Escanear Código</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><div id="reader-container"><div id="reader"></div></div><div id="scanner-status" class="text-center text-muted mt-2"></div></div></div></div></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // Elementos de la UI
    const locationStep = document.getElementById('location-step');
    const productsStep = document.getElementById('products-step');
    const locationInput = document.getElementById('location-code-input');
    const validateLocationBtn = document.getElementById('validate-location-btn');
    const scanLocationBtn = document.getElementById('scan-location-btn');
    const changeLocationBtn = document.getElementById('change-location-btn');
    const lockedLocationName = document.getElementById('locked-location-name');
    const lockedLocationDepot = document.getElementById('locked-location-depot');
    const lugarIdInput = document.getElementById('lugar_id');
    const tableBody = document.querySelector('#inventoryTable tbody');
    const addRowBtn = document.getElementById('addRowBtn');

    // Lógica del escáner
    const scannerModal = new bootstrap.Modal(document.getElementById('scannerModal'));
    let html5QrCode = null;
    let activeScannerInput = null;
    let isScanningLocation = false;

    // --- PASO 1: LÓGICA DE UBICACIÓN ---

    scanLocationBtn.addEventListener('click', () => {
        isScanningLocation = true;
        activeScannerInput = locationInput;
        scannerModal.show();
    });

    locationInput.addEventListener('change', () => {
        validateLocation(locationInput.value.trim());
    });
    locationInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            validateLocation(locationInput.value.trim());
        }
    });
    if (validateLocationBtn) {
        validateLocationBtn.addEventListener('click', () => {
            validateLocation(locationInput.value.trim());
        });
    }

    changeLocationBtn.addEventListener('click', () => {
        locationStep.style.display = 'block';
        productsStep.style.display = 'none';
        locationInput.value = '';
        locationInput.focus();
        tableBody.innerHTML = ''; // Limpiar tabla
    });

    function validateLocation(code) {
        if (!code) return;
        const locationError = document.getElementById('location-error');
        locationError.textContent = 'Validando...';

        fetch(`api.php?action=get_location&codigo=${encodeURIComponent(code)}`)
            .then(response => response.json())
            .then(data => {
                if (data.success && data.location) {
                    lockLocation(data.location);
                    locationError.textContent = '';
                } else {
                    locationError.textContent = 'Ubicación no encontrada. Intente de nuevo.';
                }
            })
            .catch(() => {
                locationError.textContent = 'Error de conexión al validar la ubicación.';
            });
    }

    function lockLocation(location) {
        locationStep.style.display = 'none';
        productsStep.style.display = 'block';
        lockedLocationName.textContent = location.codigo;
        lockedLocationDepot.textContent = `Depósito: ${location.deposito_nombre}`;
        lugarIdInput.value = location.id;
        addRowBtn.click(); // Añadir la primera fila para productos
    }

    // --- PASO 2: LÓGICA DE PRODUCTOS ---

    addRowBtn.addEventListener('click', () => {
        const newRow = document.createElement('tr');
        newRow.className = 'product-row';
        newRow.innerHTML = `
            <td data-label="Producto">
                <div class="input-group">
                    <input type="text" class="form-control product-code" placeholder="Escanear...">
                    <button class="btn btn-secondary scan-btn" type="button"><i class="bi bi-upc-scan"></i></button>
                </div>
                <input type="hidden" name="producto_id[]" class="product-id">
                <div class="product-info small text-muted mt-1"></div>
            </td>
            <td data-label="Stock Sistema">
                <input type="text" name="cantidad_sistema[]" class="form-control-plaintext text-center" readonly value="--">
            </td>
            <td data-label="Stock Contado">
                <input type="number" step="any" name="cantidad_contada[]" class="form-control quantity-input" placeholder="0" required>
            </td>
            <td><button type="button" class="btn btn-sm btn-outline-danger remove-row-btn"><i class="bi bi-trash"></i></button></td>
        `;
        tableBody.appendChild(newRow);
        initializeRowEvents(newRow);
        newRow.querySelector('.product-code').focus();
    });

    function initializeRowEvents(row) {
        const productCodeInput = row.querySelector('.product-code');
        row.querySelector('.scan-btn').addEventListener('click', () => {
            isScanningLocation = false;
            activeScannerInput = productCodeInput;
            scannerModal.show();
        });
        row.querySelector('.remove-row-btn').addEventListener('click', () => row.remove());
        productCodeInput.addEventListener('change', () => fetchProductStock(productCodeInput));
        productCodeInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                fetchProductStock(productCodeInput);
            }
        });
    }

    function fetchProductStock(input) {
        const code = input.value.trim();
        const row = input.closest('tr');
        if (!code) return;

        // Primero, obtener el ID del producto
        fetch(`api.php?action=get_product&codigo=${encodeURIComponent(code)}`)
            .then(res => res.json())
            .then(data => {
                if (data.success && data.product) {
                    row.querySelector('.product-id').value = data.product.id;
                    row.querySelector('.product-info').textContent = data.product.descripcion;
                    input.classList.remove('is-invalid');
                    input.classList.add('is-valid');

                    // Ahora, obtener el stock en la ubicación actual
                    const productoId = data.product.id;
                    const lugarId = lugarIdInput.value;
                    fetch(`api.php?action=get_stock_disponible&producto_id=${productoId}&lugar_id=${lugarId}`)
                        .then(res => res.json())
                        .then(stockData => {
                            const stockSistema = stockData.success ? parseFloat(stockData.stock_fisico) : 0;
                            row.querySelector('input[name="cantidad_sistema[]"]').value = stockSistema.toFixed(3);
                            if (stockSistema <= 0) {
                                row.querySelector('.product-info').textContent = `${data.product.descripcion} (Sin stock en esta ubicación)`;
                            }
                            row.querySelector('.quantity-input').focus();
                        });
                } else {
                    row.querySelector('.product-id').value = '';
                    input.classList.remove('is-valid');
                    input.classList.add('is-invalid');
                    row.querySelector('.product-info').textContent = data.error || 'Producto no encontrado';
                }
            });
    }

    // --- LÓGICA GENERAL DEL ESCÁNER ---

    let lastScannedCode = '';
    let lastScannedAt = 0;

    function onScanSuccess(decodedText, decodedResult) {
        const cleanCode = (decodedText || '').trim();
        if (!cleanCode) return;

        const now = Date.now();
        if (cleanCode === lastScannedCode && (now - lastScannedAt) < 1500) {
            return;
        }
        lastScannedCode = cleanCode;
        lastScannedAt = now;

        if (navigator.vibrate) navigator.vibrate(100);
        const readerContainer = document.getElementById('reader-container');
        readerContainer.classList.add('scan-success');
        setTimeout(() => readerContainer.classList.remove('scan-success'), 300);

        if (activeScannerInput) {
            activeScannerInput.value = cleanCode;
            // Disparar evento 'change' para que se procese el código
            activeScannerInput.dispatchEvent(new Event('change'));
        }
        
        if (isScanningLocation) {
            scannerModal.hide();
        } else {
            // Modo continuo para productos
            const statusDiv = document.getElementById('scanner-status');
            statusDiv.textContent = `Escaneado: ${cleanCode}. Listo para el siguiente.`;
            
            const currentRow = activeScannerInput.closest('tr');
            let nextRow = currentRow.nextElementSibling;
            if (!nextRow) {
                addRowBtn.click();
                nextRow = tableBody.querySelector('tr:last-child');
            }
            activeScannerInput = nextRow.querySelector('.product-code');
        }
    }

    const scannerModalEl = document.getElementById('scannerModal');
    scannerModalEl.addEventListener('shown.bs.modal', () => {
        const statusDiv = document.getElementById('scanner-status');
        statusDiv.textContent = 'Apuntá el código de barras dentro del recuadro...';
        lastScannedCode = '';
        lastScannedAt = 0;

        const formats = typeof Html5QrcodeSupportedFormats !== 'undefined'
            ? [
                Html5QrcodeSupportedFormats.CODE_128,
                Html5QrcodeSupportedFormats.CODE_39,
                Html5QrcodeSupportedFormats.EAN_13,
                Html5QrcodeSupportedFormats.EAN_8,
                Html5QrcodeSupportedFormats.ITF,
                Html5QrcodeSupportedFormats.QR_CODE
            ]
            : undefined;

        html5QrCode = new Html5Qrcode("reader", {
            formatsToSupport: formats,
            experimentalFeatures: { useBarCodeDetectorIfSupported: true },
            verbose: false
        });

        const config = {
            fps: 15,
            qrbox: (viewfinderWidth, viewfinderHeight) => ({
                width: Math.max(220, Math.min(340, Math.floor(viewfinderWidth * 0.88))),
                height: Math.max(110, Math.min(180, Math.floor(viewfinderHeight * 0.45)))
            }),
            videoConstraints: {
                facingMode: "environment",
                width: { ideal: 1280 },
                height: { ideal: 720 }
            }
        };

        html5QrCode.start({ facingMode: "environment" }, config, onScanSuccess, () => {})
            .catch(err => {
                statusDiv.textContent = 'No se pudo iniciar la cámara: ' + (err && err.message ? err.message : err);
            });
    });
    scannerModalEl.addEventListener('hidden.bs.modal', () => {
        if (html5QrCode) {
            const stopPromise = html5QrCode.isScanning ? html5QrCode.stop() : Promise.resolve();
            stopPromise.then(() => html5QrCode.clear()).catch(() => {});
        }
    });

    <?php if ($success): ?>
        // Limpiar todo si el formulario se envió con éxito
        changeLocationBtn.click();
    <?php endif; ?>
});
</script>
</body>
</html>
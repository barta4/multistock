<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
require_login();
require_permission('productos.crear', $pdo);
asegurar_esquema_lotes($pdo);

// Obtener categorías, marcas/modelos y clientes existentes
$categorias = $pdo->query("SELECT id, nombre FROM categorias ORDER BY nombre")->fetchAll();
$marcas     = $pdo->query("SELECT nombre FROM marcas ORDER BY nombre")->fetchAll(PDO::FETCH_COLUMN);
$modelos    = $pdo->query("SELECT DISTINCT modelo FROM productos WHERE modelo IS NOT NULL AND modelo!='' ORDER BY modelo")->fetchAll(PDO::FETCH_COLUMN);
$clientes   = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();

// Para autogen de código, busca el último ID
$lastId = $pdo->query("SELECT MAX(id) FROM productos")->fetchColumn();
$nextCode = 'PRD-' . str_pad(($lastId + 1), 5, '0', STR_PAD_LEFT);

$error = "";
$codigo = isset($_POST['codigo']) ? trim($_POST['codigo']) : $nextCode;
$descripcion = isset($_POST['descripcion']) ? trim($_POST['descripcion']) : '';
$categoria_id = isset($_POST['categoria_id']) ? ($_POST['categoria_id'] ? intval($_POST['categoria_id']) : null) : null;
$marca_nombre = isset($_POST['marca_nombre']) ? trim($_POST['marca_nombre']) : '';
$modelo = isset($_POST['modelo']) ? trim($_POST['modelo']) : '';
$referencia_fabrica = isset($_POST['referencia_fabrica']) ? trim($_POST['referencia_fabrica']) : '';
$unidad = isset($_POST['unidad']) ? trim($_POST['unidad']) : '';
$observaciones = isset($_POST['observaciones']) ? trim($_POST['observaciones']) : '';
$cliente_id = isset($_POST['cliente_id']) ? ($_POST['cliente_id'] ? intval($_POST['cliente_id']) : null) : null;

// Initialize numeric specific variables
$volumen = null;
$peso_kg = null;
$stock_minimo = null;
$precio = 0.0;
$controla_lote = !empty($_POST['controla_lote']) ? 1 : 0;
$controla_vencimiento = !empty($_POST['controla_vencimiento']) ? 1 : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validate_csrf_token($_POST['csrf_token'] ?? '')) {
    $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    generate_csrf_token();
    // Actualizar valores desde POST para re-poblar el formulario en caso de error
    $codigo              = trim($_POST['codigo']);
    $descripcion         = trim($_POST['descripcion']);
    $categoria_id        = $_POST['categoria_id'] ? intval($_POST['categoria_id']) : null;
    $marca_nombre        = trim($_POST['marca_nombre']);
    $modelo              = trim($_POST['modelo']);
    $referencia_fabrica  = trim($_POST['referencia_fabrica']);
    $unidad              = trim($_POST['unidad']);
    $observaciones       = trim($_POST['observaciones']);
    $cliente_id          = $_POST['cliente_id'] ? intval($_POST['cliente_id']) : null;

    // Validaciones
    if (empty($codigo)) {
        // Si el código está vacío al enviar, lo autogenera
        $lastId = $pdo->query("SELECT MAX(id) FROM productos")->fetchColumn();
        $codigo = 'PRD-' . str_pad(($lastId + 1), 5, '0', STR_PAD_LEFT);
    }
    if (empty($descripcion)) { $error .= "La descripción es obligatoria. "; }
    if (empty($cliente_id)) { $error .= "El cliente es obligatorio. "; }

    // Validación de precio
    $precio_val = isset($_POST['precio']) ? trim($_POST['precio']) : '';
    if ($precio_val === '') {
        $error .= "El precio es obligatorio. ";
    } else {
        // Limpiar el valor: remover espacios, cambiar comas por puntos
        $precio_clean = str_replace([' ', ','], ['', '.'], $precio_val);
        if (!is_numeric($precio_clean) || floatval($precio_clean) < 0) {
            $error .= "El precio debe ser un número mayor o igual a cero. ";
        } else {
            $precio = round(floatval($precio_clean), 2);
        }
    }

    // Validación de volumen (m3)
    $volumen_val = isset($_POST['volumen']) ? trim($_POST['volumen']) : '';
    if ($volumen_val !== '') {
        $volumen_clean = str_replace([' ', ','], ['', '.'], $volumen_val);
        if (!is_numeric($volumen_clean) || floatval($volumen_clean) < 0) {
            $error .= "El volumen debe ser un número no negativo. ";
        } else {
            $volumen = round(floatval($volumen_clean), 4);
        }
    }

    // Validación de peso (kg)
    $peso_val = isset($_POST['peso_kg']) ? trim($_POST['peso_kg']) : '';
    if ($peso_val !== '') {
        $peso_clean = str_replace([' ', ','], ['', '.'], $peso_val);
        if (!is_numeric($peso_clean) || floatval($peso_clean) < 0) {
            $error .= "El peso debe ser un número no negativo. ";
        } else {
            $peso_kg = round(floatval($peso_clean), 3);
        }
    }

    // Validación de stock_minimo
    $stock_minimo_val = isset($_POST['stock_minimo']) ? trim($_POST['stock_minimo']) : '';
    if ($stock_minimo_val !== '') {
        $stock_clean = str_replace([' ', ','], ['', '.'], $stock_minimo_val);
        if (!is_numeric($stock_clean) || floatval($stock_clean) < 0) {
            $error .= "El stock mínimo debe ser un número no negativo. ";
        } else {
            $stock_minimo = round(floatval($stock_clean), 3);
        }
    }

    // MARCA: si no existe la marca, la crea
    $marca_id = null;
    if (!empty($marca_nombre)) {
        $stmt = $pdo->prepare("SELECT id FROM marcas WHERE nombre = ?");
        $stmt->execute([$marca_nombre]);
        $marca_id = $stmt->fetchColumn();
        if (!$marca_id) {
            $stmt = $pdo->prepare("INSERT INTO marcas (nombre) VALUES (?)");
            $stmt->execute([$marca_nombre]);
            $marca_id = $pdo->lastInsertId();
        }
    }

    if (empty($error)) {
        $stmt = $pdo->prepare(
            "INSERT INTO productos
            (codigo, descripcion, categoria_id, marca_id, modelo, referencia_fabrica, volumen, peso_kg, unidad, stock_minimo, controla_lote, controla_vencimiento, precio, observaciones, cliente_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $codigo, $descripcion, $categoria_id, $marca_id, $modelo, $referencia_fabrica, $volumen, $peso_kg, $unidad, $stock_minimo, $controla_lote, $controla_vencimiento, $precio, $observaciones, $cliente_id
        ]);
        header("Location: list.php?status=added");
        exit;
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Agregar Producto</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        .container {
            padding: 2rem 1rem;
        }
        .card {
            max-width: 900px;
            margin: 20px auto;
            background: rgba(255, 255, 255, 0.95);
            border-radius: 20px;
            box-shadow: 0 25px 50px rgba(0, 0, 0, 0.15);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            overflow: hidden;
        }
        .card-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 2rem;
            border: none;
            position: relative;
        }
        .card-header h2 {
            margin: 0;
            font-weight: 700;
            font-size: 1.8rem;
            position: relative;
            z-index: 1;
        }
        .card-body {
            padding: 2.5rem;
        }
        .form-label {
            font-weight: 600;
            color: #4a5568;
            margin-bottom: 0.5rem;
            font-size: 0.9rem;
        }
        .form-control, .form-select {
            border: 2px solid #e2e8f0;
            border-radius: 12px;
            padding: 0.75rem 1rem;
            font-size: 0.95rem;
            transition: all 0.3s ease;
            background: #fff;
        }
        .form-control:focus, .form-select:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.15);
            background: #fff;
        }
        .numeric-input {
            font-family: 'Courier New', monospace;
            text-align: right;
        }
        .btn {
            border-radius: 12px;
            padding: 0.75rem 1.5rem;
            font-weight: 600;
            transition: all 0.3s ease;
            font-size: 0.95rem;
        }
        .btn-success {
            background: linear-gradient(135deg, #56ab2f 0%, #a8e6cf 100%);
            border: none;
            box-shadow: 0 4px 15px rgba(86, 171, 47, 0.3);
        }
        .btn-success:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(86, 171, 47, 0.4);
        }
        .btn-secondary {
            background: linear-gradient(135deg, #6c757d 0%, #9ca3af 100%);
            border: none;
            color: white;
        }
        .alert {
            border: none;
            border-radius: 12px;
            padding: 1rem 1.5rem;
            margin-bottom: 1.5rem;
        }
        .alert-danger {
            background: linear-gradient(135deg, #ff6b6b 0%, #ee5a52 100%);
            color: white;
        }
        .text-danger {
            color: #e53e3e !important;
            font-weight: 600;
        }
        .text-muted {
            color: #718096 !important;
            font-size: 0.85rem;
        }
        .input-group-text {
            background: #f7fafc;
            border: 2px solid #e2e8f0;
            border-right: none;
            color: #4a5568;
            font-weight: 600;
        }
        .form-actions {
            background: #f8fafc;
            padding: 1.5rem 2.5rem;
            margin: 0 -2.5rem -2.5rem;
            border-top: 1px solid #e2e8f0;
        }
        .unit-label {
            font-size: 0.75rem;
            color: #666;
            font-weight: normal;
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'maestros'); ?>

<div class="container">
    <div class="card">
        <div class="card-header">
            <h2><i class="bi bi-bag-plus me-3"></i>Agregar Nuevo Producto</h2>
        </div>
        <div class="card-body">
            <?php if($error): ?>
                <div class="alert alert-danger">
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    <?= nl2br(htmlspecialchars(trim($error))) ?>
                </div>
            <?php endif; ?>
            <form method="post" autocomplete="off" id="productForm">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-upc-scan me-1"></i>
                            Código
                            <small class="text-muted d-block">(se genera automáticamente si se deja vacío)</small>
                        </label>
                        <input type="text"
                               class="form-control"
                               name="codigo"
                               id="codigo"
                               placeholder="Ej: PRD-00001"
                               value="<?= htmlspecialchars($codigo) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-tag me-1"></i>
                            Nombre del Producto <span class="text-danger">*</span>
                        </label>
                        <input type="text"
                               class="form-control"
                               name="descripcion"
                               required
                               placeholder="Ingrese el nombre del producto"
                               value="<?= htmlspecialchars($descripcion) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-person-badge me-1"></i>
                            Cliente <span class="text-danger">*</span>
                        </label>
                        <select name="cliente_id" class="form-select" required>
                            <option value="">Seleccione un cliente...</option>
                            <?php foreach($clientes as $cli): ?>
                                <option value="<?= $cli['id'] ?>" <?= ($cliente_id == $cli['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($cli['razon_social']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-collection me-1"></i>
                            Categoría
                        </label>
                        <select name="categoria_id" class="form-select">
                            <option value="">Seleccione una categoría...</option>
                            <?php foreach($categorias as $cat): ?>
                                <option value="<?= $cat['id'] ?>" <?= ($categoria_id == $cat['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($cat['nombre']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-award me-1"></i>
                            Marca
                        </label>
                        <input type="text"
                               class="form-control"
                               name="marca_nombre"
                               id="marca_nombre"
                               list="marcasList"
                               placeholder="Escriba o seleccione una marca..."
                               autocomplete="off"
                               value="<?= htmlspecialchars($marca_nombre) ?>">
                        <datalist id="marcasList">
                            <?php foreach($marcas as $m): ?>
                                <option value="<?= htmlspecialchars($m) ?>">
                            <?php endforeach; ?>
                        </datalist>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-cpu me-1"></i>
                            Modelo
                        </label>
                        <input type="text"
                               class="form-control"
                               name="modelo"
                               id="modelo"
                               list="modelosList"
                               placeholder="Escriba o seleccione un modelo..."
                               autocomplete="off"
                               value="<?= htmlspecialchars($modelo) ?>">
                        <datalist id="modelosList">
                            <?php foreach($modelos as $mod): ?>
                                <option value="<?= htmlspecialchars($mod) ?>">
                            <?php endforeach; ?>
                        </datalist>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-hash me-1"></i>
                            Referencia de Fábrica
                        </label>
                        <input type="text"
                               class="form-control"
                               name="referencia_fabrica"
                               placeholder="Referencia del fabricante"
                               value="<?= htmlspecialchars($referencia_fabrica) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-box me-1"></i>
                            Unidad de Empaque
                            <small class="text-muted d-block">Unidades por caja/pack (ej: 12 piezas, 24 botellas)</small>
                        </label>
                        <input type="text"
                               class="form-control"
                               name="unidad"
                               placeholder="Ej: 12 piezas, 24 unidades, 6 botellas"
                               value="<?= htmlspecialchars($unidad) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">
                            <i class="bi bi-rulers me-1"></i>
                            Volumen <span class="unit-label">(m³)</span>
                        </label>
                        <div class="input-group">
                            <input type="text"
                                   class="form-control numeric-input"
                                   name="volumen"
                                   placeholder="0.0000"
                                   value="<?= $volumen !== null ? number_format($volumen, 4, '.', '') : '' ?>">
                            <span class="input-group-text">m³</span>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">
                            <i class="bi bi-speedometer2 me-1"></i>
                            Peso <span class="unit-label">(kg)</span>
                        </label>
                        <div class="input-group">
                            <input type="text"
                                   class="form-control numeric-input"
                                   name="peso_kg"
                                   placeholder="0.000"
                                   value="<?= $peso_kg !== null ? number_format($peso_kg, 3, '.', '') : '' ?>">
                            <span class="input-group-text">kg</span>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            Stock Mínimo
                        </label>
                        <input type="text"
                               class="form-control numeric-input"
                               name="stock_minimo"
                               placeholder="0.000"
                               value="<?= $stock_minimo !== null ? number_format($stock_minimo, 3, '.', '') : '' ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-currency-dollar me-1"></i>
                            Precio <span class="text-danger">*</span>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="text"
                                   class="form-control numeric-input"
                                   name="precio"
                                   required
                                   placeholder="0.00"
                                   value="<?= $precio > 0 ? number_format($precio, 2, '.', '') : (isset($_POST['precio']) ? htmlspecialchars($_POST['precio']) : '') ?>">
                        </div>
                    </div>
                    <div class="col-md-6 d-flex align-items-end">
                        <div class="p-3 border rounded-3 bg-light w-100">
                            <div class="fw-semibold small text-secondary mb-2">
                                <i class="bi bi-shield-check me-1"></i>Control obligatorio en recepción
                            </div>
                            <div class="d-flex gap-4 flex-wrap">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="controla_lote" name="controla_lote" value="1" <?= $controla_lote ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="controla_lote">Exigir Lote</label>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="controla_vencimiento" name="controla_vencimiento" value="1" <?= $controla_vencimiento ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="controla_vencimiento">Exigir Vencimiento</label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-12">
                        <label class="form-label">
                            <i class="bi bi-card-text me-1"></i>
                            Descripción Adicional
                        </label>
                        <textarea class="form-control"
                                  name="observaciones"
                                  rows="3"
                                  placeholder="Información adicional del producto..."><?= htmlspecialchars($observaciones) ?></textarea>
                    </div>
                </div>
                <div class="form-actions">
                    <div class="d-flex justify-content-between align-items-center">
                        <a href="list.php" class="btn btn-secondary">
                            <i class="bi bi-arrow-left-circle me-2"></i>Cancelar
                        </a>
                        <button type="submit" class="btn btn-success">
                            <i class="bi bi-check-circle me-2"></i>Crear Producto
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // Autocompletar código si está vacío
    const form = document.getElementById('productForm');
    if (form) {
        form.addEventListener('submit', function(e){
            let codigoInput = document.getElementById('codigo');
            if (codigoInput && !codigoInput.value.trim()) {
                codigoInput.value = <?= json_encode($nextCode) ?>;
            }
        });
    }

    // Función para limpiar y validar números
    function cleanNumericValue(value) {
        if (!value) return '';
        // Remover espacios y reemplazar comas por puntos
        return value.replace(/\s+/g, '').replace(',', '.');
    }

    // Función para formatear número con decimales
    function formatNumber(value, decimals = 3) {
        if (!value) return '';
        const num = parseFloat(cleanNumericValue(value));
        if (isNaN(num)) return '';
        return num.toFixed(decimals);
    }

    // Manejar campos numéricos
    const numericFields = document.querySelectorAll('.numeric-input');
    
    numericFields.forEach(input => {
        // Permitir solo números, punto y coma
        input.addEventListener('keypress', function(e) {
            const char = String.fromCharCode(e.which);
            const currentValue = this.value;
            
            // Permitir teclas de control
            if (e.ctrlKey || e.metaKey || e.key === 'Backspace' || e.key === 'Delete' || 
                e.key === 'Tab' || e.key === 'Enter' || e.key.startsWith('Arrow')) {
                return;
            }
            
            // Permitir solo números, punto y coma
            if (!/[0-9.,]/.test(char)) {
                e.preventDefault();
                return;
            }
            
            // Evitar múltiples separadores decimales
            if ((char === '.' || char === ',') && (currentValue.includes('.') || currentValue.includes(','))) {
                e.preventDefault();
                return;
            }
        });

        // Formatear al perder el foco
        input.addEventListener('blur', function() {
            const cleanValue = cleanNumericValue(this.value);
            if (cleanValue && !isNaN(parseFloat(cleanValue))) {
                const num = parseFloat(cleanValue);
                if (this.name === 'precio') {
                    this.value = num.toFixed(2);
                } else if (this.name === 'volumen') {
                    this.value = num.toFixed(4);
                } else {
                    this.value = num.toFixed(3);
                }
            }
        });

        // Limpiar valor en tiempo real
        input.addEventListener('input', function() {
            let value = this.value;
            
            // Remover caracteres no válidos excepto números, punto y coma
            value = value.replace(/[^0-9.,]/g, '');
            
            // Reemplazar múltiples separadores decimales
            const parts = value.split(/[.,]/);
            if (parts.length > 2) {
                value = parts[0] + '.' + parts.slice(1).join('');
            }
            
            // Limitar decimales durante la escritura
            if (parts.length === 2) {
                let maxDecimals = 3;
                if (this.name === 'precio') maxDecimals = 2;
                else if (this.name === 'volumen') maxDecimals = 4;
                
                if (parts[1].length > maxDecimals) {
                    value = parts[0] + '.' + parts[1].substring(0, maxDecimals);
                }
            }
            
            this.value = value;
        });
    });

    // Validación adicional antes del envío
    form.addEventListener('submit', function(e) {
        let hasError = false;
        
        numericFields.forEach(input => {
            if (input.value) {
                const cleanValue = cleanNumericValue(input.value);
                if (cleanValue && isNaN(parseFloat(cleanValue))) {
                    hasError = true;
                    input.style.borderColor = '#e53e3e';
                    input.focus();
                } else {
                    input.style.borderColor = '#e2e8f0';
                }
            }
        });
        
        // Validar precio obligatorio (permite 0)
        const precioInput = document.querySelector('input[name="precio"]');
        const precioValClean = cleanNumericValue(precioInput.value);
        if (precioInput.value === '' || isNaN(parseFloat(precioValClean)) || parseFloat(precioValClean) < 0) {
            hasError = true;
            precioInput.style.borderColor = '#e53e3e';
            if (precioInput.value === '') {
                alert('El precio es obligatorio');
            } else {
                alert('El precio debe ser un número mayor o igual a cero');
            }
            precioInput.focus();
        }
        
        if (hasError) {
            e.preventDefault();
        }
    });

    // Animación del botón de envío
    const submitBtn = form.querySelector('button[type="submit"]');
    if (submitBtn) {
        form.addEventListener('submit', function(e) {
            const originalContent = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="bi bi-hourglass-split me-2"></i>Guardando...';
            submitBtn.disabled = true;
            
            // Restaurar botón si hay errores
            setTimeout(() => {
                if (document.body.contains(submitBtn)) {
                    const errorDiv = document.querySelector('.alert-danger');
                    if (errorDiv && errorDiv.offsetParent !== null) {
                        submitBtn.innerHTML = originalContent;
                        submitBtn.disabled = false;
                    }
                }
            }, 1500);
        });
    }
});
</script>
</body>
</html>
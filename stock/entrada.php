<?php 
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
require_login();
require_permission('stock.entrada.crear', $pdo);
asegurar_esquema_lotes($pdo);

// Obtener cliente_id desde GET si viene de otra página
$selected_client_id = isset($_GET['cliente_id']) ? intval($_GET['cliente_id']) : (isset($_POST['cliente_id']) ? intval($_POST['cliente_id']) : 0);

$clientes  = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();
$lugares   = $pdo->query("
    SELECT l.id, CONCAT(d.nombre,' - ',l.codigo) as nombre
    FROM lugares l
    LEFT JOIN depositos d ON l.deposito_id = d.id
    ORDER BY d.nombre, l.codigo
")->fetchAll();

// Obtener terceros (transportistas / proveedores) asociados por cliente
asegurar_permisos_movimientos($pdo);
$terceros = $pdo->query("SELECT id, cliente_id, nombre, apellido FROM terceros ORDER BY nombre, apellido")->fetchAll(PDO::FETCH_ASSOC);
$agencias = $pdo->query("SELECT id, nombre, telefono FROM agencias WHERE activo = 1 ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);
require_once __DIR__.'/../includes/remito_helpers.php';

$error = "";
$success = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar'])) {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
    } else {
        generate_csrf_token();
        $cliente_id = intval($_POST['cliente_id']);
        $lugar_id = intval($_POST['lugar_id']);
        $tipo_transporte = trim($_POST['tipo_transporte'] ?? 'tercero'); // 'tercero', 'agencia', 'directo'
        $tercero_id_final = null;
        $agencia_id_final = null;
        $numero_guia_final = null;

        if ($tipo_transporte === 'agencia') {
            $observaciones_remito = trim($_POST['observaciones_remito_agencia'] ?? '');
            $agencia_id_final = !empty($_POST['agencia_id']) ? intval($_POST['agencia_id']) : null;
            $numero_guia_final = !empty($_POST['numero_guia']) ? trim($_POST['numero_guia']) : null;
        } elseif ($tipo_transporte === 'directo') {
            $observaciones_remito = trim($_POST['observaciones_remito_directo'] ?? '');
        } else {
            // Tercero asociado al cliente
            $observaciones_remito = trim($_POST['observaciones_remito'] ?? '');
            $tercero_cand = !empty($_POST['tercero_id']) ? trim($_POST['tercero_id']) : null;
            if ($tercero_cand) {
                $stmt_val_t = $pdo->prepare("SELECT id FROM terceros WHERE id = ? AND cliente_id = ?");
                $stmt_val_t->execute([$tercero_cand, $cliente_id]);
                if ($stmt_val_t->fetch()) {
                    $tercero_id_final = $tercero_cand;
                } else {
                    throw new Exception("El tercero seleccionado no corresponde al cliente elegido.");
                }
            }
        }

        $usuario_id = $_SESSION['user_id'];
        $observaciones = trim($_POST['observaciones'] ?? '');
        $doc_cliente_general = trim($_POST['numero_documento_cliente_general'] ?? '');
    
    // Datos de productos (arrays)
    $productos_ids = $_POST['producto_id'] ?? [];
    $lotes = $_POST['lote'] ?? [];
    $cantidades = $_POST['cantidad'] ?? [];
    $fechas_ingreso = $_POST['fecha_ingreso'] ?? [];
    $fechas_venc = $_POST['fecha_vencimiento'] ?? [];
    $fechas_fab = $_POST['fecha_fabricacion'] ?? [];
    $fechas_proxima_llegada = $_POST['fecha_proxima_llegada'] ?? [];
    $numeros_documento = $_POST['numero_documento_cliente'] ?? [];

    if (empty($productos_ids)) {
        $error = "Debe agregar al menos un producto.";
    } else {
        $pdo->beginTransaction();
        try {
            $grupo_operacion = date('Ymd_His') . '_' . $usuario_id . '_' . uniqid();

            // Número de remito generado DENTRO de la transacción (con lock)
            require_once __DIR__.'/../includes/remito_helpers.php';
            $numero_remito = generarNumeroRemito($pdo);

            // --- OPTIMIZACIÓN: VALIDACIÓN MASIVA ---
            // 1. Validar que todos los productos pertenecen al cliente en una sola consulta.
            $unique_productos_ids = array_unique(array_filter($productos_ids));
            if (!empty($unique_productos_ids)) {
                $placeholders = implode(',', array_fill(0, count($unique_productos_ids), '?'));
                $stmt_val_prods = $pdo->prepare("SELECT id, cliente_id FROM productos WHERE id IN ($placeholders)");
                $stmt_val_prods->execute(array_values($unique_productos_ids));
                $productos_validos = $stmt_val_prods->fetchAll(PDO::FETCH_KEY_PAIR);
            } else {
                $productos_validos = [];
            }
            // --- FIN OPTIMIZACIÓN ---

            $entradas_registradas = 0;
            $lotes_en_operacion = [];
            // Las observaciones internas del movimiento no repiten las condiciones del remito (evita duplicación al imprimir)
            $observaciones_completas = $observaciones;
            
            for ($i = 0; $i < count($productos_ids); $i++) {
                $producto_id = intval($productos_ids[$i]);
                $lote = lote_normalizar_codigo($lotes[$i] ?? '');
                $raw_cant = trim(strval($cantidades[$i] ?? ''));
                $fecha_ingreso = $fechas_ingreso[$i] ?? '';
                $fecha_venc_raw = $fechas_venc[$i] ?? null;
                $fecha_fab_raw = $fechas_fab[$i] ?? null;
                $fecha_proxima_llegada = (!empty($fechas_proxima_llegada[$i])) ? $fechas_proxima_llegada[$i] : null;
                $numero_documento_cliente = trim($numeros_documento[$i] ?? '');
                if ($numero_documento_cliente === '' && $doc_cliente_general !== '') {
                    $numero_documento_cliente = $doc_cliente_general;
                }

                if ($producto_id > 0) {
                    // Validar estrictamente número entero mayor a cero (sin decimales)
                    if ($raw_cant === '' || strpos($raw_cant, '.') !== false || strpos($raw_cant, ',') !== false || !ctype_digit($raw_cant) || intval($raw_cant) <= 0) {
                        throw new Exception("En la fila " . ($i + 1) . ": La cantidad debe ser un número entero mayor a cero (sin decimales). Se recibió '{$raw_cant}'.");
                    }
                    if (empty($fecha_ingreso)) {
                        throw new Exception("En la fila " . ($i + 1) . ": La fecha de ingreso es obligatoria.");
                    }
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_ingreso)) {
                        throw new Exception("En la fila " . ($i + 1) . ": La fecha de ingreso no es válida.");
                    }
                }
                $cantidad = intval($raw_cant);

                if ($producto_id > 0 && $cantidad > 0) {
                    // Validar que el producto pertenece al cliente
                    if (!isset($productos_validos[$producto_id]) || $productos_validos[$producto_id] != $cliente_id) {
                        throw new Exception("El producto en la fila " . ($i + 1) . " (ID: $producto_id) no existe o no pertenece al cliente seleccionado.");
                    }

                    // Validar fechas de vencimiento/fabricación y consistencia con el maestro de lotes y pendientes
                    try {
                        [$fecha_vencimiento, $fecha_fabricacion] = lote_validar_fechas($fecha_venc_raw, $fecha_fab_raw);
                        lote_validar_en_batch($lotes_en_operacion, $producto_id, $lote, $fecha_vencimiento, $fecha_fabricacion);
                        $ref_lote = lote_validar_consistencia($pdo, $producto_id, $lote, $fecha_vencimiento, $fecha_fabricacion);
                    } catch (Exception $e_lote) {
                        throw new Exception("En la fila " . ($i + 1) . ": " . $e_lote->getMessage());
                    }
                    $lote_id_ref = $ref_lote['lote_id'] ?? null;

                    // Validar fechas si ambas están presentes
                    if ($fecha_proxima_llegada && $fecha_ingreso) {
                        if (strtotime($fecha_proxima_llegada) <= strtotime($fecha_ingreso)) {
                            throw new Exception("En la fila " . ($i + 1) . ": La fecha próxima de llegada debe ser posterior a la fecha de ingreso.");
                        }
                    }

                    // Solo crear el movimiento pendiente, NO tocar stock
                    // El stock se creará/actualizará SOLO cuando se apruebe el movimiento
                    $stmt = $pdo->prepare("
                        INSERT INTO movimientos_stock (
                            producto_id, cliente_id, lugar_id, tercero_id, agencia_id, numero_guia, lote, lote_id,
                            fecha_ingreso, fecha_vencimiento, fecha_fabricacion, fecha_proxima_llegada, numero_documento_cliente,
                            fecha, tipo, cantidad, usuario_id, observaciones, 
                            estado, fecha_creacion, grupo_operacion
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'entrada', ?, ?, ?, 'pendiente', NOW(), ?)
                    ");
                    $stmt->execute([
                        $producto_id, $cliente_id, $lugar_id, $tercero_id_final, $agencia_id_final, $numero_guia_final, $lote, $lote_id_ref,
                        $fecha_ingreso, $fecha_vencimiento, $fecha_fabricacion, $fecha_proxima_llegada, 
                        (!empty($numero_documento_cliente)) ? $numero_documento_cliente : null,
                        fecha_movimiento_sql($fecha_ingreso),
                        $cantidad, $usuario_id, $observaciones_completas, $grupo_operacion
                    ]);
                    
                    $entradas_registradas++;
                }
            }

            // Registrar en la tabla de remitos
            if ($numero_remito) {
                $stmt_remito = $pdo->prepare("
                    INSERT INTO remitos (numero_remito, grupo_operacion, tercero_id, agencia_id, numero_guia, fecha_emision, condiciones_entrega, estado) 
                    VALUES (?, ?, ?, ?, ?, NOW(), ?, 'borrador')
                ");
                $stmt_remito->execute([$numero_remito, $grupo_operacion, $tercero_id_final, $agencia_id_final, $numero_guia_final, $observaciones_remito ?: '']);
            }

            $pdo->commit();
            $success = "Se registraron {$entradas_registradas} entradas pendientes de aprobación.";
            if ($numero_remito) {
                $success .= " Número de remito asignado: <strong>{$numero_remito}</strong>. ";
                $success .= "<a href='../remitos/genera_remito.php?grupo_operacion=" . urlencode($grupo_operacion) . "' target='_blank' class='btn btn-sm btn-primary ms-2 shadow-sm'><i class='bi bi-printer me-1'></i> Imprimir Remito</a>";
            }
            
            // Limpiar formulario después del éxito
            $_POST = [];
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = "Error: " . $e->getMessage();
        }
    }
}
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Entrada de Stock Multi-producto</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="../css/entrada.css" rel="stylesheet">
    <style>
        .remito-section {
            background: linear-gradient(135deg, rgba(79, 172, 254, 0.05) 0%, rgba(0, 242, 254, 0.05) 100%);
            border: 2px solid rgba(79, 172, 254, 0.2);
            border-radius: 16px;
            padding: 1.5rem;
            margin: 2rem 0;
        }
        .remito-section h5 {
            color: #0d6efd;
            font-weight: 600;
            margin-bottom: 1rem;
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'operaciones'); ?>

    <div class="container">
        <div class="main-card fade-in" style="overflow: visible;">
            <div class="card-header">
                <h3><i class="bi bi-boxes me-2"></i>Entrada de Stock Multi-producto</h3>
            </div>
            
            <div class="card-body">
                <?php if($error): ?>
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <?php if($success): ?>
                    <div class="alert alert-success">
                        <i class="bi bi-check-circle-fill me-2"></i>
                        <?= $success ?>
                    </div>
                <?php endif; ?>

                <div class="info-box">
                    <i class="bi bi-info-circle-fill me-2"></i>
                    <strong>Importante:</strong> Las entradas se registran como <strong>pendientes de aprobación</strong>. 
                    El stock físico se actualizará únicamente cuando un supervisor apruebe estos movimientos.
                </div>

                <form method="post" autocomplete="off" id="stockForm">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                    <div class="row g-4 mb-4">
                        <div class="col-md-6">
                            <label for="clienteSearchInput" class="form-label fw-semibold">Cliente <span class="text-danger">*</span></label>
                            <div class="product-search-container">
                                <input type="text" class="form-control search-input" id="clienteSearchInput"
                                       placeholder="Buscar cliente por nombre..."
                                       autocomplete="off"
                                       onkeyup="searchClient(this)"
                                       required>
                                <input type="hidden" name="cliente_id" id="clienteIdInput" value="<?= htmlspecialchars($selected_client_id, ENT_QUOTES, 'UTF-8') ?>">
                                <div class="search-dropdown" id="clienteSearchDropdown"></div>
                            </div>
                        </div>
                        
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Lugar <span class="text-danger">*</span></label>
                            <select name="lugar_id" id="lugarSelect" class="form-select" required>
                                <option value="">Seleccione un lugar...</option>
                                <?php foreach($lugares as $l): ?>
                                    <option value="<?= $l['id'] ?>" <?= (isset($_POST['lugar_id']) && $_POST['lugar_id'] == $l['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($l['nombre']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="row g-3 mb-4">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">N° Orden / Doc. Cliente</label>
                            <input type="text" name="numero_documento_cliente_general" class="form-control" maxlength="100"
                                   placeholder="Ej: OC-1020 / Factura..."
                                   value="<?= isset($_POST['numero_documento_cliente_general']) ? htmlspecialchars($_POST['numero_documento_cliente_general']) : '' ?>">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label fw-semibold">Observaciones internas de la entrada</label>
                            <input type="text" name="observaciones" class="form-control" 
                                   placeholder="Observaciones internas de recepción..."
                                   value="<?= isset($_POST['observaciones']) ? htmlspecialchars($_POST['observaciones']) : '' ?>">
                        </div>
                    </div>

                    <!-- Sección de Remito y Transporte -->
                    <div class="remito-section">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                            <h5 class="mb-0"><i class="bi bi-file-text me-2"></i>Información para Remito y Recepción</h5>
                            <div class="btn-group btn-group-sm" role="group" id="tipoTransporteGroup">
                                <input type="radio" class="btn-check" name="tipo_transporte" id="tipo_tercero" value="tercero" autocomplete="off" <?= (!isset($_POST['tipo_transporte']) || $_POST['tipo_transporte'] === 'tercero') ? 'checked' : '' ?>>
                                <label class="btn btn-outline-primary" for="tipo_tercero">
                                    <i class="bi bi-people me-1"></i> Tercero del Cliente
                                </label>

                                <input type="radio" class="btn-check" name="tipo_transporte" id="tipo_agencia" value="agencia" autocomplete="off" <?= (isset($_POST['tipo_transporte']) && $_POST['tipo_transporte'] === 'agencia') ? 'checked' : '' ?>>
                                <label class="btn btn-outline-primary" for="tipo_agencia">
                                    <i class="bi bi-truck me-1"></i> Agencia de Transporte
                                </label>

                                <input type="radio" class="btn-check" name="tipo_transporte" id="tipo_directo" value="directo" autocomplete="off" <?= (isset($_POST['tipo_transporte']) && $_POST['tipo_transporte'] === 'directo') ? 'checked' : '' ?>>
                                <label class="btn btn-outline-primary" for="tipo_directo">
                                    <i class="bi bi-building me-1"></i> Recepción Directa Cliente
                                </label>
                            </div>
                        </div>

                        <!-- Bloque dinámico: Tercero del Cliente -->
                        <div id="panel_tercero" class="tipo-panel" style="<?= (isset($_POST['tipo_transporte']) && $_POST['tipo_transporte'] !== 'tercero') ? 'display: none;' : '' ?>">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">
                                        <i class="bi bi-person-badge text-primary me-1"></i> Tercero Asociado (Transportista / Proveedor)
                                    </label>
                                    <select name="tercero_id" id="terceroSelect" class="form-select">
                                        <option value="">Seleccione un cliente primero...</option>
                                    </select>
                                    <small id="terceroHelp" class="text-muted d-block mt-1">
                                        <i class="bi bi-info-circle me-1"></i>
                                        Solo se listan los terceros asociados al cliente seleccionado.
                                    </small>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">Observaciones del Remito</label>
                                    <textarea name="observaciones_remito" class="form-control" rows="2" 
                                              placeholder="Condiciones de recepción, instrucciones especiales..."><?= isset($_POST['observaciones_remito']) ? htmlspecialchars($_POST['observaciones_remito'], ENT_QUOTES, 'UTF-8') : '' ?></textarea>
                                </div>
                            </div>
                        </div>

                        <!-- Bloque dinámico: Agencia de Transporte Global -->
                        <div id="panel_agencia" class="tipo-panel" style="<?= (!isset($_POST['tipo_transporte']) || $_POST['tipo_transporte'] !== 'agencia') ? 'display: none;' : '' ?>">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">
                                        <i class="bi bi-truck text-primary me-1"></i> Agencia de Transporte (Global)
                                    </label>
                                    <select name="agencia_id" id="agenciaSelect" class="form-select">
                                        <option value="">Seleccione una agencia de carga...</option>
                                        <?php foreach($agencias as $ag): ?>
                                            <option value="<?= $ag['id'] ?>" <?= (isset($_POST['agencia_id']) && $_POST['agencia_id'] == $ag['id']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($ag['nombre'], ENT_QUOTES, 'UTF-8') ?><?= !empty($ag['telefono']) ? ' (' . htmlspecialchars($ag['telefono'], ENT_QUOTES, 'UTF-8') . ')' : '' ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small class="text-muted d-block mt-1">
                                        Flete o encomienda nacional. <a href="../agencias/list.php" target="_blank" class="text-decoration-none"><i class="bi bi-gear"></i> Gestionar</a>
                                    </small>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-semibold">
                                        <i class="bi bi-upc-scan text-primary me-1"></i> N° de Guía / Remito Agencia
                                    </label>
                                    <input type="text" name="numero_guia" id="numeroGuiaInput" class="form-control" 
                                           placeholder="Ej: 12345678 o código tracking" 
                                           value="<?= isset($_POST['numero_guia']) ? htmlspecialchars($_POST['numero_guia'], ENT_QUOTES, 'UTF-8') : '' ?>">
                                    <small class="text-muted d-block mt-1">Se incluirá en el remito de recepción.</small>
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label fw-semibold">Observaciones del Remito</label>
                                    <textarea name="observaciones_remito_agencia" class="form-control" rows="2" 
                                              placeholder="Observaciones de recepción de la agencia..."><?= isset($_POST['observaciones_remito_agencia']) ? htmlspecialchars($_POST['observaciones_remito_agencia'], ENT_QUOTES, 'UTF-8') : '' ?></textarea>
                                </div>
                            </div>
                        </div>

                        <!-- Bloque dinámico: Entrega Directa Cliente -->
                        <div id="panel_directo" class="tipo-panel" style="<?= (!isset($_POST['tipo_transporte']) || $_POST['tipo_transporte'] !== 'directo') ? 'display: none;' : '' ?>">
                            <div class="row g-3">
                                <div class="col-md-12">
                                    <div class="alert alert-light border py-2 mb-2 d-flex align-items-center">
                                        <i class="bi bi-info-circle text-primary me-2 fs-5"></i>
                                        <div>
                                            La mercadería ingresa directamente a nombre del <strong>Cliente</strong> seleccionado, sin transporte intermedio ni tercero.
                                        </div>
                                    </div>
                                    <label class="form-label fw-semibold">Observaciones del Remito</label>
                                    <textarea name="observaciones_remito_directo" class="form-control" rows="2" 
                                              placeholder="Condiciones de recepción directa..."><?= isset($_POST['observaciones_remito_directo']) ? htmlspecialchars($_POST['observaciones_remito_directo'], ENT_QUOTES, 'UTF-8') : '' ?></textarea>
                                </div>
                            </div>
                        </div>

                        <div class="mt-2">
                            <small class="text-info d-flex align-items-center">
                                <i class="bi bi-info-circle me-1"></i>
                                Se generará automáticamente un número de remito de recepción correlativo (Formato: R000001, etc.).
                            </small>
                        </div>
                    </div>

                    <div class="table-container">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <label class="form-label fw-semibold mb-0">Productos y stock <span class="text-danger">*</span></label>
                            <div>
                                <button type="button" class="btn btn-primary btn-sm me-2" id="openQuickProductBtn" data-bs-toggle="modal" data-bs-target="#quickProductModal">
                                    <i class="bi bi-plus-lg"></i> Nuevo Producto
                                </button>
                                <button type="button" class="btn btn-outline-success btn-sm" id="addRowBtn">
                                    <i class="bi bi-plus-circle"></i> Agregar producto
                                </button>
                            </div>
                        </div>
                        
                        <div class="table-responsive">
                            <table class="table table-borderless" id="tabla_productos">
                                <thead>
                                    <tr>
                                        <th style="min-width: 200px;">Producto</th>
                                        <th style="min-width: 80px;">Lote</th>
                                        <th style="min-width: 90px;">Cantidad</th>
                                        <th style="min-width: 130px;">F. Ingreso *</th>
                                        <th style="min-width: 130px;">F. Vencimiento</th>
                                        <th style="min-width: 130px;">F. Fabricación</th>
                                        <th style="min-width: 140px;">F. Próx. Llegada</th>
                                        <th style="min-width: 120px;">Nº Doc. Cliente</th>
                                        <th style="min-width: 80px; text-align: center;">Acción</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td>
                                            <div class="product-search-container">
                                                <input type="text" class="form-control search-input" 
                                                       placeholder="Seleccione cliente primero..." 
                                                       autocomplete="off"
                                                       readonly
                                                       onkeyup="searchProduct(this)"
                                                       onclick="handleProductClick(this)"
                                                       onfocus="handleProductFocus(this)">
                                                <input type="hidden" name="producto_id[]" value="">
                                                <div class="search-dropdown"></div>
                                            </div>
                                        </td>
                                        <td>
                                            <input type="text" name="lote[]" class="form-control lote-input" 
                                                   list="datalist_lotes_0"
                                                   placeholder="Lote (elegir o escribir)" title="Seleccione un lote existente o escriba uno nuevo"
                                                   onchange="checkLote(this)">
                                            <datalist id="datalist_lotes_0" class="lote-datalist"></datalist>
                                        </td>
                                        <td>
                                            <input type="number" step="1" min="1" name="cantidad[]" class="form-control" 
                                                   required placeholder="1" title="Cantidad entera a ingresar (sin decimales)"
                                                   onkeydown="if(event.key === '.' || event.key === ',' || event.key === 'e' || event.key === 'E' || event.key === '-' || event.key === '+') event.preventDefault();"
                                                   oninput="this.value = this.value.replace(/[^0-9]/g, '');">
                                        </td>
                                        <td>
                                            <input type="date" name="fecha_ingreso[]" class="form-control" 
                                                   required value="<?= date('Y-m-d') ?>" title="Fecha de ingreso">
                                        </td>
                                        <td>
                                            <input type="date" name="fecha_vencimiento[]" class="form-control" 
                                                   title="Fecha de vencimiento (opcional)">
                                        </td>
                                        <td>
                                            <input type="date" name="fecha_fabricacion[]" class="form-control" 
                                                   title="Fecha de fabricación (opcional)">
                                        </td>
                                        <td>
                                            <input type="date" name="fecha_proxima_llegada[]" class="form-control" 
                                                   title="Fecha estimada de próxima llegada (opcional)">
                                        </td>
                                        <td>
                                            <input type="text" name="numero_documento_cliente[]" class="form-control" 
                                                   placeholder="Doc. #" title="Número de documento del cliente (opcional)" 
                                                   maxlength="100">
                                        </td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-outline-danger btn-remove-row" 
                                                    tabindex="-1" title="Eliminar fila">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="form-actions">
                        <a href="list.php" class="btn btn-secondary">
                            <i class="bi bi-arrow-left-circle"></i> Volver
                        </a>
                        <button type="submit" name="guardar" class="btn btn-success">
                            <i class="bi bi-hourglass-split"></i> Registrar entradas (pendientes)
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Información adicional sobre los nuevos campos -->
    <div class="container mt-3">
        <div class="row">
            <div class="col-md-6">
                <div class="card border-info">
                    <div class="card-body p-3">
                        <h6 class="card-title text-info">
                            <i class="bi bi-calendar-event me-2"></i>Fecha Próxima Llegada
                        </h6>
                        <p class="card-text small mb-0">
                            Campo opcional para registrar una fecha estimada de la próxima llegada del mismo producto. 
                            Útil para planificación de inventario.
                        </p>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card border-warning">
                    <div class="card-body p-3">
                        <h6 class="card-title text-warning">
                            <i class="bi bi-file-text me-2"></i>Número de Documento
                        </h6>
                        <p class="card-text small mb-0">
                            Campo opcional para registrar un número de documento específico del cliente 
                            relacionado con este movimiento (factura, orden de compra, etc.).
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Alta Rápida de Producto -->
    <div class="modal fade" id="quickProductModal" tabindex="-1" aria-labelledby="quickProductModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content shadow-lg border-0 rounded-4">
                <div class="modal-header bg-primary text-white rounded-top-4">
                    <h5 class="modal-title" id="quickProductModalLabel"><i class="bi bi-box-seam me-2"></i>Alta Rápida de Producto</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="quickProductForm">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                    <div class="modal-body p-4">
                        <div id="quickProductAlert" class="alert alert-danger d-none"></div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Cliente <span class="text-danger">*</span></label>
                                <select name="cliente_id" id="qp_cliente_id" class="form-select" required>
                                    <option value="">Seleccione un cliente...</option>
                                    <?php foreach($clientes as $c): ?>
                                        <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['razon_social'], ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Código Producto</label>
                                <input type="text" name="codigo" id="qp_codigo" class="form-control" placeholder="Autogenerado si se deja vacío">
                            </div>
                            <div class="col-md-12">
                                <label class="form-label fw-semibold">Descripción del Producto <span class="text-danger">*</span></label>
                                <input type="text" name="descripcion" id="qp_descripcion" class="form-control" placeholder="Ej: Pallet Harina 000 x 25kg" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Unidad de Medida</label>
                                <input type="text" name="unidad" id="qp_unidad" class="form-control" placeholder="Ej: unidades, kg" value="unidades">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Precio Unitario ($)</label>
                                <input type="number" step="0.01" min="0" name="precio" id="qp_precio" class="form-control" value="0.00" placeholder="0.00" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Volumen Unitario (m³)</label>
                                <input type="number" step="0.0001" min="0" name="volumen" id="qp_volumen" class="form-control" placeholder="0.0004">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer bg-light rounded-bottom-4">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-primary" id="qp_saveBtn">
                            <i class="bi bi-check-lg me-1"></i> Guardar Producto
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // --- INICIO SCRIPT MEJORADO ---
        const clientes = <?= json_encode($clientes, JSON_UNESCAPED_UNICODE) ?>;
        const todosTerceros = <?= json_encode($terceros, JSON_UNESCAPED_UNICODE) ?>;
        const agencias = <?= json_encode($agencias, JSON_UNESCAPED_UNICODE) ?>;
        let filteredProducts = [];

        // Referencias a elementos
        const clienteSearchInput = document.getElementById('clienteSearchInput');
        const clienteIdInput = document.getElementById('clienteIdInput');
        const lugarSelect = document.getElementById('lugarSelect');

        // Función para actualizar terceros asociados al cliente
        function actualizarTercerosPorCliente(clienteId, preselectedId = null) {
            const select = document.getElementById('terceroSelect');
            const help = document.getElementById('terceroHelp');
            if (!select) return;

            select.innerHTML = '';

            if (!clienteId) {
                select.innerHTML = '<option value="">Seleccione un cliente primero...</option>';
                if (help) help.innerHTML = '<i class="bi bi-info-circle me-1"></i>Seleccione un cliente para ver sus terceros asociados.';
                return;
            }

            const filtrados = todosTerceros.filter(t => String(t.cliente_id) === String(clienteId));

            if (filtrados.length === 0) {
                const opt = document.createElement('option');
                opt.value = '';
                opt.textContent = '(Sin terceros registrados para este cliente)';
                select.appendChild(opt);
                if (help) {
                    help.innerHTML = '<span class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Este cliente no tiene terceros asociados. Puede crearlos en <a href="../terceros/add.php" target="_blank" class="fw-semibold">Terceros</a> o elegir <a href="#" id="linkCambiarAgenciaEntrada" class="fw-semibold">Agencia de Transporte</a>.</span>';
                    const linkAg = document.getElementById('linkCambiarAgenciaEntrada');
                    if (linkAg) {
                        linkAg.onclick = (e) => {
                            e.preventDefault();
                            const rAg = document.getElementById('tipo_agencia');
                            if (rAg) { rAg.checked = true; rAg.dispatchEvent(new Event('change')); }
                        };
                    }
                }
            } else {
                const optDefault = document.createElement('option');
                optDefault.value = '';
                optDefault.textContent = 'Seleccione un tercero (' + filtrados.length + ' disponible' + (filtrados.length > 1 ? 's' : '') + ')...';
                select.appendChild(optDefault);

                filtrados.forEach(t => {
                    const opt = document.createElement('option');
                    opt.value = t.id;
                    opt.textContent = `${t.nombre} ${t.apellido}`;
                    if (preselectedId && String(preselectedId) === String(t.id)) {
                        opt.selected = true;
                    }
                    select.appendChild(opt);
                });

                if (help) {
                    help.innerHTML = `<i class="bi bi-check-circle text-success me-1"></i>Mostrando ${filtrados.length} tercero(s) exclusivos de este cliente.`;
                }
            }
        }

        // Control de visibilidad de paneles de transporte (Tercero / Agencia / Directo)
        function syncPanelesTransporte() {
            const checkedRadio = document.querySelector('input[name="tipo_transporte"]:checked');
            const tipo = checkedRadio ? checkedRadio.value : 'tercero';
            const panelTercero = document.getElementById('panel_tercero');
            const panelAgencia = document.getElementById('panel_agencia');
            const panelDirecto = document.getElementById('panel_directo');

            if (panelTercero) panelTercero.style.display = (tipo === 'tercero') ? 'block' : 'none';
            if (panelAgencia) panelAgencia.style.display = (tipo === 'agencia') ? 'block' : 'none';
            if (panelDirecto) panelDirecto.style.display = (tipo === 'directo') ? 'block' : 'none';
        }

        document.querySelectorAll('input[name="tipo_transporte"]').forEach(radio => {
            radio.addEventListener('change', syncPanelesTransporte);
        });

        // --- BÚSQUEDA DE CLIENTES ---
        function searchClient(input) {
            const searchTerm = input.value.toLowerCase().trim();
            const matches = clientes.filter(cliente => 
                cliente.razon_social.toLowerCase().includes(searchTerm)
            );
            showClientResults(input, matches);
        }

        function showClientResults(input, matches) {
            const dropdown = document.getElementById('clienteSearchDropdown');
            dropdown.innerHTML = '';
            if (matches.length === 0) {
                dropdown.innerHTML = '<div class="dropdown-message">No se encontraron clientes</div>';
            } else {
                matches.slice(0, 10).forEach(cliente => {
                    const item = document.createElement('div');
                    item.className = 'dropdown-item';
                    item.textContent = cliente.razon_social;
                    item.onclick = (e) => {
                        e.stopPropagation();
                        selectClient(input, cliente);
                    };
                    dropdown.appendChild(item);
                });
            }
            dropdown.classList.add('visible');
        }

        function selectClient(input, cliente) {
            const isDifferentClient = clienteIdInput.value && clienteIdInput.value != cliente.id;
            input.value = cliente.razon_social;
            clienteIdInput.value = cliente.id;
            document.getElementById('clienteSearchDropdown').classList.remove('visible');
            filterProductsByClient(cliente.id, isDifferentClient);
            actualizarTercerosPorCliente(cliente.id);
            saveDraft();
        }

        // --- BÚSQUEDA DE PRODUCTOS VÍA AJAX (stock/buscar_productos.php) ---
        function buscarProductosServidor(input, termino) {
            const clienteId = clienteIdInput.value;
            if (!clienteId || input.readOnly) return;

            if (input._searchAbort) input._searchAbort.abort();
            const controller = new AbortController();
            input._searchAbort = controller;

            fetch(`buscar_productos.php?cliente_id=${encodeURIComponent(clienteId)}&q=${encodeURIComponent(termino)}`, { signal: controller.signal })
                .then(res => res.json())
                .then(rows => showSearchResults(input, rows || []))
                .catch(err => {
                    if (err.name !== 'AbortError') console.error('Error al buscar productos:', err);
                });
        }

        function filterProductsByClient(clienteId, clearSelections = false) {
            if (!clienteId) {
                filteredProducts = [];
                updateAllProductInputs(false, 'Seleccione cliente primero...');
                if (clearSelections) clearAllProductSelections();
                return;
            }
            fetch(`buscar_productos.php?cliente_id=${encodeURIComponent(clienteId)}&limit=1`)
                .then(res => res.json())
                .then(rows => {
                    if (!rows || rows.length === 0) {
                        updateAllProductInputs(false, 'Cliente sin productos');
                    } else {
                        updateAllProductInputs(true, 'Buscar producto...');
                    }
                })
                .catch(() => updateAllProductInputs(true, 'Buscar producto...'));
            if (clearSelections) {
                clearAllProductSelections();
            }
        }

        function updateAllProductInputs(enabled, placeholder) {
            document.querySelectorAll('.search-input:not(#clienteSearchInput)').forEach(input => {
                input.readOnly = !enabled;
                input.placeholder = placeholder;
                if (enabled) {
                    input.style.backgroundColor = '#ffffff';
                    input.style.cursor = 'text';
                } else {
                    input.style.backgroundColor = '#f8f9fa';
                    input.style.cursor = 'not-allowed';
                }
            });
        }

        function clearAllProductSelections() {
            document.querySelectorAll('#tabla_productos tbody tr').forEach(row => {
                row.querySelector('.search-input').value = '';
                row.querySelector('input[name="producto_id[]"]').value = '';
                row.querySelector('input[name="lote[]"]').value = '';
                row.querySelector('input[name="cantidad[]"]').value = '';
                const vencInp = row.querySelector('input[name="fecha_vencimiento[]"]');
                if (vencInp) { vencInp.value = ''; vencInp.readOnly = false; vencInp.style.backgroundColor = ''; }
                const fabInp = row.querySelector('input[name="fecha_fabricacion[]"]');
                if (fabInp) { fabInp.value = ''; fabInp.readOnly = false; fabInp.style.backgroundColor = ''; }
            });
        }

        function handleProductClick(input) {
            if (input.readOnly) return;
            buscarProductosServidor(input, '');
        }

        function handleProductFocus(input) {
            if (input.readOnly) { input.blur(); return; }
            if (!input.value) {
                buscarProductosServidor(input, '');
            }
        }

        function searchProduct(input) {
            if (input.readOnly) return;
            clearTimeout(input._searchTimer);
            input._searchTimer = setTimeout(() => {
                if (document.activeElement !== input) return;
                buscarProductosServidor(input, input.value.trim());
            }, 200);
        }

        function showSearchResults(input, matches) {
            const dropdown = input.parentNode.querySelector('.search-dropdown');
            dropdown.innerHTML = '';
            if (matches.length === 0) {
                dropdown.innerHTML = '<div class="dropdown-message">Sin productos</div>';
            } else {
                const limite = 50;
                matches.slice(0, limite).forEach(producto => {
                    const item = document.createElement('div');
                    item.className = 'dropdown-item';
                    const unidad = producto.unidad ? ` <span class="badge bg-light text-dark border ms-1">${producto.unidad}</span>` : '';
                    item.innerHTML = `${producto.descripcion}${unidad}`;
                    item.onclick = (e) => {
                        e.stopPropagation();
                        selectProduct(input, producto);
                    };
                    dropdown.appendChild(item);
                });
                if (matches.length > limite) {
                    const more = document.createElement('div');
                    more.className = 'dropdown-message';
                    more.textContent = `... y ${matches.length - limite} más. Escriba para refinar la búsqueda.`;
                    dropdown.appendChild(more);
                }
            }
            dropdown.classList.add('visible');
        }

        function hideSearchResults(input) {
            const dropdown = input.parentNode.querySelector('.search-dropdown');
            if (dropdown) dropdown.classList.remove('visible');
        }

        let loteDatalistSeq = 1;
        function cargarLotesExistentes(row, productoId) {
            const datalist = row.querySelector('.lote-datalist');
            const loteInput = row.querySelector('input[name="lote[]"]');
            if (!datalist || !loteInput) return;
            if (!datalist.id) {
                datalist.id = 'datalist_lotes_' + (loteDatalistSeq++);
                loteInput.setAttribute('list', datalist.id);
            }
            datalist.innerHTML = '';
            if (!productoId) return;

            fetch(`../api/lote_info.php?action=listar&producto_id=${encodeURIComponent(productoId)}`)
                .then(res => res.json())
                .then(data => {
                    if (!data.success || !Array.isArray(data.lotes)) return;
                    datalist.innerHTML = '';
                    data.lotes.forEach(item => {
                        const opt = document.createElement('option');
                        opt.value = item.codigo;
                        const vtoTxt = item.fecha_vencimiento
                            ? 'Vto: ' + new Date(item.fecha_vencimiento + 'T00:00:00').toLocaleDateString()
                            : 'Sin vencimiento';
                        opt.label = `${item.codigo} (${vtoTxt})`;
                        datalist.appendChild(opt);
                    });
                    if (data.lotes.length > 0) {
                        loteInput.placeholder = `Elegir (${data.lotes.length}) o nuevo...`;
                    } else {
                        loteInput.placeholder = 'Nuevo lote...';
                    }
                })
                .catch(() => {});
        }

        function selectProduct(input, producto) {
            input.value = producto.descripcion;
            input.parentNode.querySelector('input[name="producto_id[]"]').value = producto.id;
            hideSearchResults(input);
            // Precargar lista desplegable de lotes existentes y obligatoriedad de lote/vencimiento
            const row = input.closest('tr');
            if (row) {
                const loteInput = row.querySelector('input[name="lote[]"]');
                const vencInput = row.querySelector('input[name="fecha_vencimiento[]"]');
                if (loteInput) {
                    loteInput.required = Number(producto.controla_lote || 0) === 1;
                }
                if (vencInput) {
                    vencInput.required = Number(producto.controla_vencimiento || 0) === 1;
                }
                cargarLotesExistentes(row, producto.id);
                if (loteInput && !loteInput.value) {
                    loteInput.focus();
                } else if (loteInput && loteInput.value.trim()) {
                    checkLote(loteInput);
                }
            }
            saveDraft();
        }

        // --- VALIDACIÓN DE LOTE (MAESTRO INMUTABLE) ---
        function checkLote(loteInput) {
            const lote = loteInput.value.trim();
            const row = loteInput.closest('tr');
            const productoId = row.querySelector('input[name="producto_id[]"]').value;
            const fechaVencInput = row.querySelector('input[name="fecha_vencimiento[]"]');
            const fechaFabInput = row.querySelector('input[name="fecha_fabricacion[]"]');

            // Limpiar estado anterior
            if (fechaVencInput) {
                fechaVencInput.readOnly = false;
                fechaVencInput.style.backgroundColor = '';
            }
            if (fechaFabInput) {
                fechaFabInput.readOnly = false;
                fechaFabInput.style.backgroundColor = '';
            }
            loteInput.classList.remove('is-valid', 'is-invalid');

            if (!lote || !productoId) return;

            // Llamada AJAX para verificar si el lote existe en maestro o recepciones pendientes
            fetch(`../api/lote_info.php?producto_id=${encodeURIComponent(productoId)}&lote=${encodeURIComponent(lote)}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.lote_existente) {
                        // Lote existe: precargar y bloquear ambas fechas (vencimiento y fabricación)
                        loteInput.classList.add('is-valid');
                        if (fechaVencInput) {
                            fechaVencInput.value = data.fecha_vencimiento || '';
                            fechaVencInput.readOnly = true;
                            fechaVencInput.style.backgroundColor = '#e9ecef';
                            fechaVencInput.title = 'Lote existente: la fecha de vencimiento es inmutable';
                        }
                        if (fechaFabInput) {
                            fechaFabInput.value = data.fecha_fabricacion || '';
                            fechaFabInput.readOnly = true;
                            fechaFabInput.style.backgroundColor = '#e9ecef';
                            fechaFabInput.title = 'Lote existente: la fecha de fabricación es inmutable';
                        }
                        const vencTxt = data.fecha_vencimiento ? new Date(data.fecha_vencimiento + 'T00:00:00').toLocaleDateString() : 'sin vencimiento';
                        const fabTxt = data.fecha_fabricacion ? `, Fabricación: ${new Date(data.fecha_fabricacion + 'T00:00:00').toLocaleDateString()}` : '';
                        showAlert(`Lote existente (${data.origen || 'maestro'}). Vencimiento bloqueado: ${vencTxt}${fabTxt}`, 'info');
                    } else {
                        // Lote no existe: es un lote nuevo
                        loteInput.classList.add('is-invalid');
                        showAlert('Se creará un nuevo lote para este producto.', 'warning');
                    }
                })
                .catch(error => console.error('Error al verificar lote:', error));
        }

        // --- GESTIÓN DE FILAS Y EVENTOS ---
        document.getElementById('addRowBtn').addEventListener('click', function() {
            const table = document.getElementById('tabla_productos').getElementsByTagName('tbody')[0];
            const newRow = table.rows[0].cloneNode(true);
            
            newRow.querySelectorAll('input').forEach(el => {
                if (el.type === 'date' && el.name === 'fecha_ingreso[]') {
                    el.value = new Date().toISOString().split('T')[0];
                } else {
                    el.value = '';
                }
                el.readOnly = false;
                el.style.backgroundColor = '';
                el.classList.remove('is-valid', 'is-invalid');
            });

            const searchInput = newRow.querySelector('.search-input');
            const newDatalist = newRow.querySelector('.lote-datalist');
            const newLoteInput = newRow.querySelector('input[name="lote[]"]');
            if (newDatalist && newLoteInput) {
                const dlId = 'datalist_lotes_' + (loteDatalistSeq++);
                newDatalist.id = dlId;
                newDatalist.innerHTML = '';
                newLoteInput.setAttribute('list', dlId);
                newLoteInput.required = false;
                newLoteInput.placeholder = 'Lote (elegir o escribir)';
            }
            const newVencInput = newRow.querySelector('input[name="fecha_vencimiento[]"]');
            if (newVencInput) newVencInput.required = false;
            const isClientSelected = clienteIdInput.value > 0;
            searchInput.readOnly = !isClientSelected;
            searchInput.placeholder = isClientSelected ? 'Buscar producto...' : 'Seleccione cliente primero...';
            searchInput.style.cursor = isClientSelected ? 'text' : 'not-allowed';
            searchInput.style.backgroundColor = isClientSelected ? '#ffffff' : '#f8f9fa';

            table.appendChild(newRow);
            updateRemoveRowBtns();
        });

        function updateRemoveRowBtns() {
            document.querySelectorAll('.btn-remove-row').forEach(btn => {
                btn.onclick = function() {
                    const row = this.closest('tr');
                    if (row.parentNode.rows.length > 1) {
                        row.remove();
                    } else {
                        showAlert('Debe mantener al menos una fila.', 'warning');
                    }
                }
            });
        }

        function showAlert(message, type = 'info') {
            const alertContainer = document.querySelector('.card-body');
            const existingAlert = alertContainer.querySelector('.dynamic-alert');
            if(existingAlert) existingAlert.remove();

            const alert = document.createElement('div');
            alert.className = `alert alert-${type} dynamic-alert`;
            alert.innerHTML = `<i class="bi bi-info-circle-fill me-2"></i> ${message}`;
            alertContainer.insertBefore(alert, alertContainer.querySelector('form'));

            setTimeout(() => {
                alert.style.transition = 'opacity 0.5s ease';
                alert.style.opacity = '0';
                setTimeout(() => alert.remove(), 500);
            }, 4000);
        }

        // --- INICIALIZACIÓN Y EVENTOS GLOBALES ---
        document.addEventListener('DOMContentLoaded', function() {
            if (clienteIdInput.value) {
                const selectedClient = clientes.find(c => c.id == clienteIdInput.value);
                if (selectedClient) {
                    clienteSearchInput.value = selectedClient.razon_social;
                    filterProductsByClient(clienteIdInput.value);
                }
            }
            updateRemoveRowBtns();
        });

        document.addEventListener('click', function(e) {
            // Ocultar dropdowns si se hace clic fuera
            if (!e.target.closest('.product-search-container')) {
                document.querySelectorAll('.search-dropdown').forEach(dropdown => {
                    dropdown.classList.remove('visible');
                });
            }
        });

        // Validación del formulario antes de enviar
        stockForm.addEventListener('submit', function(e) {
            let validRowCount = 0;
            const rows = document.querySelectorAll('#tabla_productos tbody tr');
            for (let idx = 0; idx < rows.length; idx++) {
                const row = rows[idx];
                const productoId = row.querySelector('input[name="producto_id[]"]').value;
                const cantInput = row.querySelector('input[name="cantidad[]"]');
                const cantVal = cantInput ? cantInput.value.trim() : '';
                const fechaIngreso = row.querySelector('input[name="fecha_ingreso[]"]').value;

                if (productoId || cantVal) {
                    const cantNum = Number(cantVal);
                    if (!cantVal || isNaN(cantNum) || !Number.isInteger(cantNum) || cantNum <= 0 || cantVal.includes('.') || cantVal.includes(',')) {
                        e.preventDefault();
                        showAlert('En la fila ' + (idx + 1) + ': La cantidad debe ser un número entero mayor a cero (sin decimales).', 'danger');
                        if (cantInput) {
                            cantInput.focus();
                            cantInput.style.borderColor = '#dc3545';
                        }
                        return false;
                    }
                }

                if (productoId && cantVal && Number(cantVal) > 0 && fechaIngreso) {
                    validRowCount++;
                }
            }

            if (validRowCount === 0) {
                e.preventDefault();
                showAlert('Debe agregar al menos un producto con cantidad y fecha de ingreso válidas.', 'danger');
                return false;
            }

            const clienteNombre = clienteSearchInput.value.trim() || '(sin cliente)';
            if (!confirm('¿Confirma el registro de esta entrada?\n\nCliente: ' + clienteNombre + '\nProductos: ' + validRowCount + '\n\nRevise que los datos estén completos antes de continuar.')) {
                e.preventDefault();
                showAlert('Registro cancelado. Puede seguir revisando o editando la carga.', 'info');
                return false;
            }
        });

        stockForm.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                const target = e.target;
                if (target && target.tagName === 'INPUT' && target.type !== 'submit' && target.type !== 'button') {
                    e.preventDefault();
                }
            }
        });

        // --- FUNCIONALIDAD ALTA RÁPIDA DE PRODUCTO (AJAX) ---
        const quickProductModal = document.getElementById('quickProductModal');
        const quickProductForm = document.getElementById('quickProductForm');
        const qpClienteSelect = document.getElementById('qp_cliente_id');
        const qpAlert = document.getElementById('quickProductAlert');

        quickProductModal.addEventListener('show.bs.modal', function() {
            qpAlert.classList.add('d-none');
            qpAlert.textContent = '';
            // Precargar cliente activo
            if (clienteIdInput.value) {
                qpClienteSelect.value = clienteIdInput.value;
            }
        });

        quickProductForm.addEventListener('submit', function(e) {
            e.preventDefault();
            const formData = new FormData(quickProductForm);
            const btnSave = document.getElementById('qp_saveBtn');
            btnSave.disabled = true;
            btnSave.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Guardando...';

            fetch('../productos/api_add.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                btnSave.disabled = false;
                btnSave.innerHTML = '<i class="bi bi-check-lg me-1"></i> Guardar Producto';

                if (data.success) {
                    const newProd = data.product;

                    // Si el cliente seleccionado coincide con el del producto nuevo
                    if (clienteIdInput.value == newProd.cliente_id) {
                        // Actualizar lista disponible sin borrar lo cargado
                        filterProductsByClient(newProd.cliente_id, false);
                        
                        // Buscar una fila vacía o disponible en la tabla
                        const rows = document.querySelectorAll('#tabla_productos tbody tr');
                        let targetRow = null;
                        for (const r of rows) {
                            const prodId = r.querySelector('input[name="producto_id[]"]').value;
                            const cant = r.querySelector('input[name="cantidad[]"]').value;
                            if (!prodId && (!cant || cant === '0' || cant === '')) {
                                targetRow = r;
                                break;
                            }
                        }
                        // Si todas las filas ya tienen producto o cantidad, agregar una nueva fila automáticamente
                        if (!targetRow) {
                            document.getElementById('addRowBtn').click();
                            const allRows = document.querySelectorAll('#tabla_productos tbody tr');
                            targetRow = allRows[allRows.length - 1];
                        }
                        if (targetRow) {
                            selectProduct(targetRow.querySelector('.search-input'), newProd);
                        }
                    } else if (!clienteIdInput.value) {
                        // Si no había cliente seleccionado, seleccionar el cliente del producto
                        const cl = clientes.find(c => c.id == newProd.cliente_id);
                        if (cl) {
                            clienteSearchInput.value = cl.razon_social;
                            clienteIdInput.value = cl.id;
                            filterProductsByClient(cl.id, false);
                            const firstRow = document.querySelector('#tabla_productos tbody tr');
                            if (firstRow) {
                                selectProduct(firstRow.querySelector('.search-input'), newProd);
                            }
                        }
                    } else {
                        // Si era para otro cliente, no cambiar el cliente actual ni borrar filas cargadas
                        filterProductsByClient(clienteIdInput.value, false);
                        const cl = clientes.find(c => c.id == newProd.cliente_id);
                        const clName = cl ? cl.razon_social : 'otro cliente';
                        showAlert(`Producto <strong>${newProd.descripcion}</strong> creado para <strong>${clName}</strong>.`, 'info');
                    }

                    // Cerrar modal y limpiar formulario
                    bootstrap.Modal.getInstance(quickProductModal).hide();
                    quickProductForm.reset();
                    showAlert(`¡Producto <strong>${newProd.descripcion}</strong> creado y agregado con éxito!`, 'success');
                    saveDraft();
                } else {
                    qpAlert.textContent = data.error || 'Ocurrió un error al guardar el producto.';
                    qpAlert.classList.remove('d-none');
                }
            })
            .catch(err => {
                btnSave.disabled = false;
                btnSave.innerHTML = '<i class="bi bi-check-lg me-1"></i> Guardar Producto';
                qpAlert.textContent = 'Error de conexión con el servidor.';
                qpAlert.classList.remove('d-none');
            });
        });

        // --- SISTEMA DE AUTOGUARDADO DE BORRADOR (LOCALSTORAGE) ---
        const CURRENT_USER_ID = <?= (int)($_SESSION['user_id'] ?? 0) ?>;
        const DRAFT_KEY = 'entrada_stock_draft_u' + CURRENT_USER_ID;

        function saveDraft() {
            const rows = [];
            document.querySelectorAll('#tabla_productos tbody tr').forEach(r => {
                rows.push({
                    producto_id: r.querySelector('input[name="producto_id[]"]')?.value || '',
                    producto_text: r.querySelector('.search-input')?.value || '',
                    lote: r.querySelector('input[name="lote[]"]')?.value || '',
                    cantidad: r.querySelector('input[name="cantidad[]"]')?.value || '',
                    fecha_ingreso: r.querySelector('input[name="fecha_ingreso[]"]')?.value || '',
                    fecha_vencimiento: r.querySelector('input[name="fecha_vencimiento[]"]')?.value || '',
                    fecha_fabricacion: r.querySelector('input[name="fecha_fabricacion[]"]')?.value || '',
                    fecha_proxima_llegada: r.querySelector('input[name="fecha_proxima_llegada[]"]')?.value || '',
                    numero_documento_cliente: r.querySelector('input[name="numero_documento_cliente[]"]')?.value || ''
                });
            });

            const checkedRadio = document.querySelector('input[name="tipo_transporte"]:checked');
            const draftData = {
                cliente_id: clienteIdInput.value,
                cliente_text: clienteSearchInput.value,
                lugar_id: lugarSelect.value,
                tipo_transporte: checkedRadio ? checkedRadio.value : 'tercero',
                observaciones: document.querySelector('input[name="observaciones"]')?.value || '',
                tercero_id: document.getElementById('terceroSelect')?.value || '',
                agencia_id: document.getElementById('agenciaSelect')?.value || '',
                numero_guia: document.getElementById('numeroGuiaInput')?.value || '',
                observaciones_remito: document.querySelector('textarea[name="observaciones_remito"]')?.value || '',
                observaciones_remito_agencia: document.querySelector('textarea[name="observaciones_remito_agencia"]')?.value || '',
                observaciones_remito_directo: document.querySelector('textarea[name="observaciones_remito_directo"]')?.value || '',
                rows: rows
            };

            localStorage.setItem(DRAFT_KEY, JSON.stringify(draftData));
        }

        function clearDraft() {
            localStorage.removeItem(DRAFT_KEY);
            localStorage.removeItem('entrada_stock_draft');
        }

        function checkAndPromptDraft() {
            const rawDraft = localStorage.getItem(DRAFT_KEY) || localStorage.getItem('entrada_stock_draft');
            if (!rawDraft) return;

            try {
                const draft = JSON.parse(rawDraft);
                // Si hay datos signficativos cargados
                if (draft.cliente_id || (draft.rows && draft.rows.some(r => r.producto_id || r.cantidad))) {
                    showDraftBanner(draft);
                }
            } catch(e) {}
        }

        function showDraftBanner(draft) {
            const alertContainer = document.querySelector('.card-body');
            const banner = document.createElement('div');
            banner.className = 'alert alert-warning d-flex justify-content-between align-items-center mb-4';
            banner.id = 'draftBanner';
            banner.innerHTML = `
                <div>
                    <i class="bi bi-hdd-fill me-2"></i>
                    <strong>Borrador no guardado encontrado:</strong> Tienes datos de una entrada anterior sin finalizar.
                </div>
                <div>
                    <button type="button" class="btn btn-sm btn-primary me-2" id="btnRestoreDraft"><i class="bi bi-arrow-counterclockwise"></i> Restaurar Borrador</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btnDiscardDraft"><i class="bi bi-x-circle"></i> Descartar</button>
                </div>
            `;
            alertContainer.insertBefore(banner, alertContainer.firstChild);

            document.getElementById('btnRestoreDraft').onclick = function() {
                restoreDraftData(draft);
                banner.remove();
                showAlert('Borrador restaurado con éxito.', 'success');
            };

            document.getElementById('btnDiscardDraft').onclick = function() {
                clearDraft();
                banner.remove();
            };
        }

        function restoreDraftData(draft) {
            if (draft.cliente_id) {
                clienteIdInput.value = draft.cliente_id;
                clienteSearchInput.value = draft.cliente_text || '';
                filterProductsByClient(draft.cliente_id);
                actualizarTercerosPorCliente(draft.cliente_id, draft.tercero_id || null);
            }
            if (draft.tipo_transporte) {
                const r = document.querySelector(`input[name="tipo_transporte"][value="${draft.tipo_transporte}"]`);
                if (r) {
                    r.checked = true;
                    syncPanelesTransporte();
                }
            }
            if (draft.lugar_id) lugarSelect.value = draft.lugar_id;
            if (draft.observaciones) document.querySelector('input[name="observaciones"]').value = draft.observaciones;
            if (draft.agencia_id && document.getElementById('agenciaSelect')) document.getElementById('agenciaSelect').value = draft.agencia_id;
            if (draft.numero_guia && document.getElementById('numeroGuiaInput')) document.getElementById('numeroGuiaInput').value = draft.numero_guia;
            if (draft.observaciones_remito) document.querySelector('textarea[name="observaciones_remito"]').value = draft.observaciones_remito;
            if (draft.observaciones_remito_agencia && document.querySelector('textarea[name="observaciones_remito_agencia"]')) document.querySelector('textarea[name="observaciones_remito_agencia"]').value = draft.observaciones_remito_agencia;
            if (draft.observaciones_remito_directo && document.querySelector('textarea[name="observaciones_remito_directo"]')) document.querySelector('textarea[name="observaciones_remito_directo"]').value = draft.observaciones_remito_directo;

            if (draft.rows && draft.rows.length > 0) {
                const tbody = document.querySelector('#tabla_productos tbody');
                if (tbody && tbody.rows.length > 0) {
                    while (tbody.rows.length > 1) tbody.deleteRow(1);
                    const initialRow = tbody.rows[0];

                    draft.rows.forEach(r => {
                        document.getElementById('addRowBtn').click();
                        const lastRow = tbody.lastElementChild;
                        if (r.producto_id) {
                            lastRow.querySelector('input[name="producto_id[]"]').value = r.producto_id;
                            lastRow.querySelector('.search-input').value = r.producto_text || '';
                        }
                        if (r.lote) lastRow.querySelector('input[name="lote[]"]').value = r.lote;
                        if (r.cantidad) lastRow.querySelector('input[name="cantidad[]"]').value = r.cantidad;
                        if (r.fecha_ingreso) lastRow.querySelector('input[name="fecha_ingreso[]"]').value = r.fecha_ingreso;
                        if (r.fecha_vencimiento) lastRow.querySelector('input[name="fecha_vencimiento[]"]').value = r.fecha_vencimiento;
                        if (r.fecha_fabricacion && lastRow.querySelector('input[name="fecha_fabricacion[]"]')) lastRow.querySelector('input[name="fecha_fabricacion[]"]').value = r.fecha_fabricacion;
                        if (r.fecha_proxima_llegada) lastRow.querySelector('input[name="fecha_proxima_llegada[]"]').value = r.fecha_proxima_llegada;
                        if (r.numero_documento_cliente) lastRow.querySelector('input[name="numero_documento_cliente[]"]').value = r.numero_documento_cliente;
                        if (r.producto_id && r.lote) checkLote(lastRow.querySelector('input[name="lote[]"]'));
                    });

                    if (initialRow && tbody.rows.length > draft.rows.length) {
                        initialRow.remove();
                    }
                }
            }
        }

        // Inicializar componentes al cargar el documento
        document.addEventListener('DOMContentLoaded', function() {
            syncPanelesTransporte();

            if (clienteIdInput.value) {
                const selectedClient = clientes.find(c => c.id == clienteIdInput.value);
                if (selectedClient) {
                    clienteSearchInput.value = selectedClient.razon_social;
                    filterProductsByClient(selectedClient.id);
                }
                const preselectedTercero = <?= json_encode($_POST['tercero_id'] ?? '') ?>;
                actualizarTercerosPorCliente(clienteIdInput.value, preselectedTercero);
            }
        });

        // Escuchar cambios para autoguardado
        document.getElementById('stockForm').addEventListener('input', saveDraft);
        document.getElementById('stockForm').addEventListener('change', saveDraft);

        // Si la carga fue procesada con éxito por el servidor, limpiar el borrador ahora
        <?php if (!empty($success)): ?>
            clearDraft();
        <?php endif; ?>

        // Keep-Alive de sesión cada 3 minutos para evitar que la sesión PHP expire mientras se cargan datos
        setInterval(function() {
            fetch('../ajax/keepalive.php', { method: 'GET', credentials: 'same-origin' })
                .then(r => r.json())
                .then(res => {
                    if (res && res.logged_in === false) {
                        if (!document.getElementById('sessionWarningAlert')) {
                            const alertBox = document.createElement('div');
                            alertBox.id = 'sessionWarningAlert';
                            alertBox.className = 'alert alert-danger fixed-top m-3 shadow-lg d-flex justify-content-between align-items-center';
                            alertBox.style.zIndex = '9999';
                            alertBox.innerHTML = `
                                <div>
                                    <i class="bi bi-shield-exclamation fs-4 me-2"></i>
                                    <strong>¡Atención! Tu sesión de usuario ha expirado.</strong>
                                    <br><small>Tus datos están protegidos en este equipo. Abre otra pestaña para iniciar sesión y luego podrás guardar sin perder nada.</small>
                                </div>
                                <a href="../public/login.php" target="_blank" class="btn btn-danger btn-sm text-nowrap ms-3">
                                    <i class="bi bi-box-arrow-in-right me-1"></i> Iniciar Sesión en otra pestaña
                                </a>
                            `;
                            document.body.prepend(alertBox);
                        }
                    }
                })
                .catch(() => {});
        }, 180000); // Cada 3 minutos

        // Control estricto global: impedir caracteres no numéricos en cantidades
        document.addEventListener('input', function(e) {
            if (e.target && e.target.name === 'cantidad[]') {
                e.target.value = e.target.value.replace(/[^0-9]/g, '');
            }
        });
        document.addEventListener('keydown', function(e) {
            if (e.target && e.target.name === 'cantidad[]') {
                if (e.key === '.' || e.key === ',' || e.key === 'e' || e.key === 'E' || e.key === '-' || e.key === '+') {
                    e.preventDefault();
                }
            }
        });

        // Verificar borrador al iniciar
        setTimeout(checkAndPromptDraft, 300);
    </script>
</body>
</html>
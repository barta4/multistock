<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

// Establecer encoding UTF-8
header('Content-Type: text/html; charset=UTF-8');
mb_internal_encoding('UTF-8');

// Obtener cliente_id desde GET si viene de otra página
$selected_client_id = isset($_GET['cliente_id']) ? intval($_GET['cliente_id']) : (isset($_POST['cliente_id']) ? intval($_POST['cliente_id']) : 0);

$productos = $pdo->query("SELECT id, descripcion, unidad, cliente_id FROM productos ORDER BY descripcion")->fetchAll();
$clientes  = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();
$lugares   = $pdo->query("
    SELECT l.id, CONCAT(d.nombre,' - ',l.codigo) as nombre
    FROM lugares l
    LEFT JOIN depositos d ON l.deposito_id = d.id
    ORDER BY d.nombre, l.codigo
")->fetchAll();

// Obtener terceros
$terceros = $pdo->query("SELECT id, nombre, apellido FROM terceros ORDER BY nombre")->fetchAll();

require_once __DIR__.'/../includes/remito_helpers.php';

$error = "";
$success = "";
$debug_info = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar'])) {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
    } else {
        generate_csrf_token();
        $debug_info[] = "--- INICIO PROCESO POST ---";
        $cliente_id = intval($_POST['cliente_id']);
    $lugar_id = intval($_POST['lugar_id']);
    $tercero_id_seleccionado = !empty($_POST['tercero_id']) ? $_POST['tercero_id'] : null;
    $usuario_id = $_SESSION['user_id'];
    $observaciones = trim($_POST['observaciones'] ?? '');
    $observaciones_remito = trim($_POST['observaciones_remito'] ?? '');
    
    // --- LÓGICA SIMPLIFICADA ---
    // Siempre se genera un remito. Si no hay tercero, el remito es para el cliente.
    // El tercero final para el movimiento será el seleccionado, o NULL si no se eligió ninguno.
    $tercero_id_final = $tercero_id_seleccionado;
    
    $numero_remito = null;
    $numero_remito = generarNumeroRemito($pdo);
    
    // Datos de productos (arrays)
    $productos_ids = $_POST['producto_id'] ?? [];
    $cantidades_solicitadas = $_POST['cantidad'] ?? [];
    $stock_ids = $_POST['stock_id'] ?? []; // IDs específicos de stock (lotes)

    $debug_info[] = "Cliente: $cliente_id, Lugar: $lugar_id, Productos: " . implode(', ', $productos_ids);
    if (empty($productos_ids)) {
        $error = "Debe agregar al menos un producto.";
    } else {
        $pdo->beginTransaction();
        try {
            $grupo_operacion = date('Ymd_His') . '_' . $usuario_id . '_' . uniqid();

            // --- OPTIMIZACIÓN: VALIDACIÓN MASIVA ---
            // 1. Validar que todos los productos pertenecen al cliente en una sola consulta.
            $placeholders = implode(',', array_fill(0, count($productos_ids), '?'));
            $stmt_val_prods = $pdo->prepare("SELECT id, cliente_id FROM productos WHERE id IN ($placeholders)");
            $stmt_val_prods->execute($productos_ids);
            $productos_validos = $stmt_val_prods->fetchAll(PDO::FETCH_KEY_PAIR);

            foreach ($productos_ids as $index => $pid) {
                if (!isset($productos_validos[$pid]) || $productos_validos[$pid] != $cliente_id) {
                    throw new Exception("El producto en la fila " . ($index + 1) . " (ID: $pid) no existe o no pertenece al cliente seleccionado.");
                }
            }

            // --- OPTIMIZACIÓN: OBTENER TODO EL STOCK RELEVANTE DE UNA VEZ ---
            // 2. Obtener todo el stock disponible (físico - pendiente) para los productos y lugar seleccionados.
            $stmt_stock_masivo = $pdo->prepare("
                SELECT s.id, s.producto_id, s.lote, s.fecha_vencimiento, s.fecha_ingreso,
                       s.cantidad - COALESCE((
                           SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
                           FROM movimientos_stock m
                           WHERE m.stock_id = s.id AND m.tipo = 'salida' AND m.estado IN ('pendiente', 'revisado_operario')
                       ), 0) AS cantidad_disponible
                FROM stock s 
                WHERE s.producto_id IN ($placeholders) AND s.cliente_id = ? AND s.lugar_id = ? AND s.cantidad > 0
                HAVING cantidad_disponible > 0
                ORDER BY s.producto_id, CASE WHEN s.fecha_vencimiento IS NULL THEN 1 ELSE 0 END, s.fecha_vencimiento ASC, s.fecha_ingreso ASC
            ");
            $params_stock = array_merge($productos_ids, [$cliente_id, $lugar_id]);
            $stmt_stock_masivo->execute($params_stock);
            $lotes_disponibles_raw = $stmt_stock_masivo->fetchAll(PDO::FETCH_ASSOC);
            
            // Agrupar manualmente los resultados por producto_id
            $stock_disponible_completo = [];
            foreach ($lotes_disponibles_raw as $lote) {
                $stock_disponible_completo[$lote['producto_id']][] = $lote;
            }

            $debug_info[] = "Stock disponible encontrado para productos: " . json_encode(array_keys($stock_disponible_completo));
            $debug_info[] = "Detalle de stock: " . json_encode($stock_disponible_completo);

            $salidas_registradas = 0;
            $observaciones_completas = $observaciones . ($observaciones_remito ? ($observaciones ? ' | ' : '') . 'Remito: ' . $observaciones_remito : '');

            // --- PROCESAMIENTO EN PHP (MÁS RÁPIDO QUE EN BBDD) ---
            for ($i = 0; $i < count($productos_ids); $i++) {
                $producto_id = intval($productos_ids[$i]);
                $cantidad_solicitada = floatval($cantidades_solicitadas[$i] ?? 0);
                $stock_id = !empty($stock_ids[$i]) ? intval($stock_ids[$i]) : null;

                $debug_info[] = "Procesando Fila " . ($i+1) . ": Producto ID $producto_id, Cantidad: $cantidad_solicitada, Stock ID: " . ($stock_id ?: 'AUTO');

                if ($producto_id > 0 && $cantidad_solicitada > 0) {
                    // Si se especificó un lote, validarlo contra el stock ya obtenido.
                    if ($stock_id) {
                        $lote_encontrado = null;
                        if (isset($stock_disponible_completo[$producto_id])) {
                            foreach ($stock_disponible_completo[$producto_id] as $lote) {
                                if ($lote['id'] == $stock_id) {
                                    $lote_encontrado = $lote;
                                    break;
                                }
                            }
                        }

                        if (!$lote_encontrado || $lote_encontrado['cantidad_disponible'] < $cantidad_solicitada) {
                            $debug_info[] = "ERROR: Stock insuficiente para lote específico. Lote encontrado: " . json_encode($lote_encontrado);
                            $disponible = $lote_encontrado ? $lote_encontrado['cantidad_disponible'] : 0;
                            throw new Exception("Fila " . ($i + 1) . ": Lote no válido o stock insuficiente. Disponible: {$disponible}, Solicitado: {$cantidad_solicitada}");
                        }

                        $stmt_mov = $pdo->prepare("
                            INSERT INTO movimientos_stock
                            (producto_id, cliente_id, lugar_id, stock_id, tipo, cantidad, usuario_id, tercero_id, observaciones, estado, fecha_creacion, grupo_operacion)
                            VALUES (?, ?, ?, ?, 'salida', ?, ?, ?, ?, 'pendiente', NOW(), ?)
                        ");
                        $stmt_mov->execute([
                            $producto_id, $cliente_id, $lugar_id, $stock_id, $cantidad_solicitada,
                            $usuario_id, $tercero_id_final, $observaciones_completas, $grupo_operacion
                        ]);

                    } else {
                        // Aplicar FEFO/FIFO automático usando el stock ya obtenido.
                        $lotes_disponibles = $stock_disponible_completo[$producto_id] ?? [];

                        $stock_total_disponible = array_sum(array_column($lotes_disponibles, 'cantidad_disponible'));
                        $debug_info[] = "Producto ID $producto_id (AUTO): Stock total disponible: $stock_total_disponible";

                        // Lógica de Backorder: determinar cuánto se puede enviar y cuánto queda pendiente.
                        $cantidad_a_enviar = min($cantidad_solicitada, $stock_total_disponible);
                        $cantidad_backorder = $cantidad_solicitada - $cantidad_a_enviar;

                        $debug_info[] = "Producto ID $producto_id: Cantidad a enviar: $cantidad_a_enviar, Cantidad en backorder: $cantidad_backorder";

                        // Procesar la parte que sí se puede enviar
                        if ($cantidad_a_enviar > 0) {
                            $debug_info[] = "Producto ID $producto_id: Procesando envío de $cantidad_a_enviar unidades.";
                            $cantidad_restante = $cantidad_a_enviar;
                            foreach ($lotes_disponibles as $lote) {
                                if ($cantidad_restante <= 0) break;

                                $cantidad_a_retirar = min($cantidad_restante, $lote['cantidad_disponible']);

                                $stmt_mov = $pdo->prepare("
                                    INSERT INTO movimientos_stock
                                    (producto_id, cliente_id, lugar_id, stock_id, tipo, cantidad, usuario_id, tercero_id, observaciones, estado, fecha_creacion, grupo_operacion)
                                    VALUES (?, ?, ?, ?, 'salida', ?, ?, ?, ?, 'pendiente', NOW(), ?)
                                ");
                                $stmt_mov->execute([
                                    $producto_id, $cliente_id, $lugar_id, $lote['id'], $cantidad_a_retirar,
                                    $usuario_id, $tercero_id_final, $observaciones_completas, $grupo_operacion
                                ]);

                                $cantidad_restante -= $cantidad_a_retirar;
                            }
                        }

                        // Procesar la parte que queda en backorder
                        if ($cantidad_backorder > 0) {
                            $debug_info[] = "Producto ID $producto_id: Creando backorder por $cantidad_backorder unidades.";
                            $obs_backorder = "BACKORDER: " . $observaciones_completas;
                            $stmt_mov = $pdo->prepare("
                                INSERT INTO movimientos_stock
                                (producto_id, cliente_id, lugar_id, stock_id, tipo, cantidad, usuario_id, tercero_id, observaciones, estado, fecha_creacion, grupo_operacion)
                                VALUES (?, ?, ?, NULL, 'salida', ?, ?, ?, ?, 'backorder', NOW(), ?)
                            ");
                            $stmt_mov->execute([
                                $producto_id, $cliente_id, $lugar_id, $cantidad_backorder,
                                $usuario_id, $tercero_id_final, $obs_backorder, $grupo_operacion
                            ]);
                        }
                    }
                    $salidas_registradas++;
                }
            }
            
            // Si se generó número de remito, crear registro en tabla remitos
            if ($numero_remito) {
                $stmt_remito = $pdo->prepare("
                    INSERT INTO remitos (numero_remito, grupo_operacion, tercero_id, fecha_emision, condiciones_entrega, estado) 
                    VALUES (?, ?, ?, NOW(), ?, 'borrador')
                ");
                $stmt_remito->execute([$numero_remito, $grupo_operacion, $tercero_id_final, $observaciones_remito ?: '']);
            }
            
            $pdo->commit();
            $mensaje_exito = "Se procesaron {$salidas_registradas} líneas de salida. ";
            $mensaje_exito .= "Las cantidades con stock disponible se registraron como <strong>PENDIENTES DE APROBACIÓN</strong>. ";
            $mensaje_exito .= "Las cantidades sin stock se registraron como <strong>BACKORDER</strong>.";

            $mensaje_exito .= " El stock se descontará cuando un supervisor apruebe los movimientos.";
            if ($numero_remito) {
                $mensaje_exito .= " Número de remito asignado: <strong>{$numero_remito}</strong>. ";
                $mensaje_exito .= "<a href='../remitos/genera_remito.php?grupo_operacion=" . urlencode($grupo_operacion) . "' target='_blank' class='btn btn-sm btn-primary ms-2 shadow-sm'><i class='bi bi-printer me-1'></i> Imprimir Remito</a>";
            }
            $success = $mensaje_exito;
            
            // Limpiar formulario después del éxito
            $_POST = [];
        } catch (Exception $e) {
            $pdo->rollBack();
            $debug_info[] = "EXCEPTION: " . $e->getMessage();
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
    <title>Salida de Stock Multi-producto - MultiStock Manager</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/style.css">
    <style>
        .main-card {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(20px);
            border-radius: 24px;
            box-shadow: 0 20px 60px -10px rgba(13, 28, 39, 0.4);
            border: 1px solid rgba(255, 255, 255, 0.2);
            /* overflow: hidden; Eliminated to allow dropdowns to show */
            max-width: 1600px;
            margin: 0 auto;
        }

        .card-header {
            background: linear-gradient(135deg, #ff6b6b 0%, #ee5a6f 100%);
            color: white;
            padding: 2rem;
            text-align: center;
            position: relative;
        }

        .card-header h3 {
            font-weight: 700;
            font-size: 1.75rem;
            margin: 0;
        }

        .card-body {
            padding: 2.5rem;
        }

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

        .table-container {
            background: rgba(255, 255, 255, 0.7);
            border-radius: 20px;
            padding: 1.5rem;
            margin: 2rem 0;
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.3);
            overflow: visible;
        }

        .table {
            margin: 0;
            border-radius: 12px;
            overflow: visible !important;
            position: relative;
            z-index: 1;
        }

        .table thead th {
            background: linear-gradient(135deg, #ff6b6b 0%, #ee5a6f 100%);
            color: white;
            border: none;
            padding: 1rem 0.5rem;
            font-weight: 600;
            text-align: center;
            font-size: 0.9rem;
        }

        .table tbody td {
            padding: 0.5rem;
            vertical-align: middle;
            border-color: rgba(0,0,0,0.1);
        }

        .search-input {
            border: 1px solid #dee2e6 !important;
            border-radius: 8px !important;
            padding: 0.5rem !important;
            font-size: 0.85rem !important;
            color: #212529 !important;
            background-color: #ffffff !important;
        }

        .search-input:focus {
            border-color: #ff6b6b !important;
            box-shadow: 0 0 0 0.2rem rgba(255, 107, 107, 0.25) !important;
        }

        .product-search-container {
            position: relative;
        }

        /* Portal dropdown — fuera del flujo de la tabla */
        #searchDropdownPortal {
            position: fixed;
            background: #ffffff;
            border: 2px solid #007bff;
            border-radius: 6px;
            max-height: 240px;
            overflow-y: auto;
            z-index: 99999;
            display: none;
            box-shadow: 0 6px 20px rgba(0,0,0,0.25);
            min-width: 200px;
        }

        #searchDropdownPortal.visible {
            display: block;
        }

        .search-dropdown {
            position: absolute;
            top: calc(100% + 2px);
            left: 0;
            right: 0;
            background: #ffffff;
            border: 2px solid #007bff;
            border-radius: 4px;
            max-height: 220px;
            overflow-y: auto;
            z-index: 999999;
            display: none;
            box-shadow: 0 4px 12px rgba(0,0,0,0.3);
        }

        .search-dropdown.visible {
            display: block !important;
            visibility: visible !important;
            opacity: 1 !important;
        }

        .dropdown-item {
            padding: 12px 15px !important;
            cursor: pointer !important;
            background: white !important;
            color: #333 !important;
            border-bottom: 1px solid #ddd !important;
            font-size: 0.9rem !important;
        }

        .dropdown-item:hover {
            background: #e6f3ff !important;
            color: #1976d2 !important;
        }

        .stock-info {
            font-size: 0.75rem;
            color: #6c757d;
            margin-top: 2px;
        }

        .stock-sufficient {
            color: #198754;
        }

        .stock-insufficient {
            color: #dc3545;
            font-weight: bold;
        }

        .lote-info {
            font-size: 0.8rem;
            color: #6b7280;
            margin-top: 2px;
            padding: 0.25rem 0.5rem;
            background: rgba(79, 172, 254, 0.1);
            border-radius: 4px;
            border-left: 3px solid #4facfe;
        }

        .lote-auto {
            background: rgba(16, 185, 129, 0.1);
            border-left-color: #10b981;
            color: #059669;
        }

        .fade-in {
            animation: fadeIn 0.5s ease-in;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @media (max-width: 768px) {
            .card-body {
                padding: 1.5rem;
            }
            
            .table-container {
                overflow-x: auto;
            }
            
            .table-container {
                overflow-x: auto !important;
            }
            
            .table thead th,
            .table tbody td {
                padding: 0.25rem;
                font-size: 0.8rem;
                white-space: nowrap; /* Ensure content doesn't wrap awkwardly */
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="main-card fade-in">
            <div class="card-header">
                <h3><i class="bi bi-box-arrow-up me-2"></i>Salida de Stock Multi-producto</h3>
                <p class="mb-0 mt-2 opacity-90">Un lote por fila - Sistema simplificado</p>
            </div>
            
            <div class="card-body">
                <?php if($error): ?>
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <?php if($success): ?>
                    <div class="alert alert-success">
                        <i class="bi bi-check-circle-fill me-2"></i>
                        <?= $success ?>
                    </div>
                <?php endif; ?>

                <?php if(isset($_GET['debug']) && $_GET['debug'] == '1' && !empty($debug_info)): ?>
                    <div class="alert alert-warning">
                        <h5 class="alert-heading">Información de Depuración</h5>
                        <pre style="white-space: pre-wrap; word-wrap: break-word;"><?= htmlspecialchars(implode("\n", $debug_info), ENT_QUOTES, 'UTF-8') ?></pre>
                    </div>
                <?php endif; ?>

                <form method="post" autocomplete="off" id="stockForm">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                    <div class="row g-4 mb-4">
                        <div class="col-md-6">
                            <label for="clienteSearchInput" class="form-label fw-semibold">Cliente <span class="text-danger">*</span></label>
                            <div class="product-search-container">
                                <input type="text" class="form-control search-input" id="clienteSearchInput"
                                       placeholder="Buscar cliente por nombre o RUC..."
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
                                        <?= htmlspecialchars($l['nombre'], ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label fw-semibold">Observaciones de la salida</label>
                        <input type="text" name="observaciones" class="form-control" 
                               placeholder="Observaciones generales de la salida..."
                               value="<?= isset($_POST['observaciones']) ? htmlspecialchars($_POST['observaciones'], ENT_QUOTES, 'UTF-8') : '' ?>">
                    </div>

                    <!-- Sección de Remito -->
                    <div class="remito-section">
                        <h5><i class="bi bi-file-text me-2"></i>Información para Remito (Opcional)</h5>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Tercero (Destinatario)</label>
                                <select name="tercero_id" id="terceroSelect" class="form-select">
                                    <option value="">Sin tercero asignado</option>
                                    <?php foreach($terceros as $t): ?>
                                        <option value="<?= $t['id'] ?>" <?= (isset($_POST['tercero_id']) && $_POST['tercero_id'] == $t['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($t['nombre'] . ' ' . $t['apellido'], ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-muted">Si selecciona un tercero, se generará automáticamente un número de remito</small>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Observaciones del Remito</label>
                                <textarea name="observaciones_remito" class="form-control" rows="2" 
                                          placeholder="Condiciones de entrega, instrucciones especiales..."><?= isset($_POST['observaciones_remito']) ? htmlspecialchars($_POST['observaciones_remito'], ENT_QUOTES, 'UTF-8') : '' ?></textarea>
                            </div>
                        </div>
                        <div class="mt-2">
                            <small class="text-info">
                                <i class="bi bi-info-circle me-1"></i>
                                El número de remito se generará automáticamente al seleccionar un tercero. Formato: R000001, R000002, etc.
                            </small>
                        </div>
                    </div>

                    <div class="table-container">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <label class="form-label fw-semibold mb-0">Productos a retirar <span class="text-danger">*</span></label>
                            <div>
                                <button type="button" class="btn btn-primary btn-sm me-2" id="openQuickProductBtn" data-bs-toggle="modal" data-bs-target="#quickProductModal">
                                    <i class="bi bi-plus-lg"></i> Nuevo Producto
                                </button>
                                <button type="button" class="btn btn-outline-success btn-sm" id="addRowBtn">
                                    <i class="bi bi-plus-circle"></i> Agregar producto
                                </button>
                            </div>
                        </div>
                        
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle me-2"></i>
                            <strong>Importante:</strong> Si un producto tiene múltiples lotes, agregue una fila separada para cada lote. 
                            Esto le permite controlar exactamente de qué lote se retiran los productos.
                        </div>
                        
                        <div class="table-responsive">
                            <table class="table" id="tabla_productos">
                                <thead>
                                    <tr>
                                        <th width="35%">Producto</th>
                                        <th width="15%">Cantidad a retirar</th>
                                        <th width="25%">Stock disponible / Lote</th>
                                        <th width="15%">Seleccionar Lote</th>
                                        <th width="10%">Acción</th>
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
                                                <input type="hidden" name="stock_id[]" value="">
                                            </div>
                                        </td>
                                        <td>
                                            <input type="number" step="0.001" name="cantidad[]" class="form-control" 
                                                   required placeholder="0" onchange="checkStock(this)">
                                        </td>
                                        <td>
                                            <div class="stock-info">Seleccione producto</div>
                                        </td>
                                        <td>
                                            <select class="form-select lote-select" name="lote_select[]" onchange="selectLote(this)" disabled>
                                                <option value="">Automático (FEFO)</option>
                                            </select>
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
                        <button type="submit" name="guardar" class="btn btn-danger">
                            <i class="bi bi-box-arrow-up"></i> Registrar salidas
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Portal global para el dropdown de búsqueda de productos -->
    <div id="searchDropdownPortal"></div>

    <!-- Modal Alta Rápida de Producto -->
    <div class="modal fade" id="quickProductModal" tabindex="-1" aria-labelledby="quickProductModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content shadow-lg border-0 rounded-4">
                <div class="modal-header bg-primary text-white rounded-top-4">
                    <h5 class="modal-title" id="quickProductModalLabel"><i class="bi bi-box-seam me-2"></i>Alta Rápida de Producto</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="quickProductForm">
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
        // Datos de productos desde PHP
        const productos = <?= json_encode($productos, JSON_UNESCAPED_UNICODE) ?>;
        const clientes = <?= json_encode($clientes, JSON_UNESCAPED_UNICODE) ?>;
        let filteredClients = [];
        let filteredProducts = []; // Productos filtrados por cliente
        let stockData = {};

        // Referencias a elementos
        const lugarSelect = document.getElementById('lugarSelect');
        const terceroSelect = document.getElementById('terceroSelect');
        const stockForm = document.getElementById('stockForm');
        const clienteSearchInput = document.getElementById('clienteSearchInput');
        const clienteIdInput = document.getElementById('clienteIdInput');

        // Función para filtrar productos por cliente
        function filterProductsByClient(clienteId, clearSelections = false) {
            console.log('=== FILTRAR PRODUCTOS SALIDA ===');
            console.log('Cliente ID:', clienteId);
            
            if (!clienteId) {
                filteredProducts = [];
                updateAllProductInputs(false, 'Seleccione cliente primero...');
                if (clearSelections) clearAllProductSelections();
                return;
            }

            filteredProducts = productos.filter(p => p.cliente_id == clienteId);
            console.log('Productos filtrados:', filteredProducts.length);
            
            if (filteredProducts.length === 0) {
                updateAllProductInputs(false, 'Cliente sin productos registrados');
                showAlert('Este cliente no tiene productos registrados', 'warning');
            } else {
                updateAllProductInputs(true, 'Buscar producto...');
            }
            
            if (clearSelections) {
                // Limpiar todas las búsquedas activas
                clearAllProductSelections();
                // Limpiar cache de stock
                stockData = {};
            }
        }

        // Función para actualizar todos los inputs de productos
        function updateAllProductInputs(enabled, placeholder) {
            document.querySelectorAll('#tabla_productos .search-input').forEach(input => {
                input.readOnly = !enabled;
                input.placeholder = placeholder;
                hideSearchResults(input);
                
                if (enabled) {
                    input.style.backgroundColor = '#ffffff';
                    input.style.cursor = 'text';
                    input.removeAttribute('readonly');
                } else {
                    input.style.backgroundColor = '#f8f9fa';
                    input.style.cursor = 'not-allowed';
                    input.setAttribute('readonly', 'readonly');
                }
            });
        }

        // Función para limpiar todas las selecciones de productos
        function clearAllProductSelections() {
            // CORRECCIÓN: Usar un selector específico para no afectar al input del cliente.
            document.querySelectorAll('#tabla_productos .search-input').forEach(input => {
                input.value = '';
                const hiddenInputs = input.parentNode.querySelectorAll('input[type="hidden"]');
                hiddenInputs.forEach(hidden => hidden.value = '');
                hideSearchResults(input);
                
                // Limpiar también el stock info y lotes
                const row = input.closest('tr');
                if (!row) return; // Si no está en una fila, no hacer nada.
                updateStockInfo(row, null);
                
                // Limpiar el campo de cantidad
                const cantidadInput = row.querySelector('input[name="cantidad[]"]');
                if (cantidadInput) {
                    cantidadInput.value = '';
                    cantidadInput.style.borderColor = '#dee2e6';
                }
                
                // Limpiar select de lotes
                const loteSelect = row.querySelector('.lote-select');
                if (loteSelect) {
                    loteSelect.disabled = true;
                    loteSelect.innerHTML = '<option value="">Automático (FEFO)</option>';
                }
            });
        }

        // Función para manejar click en campo de producto
        function handleProductClick(input) {
            if (input.readOnly) return;
            if (filteredProducts.length === 0) return;
            showSearchResults(input, filteredProducts);
        }

        // Función para manejar focus en campo de producto
        function handleProductFocus(input) {
            if (input.readOnly) {
                input.blur();
                return;
            }
            
            if (!input.value || input.value.trim() === '') {
                showSearchResults(input, filteredProducts);
            }
        }

        // Función para buscar productos
        function searchProduct(input) {
            if (input.readOnly) return;
            
            const searchTerm = input.value.toLowerCase().trim();
            let matches = filteredProducts;
            
            if (searchTerm.length >= 2) {
                matches = filteredProducts.filter(producto => 
                    producto.descripcion.toLowerCase().includes(searchTerm)
                );
            }
            
            showSearchResults(input, matches);
        }

        // Referencia al portal global
        const searchPortal = document.getElementById('searchDropdownPortal');
        let activeSearchInput = null;

        // Función para mostrar resultados de búsqueda (usando portal)
        function showSearchResults(input, matches = []) {
            if (!matches || matches.length === 0) {
                matches = filteredProducts;
            }

            activeSearchInput = input;
            searchPortal.innerHTML = '';

            if (!matches || matches.length === 0) {
                searchPortal.innerHTML = '<div class="dropdown-item text-muted">Sin productos</div>';
            } else {
                matches.forEach(producto => {
                    const item = document.createElement('div');
                    item.className = 'dropdown-item';
                    const unidad = producto.unidad ? ` <span class="badge bg-light text-dark border ms-1">${producto.unidad}</span>` : '';
                    item.innerHTML = `${producto.descripcion}${unidad}`;
                    // mousedown en vez de click para que dispare antes del blur
                    item.addEventListener('mousedown', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        selectProduct(input, producto);
                    });
                    searchPortal.appendChild(item);
                });
            }

            // Posicionar el portal justo debajo del input
            const rect = input.getBoundingClientRect();
            searchPortal.style.top  = (rect.bottom + window.scrollY + 2) + 'px';
            searchPortal.style.left = (rect.left  + window.scrollX)      + 'px';
            searchPortal.style.width = rect.width + 'px';
            // Usar position fixed (sin scroll offset) para que siga al viewport
            searchPortal.style.top  = (rect.bottom + 2) + 'px';
            searchPortal.style.left = rect.left + 'px';
            searchPortal.style.position = 'fixed';
            searchPortal.classList.add('visible');
        }

        // Función para ocultar resultados
        function hideSearchResults(input) {
            if (activeSearchInput === input || input === null) {
                searchPortal.classList.remove('visible');
                activeSearchInput = null;
            }
        }

        // Función para seleccionar un producto
        function selectProduct(input, producto) {
            console.log('Producto seleccionado:', producto.descripcion);
            input.value = producto.descripcion;
            
            const hiddenInputProducto = input.parentNode.querySelector('input[name="producto_id[]"]');
            if (hiddenInputProducto) {
                hiddenInputProducto.value = producto.id;
            }
            
            hideSearchResults(input);
            
            // Limpiar stock anterior y mostrar "Cargando..."
            const row = input.closest('tr');
            updateStockInfo(row, 'loading');
            
            // Limpiar select de lotes
            const loteSelect = row.querySelector('.lote-select');
            if (loteSelect) {
                loteSelect.disabled = true;
                loteSelect.innerHTML = '<option value="">Cargando lotes...</option>';
            }
            
            // Cargar stock del producto
            setTimeout(() => {
                loadStockInfo(row, producto.id);
            }, 300);
        }

        // Función para cargar información de stock
        function loadStockInfo(row, productoId) {
            // --- CORRECCIÓN CRÍTICA ---
            // El ID del cliente se obtiene del input oculto, no de un 'clienteSelect' que no existe.
            const clienteId = document.getElementById('clienteIdInput').value;
            const lugarId = lugarSelect.value;
            
            if (!clienteId || !lugarId) {
                updateStockInfo(row, null);
                console.error('[DEBUG] Error en loadStockInfo: Falta clienteId o lugarId.', { clienteId, lugarId });
                return;
            }

            const key = `${productoId}-${clienteId}-${lugarId}`;
            
            if (stockData[key] !== undefined) {
                updateStockInfo(row, stockData[key]);
                loadLotesSelect(row, stockData[key]);
                return;
            }

            // Consulta AJAX real al stock
            console.log(`[DEBUG] 5. loadStockInfo: Consultando stock para producto ${productoId}, cliente ${clienteId}, lugar ${lugarId}`);
            
            fetch(`stock_disponible.php?producto_id=${productoId}&cliente_id=${clienteId}&lugar_id=${lugarId}`, {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/json'
                }
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    console.log(`[DEBUG] 6. loadStockInfo: Stock obtenido ->`, data);
                    stockData[key] = data;
                    updateStockInfo(row, data);
                    loadLotesSelect(row, data);
                } else {
                    console.error('Error en respuesta:', data.error);
                    stockData[key] = { stock_disponible: 0, lotes: [] };
                    updateStockInfo(row, stockData[key]);
                    loadLotesSelect(row, stockData[key]);
                }
            })
            .catch(error => {
                console.error('Error consultando stock:', error);
                stockData[key] = { stock_disponible: 0, lotes: [] };
                updateStockInfo(row, stockData[key]);
                loadLotesSelect(row, stockData[key]);
            });
        }

        // Función para actualizar información de stock
        function updateStockInfo(row, stockInfo) {
            const stockInfoCell = row.cells[2];
            const cantidadInput = row.querySelector('input[name="cantidad[]"]');
            
            if (stockInfo === null) {
                stockInfoCell.innerHTML = '<div class="stock-info">Seleccione producto</div>';
                return;
            }
            
            if (stockInfo === 'loading') {
                stockInfoCell.innerHTML = '<div class="stock-info">Consultando stock...</div>';
                return;
            }

            const stockTotal = parseFloat(stockInfo.stock_disponible) || 0;
            let stockHtml = `<div class="stock-info"><strong>${stockTotal.toFixed(3)}</strong> total disponible</div>`;
            
            // Mostrar información del lote seleccionado si existe
            const loteSelect = row.querySelector('.lote-select');
            if (loteSelect && loteSelect.value && stockInfo.lotes) {
                const loteSeleccionado = stockInfo.lotes.find(l => l.id == loteSelect.value);
                if (loteSeleccionado) {
                    const fechaVenc = loteSeleccionado.fecha_vencimiento ? 
                        new Date(loteSeleccionado.fecha_vencimiento).toLocaleDateString('es-ES') : 
                        'Sin fecha';
                    
                    stockHtml += `<div class="lote-info">
                        Lote: ${loteSeleccionado.lote || 'Sin código'} | 
                        ${parseFloat(loteSeleccionado.cantidad).toFixed(3)} disponibles | 
                        Vence: ${fechaVenc}
                    </div>`;
                }
            } else if (stockInfo.lotes && stockInfo.lotes.length > 0) {
                stockHtml += `<div class="lote-info lote-auto">
                    Modo automático FEFO | ${stockInfo.lotes.length} lote(s) disponible(s)
                </div>`;
            }
            
            stockInfoCell.innerHTML = stockHtml;
            
            // Verificar si la cantidad solicitada es válida
            if (cantidadInput && cantidadInput.value) {
                checkStock(cantidadInput);
            }
        }

        // Función para cargar select de lotes
        function loadLotesSelect(row, stockInfo) {
            const loteSelect = row.querySelector('.lote-select');
            if (!loteSelect || !stockInfo.lotes) return;
            
            loteSelect.innerHTML = '<option value="">Automático (FEFO)</option>';
            
            if (stockInfo.lotes && stockInfo.lotes.length > 0) {
                stockInfo.lotes.forEach(lote => {
                    const fechaVenc = lote.fecha_vencimiento ? 
                        new Date(lote.fecha_vencimiento).toLocaleDateString('es-ES') : 
                        'Sin fecha';
                    
                    const option = document.createElement('option');
                    option.value = lote.id;
                    option.textContent = `Lote: ${lote.lote || 'S/C'} | ${parseFloat(lote.cantidad).toFixed(3)} disp. | Vence: ${fechaVenc}`;
                    loteSelect.appendChild(option);
                });
                
                loteSelect.disabled = false;
            } else {
                loteSelect.disabled = true;
            }
        }

        // Función para manejar selección de lote
        function selectLote(select) {
            const row = select.closest('tr');
            const stockIdInput = row.querySelector('input[name="stock_id[]"]');
            const productoIdInput = row.querySelector('input[name="producto_id[]"]');
            
            if (stockIdInput) {
                stockIdInput.value = select.value || '';
            }
            
            // Actualizar información de stock mostrada
            if (productoIdInput && productoIdInput.value) {
                // CORRECCIÓN: Usar el input oculto para el ID del cliente.
                const clienteId = document.getElementById('clienteIdInput').value;
                const lugarId = lugarSelect.value;
                const key = `${productoIdInput.value}-${clienteId}-${lugarId}`;
                
                if (stockData[key]) {
                    updateStockInfo(row, stockData[key]);
                }
            }
            
            // Revalidar cantidad si hay una ingresada
            const cantidadInput = row.querySelector('input[name="cantidad[]"]');
            if (cantidadInput && cantidadInput.value) {
                checkStock(cantidadInput);
            }
        }

        // Función para verificar stock
        function checkStock(input) {
            const row = input.closest('tr');
            const loteSelect = row.querySelector('.lote-select');
            const productoIdInput = row.querySelector('input[name="producto_id[]"]');
            const cantidadSolicitada = parseFloat(input.value) || 0;
            
            if (!productoIdInput || !productoIdInput.value) return;
            
            // CORRECCIÓN: Usar el input oculto para el ID del cliente.
            const clienteId = document.getElementById('clienteIdInput').value;
            const lugarId = lugarSelect.value;
            const key = `${productoIdInput.value}-${clienteId}-${lugarId}`;
            
            if (!stockData[key]) return;
            
            let stockDisponible = parseFloat(stockData[key].stock_disponible) || 0;
            
            // Si hay un lote específico seleccionado, usar su cantidad
            if (loteSelect && loteSelect.value && stockData[key].lotes) {
                const loteSeleccionado = stockData[key].lotes.find(l => l.id == loteSelect.value);
                if (loteSeleccionado) {
                    stockDisponible = parseFloat(loteSeleccionado.cantidad) || 0;
                }
            }
            
            const stockInfoCell = row.cells[2];
            
            if (cantidadSolicitada > stockDisponible) {
                input.style.borderColor = '#dc3545';
                
                // Actualizar mensaje de error
                let errorMsg = `Stock insuficiente. Disponible: ${stockDisponible.toFixed(3)}`;
                if (loteSelect && loteSelect.value) {
                    errorMsg = `Cantidad excede lo disponible en el lote seleccionado: ${stockDisponible.toFixed(3)}`;
                }
                
                const currentHtml = stockInfoCell.innerHTML;
                if (!currentHtml.includes('Stock insuficiente')) {
                    stockInfoCell.innerHTML = currentHtml.replace(
                        /<div class="stock-info[^"]*">[^<]+<\/div>/,
                        `<div class="stock-info stock-insufficient">${errorMsg}</div>`
                    );
                }
            } else if (cantidadSolicitada > 0) {
                input.style.borderColor = '#198754';
                
                // Restaurar información normal
                // CORRECCIÓN: Usar el input oculto para el ID del cliente.
                const clienteId = document.getElementById('clienteIdInput').value;
                const lugarId = lugarSelect.value;
                const key = `${productoIdInput.value}-${clienteId}-${lugarId}`;
                if (stockData[key]) {
                    updateStockInfo(row, stockData[key]);
                }
            } else {
                input.style.borderColor = '#dee2e6';
            }
        }

        // --- LÓGICA DE BÚSQUEDA DE CLIENTES ---
        function searchClient(input) {
            const searchTerm = input.value.toLowerCase().trim();
            let matches = [];
            if (searchTerm.length > 0) {
                matches = clientes.filter(cliente => 
                    cliente.razon_social.toLowerCase().includes(searchTerm) || 
                    (cliente.ruc && cliente.ruc.toLowerCase().includes(searchTerm))
                );
            } else {
                matches = clientes; // Mostrar todos si está vacío
            }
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
            clienteSearchInput.value = cliente.razon_social;
            document.getElementById('clienteIdInput').value = cliente.id;
            document.getElementById('clienteSearchDropdown').classList.remove('visible');
            
            // MEJORA: Limpiar la caché de stock al cambiar de cliente para forzar nuevas consultas.
            stockData = {};

            // Disparar el filtrado de productos
            filterProductsByClient(document.getElementById('clienteIdInput').value, isDifferentClient);
        }

        // Inicializar el campo de búsqueda de cliente si ya hay un ID
        document.addEventListener('DOMContentLoaded', function() {
            if (clienteIdInput.value) {
                const selectedClient = clientes.find(c => c.id == clienteIdInput.value);
                if (selectedClient) {
                    console.log('[DEBUG] 0. DOMContentLoaded: Cliente precargado por URL ->', selectedClient);
                    clienteSearchInput.value = selectedClient.razon_social;
                    filterProductsByClient(selectedClient.id);
                }
            }
        });

        // Ocultar dropdown de cliente al hacer clic fuera
        document.addEventListener('click', function(e) {
            if (!e.target.closest('#clienteSearchInput') && !e.target.closest('#clienteSearchDropdown')) {
                document.getElementById('clienteSearchDropdown').classList.remove('visible');
            }
        });

        // Event listeners
        lugarSelect.addEventListener('change', function() {
            console.log('Lugar cambiado, recalculando stock...');
            
            // Limpiar cache de stock al cambiar lugar
            stockData = {};
            
            // Recargar stock para todos los productos seleccionados
            document.querySelectorAll('input[name="producto_id[]"]').forEach(hiddenInput => {
                if (hiddenInput.value) {
                    const row = hiddenInput.closest('tr');
                    updateStockInfo(row, 'loading');
                    console.log(`[DEBUG] Recargando stock para producto ID: ${hiddenInput.value}`);
                    setTimeout(() => {
                        loadStockInfo(row, hiddenInput.value);
                    }, 200);
                }
            });
        });

        // Mostrar/ocultar información del remito basado en tercero seleccionado
        terceroSelect.addEventListener('change', function() {
            const terceroInfo = document.querySelector('.remito-section small.text-info');
            if (this.value) {
                terceroInfo.innerHTML = '<i class="bi bi-check-circle me-1"></i>Se generará automáticamente un número de remito para este tercero.';
                terceroInfo.className = 'text-success';
            } else {
                terceroInfo.innerHTML = '<i class="bi bi-info-circle me-1"></i>El número de remito se generará automáticamente al seleccionar un tercero. Formato: R000001, R000002, etc.';
                terceroInfo.className = 'text-info';
            }
        });

        // Ocultar portal al hacer clic fuera
        document.addEventListener('click', function(e) {
            if (!e.target.closest('.product-search-container') && e.target !== searchPortal && !searchPortal.contains(e.target)) {
                searchPortal.classList.remove('visible');
                activeSearchInput = null;
            }
        });

        // Reubicar portal al hacer scroll o resize
        window.addEventListener('scroll', function() {
            if (activeSearchInput && searchPortal.classList.contains('visible')) {
                const rect = activeSearchInput.getBoundingClientRect();
                searchPortal.style.top  = (rect.bottom + 2) + 'px';
                searchPortal.style.left = rect.left + 'px';
                searchPortal.style.width = rect.width + 'px';
            }
        }, true);
        window.addEventListener('resize', function() {
            if (activeSearchInput && searchPortal.classList.contains('visible')) {
                const rect = activeSearchInput.getBoundingClientRect();
                searchPortal.style.top  = (rect.bottom + 2) + 'px';
                searchPortal.style.left = rect.left + 'px';
                searchPortal.style.width = rect.width + 'px';
            }
        });

        // Gestión de filas de la tabla
        document.getElementById('addRowBtn').addEventListener('click', function() {
            const table = document.getElementById('tabla_productos').getElementsByTagName('tbody')[0];
            const newRow = table.rows[0].cloneNode(true);
            
            // Limpiar valores de la nueva fila
            Array.from(newRow.querySelectorAll('input, select')).forEach(element => { 
                if (element.type === 'hidden') {
                    element.value = '';
                } else if (element.classList.contains('search-input')) {
                    element.value = '';
                    // Aplicar el estado actual del cliente
                    if (filteredProducts.length === 0) {
                        element.readOnly = true;
                        element.placeholder = clienteIdInput.value ? 'Cliente sin productos registrados' : 'Seleccione cliente primero...';
                        element.style.backgroundColor = '#f8f9fa';
                        element.style.cursor = 'not-allowed';
                    } else {
                        element.readOnly = false;
                        element.placeholder = 'Buscar producto...';
                        element.style.backgroundColor = '#ffffff';
                        element.style.cursor = 'text';
                    }
                    // Agregar los event handlers a la nueva fila
                    element.onclick = () => handleProductClick(element);
                    element.onfocus = () => handleProductFocus(element);
                    element.onkeyup = () => searchProduct(element);
                } else if (element.classList.contains('lote-select')) {
                    element.innerHTML = '<option value="">Automático (FEFO)</option>';
                    element.disabled = true;
                    element.onchange = () => selectLote(element);
                } else {
                    element.value = ''; 
                }
            });

            // Resetear información de stock
            newRow.cells[2].innerHTML = '<div class="stock-info">Seleccione producto</div>';
            
            table.appendChild(newRow);
            updateRemoveRowBtns();
        });

        function updateRemoveRowBtns() {
            document.querySelectorAll('.btn-remove-row').forEach(btn => {
                btn.onclick = function() {
                    const row = this.closest('tr');
                    const tbody = row.parentNode;
                    
                    if (tbody.rows.length > 1) {
                        row.remove();
                    } else {
                        showAlert('Debe mantener al menos una fila', 'warning');
                    }
                }
            });
        }
        
        // Función para mostrar alertas
        function showAlert(message, type = 'warning') {
            // Remover alertas existentes del mismo tipo
            document.querySelectorAll('.alert').forEach(alert => {
                if (alert.classList.contains(`alert-${type}`)) {
                    alert.remove();
                }
            });
            
            const alert = document.createElement('div');
            alert.className = `alert alert-${type} fade show`;
            alert.innerHTML = `<i class="bi bi-exclamation-triangle me-2"></i>${message}`;
            stockForm.insertBefore(alert, stockForm.firstChild);
            
            setTimeout(() => {
                alert.classList.remove('show');
                setTimeout(() => {
                    if (alert.parentNode) {
                        alert.remove();
                    }
                }, 150);
            }, 4000);
        }

        // Inicializar botones de eliminar fila
        updateRemoveRowBtns();

        // Validación del formulario
        stockForm.addEventListener('submit', function(e) {
            const productosIds = document.querySelectorAll('input[name="producto_id[]"]');
            const cantidades = document.querySelectorAll('input[name="cantidad[]"]');
            
            let hasValidRow = false;
            let hasStockError = false;

            for (let i = 0; i < productosIds.length; i++) {
                const productoId = productosIds[i].value;
                const cantidad = parseFloat(cantidades[i].value) || 0;

                if (productoId && cantidad > 0) {
                    hasValidRow = true;
                    
                    // Verificar stock disponible
                    const row = cantidades[i].closest('tr');
                    const loteSelect = row.querySelector('.lote-select');
                    // CORRECCIÓN: Usar el input oculto para el ID del cliente.
                    const clienteId = document.getElementById('clienteIdInput').value;
                    const lugarId = lugarSelect.value;
                    const key = `${productoId}-${clienteId}-${lugarId}`;
                    
                    if (stockData[key]) {
                        let stockDisponible = parseFloat(stockData[key].stock_disponible) || 0;
                        
                        // Si hay un lote específico seleccionado, usar su cantidad
                        if (loteSelect && loteSelect.value && stockData[key].lotes) {
                            const loteSeleccionado = stockData[key].lotes.find(l => l.id == loteSelect.value);
                            if (loteSeleccionado) {
                                stockDisponible = parseFloat(loteSeleccionado.cantidad) || 0;
                            }
                        }
                        
                        if (cantidad > stockDisponible) {
                            hasStockError = true;
                            cantidades[i].style.borderColor = '#dc3545';
                        }
                    }
                }
            }

            if (!hasValidRow) {
                e.preventDefault();
                showAlert('Debe agregar al menos un producto con cantidad válida', 'warning');
                return false;
            }

            if (hasStockError) {
                e.preventDefault();
                showAlert('Hay productos con cantidades que exceden el stock disponible', 'danger');
                return false;
            }
        });

        // Auto-ocultar alertas existentes
        document.querySelectorAll('.alert').forEach(alert => {
            if (alert.id === 'draftBanner') return;
            setTimeout(() => {
                alert.style.transition = 'all 0.3s ease';
                alert.style.opacity = '0';
                alert.style.transform = 'translateY(-10px)';
                setTimeout(() => {
                    if (alert.parentNode) {
                        alert.remove();
                    }
                }, 300);
            }, 5000);
        });

        // --- FUNCIONALIDAD ALTA RÁPIDA DE PRODUCTO (AJAX) EN SALIDA ---
        const quickProductModal = document.getElementById('quickProductModal');
        const quickProductForm = document.getElementById('quickProductForm');
        const qpClienteSelect = document.getElementById('qp_cliente_id');
        const qpAlert = document.getElementById('quickProductAlert');

        if (quickProductModal) {
            quickProductModal.addEventListener('show.bs.modal', function() {
                qpAlert.classList.add('d-none');
                qpAlert.textContent = '';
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
                        productos.push(newProd);
                        
                        if (clienteIdInput.value == newProd.cliente_id) {
                            filterProductsByClient(newProd.cliente_id, false);
                            const rows = document.querySelectorAll('#tabla_productos tbody tr');
                            let targetRow = null;
                            for (const r of rows) {
                                const prodId = r.querySelector('input[name="producto_id[]"]')?.value;
                                const cant = r.querySelector('input[name="cantidad[]"]')?.value;
                                if (!prodId && (!cant || cant === '0' || cant === '')) {
                                    targetRow = r;
                                    break;
                                }
                            }
                            if (!targetRow) {
                                document.getElementById('addRowBtn')?.click();
                                const allRows = document.querySelectorAll('#tabla_productos tbody tr');
                                targetRow = allRows[allRows.length - 1];
                            }
                            if (targetRow) {
                                const sInput = targetRow.querySelector('.search-input');
                                if (sInput) selectProduct(sInput, newProd);
                            }
                        } else if (!clienteIdInput.value) {
                            const cl = clientes.find(c => c.id == newProd.cliente_id);
                            if (cl) {
                                selectClient(clienteSearchInput, cl);
                                const firstRow = document.querySelector('#tabla_productos tbody tr');
                                if (firstRow) {
                                    const sInput = firstRow.querySelector('.search-input');
                                    if (sInput) selectProduct(sInput, newProd);
                                }
                            }
                        } else {
                            filterProductsByClient(clienteIdInput.value, false);
                            const cl = clientes.find(c => c.id == newProd.cliente_id);
                            const clName = cl ? cl.razon_social : 'otro cliente';
                            showAlert(`Producto <strong>${newProd.descripcion}</strong> creado para <strong>${clName}</strong>.`, 'info');
                        }

                        bootstrap.Modal.getInstance(quickProductModal).hide();
                        quickProductForm.reset();
                        showAlert(`¡Producto <strong>${newProd.descripcion}</strong> creado con éxito!`, 'success');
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
        }

        // --- AUTOGUARDADO DE BORRADOR (LOCALSTORAGE) EN SALIDA ---
        const DRAFT_SALIDA_KEY = 'salida_stock_draft';

        function saveDraft() {
            const rows = [];
            document.querySelectorAll('#tabla_productos tbody tr').forEach(r => {
                rows.push({
                    producto_id: r.querySelector('input[name="producto_id[]"]')?.value || '',
                    producto_text: r.querySelector('.search-input')?.value || '',
                    lote: r.querySelector('input[name="lote[]"]')?.value || '',
                    cantidad: r.querySelector('input[name="cantidad[]"]')?.value || ''
                });
            });

            const draftData = {
                cliente_id: clienteIdInput.value,
                cliente_text: clienteSearchInput.value,
                lugar_id: lugarSelect.value,
                observaciones: document.querySelector('input[name="observaciones"]')?.value || '',
                tercero_id: document.getElementById('terceroSelect')?.value || '',
                observaciones_remito: document.querySelector('textarea[name="observaciones_remito"]')?.value || '',
                rows: rows
            };

            localStorage.setItem(DRAFT_SALIDA_KEY, JSON.stringify(draftData));
        }

        function clearDraft() {
            localStorage.removeItem(DRAFT_SALIDA_KEY);
        }

        function checkAndPromptDraft() {
            const rawDraft = localStorage.getItem(DRAFT_SALIDA_KEY);
            if (!rawDraft) return;

            try {
                const draft = JSON.parse(rawDraft);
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
                    <strong>Borrador no guardado encontrado:</strong> Tienes datos de una salida anterior sin finalizar.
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
            }
            if (draft.lugar_id) lugarSelect.value = draft.lugar_id;
            if (draft.observaciones && document.querySelector('input[name="observaciones"]')) document.querySelector('input[name="observaciones"]').value = draft.observaciones;
            if (draft.tercero_id) document.getElementById('terceroSelect').value = draft.tercero_id;
            if (draft.observaciones_remito && document.querySelector('textarea[name="observaciones_remito"]')) document.querySelector('textarea[name="observaciones_remito"]').value = draft.observaciones_remito;

            if (draft.rows && draft.rows.length > 0) {
                const tbody = document.querySelector('#tabla_productos tbody');
                tbody.innerHTML = '';

                draft.rows.forEach(r => {
                    document.getElementById('addRowBtn').click();
                    const lastRow = tbody.lastElementChild;
                    if (r.producto_id) {
                        const pidInput = lastRow.querySelector('input[name="producto_id[]"]');
                        if (pidInput) pidInput.value = r.producto_id;
                        const sInput = lastRow.querySelector('.search-input');
                        if (sInput) sInput.value = r.producto_text || '';
                    }
                    if (r.lote && lastRow.querySelector('input[name="lote[]"]')) lastRow.querySelector('input[name="lote[]"]').value = r.lote;
                    if (r.cantidad && lastRow.querySelector('input[name="cantidad[]"]')) lastRow.querySelector('input[name="cantidad[]"]').value = r.cantidad;
                });
            }
        }

        if (stockForm) {
            stockForm.addEventListener('input', saveDraft);
            stockForm.addEventListener('change', saveDraft);
            stockForm.addEventListener('submit', function() { clearDraft(); });
        }

        setTimeout(checkAndPromptDraft, 300);
    </script>
</body>
</html>
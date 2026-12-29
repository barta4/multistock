<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/movimientos_helpers.php';
require_once __DIR__ . '/../includes/lotes_helpers.php';
require_permission('stock.ajuste.crear', $pdo);
asegurar_esquema_lotes($pdo);

// Obtener cliente_id desde GET si viene de otra p�gina
$selected_client_id = isset($_GET['cliente_id']) ? intval($_GET['cliente_id']) : (isset($_POST['cliente_id']) ? intval($_POST['cliente_id']) : 0);

$productos = $pdo->query("SELECT id, descripcion, cliente_id FROM productos ORDER BY descripcion")->fetchAll();
$clientes = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();
$lugares = $pdo->query("
    SELECT l.id, CONCAT(d.nombre,' - ',l.codigo) as nombre
    FROM lugares l
    LEFT JOIN depositos d ON l.deposito_id = d.id
    ORDER BY d.nombre, l.codigo
")->fetchAll();

$error = "";
$success = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar'])) {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
    } else {
        generate_csrf_token();
        $cliente_id = intval($_POST['cliente_id']);
    $lugar_origen_id = intval($_POST['lugar_origen_id']);
    $lugar_destino_id = intval($_POST['lugar_destino_id'] ?? 0);
    $tipo_movimiento = $_POST['tipo_movimiento'] ?? '';
    $usuario_id = $_SESSION['user_id'];
    $observaciones = trim($_POST['observaciones']);
    $motivo_ajuste = trim($_POST['motivo_ajuste'] ?? '');

    // Datos de productos (arrays)
    $productos_ids = $_POST['producto_id'] ?? [];
    $cantidades = $_POST['cantidad'] ?? [];
    $tipos_ajuste = $_POST['tipo_ajuste'] ?? [];
    $lotes_nuevos = $_POST['lote_nuevo'] ?? [];
    $fechas_venc_nuevas = $_POST['fecha_vencimiento_nueva'] ?? [];
    $fechas_fab_nuevas = $_POST['fecha_fabricacion_nueva'] ?? [];

    if (empty($productos_ids)) {
        $error = "Debe agregar al menos un producto.";
    } elseif (!in_array($tipo_movimiento, ['ajuste', 'transferencia'])) {
        $error = "Tipo de movimiento inv�lido.";
    } elseif ($tipo_movimiento === 'transferencia' && $lugar_destino_id <= 0) {
        $error = "Para transferencias debe seleccionar un lugar de destino.";
    } elseif ($tipo_movimiento === 'transferencia' && $lugar_origen_id === $lugar_destino_id) {
        $error = "El lugar de origen y destino no pueden ser el mismo.";
    } else {
        $pdo->beginTransaction();
        try {
            $grupo_operacion = date('Ymd_His') . '_' . $usuario_id . '_' . uniqid();
            $movimientos_registrados = 0;
            $lotes_en_operacion = [];

            for ($i = 0; $i < count($productos_ids); $i++) {
                $producto_id = intval($productos_ids[$i]);
                $cantidad = floatval($cantidades[$i] ?? 0);
                $tipo_ajuste = $tipos_ajuste[$i] ?? '';
                $lote_nuevo = lote_normalizar_codigo($lotes_nuevos[$i] ?? '');
                $fecha_venc_raw = $fechas_venc_nuevas[$i] ?? null;
                $fecha_fab_raw = $fechas_fab_nuevas[$i] ?? null;
                [$fecha_venc_nueva, $fecha_fab_nueva] = lote_validar_fechas($fecha_venc_raw, $fecha_fab_raw);

                if ($producto_id > 0 && $cantidad > 0) {
                    // Validar que el producto pertenece al cliente
                    $stmt = $pdo->prepare("SELECT cliente_id FROM productos WHERE id = ?");
                    $stmt->execute([$producto_id]);
                    $cliente_producto = $stmt->fetchColumn();

                    if ($cliente_producto === false) {
                        throw new Exception("El producto en la fila " . ($i + 1) . " no existe.");
                    }

                    if ($cliente_producto != $cliente_id) {
                        throw new Exception("El producto en la fila " . ($i + 1) . " no pertenece al cliente seleccionado.");
                    }

                    if ($tipo_movimiento === 'ajuste') {
                        // PROCESO DE AJUSTE
                        if (!in_array($tipo_ajuste, ['positivo', 'negativo'])) {
                            throw new Exception("Debe especificar el tipo de ajuste para el producto en la fila " . ($i + 1) . ".");
                        }

                        $observaciones_completas = $observaciones;
                        if ($motivo_ajuste) {
                            $observaciones_completas .= ($observaciones ? ' | ' : '') . 'Motivo: ' . $motivo_ajuste;
                        }

                        if ($tipo_ajuste === 'positivo') {
                            // Ajuste positivo: validar consistencia contra maestro `lotes` y pendientes
                            $lote_final = $lote_nuevo !== '' ? $lote_nuevo : 'AJUSTE-' . date('Ymd');
                            lote_validar_en_batch($lotes_en_operacion, $producto_id, $lote_final, $fecha_venc_nueva, $fecha_fab_nueva);
                            $ref_lote_aj = lote_validar_consistencia($pdo, $producto_id, $lote_final, $fecha_venc_nueva, $fecha_fab_nueva);
                            $lote_id_aj = $ref_lote_aj['lote_id'] ?? null;
                            $hoy_aj = date('Y-m-d');

                            $stmt_mov = $pdo->prepare("
                                INSERT INTO movimientos_stock (
                                    producto_id, cliente_id, lugar_id, lote, lote_id, fecha_ingreso, fecha_vencimiento, fecha_fabricacion,
                                    fecha, tipo, cantidad, usuario_id, observaciones, estado, fecha_creacion, grupo_operacion
                                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'ajuste', ?, ?, ?, 'pendiente', NOW(), ?)
                            ");
                            $stmt_mov->execute([
                                $producto_id, 
                                $cliente_id, 
                                $lugar_origen_id, 
                                $lote_final,
                                $lote_id_aj,
                                $hoy_aj,
                                $fecha_venc_nueva,
                                $fecha_fab_nueva,
                                fecha_movimiento_sql($hoy_aj),
                                $cantidad, 
                                $usuario_id, 
                                $observaciones_completas . ' (Ajuste +)', 
                                $grupo_operacion
                            ]);

                        } else { // negativo
                            // Ajuste negativo: restar de stock existente usando FEFO.
                            // Disponible = físico - reservas pendientes (signo real), con lock pesimista.
                            $signo_rsv_aj = movimientos_signo_sql('m');
                            $stmt_lotes = $pdo->prepare("
                                SELECT id, cantidad, lote, fecha_ingreso, fecha_vencimiento,
                                       cantidad - COALESCE((
                                           SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
                                           FROM movimientos_stock m
                                           WHERE m.stock_id = stock.id AND m.estado IN ('pendiente', 'revisado_operario')
                                             AND {$signo_rsv_aj} = -1
                                       ), 0) AS cantidad_disponible
                                FROM stock
                                WHERE producto_id = ? AND cliente_id = ? AND lugar_id = ? AND cantidad > 0
                                ORDER BY
                                    CASE WHEN fecha_vencimiento IS NULL THEN 1 ELSE 0 END,
                                    fecha_vencimiento ASC,
                                    fecha_ingreso ASC
                                FOR UPDATE
                            ");
                            $stmt_lotes->execute([$producto_id, $cliente_id, $lugar_origen_id]);
                            $lotes_disponibles = array_values(array_filter($stmt_lotes->fetchAll(), function ($l) {
                                return floatval($l['cantidad_disponible']) > 0;
                            }));

                            if (empty($lotes_disponibles)) {
                                throw new Exception("No hay stock disponible para ajuste negativo del producto en la fila " . ($i + 1) . ".");
                            }

                            $stock_total = array_sum(array_column($lotes_disponibles, 'cantidad_disponible'));
                            if ($stock_total < $cantidad) {
                                throw new Exception("Stock insuficiente para ajuste negativo del producto en la fila " . ($i + 1) . ". Disponible: {$stock_total}, Solicitado: {$cantidad}");
                            }

                            // Aplicar FEFO para el ajuste negativo
                            $cantidad_restante = $cantidad;
                            foreach ($lotes_disponibles as $lote) {
                                if ($cantidad_restante <= 0)
                                    break;

                                $cantidad_a_retirar = min($cantidad_restante, floatval($lote['cantidad_disponible']));

                                // Registrar movimiento (el stock se actualiza al aprobar)
                                $stmt_mov = $pdo->prepare("INSERT INTO movimientos_stock (stock_id, producto_id, cliente_id, lugar_id, tipo, cantidad, usuario_id, observaciones, estado, fecha_creacion, grupo_operacion) VALUES (?, ?, ?, ?, 'ajuste', ?, ?, ?, 'pendiente', NOW(), ?)");
                                $stmt_mov->execute([$lote['id'], $producto_id, $cliente_id, $lugar_origen_id, $cantidad_a_retirar, $usuario_id, $observaciones_completas . ' (Ajuste -)', $grupo_operacion]);

                                $cantidad_restante -= $cantidad_a_retirar;
                            }
                        }

                    } elseif ($tipo_movimiento === 'transferencia') {
                        // PROCESO DE TRANSFERENCIA

                        // Buscar lotes disponibles en origen usando FEFO.
                        // Disponible = físico - reservas pendientes (signo real) y con lock pesimista.
                        $signo_rsv_mov = movimientos_signo_sql('m');
                        $stmt_lotes = $pdo->prepare("
                            SELECT id, cantidad, lote, lote_id, fecha_ingreso, fecha_vencimiento, fecha_fabricacion,
                                   cantidad - COALESCE((
                                       SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
                                       FROM movimientos_stock m
                                       WHERE m.stock_id = stock.id AND m.estado IN ('pendiente', 'revisado_operario')
                                         AND {$signo_rsv_mov} = -1
                                   ), 0) AS cantidad_disponible
                            FROM stock
                            WHERE producto_id = ? AND cliente_id = ? AND lugar_id = ? AND cantidad > 0
                            ORDER BY
                                CASE WHEN fecha_vencimiento IS NULL THEN 1 ELSE 0 END,
                                fecha_vencimiento ASC,
                                fecha_ingreso ASC
                            FOR UPDATE
                        ");
                        $stmt_lotes->execute([$producto_id, $cliente_id, $lugar_origen_id]);
                        $lotes_disponibles = array_values(array_filter($stmt_lotes->fetchAll(), function ($l) {
                            return floatval($l['cantidad_disponible']) > 0;
                        }));

                        if (empty($lotes_disponibles)) {
                            throw new Exception("No hay stock disponible en origen para transferir el producto en la fila " . ($i + 1) . ".");
                        }

                        $stock_total = array_sum(array_column($lotes_disponibles, 'cantidad_disponible'));
                        if ($stock_total < $cantidad) {
                            throw new Exception("Stock insuficiente en origen para transferir el producto en la fila " . ($i + 1) . ". Disponible: {$stock_total}, Solicitado: {$cantidad}");
                        }

                        // Aplicar FEFO para la transferencia
                        $cantidad_restante = $cantidad;
                        foreach ($lotes_disponibles as $lote_origen) {
                            if ($cantidad_restante <= 0)
                                break;

                            $cantidad_a_transferir = min($cantidad_restante, floatval($lote_origen['cantidad_disponible']));

                            // 1. Registrar movimiento de salida en origen (el stock se descuenta al aprobar)
                            $stmt_mov_salida = $pdo->prepare("INSERT INTO movimientos_stock (stock_id, producto_id, cliente_id, lugar_id, tipo, cantidad, usuario_id, observaciones, estado, fecha_creacion, grupo_operacion) VALUES (?, ?, ?, ?, 'transferencia', ?, ?, ?, 'pendiente', NOW(), ?)");
                            $stmt_mov_salida->execute([$lote_origen['id'], $producto_id, $cliente_id, $lugar_origen_id, $cantidad_a_transferir, $usuario_id, $observaciones . ' (Transferencia - Salida de origen)', $grupo_operacion]);

                            // 2. Registrar movimiento de entrada en destino (hereda vencimiento, fabricación y fecha de ingreso del lote origen)
                            $lote_transferencia = $lote_nuevo !== '' ? $lote_nuevo : lote_normalizar_codigo($lote_origen['lote'] ?? '');
                            $fecha_venc_transferencia = $fecha_venc_nueva !== null ? $fecha_venc_nueva : ($lote_origen['fecha_vencimiento'] ?? null);
                            $fecha_fab_transferencia = $fecha_fab_nueva !== null ? $fecha_fab_nueva : ($lote_origen['fecha_fabricacion'] ?? null);
                            lote_validar_en_batch($lotes_en_operacion, $producto_id, $lote_transferencia, $fecha_venc_transferencia, $fecha_fab_transferencia);
                            $ref_lote_tr = lote_validar_consistencia($pdo, $producto_id, $lote_transferencia, $fecha_venc_transferencia, $fecha_fab_transferencia);
                            $lote_id_tr = $ref_lote_tr['lote_id'] ?? ($lote_origen['lote_id'] ?? null);

                            $stmt_mov_entrada = $pdo->prepare("
                                INSERT INTO movimientos_stock (
                                    producto_id, cliente_id, lugar_id, lote, lote_id, fecha_ingreso, fecha_vencimiento, fecha_fabricacion,
                                    tipo, cantidad, usuario_id, observaciones, estado, fecha_creacion, grupo_operacion
                                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'transferencia', ?, ?, ?, 'pendiente', NOW(), ?)
                            ");
                            $stmt_mov_entrada->execute([
                                $producto_id, 
                                $cliente_id, 
                                $lugar_destino_id, 
                                $lote_transferencia,
                                $lote_id_tr,
                                $lote_origen['fecha_ingreso'] ?? date('Y-m-d'),
                                $fecha_venc_transferencia,
                                $fecha_fab_transferencia,
                                $cantidad_a_transferir, 
                                $usuario_id, 
                                $observaciones . ' (Transferencia - Entrada en destino)', 
                                $grupo_operacion
                            ]);

                            $cantidad_restante -= $cantidad_a_transferir;
                        }
                    }

                    $movimientos_registrados++;
                }
            }

            $pdo->commit();
            $success = "Se registraron {$movimientos_registrados} " . ($tipo_movimiento === 'ajuste' ? 'ajustes' : 'transferencias') . " exitosamente.";

            // Limpiar formulario despu�s del �xito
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
    <title>Movimientos Internos de Stock - MultiStock Manager</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/style.css">
    <style>
        /* Estilos específicos para movimientos */
        .main-card {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(20px);
            border-radius: 24px;
            box-shadow: 0 20px 60px -10px rgba(13, 28, 39, 0.4);
            border: 1px solid rgba(255, 255, 255, 0.2);
            overflow: hidden;
            max-width: 1400px;
            margin: 0 auto;
        }

        /* --- TABS --- */
        .tab-nav {
            display: flex;
            background: linear-gradient(135deg, #6366f1 0%, #8b5cf6 100%);
            padding: 0 2rem;
            gap: 4px;
        }

        .tab-btn {
            padding: 1.1rem 2rem;
            background: transparent;
            color: rgba(255, 255, 255, 0.7);
            border: none;
            border-bottom: 3px solid transparent;
            font-weight: 600;
            font-size: 1rem;
            cursor: pointer;
            transition: all 0.25s ease;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .tab-btn:hover {
            color: white;
        }

        .tab-btn.active {
            color: white;
            border-bottom-color: white;
            background: rgba(255, 255, 255, 0.12);
        }

        .tab-content {
            display: none;
        }

        .tab-content.active {
            display: block;
        }

        /* --- FIN TABS --- */

        .card-header-title {
            background: linear-gradient(135deg, #6366f1 0%, #8b5cf6 100%);
            color: white;
            padding: 2rem;
            text-align: center;
            position: relative;
        }

        .card-header-title h3 {
            font-weight: 700;
            font-size: 1.75rem;
            margin: 0;
        }

        .card-body {
            padding: 2.5rem;
        }

        .ajuste-section,
        .transferencia-section {
            background: linear-gradient(135deg, rgba(99, 102, 241, 0.05) 0%, rgba(139, 92, 246, 0.05) 100%);
            border: 2px solid rgba(99, 102, 241, 0.2);
            border-radius: 16px;
            padding: 1.5rem;
            margin: 2rem 0;
        }

        .ajuste-section h5,
        .transferencia-section h5 {
            color: #6366f1;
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
            overflow: visible !important;
        }

        .table-responsive {
            overflow: visible !important;
        }

        .table {
            margin: 0;
            border-radius: 12px;
            overflow: visible !important;
            position: relative;
            z-index: 1;
        }

        .table thead th {
            background: linear-gradient(135deg, #6366f1 0%, #8b5cf6 100%);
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
            border-color: rgba(0, 0, 0, 0.1);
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
            border-color: #6366f1 !important;
            box-shadow: 0 0 0 0.2rem rgba(99, 102, 241, 0.25) !important;
        }

        .product-search-container {
            position: relative;
            z-index: 1000;
        }

        .search-dropdown {
            position: absolute;
            top: calc(100% + 2px);
            left: 0;
            right: 0;
            background: #ffffff;
            border: 2px solid #007bff;
            border-radius: 4px;
            max-height: 120px;
            overflow-y: auto;
            z-index: 999999;
            display: none;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.3);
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

        .dropdown-item:last-child {
            border-bottom: none !important;
        }

        .dropdown-message {
            padding: 12px 15px !important;
            color: #666 !important;
            text-align: center !important;
            font-style: italic !important;
            background: #f9f9f9 !important;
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

        .tipo-ajuste-cell,
        .lote-cell,
        .fecha-cell {
            transition: all 0.3s ease;
        }

        .fade-in {
            animation: fadeIn 0.5s ease-in;
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(20px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @media (max-width: 768px) {
            .card-body {
                padding: 1.5rem;
            }

            .table-container {
                overflow-x: auto;
            }

            .table thead th,
            .table tbody td {
                padding: 0.25rem;
                font-size: 0.8rem;
            }
        }
    </style>
</head>

<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'reportes'); ?>

    <div class="container">
        <div class="main-card fade-in">
            <div class="card-header-title">
                <h3><i class="bi bi-arrow-repeat me-2"></i>Movimientos Internos de Stock</h3>
                <p class="mb-0 mt-2 opacity-90">Ajustes, transferencias y edición de movimientos</p>
            </div>

            <!-- Navegación de pestañas -->
            <nav class="tab-nav">
                <button class="tab-btn active" onclick="switchTab('nuevo', this)" id="tab-nuevo">
                    <i class="bi bi-plus-circle"></i> Nuevo Movimiento
                </button>
                <button class="tab-btn" onclick="switchTab('editar', this)" id="tab-editar">
                    <i class="bi bi-pencil-square"></i> Editar Movimiento
                </button>
            </nav>

            <div class="card-body">
                <!-- TAB 1: Nuevo Movimiento -->
                <div class="tab-content active" id="tab-content-nuevo">
                    <?php if ($error): ?>
                        <div class="alert alert-danger">
                            <i class="bi bi-exclamation-triangle-fill me-2"></i>
                            <?= htmlspecialchars($error) ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($success): ?>
                        <div class="alert alert-success">
                            <i class="bi bi-check-circle-fill me-2"></i>
                            <?= htmlspecialchars($success) ?>
                        </div>
                    <?php endif; ?>

                    <form method="post" autocomplete="off" id="stockForm">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                        <div class="row g-4 mb-4">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Tipo de Movimiento <span
                                        class="text-danger">*</span></label>
                                <select name="tipo_movimiento" id="tipoMovimientoSelect" class="form-select" required>
                                    <option value="">Seleccione tipo de movimiento...</option>
                                    <option value="ajuste" <?= (isset($_POST['tipo_movimiento']) && $_POST['tipo_movimiento'] == 'ajuste') ? 'selected' : '' ?>>
                                        <i class="bi bi-sliders"></i> Ajuste de Inventario
                                    </option>
                                    <option value="transferencia" <?= (isset($_POST['tipo_movimiento']) && $_POST['tipo_movimiento'] == 'transferencia') ? 'selected' : '' ?>>
                                        <i class="bi bi-arrow-left-right"></i> Transferencia entre Lugares
                                    </option>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Cliente <span class="text-danger">*</span></label>
                                <select name="cliente_id" id="clienteSelect" class="form-select" required>
                                    <option value="">Seleccione un cliente...</option>
                                    <?php foreach ($clientes as $c): ?>
                                        <option value="<?= $c['id'] ?>" <?= ($selected_client_id == $c['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($c['razon_social']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="row g-4 mb-4" id="lugaresContainer">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">
                                    <span id="labelLugarOrigen">Lugar</span> <span class="text-danger">*</span>
                                </label>
                                <select name="lugar_origen_id" id="lugarOrigenSelect" class="form-select" required>
                                    <option value="">Seleccione lugar...</option>
                                    <?php foreach ($lugares as $l): ?>
                                        <option value="<?= $l['id'] ?>" <?= (isset($_POST['lugar_origen_id']) && $_POST['lugar_origen_id'] == $l['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($l['nombre']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-6" id="lugarDestinoContainer" style="display: none;">
                                <label class="form-label fw-semibold">Lugar de Destino <span
                                        class="text-danger">*</span></label>
                                <select name="lugar_destino_id" id="lugarDestinoSelect" class="form-select">
                                    <option value="">Seleccione lugar destino...</option>
                                    <?php foreach ($lugares as $l): ?>
                                        <option value="<?= $l['id'] ?>" <?= (isset($_POST['lugar_destino_id']) && $_POST['lugar_destino_id'] == $l['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($l['nombre']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label class="form-label fw-semibold">Observaciones del Movimiento</label>
                            <input type="text" name="observaciones" class="form-control"
                                placeholder="Observaciones generales del movimiento..."
                                value="<?= isset($_POST['observaciones']) ? htmlspecialchars($_POST['observaciones']) : '' ?>">
                        </div>

                        <!-- Secci�n espec�fica para ajustes -->
                        <div class="ajuste-section" id="ajusteSection" style="display: none;">
                            <h5><i class="bi bi-sliders me-2"></i>Informacion del Ajuste</h5>
                            <div class="mb-3">
                                <label class="form-label fw-semibold">Motivo del Ajuste</label>
                                <textarea name="motivo_ajuste" class="form-control" rows="2"
                                    placeholder="Describa el motivo del ajuste de inventario..."><?= isset($_POST['motivo_ajuste']) ? htmlspecialchars($_POST['motivo_ajuste']) : '' ?></textarea>
                            </div>
                            <div class="alert alert-info">
                                <i class="bi bi-info-circle me-2"></i>
                                <strong>Ajustes Positivos:</strong> Agregan stock al inventario<br>
                                <strong>Ajustes Negativos:</strong> Reducen stock usando FEFO (Primero en vencer,
                                primero en salir)
                            </div>
                        </div>

                        <!-- Secci�n espec�fica para transferencias -->
                        <div class="transferencia-section" id="transferenciaSection" style="display: none;">
                            <div class="alert alert-info">
                                <i class="bi bi-info-circle me-2"></i>
                                Las transferencias mueven stock entre lugares usando FEFO autom�ticamente.
                                El stock se retira del lugar origen y se agrega al lugar destino manteniendo las
                                propiedades del lote.
                            </div>
                        </div>

                        <div class="table-container">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <label class="form-label fw-semibold mb-0">
                                    <span id="labelProductos">Productos</span> <span class="text-danger">*</span>
                                </label>
                                <button type="button" class="btn btn-outline-success" id="addRowBtn">
                                    <i class="bi bi-plus-circle"></i> Agregar producto
                                </button>
                            </div>

                            <div class="table-responsive">
                                <table class="table" id="tabla_productos">
                                    <thead>
                                        <tr id="tableHeader">
                                            <th width="30%">Producto</th>
                                            <th width="15%">Cantidad</th>
                                            <th width="20%" id="stockColumn">Stock disponible</th>
                                            <th width="15%" id="tipoColumn" style="display: none;">Tipo Ajuste</th>
                                            <th width="10%" id="loteColumn" style="display: none;">Lote Nuevo</th>
                                            <th width="10%" id="fechaColumn" style="display: none;">F. Venc. Nueva</th>
                                            <th width="10%">Accion</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td>
                                                <div class="product-search-container">
                                                    <input type="text" class="form-control search-input"
                                                        placeholder="Seleccione cliente primero..." autocomplete="off"
                                                        readonly onkeyup="searchProduct(this)"
                                                        onclick="handleProductClick(this)"
                                                        onfocus="handleProductFocus(this)">
                                                    <input type="hidden" name="producto_id[]" value="">
                                                    <div class="search-dropdown"></div>
                                                </div>
                                            </td>
                                            <td>
                                                <input type="number" step="0.001" name="cantidad[]" class="form-control"
                                                    required placeholder="0.000" onchange="checkStock(this)">
                                            </td>
                                            <td>
                                                <div class="stock-info">Seleccione producto</div>
                                            </td>
                                            <td class="tipo-ajuste-cell" style="display: none;">
                                                <select name="tipo_ajuste[]" class="form-select">
                                                    <option value="">Seleccionar...</option>
                                                    <option value="positivo">Positivo (+)</option>
                                                    <option value="negativo">Negativo (-)</option>
                                                </select>
                                            </td>
                                            <td class="lote-cell" style="display: none;">
                                                <input type="text" name="lote_nuevo[]" class="form-control"
                                                    placeholder="Lote nuevo...">
                                            </td>
                                            <td class="fecha-cell" style="display: none;">
                                                <input type="date" name="fecha_vencimiento_nueva[]"
                                                    class="form-control">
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
                            <a href="../stock/list.php" class="btn btn-secondary">
                                <i class="bi bi-arrow-left-circle"></i> Volver
                            </a>
                            <button type="submit" name="guardar" class="btn btn-primary">
                                <i class="bi bi-arrow-repeat"></i> <span id="btnText">Registrar movimientos</span>
                            </button>
                        </div>
                    </form>
                </div><!-- /tab-content-nuevo -->

                <!-- TAB 2: Editar Movimiento -->
                <div class="tab-content" id="tab-content-editar">
                    <div style="max-width:900px;margin:0 auto;">

                        <!-- Selector de movimiento: carga automática -->
                        <div class="mb-4 p-4"
                            style="background:linear-gradient(135deg,rgba(99,102,241,.05),rgba(139,92,246,.05));border:2px solid rgba(99,102,241,.2);border-radius:16px;">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 style="color:#6366f1;font-weight:600;margin:0;"><i
                                        class="bi bi-list-ul me-2"></i>Movimientos del Cliente</h5>
                                <button type="button" class="btn btn-sm btn-outline-primary"
                                    onclick="cargarMovimientos()">
                                    <i class="bi bi-arrow-clockwise me-1"></i> Actualizar
                                </button>
                            </div>
                            <div id="lista_movimientos_container">
                                <div class="text-center text-muted py-3">
                                    <i class="bi bi-hourglass-split me-1"></i> Cargando movimientos...
                                </div>
                            </div>
                            <div id="buscar_resultado" class="mt-2"></div>
                        </div>

                        <!-- Formulario de edición (oculto hasta buscar) -->
                        <div id="edicion_panel" style="display:none;">

                            <!-- Info del movimiento encontrado -->
                            <div id="mov_info_banner" class="alert alert-info mb-4" style="border-radius:12px;"></div>

                            <!-- Campos editables -->
                            <div class="p-4 mb-4"
                                style="background:white;border:2px solid rgba(99,102,241,.2);border-radius:16px;box-shadow:0 4px 20px rgba(0,0,0,.06);">
                                <h5 style="color:#6366f1;font-weight:600;margin-bottom:1.5rem;"><i
                                        class="bi bi-sliders me-2"></i>Valores a Modificar</h5>
                                <div class="row g-3">
                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold">Producto</label>
                                        <select id="edit_producto_id" class="form-select">
                                            <option value="">Sin cambiar</option>
                                            <?php if (isset($productos) && is_array($productos)): ?>
                                                <?php foreach ($productos as $p): ?>
                                                    <option value="<?= $p['id'] ?>">
                                                        <?= htmlspecialchars($p['descripcion']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </select>
                                        <div class="form-text text-muted" style="font-size: 0.75rem"
                                            id="edit_producto_id_actual"></div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold">Lote</label>
                                        <input type="text" id="edit_lote" class="form-control"
                                            placeholder="Sin cambiar">
                                        <div class="form-text text-muted" style="font-size: 0.75rem"
                                            id="edit_lote_actual"></div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold">F. Ingreso</label>
                                        <input type="date" id="edit_fecha_ingreso" class="form-control">
                                        <div class="form-text text-muted" style="font-size: 0.75rem"
                                            id="edit_fecha_ingreso_actual"></div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold">F. Vencimiento</label>
                                        <input type="date" id="edit_fecha_vencimiento" class="form-control">
                                        <div class="form-text text-muted" style="font-size: 0.75rem"
                                            id="edit_fecha_vencimiento_actual"></div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold">F. Próx. Llegada</label>
                                        <input type="date" id="edit_fecha_proxima_llegada" class="form-control">
                                        <div class="form-text text-muted" style="font-size: 0.75rem"
                                            id="edit_fecha_proxima_llegada_actual"></div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold">Nº Doc. Cliente</label>
                                        <input type="text" id="edit_numero_documento_cliente" class="form-control"
                                            placeholder="Sin cambiar">
                                        <div class="form-text text-muted" style="font-size: 0.75rem"
                                            id="edit_numero_documento_cliente_actual"></div>
                                    </div>

                                    <div class="col-12">
                                        <hr class="text-muted">
                                    </div>

                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold">Cantidad</label>
                                        <input type="number" id="edit_cantidad" class="form-control" step="0.001"
                                            placeholder="Sin cambiar">
                                        <div class="form-text" id="edit_cantidad_actual"></div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold">Cant. Revisada</label>
                                        <input type="number" id="edit_cant_rev" class="form-control" step="0.001"
                                            placeholder="Sin cambiar">
                                        <div class="form-text" id="edit_cant_rev_actual"></div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold">Estado</label>
                                        <select id="edit_estado" class="form-select">
                                            <option value="">Sin cambiar</option>
                                            <option value="pendiente">Pendiente</option>
                                            <option value="revisado_operario">Revisado Operario</option>
                                            <option value="aprobado">Aprobado</option>
                                            <option value="rechazado">Rechazado</option>
                                        </select>
                                        <div class="form-text" id="edit_estado_actual"></div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold text-muted">Tipo <small>(no
                                                editable)</small></label>
                                        <input type="text" id="edit_tipo_display" class="form-control" readonly
                                            style="background:#f8f9fa;cursor:not-allowed;">
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label fw-semibold">Agregar texto a Observaciones</label>
                                        <textarea id="edit_observaciones" class="form-control" rows="2"
                                            placeholder="Texto a agregar al final de las observaciones actuales..."></textarea>
                                    </div>
                                </div>
                            </div>

                            <!-- Seguridad -->
                            <div class="p-4 mb-4"
                                style="background:linear-gradient(135deg,rgba(239,68,68,.04),rgba(220,38,38,.04));border:2px solid rgba(239,68,68,.25);border-radius:16px;">
                                <h5 style="color:#dc2626;font-weight:600;margin-bottom:1.5rem;"><i
                                        class="bi bi-shield-lock me-2"></i>Autorización Requerida</h5>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label fw-semibold">Contraseña Administrador <span
                                                class="text-danger">*</span></label>
                                        <div class="input-group">
                                            <input type="password" id="edit_admin_pass" class="form-control"
                                                placeholder="Contraseña del admin..." onblur="verificarPasswordAdmin()">
                                            <span class="input-group-text" id="pass_status"
                                                style="min-width:42px;justify-content:center;">
                                                <i class="bi bi-question-circle text-muted"></i>
                                            </span>
                                        </div>
                                        <div class="form-text" id="pass_feedback"></div>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label fw-semibold">Nota / Motivo del cambio <span
                                                class="text-danger">*</span></label>
                                        <textarea id="edit_nota" class="form-control" rows="2"
                                            placeholder="Explique por qué se realiza este cambio... (mínimo 10 caracteres)"
                                            oninput="checkFormReady()"></textarea>
                                        <div class="form-text" id="nota_feedback"></div>
                                    </div>
                                </div>
                            </div>

                            <!-- Botones -->
                            <div class="d-flex gap-3 justify-content-end mb-4">
                                <button type="button" class="btn btn-outline-secondary" onclick="limpiarEdicion()">
                                    <i class="bi bi-x-circle me-1"></i> Cancelar
                                </button>
                                <button type="button" id="btn_guardar_edicion" class="btn btn-danger"
                                    onclick="guardarEdicion()" disabled style="min-width:180px;">
                                    <i class="bi bi-floppy me-1"></i> Guardar Cambios
                                </button>
                            </div>

                            <!-- Historial de ediciones -->
                            <div id="historial_panel" style="display:none;">
                                <h6 class="fw-bold mb-3" style="color:#6366f1;">
                                    <i class="bi bi-clock-history me-2"></i>Historial de Ediciones
                                </h6>
                                <div id="historial_tabla"></div>
                            </div>

                        </div><!-- /edicion_panel -->

                    </div>
                </div><!-- /tab-content-editar -->

            </div><!-- /card-body -->
        </div>

        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
        <script>
            // Datos de clientes desde PHP
            let filteredProducts = [];
            let stockData = {};

            // Referencias a elementos
            const clienteSelect = document.getElementById('clienteSelect');
            const lugarOrigenSelect = document.getElementById('lugarOrigenSelect');
            const lugarDestinoSelect = document.getElementById('lugarDestinoSelect');
            const tipoMovimientoSelect = document.getElementById('tipoMovimientoSelect');
            const stockForm = document.getElementById('stockForm');

            // Funci�n para filtrar productos por cliente (v�a AJAX)
            function filterProductsByClient(clienteId) {
                if (!clienteId) {
                    filteredProducts = [];
                    updateAllProductInputs(false, 'Seleccione cliente primero...');
                    return;
                }

                fetch(`../stock/buscar_productos.php?cliente_id=${encodeURIComponent(clienteId)}&limit=1`)
                    .then(res => res.json())
                    .then(rows => {
                        if (!rows || rows.length === 0) {
                            updateAllProductInputs(false, 'Cliente sin productos registrados');
                            showAlert('Este cliente no tiene productos registrados', 'warning');
                        } else {
                            updateAllProductInputs(true, 'Buscar producto...');
                        }
                    })
                    .catch(() => updateAllProductInputs(true, 'Buscar producto...'));

                // Limpiar todas las b�squedas activas
                clearAllProductSelections();

                // Limpiar cache de stock
                stockData = {};
            }

            // Funci�n para actualizar todos los inputs de productos
            function updateAllProductInputs(enabled, placeholder) {
                console.log('Actualizando inputs. Habilitado:', enabled);

                document.querySelectorAll('.search-input').forEach(input => {
                    input.readOnly = !enabled;
                    input.placeholder = placeholder;
                    input.value = '';
                    input.nextElementSibling.value = '';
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

            // Funci�n para limpiar todas las selecciones de productos
            function clearAllProductSelections() {
                document.querySelectorAll('.search-input').forEach(input => {
                    input.value = '';
                    input.nextElementSibling.value = '';
                    hideSearchResults(input);

                    // Limpiar tambi�n el stock info
                    const row = input.closest('tr');
                    updateStockInfo(row, null);

                    // Limpiar el campo de cantidad
                    const cantidadInput = row.querySelector('input[name="cantidad[]"]');
                    if (cantidadInput) {
                        cantidadInput.value = '';
                        cantidadInput.style.borderColor = '#dee2e6';
                    }
                });
            }

            // Funci�n para buscar productos v�a AJAX (stock/buscar_productos.php)
            function buscarProductosServidor(input, termino) {
                const clienteId = clienteSelect.value;
                if (!clienteId || input.readOnly) return;

                if (input._searchAbort) input._searchAbort.abort();
                const controller = new AbortController();
                input._searchAbort = controller;

                fetch(`../stock/buscar_productos.php?cliente_id=${encodeURIComponent(clienteId)}&q=${encodeURIComponent(termino)}`, { signal: controller.signal })
                    .then(res => res.json())
                    .then(rows => showSearchResults(input, rows || []))
                    .catch(err => {
                        if (err.name !== 'AbortError') console.error('Error al buscar productos:', err);
                    });
            }

            // Funci�n para manejar click en campo de producto
            function handleProductClick(input) {
                if (input.readOnly) return;
                buscarProductosServidor(input, '');
            }

            // Funci�n para manejar focus en campo de producto
            function handleProductFocus(input) {
                if (input.readOnly) {
                    input.blur();
                    return;
                }

                if (!input.value || input.value.trim() === '') {
                    buscarProductosServidor(input, '');
                }
            }

            // Funci�n para buscar productos
            function searchProduct(input) {
                if (input.readOnly) return;

                clearTimeout(input._searchTimer);
                input._searchTimer = setTimeout(() => {
                    if (document.activeElement !== input) return;
                    buscarProductosServidor(input, input.value.trim());
                }, 200);
            }

            // Funci�n para mostrar resultados de b�squeda
            function showSearchResults(input, matches = []) {
                const dropdown = input.parentNode.querySelector('.search-dropdown');

                if (!dropdown) {
                    return;
                }

                dropdown.innerHTML = '';

                if (!matches || matches.length === 0) {
                    dropdown.innerHTML = '<div class="dropdown-message">Sin productos</div>';
                } else {
                    const limite = 50;
                    matches.slice(0, limite).forEach(producto => {
                        const item = document.createElement('div');
                        item.className = 'dropdown-item';
                        item.textContent = producto.descripcion;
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

            // Funci�n para ocultar resultados
            function hideSearchResults(input) {
                const dropdown = input.parentNode.querySelector('.search-dropdown');
                if (dropdown) {
                    dropdown.classList.remove('visible');
                }
            }

            // Funci�n para seleccionar un producto
            function selectProduct(input, producto) {
                console.log('Producto seleccionado:', producto.descripcion);
                input.value = producto.descripcion;
                input.nextElementSibling.value = producto.id;
                hideSearchResults(input);

                // Limpiar stock anterior y mostrar "Cargando..."
                const row = input.closest('tr');
                updateStockInfo(row, 'loading');

                // Cargar stock del producto con peque�o delay para simular consulta
                setTimeout(() => {
                    loadStockInfo(row, producto.id);
                }, 300);
            }

            // Funci�n para cargar informaci�n de stock
            function loadStockInfo(row, productoId) {
                const clienteId = clienteSelect.value;
                const lugarId = lugarOrigenSelect.value;

                if (!clienteId || !lugarId) {
                    updateStockInfo(row, null);
                    return;
                }

                const key = `${productoId}-${clienteId}-${lugarId}`;

                if (stockData[key]) {
                    updateStockInfo(row, stockData[key]);
                    return;
                }

                // Consulta AJAX real al stock
                console.log(`Consultando stock real para producto ${productoId}`);

                fetch(`../stock/stock_disponible.php?producto_id=${productoId}&cliente_id=${clienteId}&lugar_id=${lugarId}`, {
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
                            console.log(`Stock real obtenido: ${data.stock_disponible} ${data.unidad}`);
                            stockData[key] = data.stock_disponible;
                            updateStockInfo(row, data.stock_disponible);
                        } else {
                            console.error('Error en respuesta:', data.error);
                            updateStockInfo(row, 0);
                        }
                    })
                    .catch(error => {
                        console.error('Error consultando stock:', error);
                        stockData[key] = 0;
                        updateStockInfo(row, 0);

                        // Mostrar error en la celda de stock
                        const stockInfoCell = row.cells[2];
                        stockInfoCell.innerHTML = '<div class="stock-info stock-insufficient">Error consultando stock</div>';
                    });
            }

            // Funci�n para actualizar informaci�n de stock
            function updateStockInfo(row, stock) {
                const stockInfoCell = row.cells[2];
                const cantidadInput = row.querySelector('input[name="cantidad[]"]');

                if (stock === null) {
                    stockInfoCell.innerHTML = '<div class="stock-info">Seleccione producto</div>';
                    return;
                }

                if (stock === 'loading') {
                    stockInfoCell.innerHTML = '<div class="stock-info">Consultando stock...</div>';
                    return;
                }

                stockInfoCell.innerHTML = `<div class="stock-info"><strong>${stock.toFixed(3)}</strong> disponibles</div>`;

                // Verificar si la cantidad solicitada es v�lida
                if (cantidadInput.value) {
                    checkStock(cantidadInput);
                }
            }

            // Funci�n para verificar stock
            function checkStock(input) {
                const row = input.closest('tr');
                const stockInfoCell = row.cells[2];
                const stockText = stockInfoCell.textContent;
                const match = stockText.match(/(\d+\.?\d*)/);

                if (!match) return;

                const stockDisponible = parseFloat(match[1]);
                const cantidadSolicitada = parseFloat(input.value) || 0;

                // Solo validar para ajustes negativos y transferencias
                const tipoAjuste = row.querySelector('select[name="tipo_ajuste[]"]');
                const esAjusteNegativo = tipoAjuste && tipoAjuste.value === 'negativo';
                const esTransferencia = tipoMovimientoSelect.value === 'transferencia';

                if ((esAjusteNegativo || esTransferencia) && cantidadSolicitada > stockDisponible) {
                    stockInfoCell.innerHTML = `<div class="stock-info stock-insufficient">Stock insuficiente<br><strong>${stockDisponible.toFixed(3)}</strong> disponibles</div>`;
                    input.style.borderColor = '#dc3545';
                } else if (cantidadSolicitada > 0) {
                    stockInfoCell.innerHTML = `<div class="stock-info stock-sufficient"><strong>${stockDisponible.toFixed(3)}</strong> disponibles</div>`;
                    input.style.borderColor = '#198754';
                } else {
                    stockInfoCell.innerHTML = `<div class="stock-info"><strong>${stockDisponible.toFixed(3)}</strong> disponibles</div>`;
                    input.style.borderColor = '#dee2e6';
                }
            }

            // Manejo del tipo de movimiento
            tipoMovimientoSelect.addEventListener('change', function () {
                const tipo = this.value;
                const ajusteSection = document.getElementById('ajusteSection');
                const transferenciaSection = document.getElementById('transferenciaSection');
                const lugarDestinoContainer = document.getElementById('lugarDestinoContainer');
                const labelLugarOrigen = document.getElementById('labelLugarOrigen');
                const tipoColumns = document.querySelectorAll('.tipo-ajuste-cell');
                const loteColumns = document.querySelectorAll('.lote-cell');
                const fechaColumns = document.querySelectorAll('.fecha-cell');
                const tipoColumn = document.getElementById('tipoColumn');
                const loteColumn = document.getElementById('loteColumn');
                const fechaColumn = document.getElementById('fechaColumn');
                const btnText = document.getElementById('btnText');

                if (tipo === 'ajuste') {
                    ajusteSection.style.display = 'block';
                    transferenciaSection.style.display = 'none';
                    lugarDestinoContainer.style.display = 'none';
                    labelLugarOrigen.textContent = 'Lugar del Ajuste';
                    tipoColumn.style.display = 'table-cell';
                    loteColumn.style.display = 'table-cell';
                    fechaColumn.style.display = 'table-cell';
                    tipoColumns.forEach(cell => cell.style.display = 'table-cell');
                    loteColumns.forEach(cell => cell.style.display = 'table-cell');
                    fechaColumns.forEach(cell => cell.style.display = 'table-cell');
                    btnText.textContent = 'Registrar ajustes';
                    lugarDestinoSelect.removeAttribute('required');
                } else if (tipo === 'transferencia') {
                    ajusteSection.style.display = 'none';
                    transferenciaSection.style.display = 'block';
                    lugarDestinoContainer.style.display = 'block';
                    labelLugarOrigen.textContent = 'Lugar de Origen';
                    tipoColumn.style.display = 'none';
                    loteColumn.style.display = 'table-cell';
                    fechaColumn.style.display = 'table-cell';
                    tipoColumns.forEach(cell => cell.style.display = 'none');
                    loteColumns.forEach(cell => cell.style.display = 'table-cell');
                    fechaColumns.forEach(cell => cell.style.display = 'table-cell');
                    btnText.textContent = 'Registrar transferencias';
                    lugarDestinoSelect.setAttribute('required', 'required');
                } else {
                    ajusteSection.style.display = 'none';
                    transferenciaSection.style.display = 'none';
                    lugarDestinoContainer.style.display = 'none';
                    labelLugarOrigen.textContent = 'Lugar';
                    tipoColumn.style.display = 'none';
                    loteColumn.style.display = 'none';
                    fechaColumn.style.display = 'none';
                    tipoColumns.forEach(cell => cell.style.display = 'none');
                    loteColumns.forEach(cell => cell.style.display = 'none');
                    fechaColumns.forEach(cell => cell.style.display = 'none');
                    btnText.textContent = 'Registrar movimientos';
                    lugarDestinoSelect.removeAttribute('required');
                }

                // Limpiar cache de stock al cambiar tipo
                stockData = {};

                // Recargar stock para todos los productos seleccionados
                document.querySelectorAll('input[name="producto_id[]"]').forEach(hiddenInput => {
                    if (hiddenInput.value) {
                        const row = hiddenInput.closest('tr');
                        updateStockInfo(row, 'loading');

                        setTimeout(() => {
                            loadStockInfo(row, hiddenInput.value);
                        }, 200);
                    }
                });
            });

            // Event listeners
            clienteSelect.addEventListener('change', function () {
                const clienteId = this.value;
                console.log('Cliente cambiado:', clienteId);
                filterProductsByClient(clienteId);
            });

            lugarOrigenSelect.addEventListener('change', function () {
                console.log('Lugar origen cambiado, recalculando stock...');

                // Limpiar cache de stock al cambiar lugar
                stockData = {};

                // Recargar stock para todos los productos seleccionados
                document.querySelectorAll('input[name="producto_id[]"]').forEach(hiddenInput => {
                    if (hiddenInput.value) {
                        const row = hiddenInput.closest('tr');
                        updateStockInfo(row, 'loading');

                        setTimeout(() => {
                            loadStockInfo(row, hiddenInput.value);
                        }, 200);
                    }
                });
            });

            // Ocultar resultados al hacer clic fuera
            document.addEventListener('click', function (e) {
                if (!e.target.closest('.product-search-container')) {
                    document.querySelectorAll('.search-dropdown').forEach(dropdown => {
                        dropdown.classList.remove('visible');
                    });
                }
            });

            // Inicializaci�n
            document.addEventListener('DOMContentLoaded', function () {
                console.log('DOM cargado. Cliente preseleccionado:', clienteSelect.value);

                if (clienteSelect.value) {
                    setTimeout(() => {
                        console.log('Ejecutando filtrado diferido...');
                        filterProductsByClient(clienteSelect.value);
                    }, 200);
                }

                // Inicializar tipo de movimiento si hay valor
                if (tipoMovimientoSelect.value) {
                    tipoMovimientoSelect.dispatchEvent(new Event('change'));
                }
            });

            // Gesti�n de filas de la tabla
            document.getElementById('addRowBtn').addEventListener('click', function () {
                const table = document.getElementById('tabla_productos').getElementsByTagName('tbody')[0];
                const newRow = table.rows[0].cloneNode(true);

                // Limpiar valores de la nueva fila
                Array.from(newRow.querySelectorAll('input, select')).forEach(input => {
                    if (input.type === 'hidden') {
                        input.value = '';
                    } else if (input.classList.contains('search-input')) {
                        input.value = '';
                        // Aplicar el estado actual del cliente
                        if (!clienteSelect.value || input.readOnly) {
                            input.readOnly = true;
                            input.placeholder = clienteSelect.value ? 'Cliente sin productos registrados' : 'Seleccione cliente primero...';
                            input.style.backgroundColor = '#f8f9fa';
                            input.style.cursor = 'not-allowed';
                        } else {
                            input.readOnly = false;
                            input.placeholder = 'Buscar producto...';
                            input.style.backgroundColor = '#ffffff';
                            input.style.cursor = 'text';
                        }
                        // Agregar los event handlers a la nueva fila
                        input.onclick = () => handleProductClick(input);
                        input.onfocus = () => handleProductFocus(input);
                        input.onkeyup = () => searchProduct(input);
                    } else {
                        input.value = '';
                        if (input.onchange) {
                            input.onchange = () => checkStock(input);
                        }
                    }
                });

                // Resetear informaci�n de stock
                newRow.cells[2].innerHTML = '<div class="stock-info">Seleccione producto</div>';

                // Ocultar dropdown en la nueva fila
                newRow.querySelector('.search-dropdown').classList.remove('visible');

                // Aplicar visibilidad de columnas seg�n tipo de movimiento
                const tipo = tipoMovimientoSelect.value;
                if (tipo === 'ajuste') {
                    newRow.querySelector('.tipo-ajuste-cell').style.display = 'table-cell';
                    newRow.querySelector('.lote-cell').style.display = 'table-cell';
                    newRow.querySelector('.fecha-cell').style.display = 'table-cell';
                } else if (tipo === 'transferencia') {
                    newRow.querySelector('.tipo-ajuste-cell').style.display = 'none';
                    newRow.querySelector('.lote-cell').style.display = 'table-cell';
                    newRow.querySelector('.fecha-cell').style.display = 'table-cell';
                } else {
                    newRow.querySelector('.tipo-ajuste-cell').style.display = 'none';
                    newRow.querySelector('.lote-cell').style.display = 'none';
                    newRow.querySelector('.fecha-cell').style.display = 'none';
                }

                table.appendChild(newRow);
                updateRemoveRowBtns();
            });

            function updateRemoveRowBtns() {
                document.querySelectorAll('.btn-remove-row').forEach(btn => {
                    btn.onclick = function () {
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

            // Funci�n para mostrar alertas
            function showAlert(message, type = 'warning') {
                const alert = document.createElement('div');
                alert.className = `alert alert-${type} fade show`;
                alert.innerHTML = `<i class="bi bi-exclamation-triangle me-2"></i>${message}`;
                stockForm.insertBefore(alert, stockForm.firstChild);

                setTimeout(() => {
                    alert.classList.remove('show');
                    setTimeout(() => alert.remove(), 150);
                }, 3000);
            }

            // Inicializar botones de eliminar fila
            updateRemoveRowBtns();

            // Auto-ocultar alertas existentes
            document.querySelectorAll('.alert').forEach(alert => {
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
        </script>

        <script>
            /* =============================================
               TAB SYSTEM
            ============================================= */
            function switchTab(name, btn) {
                document.querySelectorAll('.tab-content').forEach(t => t.classList.remove('active'));
                document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
                document.getElementById('tab-content-' + name).classList.add('active');
                btn.classList.add('active');
                if (name === 'editar') cargarMovimientos();
            }

            /* =============================================
               TAB 2 — EDITAR MOVIMIENTO
            ============================================= */
            let movimientoActual = null;
            let adminPasswordOk = false;
            const clienteIdActual = <?= intval($_GET['cliente_id'] ?? 0) ?>;

            // Cargar lista de movimientos del cliente automáticamente
            async function cargarMovimientos() {
                const container = document.getElementById('lista_movimientos_container');
                container.innerHTML = '<div class="text-center text-muted py-3"><i class="bi bi-hourglass-split me-1"></i> Cargando...</div>';
                ocultarEdicion();

                try {
                    const url = `../api/buscar_movimiento.php?cliente_id=${clienteIdActual}`;
                    const res = await fetch(url, { credentials: 'same-origin' });
                    const text = await res.text();

                    let data;
                    try { data = JSON.parse(text); }
                    catch (e) {
                        container.innerHTML = `<div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-2"></i>Error del servidor: <pre style="font-size:.8rem;margin:0;">${escHtml(text.substring(0, 300))}</pre></div>`;
                        return;
                    }

                    if (!data.ok) {
                        container.innerHTML = `<div class="alert alert-danger">${escHtml(data.error)}</div>`;
                        return;
                    }

                    if (!data.movimientos || data.movimientos.length === 0) {
                        container.innerHTML = '<div class="alert alert-info">No hay movimientos registrados para este cliente.</div>';
                        return;
                    }

                    // Badges de estado con colores
                    const estadoBadge = (e) => {
                        const map = {
                            'pendiente': 'warning text-dark',
                            'revisado_operario': 'info text-dark',
                            'aprobado': 'success',
                            'rechazado': 'danger'
                        };
                        return `<span class="badge bg-${map[e] || 'secondary'}">${escHtml(e || '—')}</span>`;
                    };

                    const tipoBadge = (t) => {
                        const map = {
                            'entrada': 'success',
                            'salida': 'warning text-dark',
                            'ajuste': 'info text-dark',
                            'transferencia': 'primary'
                        };
                        return `<span class="badge bg-${map[t] || 'secondary'}">${escHtml(t || '—')}</span>`;
                    };

                    container.innerHTML = `
                    <div class="table-responsive" style="max-height:320px;overflow-y:auto;">
                        <table class="table table-sm table-hover" style="font-size:.86rem;cursor:pointer;">
                            <thead style="position:sticky;top:0;background:linear-gradient(135deg,#6366f1,#8b5cf6);color:white;z-index:1;">
                                <tr>
                                    <th>ID</th><th>Fecha</th><th>Tipo</th><th>Producto</th>
                                    <th>Cantidad</th><th>Cant.Revisada</th><th>Estado</th><th>Lote</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${data.movimientos.map(m => `
                                    <tr onclick="seleccionarMovimiento(${m.id})" 
                                        title="Clic para editar este movimiento"
                                        style="transition:background .15s;">
                                        <td><strong>#${m.id}</strong></td>
                                        <td class="text-nowrap">${(m.fecha || m.fecha_creacion || '').substring(0, 10)}</td>
                                        <td>${tipoBadge(m.tipo)}</td>
                                        <td>${escHtml(m.producto || '—')}</td>
                                        <td>${m.cantidad ?? '—'}</td>
                                        <td>${m.cantidad_revisada ?? '<span class="text-muted">—</span>'}</td>
                                        <td>${estadoBadge(m.estado)}</td>
                                        <td>${escHtml(m.lote || '—')}</td>
                                    </tr>`).join('')}
                            </tbody>
                        </table>
                    </div>
                    <div class="text-muted mt-1" style="font-size:.8rem;">${data.movimientos.length} movimiento(s) · Clic en una fila para editar</div>`;

                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger">Error de red: ${e.message}</div>`;
                }
            }

            // Seleccionar movimiento de la tabla y cargar su formulario de edición
            async function seleccionarMovimiento(id) {
                const resultDiv = document.getElementById('buscar_resultado');
                resultDiv.innerHTML = '<div class="text-muted py-1"><i class="bi bi-hourglass-split me-1"></i> Cargando movimiento #' + id + '...</div>';
                ocultarEdicion();

                try {
                    const url = `../api/buscar_movimiento.php?movimiento_id=${id}` +
                        (clienteIdActual ? `&cliente_id=${clienteIdActual}` : '');
                    const res = await fetch(url, { credentials: 'same-origin' });
                    const text = await res.text();

                    let data;
                    try { data = JSON.parse(text); }
                    catch (e) {
                        resultDiv.innerHTML = `<div class="alert alert-danger">Respuesta inválida del servidor:<br><pre>${escHtml(text.substring(0, 300))}</pre></div>`;
                        return;
                    }

                    if (!data.ok) {
                        resultDiv.innerHTML = `<div class="alert alert-danger">${escHtml(data.error)}</div>`;
                        return;
                    }

                    resultDiv.innerHTML = '<div class="alert alert-success py-2"><i class="bi bi-check-circle me-1"></i>Movimiento seleccionado. Completa los campos a modificar abajo.</div>';
                    mostrarEdicion(data.movimiento, data.historial);

                    // Scroll al formulario
                    setTimeout(() => {
                        document.getElementById('edicion_panel').scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }, 100);

                } catch (e) {
                    resultDiv.innerHTML = `<div class="alert alert-danger">Error de red: ${e.message}</div>`;
                }
            }

            // Mostrar panel de edición con datos actuales
            function mostrarEdicion(mov, historial) {
                try {
                    movimientoActual = mov;
                    adminPasswordOk = false;

                    // Banner informativo
                    const banner = document.getElementById('mov_info_banner');
                    if (banner) {
                        banner.innerHTML = `
                        <div class="d-flex flex-wrap gap-3 align-items-center">
                            <span><i class="bi bi-hash me-1"></i><strong>${mov.id}</strong></span>
                            <span class="badge bg-secondary fs-6">${mov.tipo}</span>
                            <strong>${escHtml(mov.producto || '—')}</strong>
                            <span class="text-muted">${escHtml(mov.deposito || '')} ${mov.lugar ? '· ' + escHtml(mov.lugar) : ''}</span>
                            <span>Lote: <strong>${escHtml(mov.lote || '—')}</strong></span>
                            <span class="ms-auto text-muted">${(mov.fecha || mov.fecha_creacion || '').substring(0, 10)}</span>
                        </div>`;
                    } else { console.error("Missing mov_info_banner"); }

                    // Resetear campos
                    const fCantidad = document.getElementById('edit_cantidad'); if (fCantidad) fCantidad.value = '';
                    const fCantRev = document.getElementById('edit_cant_rev'); if (fCantRev) fCantRev.value = '';
                    const fObs = document.getElementById('edit_observaciones'); if (fObs) fObs.value = '';
                    const fNota = document.getElementById('edit_nota'); if (fNota) fNota.value = '';
                    const fPass = document.getElementById('edit_admin_pass'); if (fPass) fPass.value = '';
                    const fEstado = document.getElementById('edit_estado'); if (fEstado) fEstado.value = '';
                    const fTipo = document.getElementById('edit_tipo_display'); if (fTipo) fTipo.value = mov.tipo;

                    const fProdId = document.getElementById('edit_producto_id'); if (fProdId) fProdId.value = '';
                    const fLote = document.getElementById('edit_lote'); if (fLote) fLote.value = '';
                    const fIngreso = document.getElementById('edit_fecha_ingreso'); if (fIngreso) fIngreso.value = '';
                    const fVenc = document.getElementById('edit_fecha_vencimiento'); if (fVenc) fVenc.value = '';
                    const fLlegada = document.getElementById('edit_fecha_proxima_llegada'); if (fLlegada) fLlegada.value = '';
                    const fDoc = document.getElementById('edit_numero_documento_cliente'); if (fDoc) fDoc.value = '';

                    // Placeholders de valores actuales
                    const cAct = document.getElementById('edit_cantidad_actual'); if (cAct) cAct.textContent = `Actual: ${mov.cantidad ?? '—'}`;
                    const crAct = document.getElementById('edit_cant_rev_actual'); if (crAct) crAct.textContent = `Actual: ${mov.cantidad_revisada ?? '—'}`;
                    const eAct = document.getElementById('edit_estado_actual'); if (eAct) eAct.textContent = `Actual: ${mov.estado ?? '—'}`;

                    const cLoteAct = document.getElementById('edit_lote_actual'); if (cLoteAct) cLoteAct.textContent = `Actual: ${mov.lote_movimiento ?? mov.lote ?? '—'}`;
                    const cIngresoAct = document.getElementById('edit_fecha_ingreso_actual'); if (cIngresoAct) cIngresoAct.textContent = `Actual: ${mov.f_ingreso_movimiento ?? '—'}`;
                    const cVencAct = document.getElementById('edit_fecha_vencimiento_actual'); if (cVencAct) cVencAct.textContent = `Actual: ${mov.f_vencimiento_movimiento ?? mov.fecha_vencimiento ?? '—'}`;
                    const cLlegadaAct = document.getElementById('edit_fecha_proxima_llegada_actual'); if (cLlegadaAct) cLlegadaAct.textContent = `Actual: ${mov.f_llegada_movimiento ?? '—'}`;
                    const cDocAct = document.getElementById('edit_numero_documento_cliente_actual'); if (cDocAct) cDocAct.textContent = `Actual: ${mov.numero_documento_cliente ?? '—'}`;
                    const cProdAct = document.getElementById('edit_producto_id_actual'); if (cProdAct) cProdAct.textContent = `Actual: ${mov.producto ?? '—'} (ID: ${mov.producto_id ?? '—'})`;

                    // Reset password
                    const pStatus = document.getElementById('pass_status'); if (pStatus) pStatus.innerHTML = '<i class="bi bi-question-circle text-muted"></i>';
                    const pFeedback = document.getElementById('pass_feedback'); if (pFeedback) pFeedback.textContent = '';
                    const nFeedback = document.getElementById('nota_feedback'); if (nFeedback) nFeedback.innerHTML = '';
                    const btnSave = document.getElementById('btn_guardar_edicion'); if (btnSave) btnSave.disabled = true;

                    const pEdicion = document.getElementById('edicion_panel'); if (pEdicion) pEdicion.style.display = 'block';
                    renderHistorial(historial);
                } catch (err) {
                    console.error("Error in mostrarEdicion:", err);
                    throw new Error("mostrarEdicion: " + err.message);
                }
            }

            function ocultarEdicion() {
                movimientoActual = null;
                document.getElementById('edicion_panel').style.display = 'none';
                document.getElementById('buscar_resultado').innerHTML = '';
            }

            function limpiarEdicion() {
                ocultarEdicion();
                cargarMovimientos();
            }

            // Verificar contraseña admin vía AJAX
            async function verificarPasswordAdmin() {
                const pass = document.getElementById('edit_admin_pass').value;
                const passStatus = document.getElementById('pass_status');
                const passFeedback = document.getElementById('pass_feedback');

                if (!pass) {
                    passStatus.innerHTML = '<i class="bi bi-question-circle text-muted"></i>';
                    adminPasswordOk = false;
                    checkFormReady();
                    return;
                }

                passStatus.innerHTML = '<div class="spinner-border spinner-border-sm" role="status"></div>';

                const fd = new FormData();
                fd.append('password', pass);

                try {
                    const res = await fetch('../api/verificar_admin.php', { method: 'POST', body: fd, credentials: 'same-origin' });
                    const text = await res.text();
                    let data;
                    try { data = JSON.parse(text); }
                    catch (e) { data = { ok: false, error: 'Respuesta inválida' }; }

                    if (data.ok) {
                        passStatus.innerHTML = '<i class="bi bi-check-circle-fill text-success fs-5"></i>';
                        passFeedback.innerHTML = '<span class="text-success">✓ Contraseña correcta</span>';
                        adminPasswordOk = true;
                    } else {
                        passStatus.innerHTML = '<i class="bi bi-x-circle-fill text-danger fs-5"></i>';
                        passFeedback.innerHTML = `<span class="text-danger">✗ ${escHtml(data.error || 'Incorrecta')}</span>`;
                        adminPasswordOk = false;
                    }
                } catch (e) {
                    passStatus.innerHTML = '<i class="bi bi-exclamation-triangle text-warning fs-5"></i>';
                    passFeedback.innerHTML = `<span class="text-warning">Error: ${e.message}</span>`;
                    adminPasswordOk = false;
                }
                checkFormReady();
            }

            // Verificar si el formulario está listo
            function checkFormReady() {
                const nota = document.getElementById('edit_nota').value.trim();
                const btn = document.getElementById('btn_guardar_edicion');
                const notaFeedback = document.getElementById('nota_feedback');

                const notaOk = nota.length >= 10;
                notaFeedback.innerHTML = nota.length > 0 && !notaOk
                    ? `<span class="text-danger">Mínimo 10 caracteres (${nota.length}/10)</span>`
                    : (notaOk ? '<span class="text-success">✓</span>' : '');

                btn.disabled = !(adminPasswordOk && notaOk);
            }

            // Guardar edición
            async function guardarEdicion() {
                if (!movimientoActual) return;

                const btn = document.getElementById('btn_guardar_edicion');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Guardando...';

                try {
                    const fd = new FormData();
                    fd.append('movimiento_id', movimientoActual.id);
                    fd.append('admin_password', (document.getElementById('edit_admin_pass')?.value || ''));
                    fd.append('nota_edicion', (document.getElementById('edit_nota')?.value || '').trim());
                    fd.append('cantidad', (document.getElementById('edit_cantidad')?.value || ''));
                    fd.append('cantidad_revisada', (document.getElementById('edit_cant_rev')?.value || ''));
                    fd.append('estado', (document.getElementById('edit_estado')?.value || ''));
                    fd.append('observaciones_extra', (document.getElementById('edit_observaciones')?.value || '').trim());

                    fd.append('producto_id', (document.getElementById('edit_producto_id')?.value || ''));
                    fd.append('lote', (document.getElementById('edit_lote')?.value || '').trim());
                    fd.append('fecha_ingreso', (document.getElementById('edit_fecha_ingreso')?.value || ''));
                    fd.append('fecha_vencimiento', (document.getElementById('edit_fecha_vencimiento')?.value || ''));
                    fd.append('fecha_proxima_llegada', (document.getElementById('edit_fecha_proxima_llegada')?.value || ''));
                    fd.append('numero_documento_cliente', (document.getElementById('edit_numero_documento_cliente')?.value || '').trim());
                    fd.append('csrf_token', '<?= generate_csrf_token(); ?>');

                    const res = await fetch('../api/editar_movimiento.php', { method: 'POST', body: fd, credentials: 'same-origin' });
                    const text = await res.text();
                    let data;
                    try { data = JSON.parse(text); }
                    catch (e) {
                        document.getElementById('buscar_resultado').innerHTML =
                            `<div class="alert alert-danger">Error del servidor:<br><pre>${escHtml(text.substring(0, 300))}</pre></div>`;
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-floppy me-1"></i> Guardar Cambios';
                        return;
                    }

                    if (data.ok) {
                        const savedId = movimientoActual.id;
                        document.getElementById('buscar_resultado').innerHTML =
                            `<div class="alert alert-success"><i class="bi bi-check-circle-fill me-2"></i><strong>${escHtml(data.mensaje)}</strong></div>`;
                        ocultarEdicion();
                        await cargarMovimientos();
                        // Re-seleccionar el mismo movimiento para ver el historial actualizado
                        setTimeout(() => seleccionarMovimiento(savedId), 400);
                    } else {
                        document.getElementById('buscar_resultado').innerHTML =
                            `<div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-2"></i>${escHtml(data.error)}</div>`;
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-floppy me-1"></i> Guardar Cambios';
                    }
                } catch (e) {
                    document.getElementById('buscar_resultado').innerHTML =
                        `<div class="alert alert-danger">Error de red: ${e.message}</div>`;
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-floppy me-1"></i> Guardar Cambios';
                }
            }

            // Renderizar historial de ediciones
            function renderHistorial(historial) {
                const panel = document.getElementById('historial_panel');
                const tabla = document.getElementById('historial_tabla');

                if (!panel || !tabla) return;

                if (!historial || historial.length === 0) {
                    panel.style.display = 'none';
                    return;
                }

                panel.style.display = 'block';
                tabla.innerHTML = `
                <div class="table-responsive">
                    <table class="table table-sm table-bordered" style="font-size:.85rem;">
                        <thead style="background:linear-gradient(135deg,#6366f1,#8b5cf6);color:white;">
                            <tr><th>Fecha</th><th>Admin</th><th>Campo</th><th>Antes</th><th>Después</th><th>Motivo</th></tr>
                        </thead>
                        <tbody>
                            ${historial.map(h => `
                                <tr>
                                    <td class="text-nowrap">${h.fecha_edicion}</td>
                                    <td><span class="badge bg-primary">${escHtml(h.admin_nombre || '—')}</span></td>
                                    <td><code>${escHtml(h.campo_editado)}</code></td>
                                    <td class="text-danger">${escHtml(h.valor_anterior ?? '—')}</td>
                                    <td class="text-success fw-bold">${escHtml(h.valor_nuevo ?? '—')}</td>
                                    <td class="text-muted fst-italic">${escHtml(h.nota)}</td>
                                </tr>`).join('')}
                        </tbody>
                    </table>
                </div>`;
            }

            function escHtml(str) {
                if (str === null || str === undefined) return '—';
                return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            }
        </script>
</body>

</html>
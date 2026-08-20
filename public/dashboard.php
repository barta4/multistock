<?php
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/notificaciones.php';
require_login();
// Variables de contexto usando el nuevo sistema de permisos granulares
$canManageStock    = can('stock.entrada.crear', $pdo);
$canApproveStock   = can('stock.revision.supervisor', $pdo);
$canManageBackords = can('stock.backorders.ver', $pdo);
$canViewReports    = can('reportes.ver', $pdo);
$canViewAdmin      = can('admin.configuracion', $pdo);
$canViewUsers      = can('usuarios.ver', $pdo);
$canViewAudit      = can('admin.auditoria.ver', $pdo);
$canViewRoles      = can('roles.ver', $pdo);
$canViewRemitos    = can('remitos.ver', $pdo);
// Compatibilidad con vistas que usan estas variables antiguas
$isAdmin           = can('admin.configuracion', $pdo);
$isSupervisor      = can('stock.revision.supervisor', $pdo);
$isOperator        = can('stock.pendientes.ver', $pdo);

// Datos para el dashboard
$total_stock = $pdo->query("SELECT SUM(cantidad) AS total FROM stock")->fetchColumn();
if ($total_stock === null) $total_stock = 0;

$stock_clientes = $pdo->query("
    SELECT c.razon_social, SUM(s.cantidad) AS total
    FROM stock s
    LEFT JOIN clientes c ON s.cliente_id = c.id
    GROUP BY c.razon_social
    ORDER BY total DESC
    LIMIT 5
")->fetchAll();

$prox_vencer = $pdo->query("
    SELECT COUNT(*) FROM stock
    WHERE cantidad > 0
    AND fecha_vencimiento IS NOT NULL
    AND fecha_vencimiento >= CURDATE()
    AND fecha_vencimiento <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
")->fetchColumn();
if ($prox_vencer === null) $prox_vencer = 0;

$stock_bajo = $pdo->query("
    SELECT p.descripcion, SUM(s.cantidad) as cantidad, p.stock_minimo
    FROM stock s
    LEFT JOIN productos p ON s.producto_id = p.id
    WHERE s.cantidad < p.stock_minimo
    GROUP BY p.id, p.descripcion, p.stock_minimo
    ORDER BY p.descripcion
    LIMIT 5
")->fetchAll();

// Datos para tarjeta de pendientes de supervisor
$stmt_pend_sup_groups = $pdo->query("SELECT COUNT(DISTINCT grupo_operacion) FROM movimientos_stock WHERE estado = 'revisado_operario' AND grupo_operacion IS NOT NULL AND grupo_operacion != ''");
$pend_sup_groups = $stmt_pend_sup_groups->fetchColumn() ?: 0;

$stmt_pend_sup_ind = $pdo->query("SELECT COUNT(*) FROM movimientos_stock WHERE estado = 'revisado_operario' AND (grupo_operacion IS NULL OR grupo_operacion = '')");
$pend_sup_ind = $stmt_pend_sup_ind->fetchColumn() ?: 0;

$pendientes_supervisor = $pend_sup_groups + $pend_sup_ind;

// Datos para tarjeta de pendientes de operario
$stmt_pend_op_groups = $pdo->query("SELECT COUNT(DISTINCT grupo_operacion) FROM movimientos_stock WHERE estado = 'pendiente' AND grupo_operacion IS NOT NULL AND grupo_operacion != ''");
$pend_op_groups = $stmt_pend_op_groups->fetchColumn() ?: 0;

$stmt_pend_op_ind = $pdo->query("SELECT COUNT(*) FROM movimientos_stock WHERE estado = 'pendiente' AND (grupo_operacion IS NULL OR grupo_operacion = '')");
$pend_op_ind = $stmt_pend_op_ind->fetchColumn() ?: 0;

$pendientes_operario = $pend_op_groups + $pend_op_ind;

// Datos para tarjeta de Backorders (NUEVO)
$stmt_backorders = $pdo->query("SELECT COUNT(*) FROM movimientos_stock WHERE estado = 'backorder'");
$total_backorders = $stmt_backorders->fetchColumn() ?: 0;

$movs = $pdo->query("
    SELECT m.fecha, m.tipo, p.descripcion AS producto, c.razon_social AS cliente, COALESCE(m.cantidad_revisada, m.cantidad) AS cantidad
    FROM movimientos_stock m
    LEFT JOIN stock s ON m.stock_id = s.id
    LEFT JOIN productos p ON s.producto_id = p.id
    LEFT JOIN clientes c ON s.cliente_id = c.id
    ORDER BY m.fecha DESC
    LIMIT 5
")->fetchAll();

// Datos para Chart.js
$labels_clientes = [];
$data_clientes = [];
foreach ($stock_clientes as $row) {
    $labels_clientes[] = $row['razon_social'];
    $data_clientes[] = floatval($row['total']);
}

$labels_bajo = [];
$data_bajo = [];
foreach ($stock_bajo as $b) {
    $labels_bajo[] = $b['descripcion'];
    $data_bajo[] = floatval($b['cantidad']);
}

// --- Lógica de Notificaciones para la tarjeta del Dashboard ---
$usuario_id = $_SESSION['user_id'];
$stmt_unread = $pdo->prepare("SELECT COUNT(*) FROM notificaciones WHERE usuario_id = ? AND leido = 0");
$stmt_unread->execute([$usuario_id]);
$notificaciones_no_leidas = $stmt_unread->fetchColumn() ?: 0;
// --- Fin Lógica de Notificaciones ---

// --- Datos de Remitos para el dashboard ---
$total_remitos = 0;
$ultimos_remitos = [];
if ($canViewRemitos) {
    $stmt_total_remitos = $pdo->query("SELECT COUNT(*) FROM remitos");
    $total_remitos = $stmt_total_remitos->fetchColumn() ?: 0;

    $stmt_remitos = $pdo->query("
        SELECT r.id,
               r.numero_remito,
               r.grupo_operacion,
               r.fecha_emision,
               r.estado,
               COALESCE(c_mov.razon_social, c_tercero.razon_social, '—') AS cliente_nombre,
               m_info.tipo AS tipo_movimiento,
               m_info.total_items,
               m_info.total_unidades
        FROM remitos r
        LEFT JOIN terceros t ON r.tercero_id = t.id
        LEFT JOIN clientes c_tercero ON t.cliente_id = c_tercero.id
        LEFT JOIN (
            SELECT grupo_operacion,
                   MAX(cliente_id) AS cliente_id,
                   MAX(tipo) AS tipo,
                   COUNT(*) AS total_items,
                   SUM(COALESCE(cantidad_revisada, cantidad)) AS total_unidades
            FROM movimientos_stock
            WHERE grupo_operacion IS NOT NULL AND grupo_operacion != ''
            GROUP BY grupo_operacion
        ) m_info ON r.grupo_operacion = m_info.grupo_operacion
        LEFT JOIN clientes c_mov ON m_info.cliente_id = c_mov.id
        ORDER BY r.fecha_emision DESC, r.id DESC
        LIMIT 6
    ");
    $ultimos_remitos = $stmt_remitos->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Control de Stock</title>
    <!-- Bootstrap 5 -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <style>
        body {
            background: linear-gradient(135deg, #e3f2fd 0%, #f3e5f5 100%);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }

        .navbar {
            background: linear-gradient(135deg, #1976d2 0%, #7b1fa2 100%) !important;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }

        .navbar-brand {
            font-weight: bold;
            font-size: 1.4rem;
        }

        .card {
            border: none;
            border-radius: 15px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            overflow: hidden;
        }

        .card:hover {
            transform: translateY(-5px);
            box-shadow: 0 8px 25px rgba(0,0,0,0.15);
        }

        .card-header {
            background: transparent;
            border-bottom: none;
            padding: 1.5rem 1.5rem 0.5rem;
        }

        .card-body {
            padding: 1.5rem;
        }

        .display-4 {
            font-weight: 700;
            font-size: 2.5rem;
        }

        .bg-gradient-primary {
            background: linear-gradient(135deg, #1976d2 0%, #42a5f5 100%) !important;
        }

        .bg-gradient-success {
            background: linear-gradient(135deg, #388e3c 0%, #66bb6a 100%) !important;
        }

        .bg-gradient-warning {
            background: linear-gradient(135deg, #f57c00 0%, #ffb74d 100%) !important;
        }

        .bg-gradient-danger {
            background: linear-gradient(135deg, #d32f2f 0%, #f44336 100%) !important;
        }

        .bg-gradient-info {
            background: linear-gradient(135deg, #6366f1 0%, #8b5cf6 100%) !important;
        }

        .bg-gradient-secondary {
            background: linear-gradient(135deg, #6c757d 0%, #90a4ae 100%) !important;
        }

        .notification-bell {
            position: relative;
            color: white !important;
        }
        .notification-count {
            position: absolute;
            top: 0px;
            right: -5px;
            background-color: #d32f2f;
            color: white;
            border-radius: 50%;
            padding: 1px 6px;
            font-size: 0.7rem;
            font-weight: bold;
            border: 2px solid #1976d2;
        }

        .table {
            border-radius: 10px;
            overflow: hidden;
        }

        .table thead th {
            background: linear-gradient(135deg, #1976d2 0%, #42a5f5 100%);
            color: white;
            border: none;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.85rem;
        }

        .table tbody tr:hover {
            background-color: rgba(25, 118, 210, 0.05);
        }

        .dropdown-menu {
            border: none;
            box-shadow: 0 4px 15px rgba(0,0,0,0.15);
            border-radius: 10px;
        }

        .dropdown-item:hover {
            background-color: rgba(25, 118, 210, 0.1);
        }

        .btn {
            border-radius: 25px;
            font-weight: 500;
            transition: all 0.3s ease;
        }

        .btn:hover {
            transform: translateY(-2px);
        }

        .stats-icon {
            font-size: 2.5rem;
            opacity: 0.8;
        }

        .chart-container {
            position: relative;
            height: 300px;
        }

        .page-title {
            color: #1976d2;
            font-weight: 700;
            margin-bottom: 2rem;
        }

        .status-badge {
            font-size: 0.8rem;
            padding: 0.4rem 0.8rem;
            border-radius: 20px;
        }

        /* Animación suave */
        .fade-in {
            animation: fadeIn 0.8s ease-in;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .notification-item {
            display: flex;
            align-items: flex-start;
            padding: 0.75rem 1rem;
            border-bottom: 1px solid #e9ecef;
            text-decoration: none;
            color: #212529;
            transition: background-color 0.2s ease;
        }
        .notification-item:hover { background-color: #f1f3f5; }
        .notification-item.unread { background-color: #e9f5ff; }
        .notification-icon { font-size: 1.2rem; margin-right: 0.75rem; margin-top: 2px; }
        .notification-icon.warning { color: #ffc107; }
        .notification-icon.danger { color: #dc3545; }
        .notification-icon.info { color: #0dcaf0; }
        .notification-icon.success { color: #198754; }
        .notification-body { flex-grow: 1; }
        .notification-message { font-size: 0.9rem; margin-bottom: 0.25rem !important; }
        .notification-time { font-size: 0.75rem; color: #6c757d; }
        .notification-footer { padding: 0.5rem; border-top: 1px solid #e9ecef; background-color: #f8f9fa; }
    </style>
</head>
<body>
    <!-- Navbar -->
    <nav class="navbar navbar-expand-lg navbar-dark mb-4">
        <div class="container">
            <a class="navbar-brand" href="dashboard.php">
                <i class="bi bi-box-seam me-2"></i>MultiStock Pro
            </a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNavbar">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="mainNavbar">
                <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                    <?php if ($isAdmin || $isSupervisor): ?>
                    <!-- Operaciones -->
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="navOperaciones" role="button" data-bs-toggle="dropdown">
                            <i class="bi bi-cpu me-1"></i> Operaciones
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="../stock/entrada.php"><i class="bi bi-box-arrow-in-down me-2"></i> Nueva Entrada</a></li>
                            <li><a class="dropdown-item" href="../stock/salida.php"><i class="bi bi-box-arrow-up me-2"></i> Nueva Salida</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="../stock/pendientes_operario.php"><i class="bi bi-clipboard-check me-2"></i> Pendientes de Revisión</a></li>
                            <li><a class="dropdown-item" href="../stock/pendientes_supervisor.php"><i class="bi bi-shield-check me-2"></i> Pendientes de Aprobación</a></li>
                            <li><a class="dropdown-item" href="../stock/backorders.php"><i class="bi bi-hourglass-bottom me-2"></i>Gestionar Backorders</a></li>
                            <li><a class="dropdown-item" href="../stock/rechazados_ajuste.php"><i class="bi bi-dash-circle me-2"></i>Rechazados</a></li>
                            <?php if ($canViewRemitos): ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="../remitos/list.php"><i class="bi bi-receipt me-2"></i> Gestión de Remitos</a></li>
                            <?php endif; ?>
                        </ul>
                    </li>

                    <!-- Maestros -->
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="navMaestros" role="button" data-bs-toggle="dropdown">
                            <i class="bi bi-archive me-1"></i> Maestros
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="../productos/list.php"><i class="bi bi-bag me-2"></i> Productos</a></li>
                            <li><a class="dropdown-item" href="../clientes/list.php"><i class="bi bi-person-badge me-2"></i> Clientes</a></li>
                            <li><a class="dropdown-item" href="../terceros/list.php"><i class="bi bi-truck me-2"></i> Terceros</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="../marcas/list.php"><i class="bi bi-bookmark me-2"></i> Marcas</a></li>
                            <li><a class="dropdown-item" href="../categorias/list.php"><i class="bi bi-grid me-2"></i> Categorías</a></li>
                        </ul>
                    </li>

                    <!-- Almacén -->
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="navAlmacen" role="button" data-bs-toggle="dropdown">
                            <i class="bi bi-house-door me-1"></i> Almacén
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="../stock/list.php"><i class="bi bi-table me-2"></i> Consulta de Stock</a></li>
                            <li><a class="dropdown-item" href="../depositos/list.php"><i class="bi bi-building me-2"></i> Depósitos</a></li>
                            <li><a class="dropdown-item" href="../lugares/list.php"><i class="bi bi-geo-alt me-2"></i> Lugares</a></li>
                        </ul>
                    </li>

                    <!-- Reportes -->
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="navReportes" role="button" data-bs-toggle="dropdown">
                            <i class="bi bi-bar-chart me-1"></i> Reportes
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="../reportes/reportemov.php"><i class="bi bi-activity me-2"></i> Movimientos</a></li>
                            <li><a class="dropdown-item" href="../reportes/reportestock.php"><i class="bi bi-calendar2-week me-2"></i> Stock a una fecha</a></li>
                            <li><a class="dropdown-item" href="../reportes/mayores.php"><i class="bi bi-journal-text"></i> Reporte Mayores</a></li>
                            <li><a class="dropdown-item" href="../reportes/historial_revisiones.php"><i class="bi bi-person-check me-2"></i> Historial de Revisiones</a></li>
                            <li><a class="dropdown-item" href="../reportes/reportevencimiento.php"><i class="bi bi-alarm me-2"></i> Próximos a vencer</a></li>
                        </ul>
                    </li>

                    <?php if ($isAdmin): ?>
                    <!-- Configuración -->
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="navConfig" role="button" data-bs-toggle="dropdown">
                            <i class="bi bi-gear me-1"></i> Configuración
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="../admin/configuracion.php"><i class="bi bi-sliders me-2"></i> Configuración General</a></li>
                            <li><a class="dropdown-item" href="../usuarios/list.php"><i class="bi bi-person-lines-fill me-2"></i> Usuarios</a></li>
                            <li><a class="dropdown-item" href="../admin/permisos.php"><i class="bi bi-shield-lock me-2"></i> Gestión de Permisos</a></li>
                            <li><a class="dropdown-item" href="../admin/auditoria.php"><i class="bi bi-journal-text me-2"></i> Log de Auditoría</a></li>
                            <li><a class="dropdown-item" href="../roles/list.php"><i class="bi bi-shield-check me-2"></i> Roles</a></li>
                        </ul>
                    </li>
                    <?php endif; ?>
                    <?php endif; ?>
                </ul>
                <ul class="navbar-nav ms-auto d-flex align-items-center">

                    <!-- Notificaciones -->
                    <li class="nav-item me-2">
                        <a class="nav-link notification-bell" href="../notificaciones/historial.php" title="Ver Notificaciones">
                            <i class="bi bi-bell-fill fs-5"></i>
                            <?php if ($notificaciones_no_leidas > 0): ?>
                                <span class="notification-count"><?= $notificaciones_no_leidas ?></span>
                            <?php endif; ?>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="/public/logout.php">
                            <i class="bi bi-box-arrow-right me-1"></i> Salir
                        </a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <div class="container my-4 fade-in">
        <h1 class="page-title text-center mb-5">
            <i class="bi bi-speedometer2 me-3"></i>Dashboard de Control de Stock
        </h1>

        <!-- Métricas principales -->
        <div class="row mb-5">
            <!-- Stock Total -->
            <div class="col-lg-4 col-md-6 mb-4">
                <div class="card bg-gradient-primary text-white h-100 fade-in" style="animation-delay: 0s;">
                    <div class="card-body text-center">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div>
                                <h5 class="card-title mb-1">Stock Total</h5>
                                <small class="opacity-75">Unidades en inventario</small>
                            </div>
                            <i class="bi bi-box-seam stats-icon"></i>
                        </div>
                        <h2 class="display-4 mb-0"><?= number_format($total_stock, 0, ',', '.') ?></h2>
                    </div>
                </div>
            </div>

            <!-- Pendientes de Revisión (NUEVA TARJETA OPERARIO) -->
            <div class="col-lg-4 col-md-6 mb-4">
                <div class="card <?= $pendientes_operario > 0 ? 'bg-gradient-warning' : 'bg-gradient-success' ?> text-white h-100 fade-in" style="animation-delay: 0.1s;">
                    <div class="card-body text-center">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div>
                                <h5 class="card-title mb-1">Pendiente Revisión</h5>
                                <small class="opacity-75">Operaciones por revisar</small>
                            </div>
                            <i class="bi bi-hourglass-split stats-icon"></i>
                        </div>
                        <h2 class="display-4 mb-2"><?= $pendientes_operario ?></h2>
                        <?php if ($pendientes_operario > 0): ?>
                            <a href="../stock/pendientes_operario.php" class="btn btn-light btn-sm"><i class="bi bi-eye me-1"></i> Ir a Revisar</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Pendientes de Aprobación (NUEVA TARJETA) -->
            <?php if ($isAdmin || $isSupervisor): ?>
            <div class="col-lg-4 col-md-6 mb-4">
                <div class="card <?= $pendientes_supervisor > 0 ? 'bg-gradient-info' : 'bg-gradient-success' ?> text-white h-100 fade-in" style="animation-delay: 0.2s;">
                    <div class="card-body text-center">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div>
                                <h5 class="card-title mb-1">Pendiente Aprobación</h5>
                                <small class="opacity-75">Operaciones para revisar</small>
                            </div>
                            <i class="bi bi-shield-check stats-icon"></i>
                        </div>
                        <h2 class="display-4 mb-2"><?= $pendientes_supervisor ?></h2>
                        <?php if ($pendientes_supervisor > 0): ?>
                            <a href="../stock/pendientes_supervisor.php" class="btn btn-light btn-sm"><i class="bi bi-eye me-1"></i> Revisar Ahora</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Próximos a vencer -->
            <?php if ($isAdmin || $isSupervisor): ?>
            <div class="col-lg-4 col-md-6 mb-4">
                <div class="card <?= $prox_vencer > 0 ? 'bg-gradient-danger' : 'bg-gradient-success' ?> text-white h-100 fade-in" style="animation-delay: 0.3s;">
                    <div class="card-body text-center">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div>
                                <h5 class="card-title mb-1">Próximos a Vencer</h5>
                                <small class="opacity-75">En los próximos 30 días</small>
                            </div>
                            <i class="bi bi-alarm stats-icon"></i>
                        </div>
                        <h2 class="display-4 mb-2"><?= $prox_vencer ?></h2>
                        <a href="../reportes/reportevencimiento.php" class="btn btn-light btn-sm">
                            <i class="bi bi-eye me-1"></i> Ver Detalles
                        </a>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Stock Bajo Mínimo -->
            <?php if ($isAdmin || $isSupervisor): ?>
            <div class="col-lg-4 col-md-6 mb-4">
                <div class="card <?= count($stock_bajo) > 0 ? 'bg-gradient-warning' : 'bg-gradient-success' ?> text-white h-100 fade-in" style="animation-delay: 0.4s;">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div>
                                <h5 class="card-title mb-1">Stock Bajo Mínimo</h5>
                                <small class="opacity-75">Productos con stock crítico</small>
                            </div>
                            <i class="bi bi-exclamation-triangle stats-icon"></i>
                        </div>

                        <?php if (count($stock_bajo) > 0): ?>
                            <h2 class="display-4 mb-3"><?= count($stock_bajo) ?></h2>
                            <div class="small">
                                <?php foreach(array_slice($stock_bajo, 0, 3) as $b): ?>
                                    <div class="d-flex justify-content-between py-1">
                                        <span><?= htmlspecialchars(substr($b['descripcion'], 0, 20)) ?>...</span>
                                        <span class="fw-bold"><?= number_format($b['cantidad'] ?? 0, 0) ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="text-center">
                                <h2 class="display-4 mb-2">✓</h2>
                                <p class="mb-0">Stock en niveles óptimos</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Notificaciones (NUEVA TARJETA) -->
            <?php if ($isAdmin || $isSupervisor): ?>
            <div class="col-lg-4 col-md-6 mb-4">
                <div class="card <?= $notificaciones_no_leidas > 0 ? 'bg-gradient-danger' : 'bg-gradient-secondary' ?> text-white h-100 fade-in" style="animation-delay: 0.5s;">
                    <div class="card-body text-center">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div>
                                <h5 class="card-title mb-1">Notificaciones</h5>
                                <small class="opacity-75">Mensajes sin leer</small>
                            </div>
                            <i class="bi bi-bell stats-icon"></i>
                        </div>
                        <h2 class="display-4 mb-2"><?= $notificaciones_no_leidas ?></h2>
                        <?php if ($notificaciones_no_leidas > 0): ?>
                            <a href="../notificaciones/historial.php" class="btn btn-light btn-sm"><i class="bi bi-eye me-1"></i> Ver Notificaciones</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Gráficos -->
        <div class="row mb-5">
            <div class="col-lg-6 mb-4">
                <div class="card h-100">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-people-fill text-primary me-2"></i>
                            Top 5 Clientes por Stock
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="chartClientes"></canvas>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-6 mb-4">
                <div class="card h-100">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-graph-down text-warning me-2"></i>
                            Stock Bajo Mínimo
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="chartBajo"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($canViewRemitos): ?>
        <!-- Últimos Remitos Emitidos -->
        <div class="row mb-5">
            <div class="col-12">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-receipt text-primary me-2"></i>
                            Últimos Remitos de Stock
                        </h5>
                        <a href="../remitos/list.php" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                            <i class="bi bi-list-ul me-1"></i> Ver Todos los Remitos
                        </a>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0 align-middle">
                                <thead>
                                    <tr>
                                        <th><i class="bi bi-receipt me-1"></i> N° Remito</th>
                                        <th><i class="bi bi-calendar3 me-1"></i> Fecha</th>
                                        <th><i class="bi bi-arrow-up-down me-1"></i> Tipo</th>
                                        <th><i class="bi bi-person me-1"></i> Cliente / Destinatario</th>
                                        <th><i class="bi bi-boxes me-1"></i> Items</th>
                                        <th><i class="bi bi-tag me-1"></i> Estado</th>
                                        <th class="text-center"><i class="bi bi-printer me-1"></i> Imprimir</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($ultimos_remitos)): ?>
                                        <tr>
                                            <td colspan="7" class="text-center py-4 text-muted">
                                                <i class="bi bi-receipt fs-2 d-block mb-2 text-secondary"></i>
                                                No hay remitos registrados en el sistema.
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach($ultimos_remitos as $r): 
                                            $badge_color = 'bg-secondary';
                                            if ($r['estado'] === 'emitido') $badge_color = 'bg-success';
                                            elseif ($r['estado'] === 'entregado') $badge_color = 'bg-info text-dark';
                                            elseif ($r['estado'] === 'borrador') $badge_color = 'bg-warning text-dark';
                                            elseif ($r['estado'] === 'anulado') $badge_color = 'bg-danger';
                                            $grupo = $r['grupo_operacion'] ?? '';
                                        ?>
                                            <tr>
                                                <td class="fw-bold">
                                                    <a href="../remitos/list.php?numero=<?= urlencode($r['numero_remito']) ?>" class="text-decoration-none">
                                                        <span class="badge bg-light text-dark border">
                                                            <?= htmlspecialchars($r['numero_remito'] ?: ('#' . $r['id'])) ?>
                                                        </span>
                                                    </a>
                                                </td>
                                                <td>
                                                    <strong><?= date('d/m/Y', strtotime($r['fecha_emision'])) ?></strong>
                                                    <br><small class="text-muted"><?= date('H:i', strtotime($r['fecha_emision'])) ?></small>
                                                </td>
                                                <td>
                                                    <span class="status-badge <?= ($r['tipo_movimiento'] ?? '') === 'entrada' ? 'bg-success' : 'bg-danger' ?> text-white">
                                                        <i class="bi bi-<?= ($r['tipo_movimiento'] ?? '') === 'entrada' ? 'plus' : 'dash' ?>-circle me-1"></i>
                                                        <?= ucfirst($r['tipo_movimiento'] ?? 'Movimiento') ?>
                                                    </span>
                                                </td>
                                                <td class="fw-semibold"><?= htmlspecialchars($r['cliente_nombre']) ?></td>
                                                <td><?= number_format($r['total_items'] ?? 0, 0) ?> ítems <small class="text-muted">(<?= number_format($r['total_unidades'] ?? 0, 0) ?> u.)</small></td>
                                                <td>
                                                    <span class="badge <?= $badge_color ?> rounded-pill px-3 py-2">
                                                        <?= ucfirst($r['estado']) ?>
                                                    </span>
                                                </td>
                                                <td class="text-center">
                                                    <?php if (!empty($grupo)): ?>
                                                        <a href="../remitos/genera_remito.php?grupo_operacion=<?= urlencode($grupo) ?>" 
                                                           target="_blank" 
                                                           class="btn btn-sm btn-primary rounded-pill px-3 shadow-sm"
                                                           title="Imprimir Remito PDF">
                                                            <i class="bi bi-printer me-1"></i> Imprimir PDF
                                                        </a>
                                                    <?php else: ?>
                                                        <a href="../remitos/genera_remito.php?id=<?= $r['id'] ?>" 
                                                           target="_blank" 
                                                           class="btn btn-sm btn-outline-primary rounded-pill px-3"
                                                           title="Imprimir Remito PDF">
                                                            <i class="bi bi-printer me-1"></i> Imprimir PDF
                                                        </a>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Últimos movimientos -->
        <div class="row">
            <div class="col-12">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-activity text-info me-2"></i>
                            Últimos Movimientos de Stock
                        </h5>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th><i class="bi bi-calendar3 me-2"></i>Fecha</th>
                                        <th><i class="bi bi-arrow-up-down me-2"></i>Tipo</th>
                                        <th><i class="bi bi-box me-2"></i>Producto</th>
                                        <th><i class="bi bi-person me-2"></i>Cliente</th>
                                        <th><i class="bi bi-hash me-2"></i>Cantidad</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($movs as $m): ?>
                                        <tr>
                                            <td>
                                                <strong><?= date('d/m/Y', strtotime($m['fecha'])) ?></strong>
                                                <br><small class="text-muted"><?= date('H:i', strtotime($m['fecha'])) ?></small>
                                            </td>
                                            <td>
                                                <span class="status-badge <?= $m['tipo'] == 'entrada' ? 'bg-success' : 'bg-danger' ?> text-white">
                                                    <i class="bi bi-<?= $m['tipo'] == 'entrada' ? 'plus' : 'dash' ?>-circle me-1"></i>
                                                    <?= ucfirst($m['tipo']) ?>
                                                </span>
                                            </td>
                                            <td class="fw-semibold"><?= htmlspecialchars($m['producto']) ?></td>
                                            <td><?= htmlspecialchars($m['cliente']) ?></td>
                                            <td class="fw-bold text-primary"><?= number_format($m['cantidad'] ?? 0, 0, ',', '.') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Scripts -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Configuración de Chart.js
            Chart.defaults.font.family = "'Segoe UI', Tahoma, Geneva, Verdana, sans-serif";
            Chart.defaults.plugins.legend.display = true;
            Chart.defaults.plugins.legend.position = 'bottom';

            // Gráfico de clientes - Doughnut
            const ctxClientes = document.getElementById('chartClientes').getContext('2d');
            new Chart(ctxClientes, {
                type: 'doughnut',
                data: {
                    labels: <?= json_encode($labels_clientes) ?>,
                    datasets: [{
                        data: <?= json_encode($data_clientes) ?>,
                        backgroundColor: [
                            '#1976d2', '#7b1fa2', '#388e3c', '#f57c00', '#d32f2f'
                        ],
                        borderWidth: 3,
                        borderColor: '#ffffff'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: {
                                padding: 20,
                                usePointStyle: true
                            }
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    return context.label + ': ' + context.parsed.toLocaleString() + ' unidades';
                                }
                            }
                        }
                    }
                }
            });

            // Gráfico de stock bajo - Bar
            const ctxBajo = document.getElementById('chartBajo').getContext('2d');
            new Chart(ctxBajo, {
                type: 'bar',
                data: {
                    labels: <?= json_encode($labels_bajo) ?>,
                    datasets: [{
                        label: 'Stock Actual',
                        data: <?= json_encode($data_bajo) ?>,
                        backgroundColor: '#f57c00',
                        borderColor: '#e65100',
                        borderWidth: 1,
                        borderRadius: 5
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: {
                                callback: function(value) {
                                    return value.toLocaleString();
                                }
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            display: false
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    return 'Stock: ' + context.parsed.y.toLocaleString() + ' unidades';
                                }
                            }
                        }
                    }
                }
            });
        });
    </script>
</body>
</html>

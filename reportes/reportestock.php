<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/paginacion.php';
require_permission('reportes.ver', $pdo);
asegurar_permisos_movimientos($pdo);

$productos = $pdo->query("SELECT id, descripcion FROM productos ORDER BY descripcion")->fetchAll();
$clientes  = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();

$where = [];
$params = [];

if (!empty($_GET['fecha_corte'])) {
    $fecha_corte = $_GET['fecha_corte'];
} elseif (!empty($_GET['fecha'])) {
    $fecha_corte = $_GET['fecha'];
} else {
    $fecha_corte = date('Y-m-d');
}

$where[] = "m.fecha <= ?";
$params[] = $fecha_corte . " 23:59:59";
if (!empty($_GET['producto_id'])) {
    $where[] = "s.producto_id = ?";
    $params[] = intval($_GET['producto_id']);
}
if (!empty($_GET['cliente_id'])) {
    $where[] = "s.cliente_id = ?";
    $params[] = intval($_GET['cliente_id']);
}

$signo_reserva = movimientos_signo_sql('m_res');

$sql = "
SELECT
    MAX(s.id) AS id,
    s.producto_id,
    p.descripcion AS producto,
    p.unidad AS producto_unidad,
    s.cliente_id,
    c.razon_social AS cliente,
    l.codigo AS lugar,
    d.nombre AS deposito,
    s.lote,
    s.fecha_vencimiento,
    MAX(s.fecha_ingreso) AS fecha_ingreso,
    SUM(
        CASE
            WHEN m.estado IN ('pendiente', 'revisado_operario', 'rechazado') THEN 0
            WHEN m.tipo='entrada' THEN COALESCE(m.cantidad_revisada, m.cantidad)
            WHEN m.tipo='salida' THEN -COALESCE(m.cantidad_revisada, m.cantidad)
            WHEN m.tipo='ajuste' AND m.observaciones LIKE '%(Ajuste -)%' THEN -COALESCE(m.cantidad_revisada, m.cantidad)
            WHEN m.tipo='ajuste' AND m.observaciones LIKE '%Conteo de inventario%' AND m.cantidad < 0 THEN -ABS(COALESCE(m.cantidad_revisada, m.cantidad))
            WHEN m.tipo='ajuste' THEN COALESCE(m.cantidad_revisada, m.cantidad)
            WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Salida de origen%' OR m.observaciones LIKE '%Traslado Origen%') THEN -COALESCE(m.cantidad_revisada, m.cantidad)
            WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Entrada en destino%' OR m.observaciones LIKE '%Traslado Destino%') THEN COALESCE(m.cantidad_revisada, m.cantidad)
            ELSE 0 END
    ) AS cantidad,
    COALESCE((
        SELECT SUM(COALESCE(m_res.cantidad_revisada, m_res.cantidad))
        FROM movimientos_stock m_res
        WHERE m_res.stock_id = MAX(s.id)
          AND m_res.estado IN ('pendiente', 'revisado_operario')
          AND {$signo_reserva} = -1
    ), 0) AS salidas_pendientes,
    p.volumen,
    p.precio
FROM movimientos_stock m
LEFT JOIN stock s ON m.stock_id = s.id
LEFT JOIN productos p ON s.producto_id = p.id
LEFT JOIN clientes c ON s.cliente_id = c.id
LEFT JOIN lugares l ON s.lugar_id = l.id
LEFT JOIN depositos d ON l.deposito_id = d.id
WHERE " . implode(' AND ', $where) . "
GROUP BY s.producto_id, s.cliente_id, l.codigo, d.nombre, s.lote, s.fecha_vencimiento, p.volumen, p.precio, p.unidad, p.descripcion, c.razon_social
HAVING cantidad > 0
";

$order = "ORDER BY t.cliente, t.producto, t.deposito, t.lugar";
$pag = paginar_query($pdo, "SELECT *", "FROM ({$sql}) t {$order}", $params, 50);
$stocks = $pag['datos'];

// Disponible por fila (para la tabla)
$threshold = defined('LOW_STOCK_THRESHOLD') ? LOW_STOCK_THRESHOLD : 5;
foreach ($stocks as $k => $s) {
    $cantidad = (float)($s['cantidad'] ?? 0);
    $pendientes = (float)($s['salidas_pendientes'] ?? 0);
    $stocks[$k]['stock_disponible'] = max(0, $cantidad - $pendientes);
}

// Métricas y totales sobre TODO el filtro (no solo la página)
$stmtStats = $pdo->prepare("
    SELECT COUNT(*) AS total_items,
           COUNT(DISTINCT t.producto_id) AS productos_unicos,
           COALESCE(SUM(t.cantidad), 0) AS total_cantidad,
           COALESCE(SUM(t.salidas_pendientes), 0) AS total_pendientes,
           COALESCE(SUM(GREATEST(t.cantidad - t.salidas_pendientes, 0)), 0) AS total_disponible,
           COALESCE(SUM(t.volumen * t.cantidad), 0) AS total_volumen,
           COALESCE(SUM(t.precio * t.cantidad), 0) AS total_precio,
           COALESCE(SUM(CASE WHEN GREATEST(t.cantidad - t.salidas_pendientes, 0) < ? THEN 1 ELSE 0 END), 0) AS stock_bajo,
           COALESCE(SUM(CASE WHEN t.fecha_vencimiento IS NOT NULL
                              AND t.fecha_vencimiento >= CURDATE()
                              AND t.fecha_vencimiento <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
                         THEN 1 ELSE 0 END), 0) AS proximos_vencer
    FROM ({$sql}) t
");
$stmtStats->execute(array_merge([$threshold], $params));
$stats = $stmtStats->fetch(PDO::FETCH_ASSOC) ?: [];
$total_items = (int)($stats['total_items'] ?? 0);
$total_productos_unicos = (int)($stats['productos_unicos'] ?? 0);
$total_cantidad = (float)($stats['total_cantidad'] ?? 0);
$total_pendientes = (float)($stats['total_pendientes'] ?? 0);
$total_disponible = (float)($stats['total_disponible'] ?? 0);
$total_volumen = (float)($stats['total_volumen'] ?? 0);
$total_precio = (float)($stats['total_precio'] ?? 0);
$stock_bajo = (int)($stats['stock_bajo'] ?? 0);
$proximos_vencer = (int)($stats['proximos_vencer'] ?? 0);

// Detectar si es acceso directo o include
$es_directo = (basename(__FILE__) == basename($_SERVER['SCRIPT_FILENAME']));
?>
<style>
    .table-card {
        background: white;
        border-radius: 16px;
        box-shadow: 0 8px 25px rgba(0,0,0,0.08);
        border: 1px solid rgba(0,0,0,0.05);
        overflow: hidden;
    }
    
    .table-modern {
        margin-bottom: 0;
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
    }
    
    .table-modern thead,
    .table-modern thead tr {
        background: linear-gradient(135deg, #1e3c72 0%, #2a5298 100%) !important;
        background-color: #1e3c72 !important;
    }
    
    .table-modern thead th {
        background: linear-gradient(135deg, #1e3c72 0%, #2a5298 100%) !important;
        background-color: #1e3c72 !important;
        color: #ffffff !important;
        --bs-table-bg: transparent !important;
        --bs-table-accent-bg: transparent !important;
        box-shadow: none !important;
        border: none !important;
        padding: 14px 10px !important;
        font-weight: 700 !important;
        text-transform: uppercase !important;
        font-size: 0.8rem !important;
        letter-spacing: 0.5px !important;
        text-align: center !important;
        vertical-align: middle !important;
        white-space: nowrap !important;
    }
    
    .table-modern thead th:nth-child(2) {
        text-align: left !important;
    }
    
    .table-modern tbody tr {
        transition: all 0.2s ease;
    }
    
    .table-modern tbody tr:hover {
        background-color: rgba(102, 126, 234, 0.05);
    }
    
    .table-modern td {
        padding: 0.9rem 0.8rem;
        border-bottom: 1px solid #f1f3f4;
        vertical-align: middle;
    }
    
    .quantity-badge {
        background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
        color: white;
        padding: 6px 14px;
        border-radius: 20px;
        font-weight: 600;
        font-size: 0.9rem;
        display: inline-block;
    }
    
    .quantity-badge.low {
        background: linear-gradient(135deg, #ff6b6b 0%, #ee5a24 100%);
    }
    
    .expiry-badge {
        padding: 5px 10px;
        border-radius: 15px;
        font-size: 0.8rem;
        font-weight: 600;
        display: inline-block;
    }
    
    .expiry-soon {
        background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
        color: white;
    }
    
    .expiry-expired {
        background: linear-gradient(135deg, #ff758c 0%, #ff7eb3 100%);
        color: white;
    }
    
    .expiry-normal {
        background: #e9ecef;
        color: #495057;
    }
    
    .table-modern tfoot,
    .table-modern tfoot tr,
    .totals-row {
        background: linear-gradient(135deg, #1e3c72 0%, #2a5298 100%) !important;
        background-color: #1e3c72 !important;
        color: #ffffff !important;
    }
    
    .table-modern tfoot td,
    .table-modern tfoot tr.totals-row td,
    .totals-row td {
        background: linear-gradient(135deg, #1e3c72 0%, #2a5298 100%) !important;
        background-color: #1e3c72 !important;
        color: #ffffff !important;
        --bs-table-bg: transparent !important;
        --bs-table-accent-bg: transparent !important;
        box-shadow: none !important;
        font-weight: 700 !important;
        font-size: 0.9rem !important;
        border: none !important;
        padding: 14px 10px !important;
        vertical-align: middle !important;
        white-space: nowrap !important;
    }
    
    .totals-row td.text-white-50 {
        color: rgba(255, 255, 255, 0.6) !important;
    }
    
    .empty-state {
        text-align: center;
        padding: 3rem;
        color: #6c757d;
    }
    
    .empty-state i {
        font-size: 4rem;
        margin-bottom: 1rem;
        opacity: 0.3;
    }
</style>

<?php if ($es_directo): ?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Control de Stock Actual</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --success-gradient: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            --warning-gradient: linear-gradient(135deg, #fa709a 0%, #fee140 100%);
            --danger-gradient: linear-gradient(135deg, #ff758c 0%, #ff7eb3 100%);
        }
        
        body { 
            background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
            min-height: 100vh;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .header-card {
            background: var(--primary-gradient);
            border-radius: 20px;
            color: white;
            margin-bottom: 2rem;
            box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
        }
        
        .stats-card {
            border-radius: 20px;
            border: none;
            box-shadow: 0 8px 25px rgba(0,0,0,0.1);
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            overflow: hidden;
        }
        
        .stats-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 15px 35px rgba(0,0,0,0.15);
        }
        
        .stats-card.primary { background: var(--primary-gradient); }
        .stats-card.success { background: var(--success-gradient); }
        .stats-card.warning { background: var(--warning-gradient); }
        .stats-card.danger { background: var(--danger-gradient); }
        
        .stats-number {
            font-size: 3rem;
            font-weight: 700;
            line-height: 1;
        }
        
        .stats-label {
            font-size: 1rem;
            opacity: 0.9;
            font-weight: 500;
        }
        
        .stats-icon {
            font-size: 3rem;
            opacity: 0.3;
            position: absolute;
            right: 1rem;
            top: 1rem;
        }
        
        .filter-card {
            background: white;
            border-radius: 20px;
            box-shadow: 0 8px 25px rgba(0,0,0,0.08);
            border: none;
        }
        
        .btn-modern {
            border-radius: 15px;
            padding: 0.7rem 1.5rem;
            font-weight: 600;
            border: none;
            transition: all 0.3s ease;
        }
        
        .btn-primary-modern {
            background: var(--primary-gradient);
            color: white;
        }
        
        .btn-primary-modern:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(102, 126, 234, 0.4);
        }
        
        .search-box {
            border-radius: 15px;
            border: 2px solid #e9ecef;
            padding: 0.8rem 1rem;
            transition: all 0.3s ease;
        }
        
        .search-box:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'reportes'); ?>

<div class="container-fluid px-4 py-3">
    <!-- Header -->
    <div class="header-card p-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h1 class="mb-0 fw-bold">
                    <i class="bi bi-boxes me-2"></i>
                    Control de Stock Actual
                </h1>
                <p class="mb-0 opacity-75">Gestión y seguimiento de inventario con disponibilidad real</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="btn btn-light btn-modern shadow-sm" onclick="toggleStockFullscreen()" id="btnStockFullscreen">
                    <i class="bi bi-arrows-fullscreen me-1"></i> <span id="btnStockFullscreenText">Pantalla Completa</span>
                </button>
                <a href="../clientes/list.php" class="btn btn-success btn-modern">
                    <i class="bi bi-plus-circle me-1"></i> Clientes
                </a>
            </div>
        </div>
    </div>

    <!-- Stats Cards -->
    <div class="row g-4 mb-4">
        <div class="col-md-3">
            <div class="card stats-card primary text-white h-100 position-relative">
                <div class="card-body p-4">
                    <div class="stats-number"><?= $total_productos_unicos ?></div>
                    <div class="stats-label">Total Items en Stock</div>
                    <i class="bi bi-boxes stats-icon"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card stats-card success text-white h-100 position-relative">
                <div class="card-body p-4">
                    <div class="stats-number"><?= number_format($total_cantidad, 0) ?></div>
                    <div class="stats-label">Cantidad Total Física</div>
                    <i class="bi bi-stack stats-icon"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card stats-card warning text-white h-100 position-relative">
                <div class="card-body p-4">
                    <div class="stats-number"><?= $proximos_vencer ?></div>
                    <div class="stats-label">Próximos a Vencer</div>
                    <i class="bi bi-clock stats-icon"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card stats-card danger text-white h-100 position-relative">
                <div class="card-body p-4">
                    <div class="stats-number"><?= $stock_bajo ?></div>
                    <div class="stats-label">Stock Bajo</div>
                    <i class="bi bi-exclamation-triangle stats-icon"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Filtros -->
    <div class="card filter-card mb-4">
        <div class="card-body p-4">
            <form method="get" class="row g-3 align-items-end">
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Fecha de corte</label>
                    <input type="date" name="fecha_corte" class="form-control search-box" value="<?= htmlspecialchars($fecha_corte) ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Producto</label>
                    <select name="producto_id" class="form-select search-box">
                        <option value="">Todos los productos</option>
                        <?php foreach($productos as $p): ?>
                            <option value="<?= $p['id'] ?>"<?= (isset($_GET['producto_id']) && $_GET['producto_id']==$p['id']) ? ' selected' : '' ?>>
                                <?= htmlspecialchars($p['descripcion']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Cliente</label>
                    <select name="cliente_id" class="form-select search-box">
                        <option value="">Todos los clientes</option>
                        <?php foreach($clientes as $c): ?>
                            <option value="<?= $c['id'] ?>"<?= (isset($_GET['cliente_id']) && $_GET['cliente_id']==$c['id']) ? ' selected' : '' ?>>
                                <?= htmlspecialchars($c['razon_social']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary-modern btn-modern flex-grow-1">
                            <i class="bi bi-funnel me-1"></i>Filtrar
                        </button>
                        <button type="submit" formaction="exportar_stock.php" formtarget="_blank" class="btn btn-success btn-modern flex-grow-1" title="Descargar stock filtrado a Excel">
                            <i class="bi bi-file-earmark-excel me-1"></i>Excel
                        </button>
                        <a href="reportestock.php" class="btn btn-outline-secondary btn-modern" title="Limpiar filtros">
                            <i class="bi bi-x-circle"></i>
                        </a>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Búsqueda -->
    <div class="row mb-4">
        <div class="col-md-6">
            <div class="position-relative">
                <i class="bi bi-search position-absolute top-50 start-0 translate-middle-y ms-3 text-muted"></i>
                <input type="text" class="form-control search-box ps-5" placeholder="Buscar productos, clientes, depósitos..." id="searchInput">
            </div>
        </div>
    </div>
<?php endif; ?>

    <!-- Tabla de Stock -->
    <div class="card table-card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-modern align-middle" id="stockTable">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>PRODUCTO</th>
                            <th>CLIENTE</th>
                            <th>DEPÓSITO</th>
                            <th>LUGAR</th>
                            <th>SALDO</th>
                            <th>VOL. UNIT (m³)</th>
                            <th>VOL. TOTAL (m³)</th>
                            <th>PENDIENTES</th>
                            <th>DISPONIBLE</th>
                            <th>INGRESO</th>
                            <th>VENCIMIENTO</th>
                            <th>LOTE</th>
                            <th>ACCIONES</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (count($stocks) > 0): ?>
                        <?php foreach ($stocks as $s): ?>
                            <?php
                                $cantidad = (float)($s['cantidad'] ?? 0);
                                $pendientes = (float)($s['salidas_pendientes'] ?? 0);
                                $disponible = (float)($s['stock_disponible'] ?? max(0, $cantidad - $pendientes));
                                $vol_unit = (float)($s['volumen'] ?? 0);
                                $vol_total = $cantidad * $vol_unit;
                                
                                $clase_disponible = 'bg-success';
                                if ($disponible <= 0 || $disponible < $threshold) {
                                    $clase_disponible = 'bg-danger';
                                } elseif ($pendientes > 0) {
                                    $clase_disponible = 'bg-info text-dark';
                                }
                                
                                $fecha_venc = $s['fecha_vencimiento'] ?? '';
                                $dias_vencer_texto = '';
                                $clase_vencimiento = 'expiry-normal';
                                
                                if (!empty($fecha_venc)) {
                                    $fecha_venc_timestamp = strtotime($fecha_venc);
                                    $dias_restantes = ($fecha_venc_timestamp - time()) / (60 * 60 * 24);
                                    
                                    if ($dias_restantes < 0) {
                                        $dias_vencer_texto = 'Vencido';
                                        $clase_vencimiento = 'expiry-expired';
                                    } elseif ($dias_restantes <= 30) {
                                        $dias_vencer_texto = '(' . max(0, round($dias_restantes)) . ' días)';
                                        $clase_vencimiento = 'expiry-soon';
                                    }
                                }
                            ?>
                            <tr>
                                <td><strong><?= $s['id'] ?></strong></td>
                                <td>
                                    <div class="fw-semibold"><?= htmlspecialchars($s['producto'] ?? '') ?></div>
                                    <?php if (!empty($s['producto_unidad'])): ?>
                                        <div class="mt-1">
                                            <span class="badge bg-light text-dark border" title="Unidad de presentación">
                                                <?= htmlspecialchars($s['producto_unidad']) ?>
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($s['cliente'] ?? '') ?></td>
                                <td><?= htmlspecialchars($s['deposito'] ?? '') ?></td>
                                <td>
                                    <code><?= htmlspecialchars($s['lugar'] ?? '') ?></code>
                                </td>
                                <td>
                                    <span class="quantity-badge <?= $cantidad < $threshold ? 'low' : '' ?>">
                                        <?= number_format($cantidad, 2) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border" title="Volumen unitario">
                                        <?= $vol_unit > 0 ? number_format($vol_unit, 4) : '-' ?>
                                    </span>
                                </td>
                                <td>
                                    <strong class="text-primary" title="Volumen total del lote">
                                        <?= $vol_total > 0 ? (number_format($vol_total, 4) . ' m³') : '-' ?>
                                    </strong>
                                </td>
                                <td>
                                    <?php if ($pendientes > 0): ?>
                                        <span class="badge bg-warning text-dark px-2 py-1" title="Salidas pendientes de aprobación">
                                            -<?= number_format($pendientes, 2) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?= $clase_disponible ?> px-3 py-2 fs-6 rounded-pill" title="Stock disponible (físico - pendientes)">
                                        <?= number_format($disponible, 2) ?>
                                    </span>
                                </td>
                                <td><?= !empty($s['fecha_ingreso']) ? date('d/m/Y', strtotime($s['fecha_ingreso'])) : '-' ?></td>
                                <td>
                                    <?php if (!empty($fecha_venc)): ?>
                                        <span class="expiry-badge <?= $clase_vencimiento ?>">
                                             <?= date('d/m/Y', strtotime($fecha_venc)) ?>
                                            <?php if (!empty($dias_vencer_texto)): ?>
                                                <br><small><?= $dias_vencer_texto ?></small>
                                            <?php endif; ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($s['lote']) && $s['lote'] !== '-'): ?>
                                        <span class="badge bg-secondary px-2 py-1 rounded-pill"><?= htmlspecialchars($s['lote']) ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="../reportes/movimiento.php?stock_id=<?= $s['id'] ?>" 
                                       class="btn btn-outline-primary btn-sm rounded-pill px-3" 
                                       title="Ver movimientos">
                                        <i class="bi bi-arrow-left-right me-1"></i> Movimientos
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="14">
                                <div class="empty-state">
                                    <i class="bi bi-inbox"></i>
                                    <h5>No hay stock registrado</h5>
                                    <p class="text-muted">No se encontraron productos con los filtros aplicados.</p>
                                </div>
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                    <?php if (count($stocks) > 0): ?>
                    <tfoot>
                        <tr class="totals-row">
                            <td colspan="5" class="text-end fw-bold text-uppercase" style="letter-spacing: 0.5px;">TOTAL SALDO:</td>
                            <td class="fw-bold text-white"><?= number_format($total_cantidad, 2) ?></td>
                            <td class="text-center text-white-50">—</td>
                            <td class="fw-bold" title="Volumen Total" style="color: #7dd3fc !important;"><?= number_format($total_volumen, 4) ?> m³</td>
                            <td class="fw-bold text-white"><?= $total_pendientes > 0 ? ('-' . number_format($total_pendientes, 2)) : '-' ?></td>
                            <td class="fw-bold text-white"><?= number_format($total_disponible, 2) ?></td>
                            <td colspan="2" class="text-end fw-bold text-uppercase" style="letter-spacing: 0.5px;">VALOR TOTAL:</td>
                            <td colspan="2" class="fw-bold" style="color: #86efac !important; font-size: 1rem;">$<?= number_format($total_precio, 2) ?></td>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            </div>
            <div class="px-3 pb-3">
                <?php render_paginacion($pag); ?>
            </div>
        </div>
    </div>

<?php if ($es_directo): ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Búsqueda en tiempo real
    const searchInput = document.getElementById('searchInput');
    if (searchInput) {
        searchInput.addEventListener('input', function() {
            const searchTerm = this.value.toLowerCase();
            const tableRows = document.querySelectorAll('#stockTable tbody tr');
            
            tableRows.forEach(row => {
                const text = row.textContent.toLowerCase();
                row.style.display = text.includes(searchTerm) ? '' : 'none';
            });
        });
    }

    // Animación de entrada para las cards
    document.addEventListener('DOMContentLoaded', function() {
        const cards = document.querySelectorAll('.stats-card');
        cards.forEach((card, index) => {
            card.style.opacity = '0';
            card.style.transform = 'translateY(20px)';
            
            setTimeout(() => {
                card.style.transition = 'all 0.6s ease';
                card.style.opacity = '1';
                card.style.transform = 'translateY(0)';
            }, index * 100);
        });
    // Alternar pantalla completa
    function toggleStockFullscreen() {
        const elem = document.documentElement;
        const btnText = document.getElementById('btnStockFullscreenText');
        if (!document.fullscreenElement && !document.webkitFullscreenElement) {
            if (elem.requestFullscreen) {
                elem.requestFullscreen();
            } else if (elem.webkitRequestFullscreen) {
                elem.webkitRequestFullscreen();
            }
            if (btnText) btnText.textContent = 'Salir Pantalla Completa';
        } else {
            if (document.exitFullscreen) {
                document.exitFullscreen();
            } else if (document.webkitExitFullscreen) {
                document.webkitExitFullscreen();
            }
            if (btnText) btnText.textContent = 'Pantalla Completa';
        }
    }

    document.addEventListener('fullscreenchange', function() {
        const btnText = document.getElementById('btnStockFullscreenText');
        if (!document.fullscreenElement) {
            if (btnText) btnText.textContent = 'Pantalla Completa';
        }
    });
</script>
</body>
</html>
<?php endif; ?>
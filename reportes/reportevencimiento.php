<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_permission('reportes.ver', $pdo);

$productos = $pdo->query("SELECT id, descripcion FROM productos ORDER BY descripcion")->fetchAll();
$clientes  = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();

$fecha_corte = $_GET['fecha_corte'] ?? date('Y-m-d');
$dias_anticipacion = isset($_GET['dias_anticipacion']) ? intval($_GET['dias_anticipacion']) : 30;

$where = [];
$params = [];

$where[] = "s.fecha_vencimiento IS NOT NULL";
$where[] = "s.fecha_vencimiento <= ?";
$params[] = date('Y-m-d', strtotime("$fecha_corte +$dias_anticipacion days"));

if (!empty($_GET['producto_id'])) {
    $where[] = "s.producto_id = ?";
    $params[] = intval($_GET['producto_id']);
}
if (!empty($_GET['cliente_id'])) {
    $where[] = "s.cliente_id = ?";
    $params[] = intval($_GET['cliente_id']);
}

$sql = "
SELECT
    s.producto_id,
    p.descripcion AS producto,
    s.cliente_id,
    c.razon_social AS cliente,
    l.codigo AS lugar,
    d.nombre AS deposito,
    s.lote,
    s.fecha_vencimiento,
    p.precio,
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
    ) AS cantidad
FROM movimientos_stock m
LEFT JOIN stock s ON m.stock_id = s.id
LEFT JOIN productos p ON s.producto_id = p.id
LEFT JOIN clientes c ON s.cliente_id = c.id
LEFT JOIN lugares l ON s.lugar_id = l.id
LEFT JOIN depositos d ON l.deposito_id = d.id
WHERE s.cantidad > 0 AND " . implode(' AND ', $where) . "
GROUP BY s.id, p.descripcion, c.razon_social, l.codigo, d.nombre, s.lote, s.fecha_vencimiento
HAVING cantidad > 0
ORDER BY s.fecha_vencimiento ASC, cliente, producto
LIMIT 500
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$stocks = $stmt->fetchAll();

// Calcular métricas
$total_productos = count($stocks);
$vencidos = 0;
$vence_hoy = 0;
$vence_esta_semana = 0;
$vence_este_mes = 0;
$valor_total_riesgo = 0;

foreach ($stocks as $s) {
    $dias_restantes = (strtotime($s['fecha_vencimiento']) - strtotime($fecha_corte)) / 86400;
    $cantidad = (float)($s['cantidad'] ?? 0);
    
    if ($dias_restantes < 0) {
        $vencidos++;
    } elseif ($dias_restantes == 0) {
        $vence_hoy++;
    } elseif ($dias_restantes <= 7) {
        $vence_esta_semana++;
    } elseif ($dias_restantes <= 30) {
        $vence_este_mes++;
    }
    
    $valor_total_riesgo += $cantidad * (float)($s['precio'] ?? 0);
}

require_once __DIR__.'/../includes/xlsx_helper.php';

// Exportar a Excel (XLSX)
if (isset($_GET['exportar']) && $stocks) {
    $xlsx = new SimpleXlsxBuilder('Vencimientos');
    $xlsx->setColWidths([25, 32, 16, 14, 16, 16, 16, 16, 16, 18]);

    // Título
    $xlsx->addRow([
        ['val' => 'MULTISTOCK WMS - CONTROL DE VENCIMIENTOS', 'style' => 1, 'type' => 's']
    ]);
    $xlsx->addRow([]);

    // Cabecera
    $xlsx->addRow([
        ['val' => 'Cliente', 'style' => 5, 'type' => 's'],
        ['val' => 'Producto', 'style' => 5, 'type' => 's'],
        ['val' => 'Depósito', 'style' => 4, 'type' => 's'],
        ['val' => 'Ubicación', 'style' => 4, 'type' => 's'],
        ['val' => 'Lote', 'style' => 4, 'type' => 's'],
        ['val' => 'F. Vencimiento', 'style' => 4, 'type' => 's'],
        ['val' => 'Cantidad', 'style' => 4, 'type' => 's'],
        ['val' => 'Días Restantes', 'style' => 4, 'type' => 's'],
        ['val' => 'Estado', 'style' => 4, 'type' => 's'],
        ['val' => 'Valor en Riesgo ($)', 'style' => 4, 'type' => 's']
    ]);

    $total_cant = 0;
    $total_riesgo = 0;

    foreach ($stocks as $s) {
        $dias_restantes = floor((strtotime($s['fecha_vencimiento']) - strtotime($fecha_corte)) / 86400);
        $cantidad = (float)($s['cantidad'] ?? 0);
        $precio = (float)($s['precio'] ?? 0);
        $valor_riesgo = $cantidad * $precio;

        $total_cant += $cantidad;
        $total_riesgo += $valor_riesgo;

        $estado_txt = 'Vigente';
        if ($dias_restantes < 0) {
            $estado_txt = 'Vencido (' . abs($dias_restantes) . ' d)';
        } elseif ($dias_restantes == 0) {
            $estado_txt = 'Vence HOY';
        } elseif ($dias_restantes <= 7) {
            $estado_txt = 'Crítico (' . $dias_restantes . ' d)';
        } elseif ($dias_restantes <= 30) {
            $estado_txt = 'Alerta (' . $dias_restantes . ' d)';
        }

        $f_venc = !empty($s['fecha_vencimiento']) ? date('d/m/Y', strtotime($s['fecha_vencimiento'])) : '—';

        $xlsx->addRow([
            ['val' => $s['cliente'] ?? '', 'style' => 7, 'type' => 's'],
            ['val' => $s['producto'] ?? '', 'style' => 7, 'type' => 's'],
            ['val' => $s['deposito'] ?? '', 'style' => 6, 'type' => 's'],
            ['val' => $s['lugar'] ?? '', 'style' => 6, 'type' => 's'],
            ['val' => $s['lote'] ?: '—', 'style' => 6, 'type' => 's'],
            ['val' => $f_venc, 'style' => 6, 'type' => 's'],
            ['val' => $cantidad, 'style' => 8, 'type' => 'n'],
            ['val' => $dias_restantes, 'style' => 8, 'type' => 'n'],
            ['val' => $estado_txt, 'style' => 6, 'type' => 's'],
            ['val' => $valor_riesgo, 'style' => 10, 'type' => 'n']
        ]);
    }

    // Totales
    $xlsx->addRow([
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => 'TOTALES:', 'style' => 11, 'type' => 's'],
        ['val' => $total_cant, 'style' => 12, 'type' => 'n'],
        ['val' => '—', 'style' => 15, 'type' => 's'],
        ['val' => '—', 'style' => 15, 'type' => 's'],
        ['val' => $total_riesgo, 'style' => 14, 'type' => 'n']
    ]);

    $xlsx->download('control_vencimientos_' . date('Ymd_His') . '.xlsx');
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Control de Vencimientos</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --danger-gradient: linear-gradient(135deg, #ff416c 0%, #ff4b2b 100%);
            --warning-gradient: linear-gradient(135deg, #ff9a56 0%, #ffad56 100%);
            --success-gradient: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            --info-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        }
        
        body { 
            background: linear-gradient(135deg, #ffecd2 0%, #fcb69f 100%);
            min-height: 100vh;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .header-card {
            background: var(--danger-gradient);
            border-radius: 20px;
            color: white;
            margin-bottom: 2rem;
            box-shadow: 0 10px 30px rgba(255, 65, 108, 0.3);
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
        
        .stats-card.danger { background: var(--danger-gradient); }
        .stats-card.warning { background: var(--warning-gradient); }
        .stats-card.success { background: var(--success-gradient); }
        .stats-card.info { background: var(--info-gradient); }
        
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
        
        .table-card {
            background: white;
            border-radius: 20px;
            box-shadow: 0 8px 25px rgba(0,0,0,0.08);
            border: none;
            overflow: hidden;
        }
        
        .table-modern {
            margin-bottom: 0;
        }
        
        .table-modern thead {
            background: linear-gradient(135deg, #ff416c 0%, #ff4b2b 100%);
            color: white;
        }
        
        .table-modern thead th {
            border: none;
            padding: 1rem;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.85rem;
            letter-spacing: 0.5px;
        }
        
        .table-modern tbody tr {
            transition: all 0.3s ease;
        }
        
        .table-modern tbody tr:hover {
            background-color: #fff5f5;
            transform: scale(1.01);
        }
        
        .table-modern td {
            padding: 1rem;
            border: none;
            vertical-align: middle;
        }
        
        .row-expired {
            background: linear-gradient(135deg, #ff416c20, #ff4b2b20) !important;
            border-left: 4px solid #ff416c;
        }
        
        .row-today {
            background: linear-gradient(135deg, #ff9a5620, #ffad5620) !important;
            border-left: 4px solid #ff9a56;
        }
        
        .row-week {
            background: linear-gradient(135deg, #ff9a5610, #ffad5610) !important;
            border-left: 4px solid #ffad56;
        }
        
        .badge-quantity {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            color: white;
            border-radius: 20px;
            padding: 0.5rem 1rem;
            font-weight: 600;
        }
        
        .badge-days {
            border-radius: 15px;
            padding: 0.4rem 0.8rem;
            font-size: 0.85rem;
            font-weight: 600;
        }
        
        .badge-days.expired {
            background: linear-gradient(135deg, #ff416c 0%, #ff4b2b 100%);
            color: white;
        }
        
        .badge-days.today {
            background: linear-gradient(135deg, #ff9a56 0%, #ffad56 100%);
            color: white;
        }
        
        .badge-days.week {
            background: linear-gradient(135deg, #ffa726 0%, #ffb74d 100%);
            color: white;
        }
        
        .badge-days.month {
            background: linear-gradient(135deg, #42a5f5 0%, #64b5f6 100%);
            color: white;
        }
        
        .btn-modern {
            border-radius: 15px;
            padding: 0.7rem 1.5rem;
            font-weight: 600;
            border: none;
            transition: all 0.3s ease;
        }
        
        .btn-danger-modern {
            background: var(--danger-gradient);
            color: white;
        }
        
        .btn-danger-modern:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(255, 65, 108, 0.4);
        }
        
        .btn-success-modern {
            background: var(--success-gradient);
            color: white;
        }
        
        .btn-success-modern:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(17, 153, 142, 0.4);
        }
        
        .search-box {
            border-radius: 15px;
            border: 2px solid #e9ecef;
            padding: 0.8rem 1rem;
            transition: all 0.3s ease;
        }
        
        .search-box:focus {
            border-color: #ff416c;
            box-shadow: 0 0 0 0.2rem rgba(255, 65, 108, 0.25);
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
        
        .alert-danger-modern {
            background: linear-gradient(135deg, #ff416c10, #ff4b2b10);
            border: 1px solid #ff416c;
            border-radius: 15px;
            color: #721c24;
        }
        
        .urgency-indicator {
            width: 10px;
            height: 60px;
            border-radius: 5px;
            margin-right: 15px;
        }
        
        .urgency-expired { background: linear-gradient(to bottom, #ff416c, #ff4b2b); }
        .urgency-today { background: linear-gradient(to bottom, #ff9a56, #ffad56); }
        .urgency-week { background: linear-gradient(to bottom, #ffa726, #ffb74d); }
        .urgency-month { background: linear-gradient(to bottom, #42a5f5, #64b5f6); }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'reportes'); ?>

<div class="container-fluid px-4 py-3">
    <!-- Header -->
    <div class="header-card p-4">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <h1 class="mb-0 fw-bold">
                    <i class="bi bi-alarm-fill me-2"></i>
                    Control de Vencimientos
                </h1>
                <p class="mb-0 opacity-75">Monitoreo de productos próximos a vencer</p>
            </div>
        
        </div>
    </div>

    <!-- Alert de productos críticos -->
    <?php if ($vencidos > 0 || $vence_hoy > 0): ?>
    <div class="alert alert-danger-modern mb-4">
        <div class="d-flex align-items-center">
            <i class="bi bi-exclamation-triangle-fill me-3 fs-3"></i>
            <div>
                <h5 class="mb-1">¡Atención Requerida!</h5>
                <p class="mb-0">
                    <?php if ($vencidos > 0): ?>
                        <strong><?= $vencidos ?></strong> productos ya vencidos.
                    <?php endif; ?>
                    <?php if ($vence_hoy > 0): ?>
                        <strong><?= $vence_hoy ?></strong> productos vencen hoy.
                    <?php endif; ?>
                </p>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Stats Cards -->
    <div class="row g-4 mb-4">
        <div class="col-md-3">
            <div class="card stats-card danger text-white h-100 position-relative">
                <div class="card-body p-4">
                    <div class="stats-number"><?= $vencidos + $vence_hoy ?></div>
                    <div class="stats-label">Críticos (Vencidos + Hoy)</div>
                    <i class="bi bi-exclamation-triangle-fill stats-icon"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card stats-card warning text-white h-100 position-relative">
                <div class="card-body p-4">
                    <div class="stats-number"><?= $vence_esta_semana ?></div>
                    <div class="stats-label">Esta Semana</div>
                    <i class="bi bi-calendar-week stats-icon"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card stats-card info text-white h-100 position-relative">
                <div class="card-body p-4">
                    <div class="stats-number"><?= $vence_este_mes ?></div>
                    <div class="stats-label">Este Mes</div>
                    <i class="bi bi-calendar-month stats-icon"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card stats-card success text-white h-100 position-relative">
                <div class="card-body p-4">
                    <div class="stats-number">$<?= number_format($valor_total_riesgo, 0) ?></div>
                    <div class="stats-label">Valor en Riesgo</div>
                    <i class="bi bi-currency-dollar stats-icon"></i>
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
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Días anticipación</label>
                    <input type="number" name="dias_anticipacion" class="form-control search-box" value="<?= $dias_anticipacion ?>" min="1" max="365">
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
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Cliente</label>
                    <select name="cliente_id" class="form-select search-box">
                        <option value="">Todos</option>
                        <?php foreach($clientes as $c): ?>
                            <option value="<?= $c['id'] ?>"<?= (isset($_GET['cliente_id']) && $_GET['cliente_id']==$c['id']) ? ' selected' : '' ?>>
                                <?= htmlspecialchars($c['razon_social']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-1">
                    <button type="submit" class="btn btn-danger-modern btn-modern w-100">
                        <i class="bi bi-funnel"></i>
                    </button>
                </div>
                <div class="col-md-1">
                    <button type="submit" name="exportar" value="1" class="btn btn-success-modern btn-modern w-100">
                        <i class="bi bi-download"></i>
                    </button>
                </div>
                <div class="col-md-1">
                    <a href="reportevencimiento.php" class="btn btn-outline-secondary btn-modern w-100">
                        <i class="bi bi-x-circle"></i>
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- Búsqueda -->
    <div class="row mb-4">
        <div class="col-md-6">
            <div class="position-relative">
                <i class="bi bi-search position-absolute top-50 start-0 translate-middle-y ms-3 text-muted"></i>
                <input type="text" class="form-control search-box ps-5" placeholder="Buscar productos, clientes, lotes..." id="searchInput">
            </div>
        </div>
        <div class="col-md-6 text-end">
            <div class="d-inline-flex gap-3">
                <div class="d-flex align-items-center">
                    <div class="urgency-indicator urgency-expired me-2"></div>
                    <small>Vencido</small>
                </div>
                <div class="d-flex align-items-center">
                    <div class="urgency-indicator urgency-today me-2"></div>
                    <small>Hoy</small>
                </div>
                <div class="d-flex align-items-center">
                    <div class="urgency-indicator urgency-week me-2"></div>
                    <small>Esta semana</small>
                </div>
                <div class="d-flex align-items-center">
                    <div class="urgency-indicator urgency-month me-2"></div>
                    <small>Este mes</small>
                </div>
            </div>
        </div>
    </div>

    <!-- Tabla de Vencimientos -->
    <div class="card table-card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-modern" id="expiryTable">
                    <thead>
                        <tr>
                            <th>URGENCIA</th>
                            <th>CLIENTE</th>
                            <th>PRODUCTO</th>
                            <th>DEPÓSITO</th>
                            <th>LUGAR</th>
                            <th>LOTE</th>
                            <th>VENCIMIENTO</th>
                            <th>CANTIDAD</th>
                            <th>DÍAS RESTANTES</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (count($stocks) > 0): ?>
                        <?php foreach ($stocks as $s): ?>
                            <?php
                                $dias_restantes = (strtotime($s['fecha_vencimiento']) - strtotime($fecha_corte)) / 86400;
                                $dias_floor = floor($dias_restantes);
                                $cantidad = (float)($s['cantidad'] ?? 0);
                                
                                $clase_fila = '';
                                $clase_urgencia = '';
                                $texto_urgencia = '';
                                
                                if ($dias_restantes < 0) {
                                    $clase_fila = 'row-expired';
                                    $clase_urgencia = 'urgency-expired';
                                    $texto_urgencia = 'VENCIDO';
                                } elseif ($dias_restantes == 0) {
                                    $clase_fila = 'row-today';
                                    $clase_urgencia = 'urgency-today';
                                    $texto_urgencia = 'HOY';
                                } elseif ($dias_restantes <= 7) {
                                    $clase_fila = 'row-week';
                                    $clase_urgencia = 'urgency-week';
                                    $texto_urgencia = 'SEMANA';
                                } else {
                                    $clase_urgencia = 'urgency-month';
                                    $texto_urgencia = 'MES';
                                }
                                
                                $badge_class = '';
                                if ($dias_restantes < 0) $badge_class = 'expired';
                                elseif ($dias_restantes == 0) $badge_class = 'today';
                                elseif ($dias_restantes <= 7) $badge_class = 'week';
                                else $badge_class = 'month';
                            ?>
                            <tr class="<?= $clase_fila ?>">
                                <td>
                                    <div class="d-flex align-items-center">
                                        <div class="urgency-indicator <?= $clase_urgencia ?>"></div>
                                        <small class="fw-bold"><?= $texto_urgencia ?></small>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars($s['cliente'] ?? '') ?></td>
                                <td>
                                    <div class="fw-semibold"><?= htmlspecialchars($s['producto'] ?? '') ?></div>
                                </td>
                                <td><?= htmlspecialchars($s['deposito'] ?? '') ?></td>
                                <td>
                                    <span class="badge bg-primary"><?= htmlspecialchars($s['lugar'] ?? '') ?></span>
                                </td>
                                <td>
                                    <span class="badge bg-secondary"><?= htmlspecialchars($s['lote'] ?? '-') ?></span>
                                </td>
                                <td><?= date('d/m/Y', strtotime($s['fecha_vencimiento'])) ?></td>
                                <td>
                                    <span class="badge-quantity">
                                        <?= number_format($cantidad, 0) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="badge-days <?= $badge_class ?>">
                                        <?= $dias_floor ?> días
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="9">
                                <div class="empty-state">
                                    <i class="bi bi-check-circle"></i>
                                    <h5>¡Excelente!</h5>
                                    <p class="text-muted">No hay productos próximos a vencer en el período seleccionado.</p>
                                </div>
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Búsqueda en tiempo real
    document.getElementById('searchInput').addEventListener('input', function() {
        const searchTerm = this.value.toLowerCase();
        const tableRows = document.querySelectorAll('#expiryTable tbody tr');
        
        tableRows.forEach(row => {
            const text = row.textContent.toLowerCase();
            row.style.display = text.includes(searchTerm) ? '' : 'none';
        });
    });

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
        
        // Parpadeo suave para productos críticos
        const criticalRows = document.querySelectorAll('.row-expired, .row-today');
        setInterval(() => {
            criticalRows.forEach(row => {
                row.style.opacity = row.style.opacity === '0.7' ? '1' : '0.7';
            });
        }, 2000);
    });
    
    // Ordenamiento de tabla por urgencia
    function sortByUrgency() {
        const tbody = document.querySelector('#expiryTable tbody');
        const rows = Array.from(tbody.querySelectorAll('tr'));
        
        rows.sort((a, b) => {
            const urgencyOrder = { 'VENCIDO': 0, 'HOY': 1, 'SEMANA': 2, 'MES': 3 };
            const aUrgency = a.querySelector('small').textContent;
            const bUrgency = b.querySelector('small').textContent;
            return urgencyOrder[aUrgency] - urgencyOrder[bUrgency];
        });
        
        rows.forEach(row => tbody.appendChild(row));
    }
    
    // Auto-sort al cargar
    setTimeout(sortByUrgency, 500);
</script>
</body>
</html>
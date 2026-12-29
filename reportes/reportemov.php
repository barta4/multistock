<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/paginacion.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_permission('reportes.ver', $pdo);
asegurar_permisos_movimientos($pdo);

// Función para formatear volúmenes de manera inteligente (hasta 4 decimales para valores como 0.0004 m³)
function formatearVolumen($numero) {
    $numero = (float)$numero;
    if ($numero == 0) return '0';
    
    // Para números enteros, mostrar sin decimales
    if ($numero == round($numero)) {
        return number_format($numero, 0);
    }
    
    // Formatear hasta 4 decimales y eliminar ceros innecesarios a la derecha
    $formatted = number_format($numero, 4, '.', '');
    return rtrim(rtrim($formatted, '0'), '.');
}

// Función para formatear precios (siempre sin decimales)
function formatearPrecio($numero) {
    return number_format((float)$numero, 0);
}

// Función para formatear cantidades (sin decimales)
function formatearCantidad($numero) {
    return number_format((float)$numero, 0);
}

// Impacto canónico de un movimiento sobre el saldo (cantidad con signo)
function movimiento_impacto($row) {
    $tipo = $row['tipo'] ?? '';
    $observaciones = (string)($row['observaciones'] ?? '');
    $cantidad_efectiva = (float)($row['cantidad_revisada'] ?? $row['cantidad'] ?? 0);
    switch ($tipo) {
        case 'entrada':
            return $cantidad_efectiva;
        case 'salida':
            return -$cantidad_efectiva;
        case 'ajuste':
            if (strpos($observaciones, '(Ajuste -)') !== false) {
                return -$cantidad_efectiva;
            }
            if (strpos($observaciones, 'Conteo de inventario') !== false && (float)($row['cantidad'] ?? 0) < 0) {
                return -abs($cantidad_efectiva);
            }
            return $cantidad_efectiva;
        case 'transferencia':
            if (strpos($observaciones, 'Salida de origen') !== false || strpos($observaciones, 'Traslado Origen') !== false) {
                return -$cantidad_efectiva;
            }
            if (strpos($observaciones, 'Entrada en destino') !== false || strpos($observaciones, 'Traslado Destino') !== false) {
                return $cantidad_efectiva;
            }
            return 0;
        default:
            return 0;
    }
}

$productos = $pdo->query("SELECT id, descripcion FROM productos ORDER BY descripcion")->fetchAll();
$clientes  = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();

// Leer filtros
$filtros = [];
$where = [];
$params = [];

if (!empty($_GET['fecha_desde'])) {
    $where[] = "m.fecha >= ?";
    $params[] = $_GET['fecha_desde'] . " 00:00:00";
    $filtros['fecha_desde'] = $_GET['fecha_desde'];
}
if (!empty($_GET['fecha_hasta'])) {
    $where[] = "m.fecha <= ?";
    $params[] = $_GET['fecha_hasta'] . " 23:59:59";
    $filtros['fecha_hasta'] = $_GET['fecha_hasta'];
}
if (!empty($_GET['producto_id'])) {
    $where[] = "m.producto_id = ?";
    $params[] = intval($_GET['producto_id']);
    $filtros['producto_id'] = $_GET['producto_id'];
}
if (!empty($_GET['cliente_id'])) {
    $where[] = "m.cliente_id = ?";
    $params[] = intval($_GET['cliente_id']);
    $filtros['cliente_id'] = $_GET['cliente_id'];
}
if (!empty($_GET['tipo'])) {
    $where[] = "m.tipo = ?";
    $params[] = $_GET['tipo'];
    $filtros['tipo'] = $_GET['tipo'];
}

// Filtrar movimientos pendientes y rechazados
$where[] = "(m.estado NOT IN ('pendiente', 'revisado_operario', 'rechazado') OR m.estado IS NULL)";

$select = "
    SELECT m.*, 
        p.descripcion AS producto,
        c.razon_social AS cliente,
        l.codigo AS lugar,
        d.nombre AS deposito, 
        s.lote, s.fecha_vencimiento,
        u.username AS usuario,
        p.volumen, 
        p.precio,
        r.numero_remito,
        r.estado AS remito_estado
";
$fromWhere = "
    FROM movimientos_stock m
    LEFT JOIN stock s ON m.stock_id = s.id
    LEFT JOIN productos p ON COALESCE(s.producto_id, m.producto_id) = p.id
    LEFT JOIN clientes c ON COALESCE(s.cliente_id, m.cliente_id) = c.id
    LEFT JOIN lugares l ON COALESCE(s.lugar_id, m.lugar_id) = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    LEFT JOIN usuarios u ON m.usuario_id = u.id
    LEFT JOIN remitos r ON m.grupo_operacion = r.grupo_operacion
";
if ($where) {
    $fromWhere .= " WHERE " . implode(" AND ", $where);
}
$orderBy = " ORDER BY m.fecha DESC";

$esExportacion = isset($_GET['exportar']);

if ($esExportacion) {
    // La exportación lleva TODOS los movimientos del filtro, no solo la página
    $stmt = $pdo->prepare($select . ' ' . $fromWhere . $orderBy);
    $stmt->execute($params);
    $movs = $stmt->fetchAll();
    $pag = [
        'datos' => $movs,
        'total' => count($movs),
        'pagina' => 1,
        'paginas' => 1,
        'por_pagina' => max(1, count($movs)),
        'offset' => 0,
    ];
} else {
    $pag = paginar_query($pdo, $select, $fromWhere . $orderBy, $params, 50);
    $movs = $pag['datos'];
}

// Estadísticas y totales sobre TODO el filtro (no solo la página visible)
$signo_sql = "CASE
    WHEN m.tipo = 'entrada' THEN 1
    WHEN m.tipo = 'salida' THEN -1
    WHEN m.tipo = 'ajuste' AND m.observaciones LIKE '%(Ajuste -)%' THEN -1
    WHEN m.tipo = 'ajuste' AND m.observaciones LIKE '%Conteo de inventario%' AND m.cantidad < 0 THEN -1
    WHEN m.tipo = 'ajuste' THEN 1
    WHEN m.tipo = 'transferencia' AND (m.observaciones LIKE '%Salida de origen%' OR m.observaciones LIKE '%Traslado Origen%') THEN -1
    WHEN m.tipo = 'transferencia' AND (m.observaciones LIKE '%Entrada en destino%' OR m.observaciones LIKE '%Traslado Destino%') THEN 1
    WHEN m.tipo = 'transferencia' THEN 0
    ELSE 0
END";
$stmtStats = $pdo->prepare("
    SELECT COUNT(*) AS total,
           COALESCE(SUM(CASE WHEN m.tipo = 'entrada' THEN 1 ELSE 0 END), 0) AS entradas,
           COALESCE(SUM(CASE WHEN m.tipo = 'salida' THEN 1 ELSE 0 END), 0) AS salidas,
           COALESCE(SUM(CASE WHEN m.tipo = 'transferencia' THEN 1 ELSE 0 END), 0) AS transferencias,
           COALESCE(SUM(COALESCE(m.cantidad_revisada, m.cantidad, 0) * ({$signo_sql}) * COALESCE(p.volumen, 0)), 0) AS total_volumen,
           COALESCE(SUM(COALESCE(m.cantidad_revisada, m.cantidad, 0) * ({$signo_sql}) * COALESCE(p.precio, 0)), 0) AS total_precio
    {$fromWhere}
");
$stmtStats->execute($params);
$stats = $stmtStats->fetch(PDO::FETCH_ASSOC) ?: [];
$total_movimientos = (int) ($stats['total'] ?? 0);
$total_entradas = (int) ($stats['entradas'] ?? 0);
$total_salidas = (int) ($stats['salidas'] ?? 0);
$total_volumen = (float) ($stats['total_volumen'] ?? 0);
$total_precio = (float) ($stats['total_precio'] ?? 0);
$hay_transferencias = ((int) ($stats['transferencias'] ?? 0)) > 0;

require_once __DIR__.'/../includes/xlsx_helper.php';

// Exportar a Excel (XLSX)
if (isset($_GET['exportar']) && $movs) {
    $xlsx = new SimpleXlsxBuilder('Movimientos');
    $xlsx->setColWidths([16, 14, 20, 30, 22, 16, 14, 14, 14, 14, 16, 25, 14, 14, 14, 14]);

    // Cabecera
    $xlsx->addRow([
        ['val' => 'Fecha', 'style' => 4, 'type' => 's'],
        ['val' => 'Tipo', 'style' => 4, 'type' => 's'],
        ['val' => 'Remito', 'style' => 4, 'type' => 's'],
        ['val' => 'Producto', 'style' => 5, 'type' => 's'],
        ['val' => 'Cliente', 'style' => 5, 'type' => 's'],
        ['val' => 'Depósito', 'style' => 4, 'type' => 's'],
        ['val' => 'Lugar', 'style' => 4, 'type' => 's'],
        ['val' => 'Lote', 'style' => 4, 'type' => 's'],
        ['val' => 'Vencimiento', 'style' => 4, 'type' => 's'],
        ['val' => 'Cantidad', 'style' => 4, 'type' => 's'],
        ['val' => 'Usuario', 'style' => 4, 'type' => 's'],
        ['val' => 'Observaciones', 'style' => 5, 'type' => 's'],
        ['val' => 'Vol. Unit. (m³)', 'style' => 4, 'type' => 's'],
        ['val' => 'Vol. Total (m³)', 'style' => 4, 'type' => 's'],
        ['val' => 'Precio Unit. ($)', 'style' => 4, 'type' => 's'],
        ['val' => 'Precio Total ($)', 'style' => 4, 'type' => 's']
    ]);

    $total_cantidad = 0;
    $total_volumen = 0;
    $total_precio = 0;

    foreach ($movs as $m) {
        $cantidad = (float)($m['cantidad_revisada'] ?? $m['cantidad'] ?? 0);
        $volumen = isset($m['volumen']) ? (float)$m['volumen'] : 0;
        $precio = isset($m['precio']) ? (float)$m['precio'] : 0;

        $impacto = movimiento_impacto($m);
        $volumen_art = $volumen * $impacto;
        $precio_art = $precio * $impacto;

        $total_cantidad += $cantidad * ($impacto != 0 ? $impacto : 1);
        $total_volumen += $volumen_art;
        $total_precio += $precio_art;

        $f_fecha = !empty($m['fecha']) ? date('d/m/Y H:i', strtotime($m['fecha'])) : '';
        $f_venc = !empty($m['fecha_vencimiento']) ? date('d/m/Y', strtotime($m['fecha_vencimiento'])) : '—';

        $remito_texto = '—';
        if (!empty($m['numero_remito'])) {
            $remito_texto = '#' . $m['numero_remito'];
            if (!empty($m['remito_estado'])) {
                $remito_texto .= ' (' . ucfirst($m['remito_estado']) . ')';
            }
        }

        $xlsx->addRow([
            ['val' => $f_fecha, 'style' => 6, 'type' => 's'],
            ['val' => ucfirst($m['tipo'] ?? ''), 'style' => 6, 'type' => 's'],
            ['val' => $remito_texto, 'style' => 6, 'type' => 's'],
            ['val' => $m['producto'] ?? '', 'style' => 7, 'type' => 's'],
            ['val' => $m['cliente'] ?? '', 'style' => 7, 'type' => 's'],
            ['val' => $m['deposito'] ?? '', 'style' => 6, 'type' => 's'],
            ['val' => $m['lugar'] ?? '', 'style' => 6, 'type' => 's'],
            ['val' => $m['lote'] ?: '—', 'style' => 6, 'type' => 's'],
            ['val' => $f_venc, 'style' => 6, 'type' => 's'],
            ['val' => $cantidad, 'style' => 8, 'type' => 'n'],
            ['val' => $m['usuario'] ?? '', 'style' => 6, 'type' => 's'],
            ['val' => $m['observaciones'] ?? '', 'style' => 7, 'type' => 's'],
            ['val' => $volumen, 'style' => 9, 'type' => 'n'],
            ['val' => $volumen_art, 'style' => 9, 'type' => 'n'],
            ['val' => $precio, 'style' => 10, 'type' => 'n'],
            ['val' => $precio_art, 'style' => 10, 'type' => 'n']
        ]);
    }

    // Fila totales
    $xlsx->addRow([
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => 'TOTALES:', 'style' => 11, 'type' => 's'],
        ['val' => $total_cantidad, 'style' => 12, 'type' => 'n'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '—', 'style' => 15, 'type' => 's'],
        ['val' => $total_volumen, 'style' => 13, 'type' => 'n'],
        ['val' => '—', 'style' => 15, 'type' => 's'],
        ['val' => $total_precio, 'style' => 14, 'type' => 'n']
    ]);

    $xlsx->download('movimientos_stock_' . date('Ymd_His') . '.xlsx');
}

// Detectar si es acceso directo o include
$es_directo = (basename(__FILE__) == basename($_SERVER['SCRIPT_FILENAME']));
?>
<?php if ($es_directo): ?>
<!DOCTYPE html>
<html>
<head>
    <title>Reporte movimientos históricos</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        body { 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
        }
        
        .main-container {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            border-radius: 20px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
            margin: 20px;
            padding: 30px;
        }
        
        .header-section {
            background: linear-gradient(135deg, #1e3c72 0%, #2a5298 100%);
            color: white;
            padding: 25px;
            border-radius: 15px;
            margin-bottom: 30px;
            box-shadow: 0 10px 30px rgba(30, 60, 114, 0.3);
        }
        
        .header-title {
            font-size: 2rem;
            font-weight: 700;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        
        .stats-cards {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }
        
        .stat-card {
            background: white;
            border-radius: 15px;
            padding: 25px;
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.08);
            border: 1px solid rgba(0, 0, 0, 0.05);
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            position: relative;
            overflow: hidden;
        }
        
        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.15);
        }
        
        .stat-card.blue {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        
        .stat-card.green {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            color: white;
        }
        
        .stat-card.orange {
            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
            color: white;
        }
        
        .stat-number {
            font-size: 2.5rem;
            font-weight: 800;
            margin: 10px 0;
            line-height: 1;
        }
        
        .stat-label {
            font-size: 0.9rem;
            opacity: 0.9;
            font-weight: 500;
        }
        
        .stat-icon {
            font-size: 2.5rem;
            opacity: 0.3;
            position: absolute;
            right: 15px;
            top: 15px;
        }
        
        .filters-section {
            background: white;
            border-radius: 15px;
            padding: 25px;
            margin-bottom: 25px;
            box-shadow: 0 5px 20px rgba(0, 0, 0, 0.05);
            border: 1px solid rgba(0, 0, 0, 0.05);
        }
        
        .form-control, .form-select {
            border-radius: 10px;
            border: 2px solid #e9ecef;
            padding: 12px 15px;
            transition: all 0.3s ease;
        }
        
        .form-control:focus, .form-select:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.15);
        }
        
        .btn {
            border-radius: 10px;
            padding: 12px 20px;
            font-weight: 600;
            transition: all 0.3s ease;
            border: none;
        }
        
        .btn-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        }
        
        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(102, 126, 234, 0.4);
        }
        
        .btn-success {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            box-shadow: 0 4px 15px rgba(17, 153, 142, 0.3);
        }
        
        .btn-success:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(17, 153, 142, 0.4);
        }
        
        .btn-warning {
            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
            color: white;
            box-shadow: 0 4px 15px rgba(245, 87, 108, 0.3);
        }
        
        .btn-warning:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(245, 87, 108, 0.4);
            color: white;
        }
        
        .table-container {
            background: white;
            border-radius: 15px;
            overflow: hidden;
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.08);
            border: 1px solid rgba(0, 0, 0, 0.05);
        }
        
        .table {
            margin: 0;
        }
        
        .table thead th {
            background: linear-gradient(135deg, #1e3c72 0%, #2a5298 100%);
            color: white;
            border: none;
            padding: 18px 15px;
            font-weight: 600;
            font-size: 0.9rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        
        .table tbody td {
            padding: 15px;
            border-bottom: 1px solid #f1f3f4;
            vertical-align: middle;
        }
        
        .table tbody tr:hover {
            background-color: rgba(102, 126, 234, 0.05);
        }
        
        .table tbody tr:last-child td {
            border-bottom: none;
        }
        
        .totals-row {
            background: linear-gradient(135deg, #f8f9ff 0%, #e9ecff 100%) !important;
            font-weight: 700;
            border-top: 3px solid #667eea;
        }
        
        .badge-entrada,
        .badge-salida {
            color: white;
            padding: 3px 8px;
            border-radius: 999px;
            font-size: 0.7rem;
            font-weight: 600;
            line-height: 1.2;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            white-space: nowrap;
            vertical-align: middle;
        }
        .badge-entrada { background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); }
        .badge-salida  { background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%); }
        .badge-entrada i,
        .badge-salida i { font-size: 0.9em; line-height: 1; }
        
        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #6c757d;
        }
        
        .empty-state i {
            font-size: 4rem;
            margin-bottom: 20px;
            opacity: 0.3;
        }
        
        @media (max-width: 768px) {
            .main-container {
                margin: 10px;
                padding: 20px;
            }
            
            .stats-cards {
                grid-template-columns: 1fr;
            }
            
            .header-title {
                font-size: 1.5rem;
            }
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'reportes'); ?>

<div class="main-container">
    <!-- Header Section -->
    <div class="header-section">
        <div class="d-flex justify-content-between align-items-center">
            <h1 class="header-title">
                <i class="bi bi-graph-up-arrow"></i>
                Reporte de Movimientos de Stock
            </h1>
            <form action="reportestock.php" method="get" style="display:inline;">
                <button type="submit" class="btn btn-warning">
                    <i class="bi bi-database"></i> Stock Actual
                </button>
            </form>
        </div>
    </div>

    <!-- Stats Cards -->
    <div class="stats-cards">
        <div class="stat-card blue">
            <div class="stat-icon">
                <i class="bi bi-graph-up"></i>
            </div>
            <div class="stat-label">Total Movimientos</div>
            <div class="stat-number"><?= $total_movimientos ?></div>
        </div>
        <div class="stat-card green">
            <div class="stat-icon">
                <i class="bi bi-arrow-down-circle"></i>
            </div>
            <div class="stat-label">Entradas</div>
            <div class="stat-number"><?= $total_entradas ?></div>
        </div>
        <div class="stat-card orange">
            <div class="stat-icon">
                <i class="bi bi-arrow-up-circle"></i>
            </div>
            <div class="stat-label">Salidas</div>
            <div class="stat-number"><?= $total_salidas ?></div>
        </div>
    </div>

    <!-- Filters Section -->
    <div class="filters-section">
        <h5 class="mb-3"><i class="bi bi-funnel"></i> Filtros de Búsqueda</h5>
        <form method="get" class="row g-3">
            <div class="col-md-3">
                <label class="form-label">Fecha desde</label>
                <input type="date" name="fecha_desde" class="form-control" value="<?= htmlspecialchars($_GET['fecha_desde'] ?? '') ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label">Fecha hasta</label>
                <input type="date" name="fecha_hasta" class="form-control" value="<?= htmlspecialchars($_GET['fecha_hasta'] ?? '') ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label">Producto</label>
                <select name="producto_id" class="form-select">
                    <option value="">Todos los productos</option>
                    <?php foreach($productos as $p): ?>
                        <option value="<?= $p['id'] ?>"<?= (isset($_GET['producto_id']) && $_GET['producto_id']==$p['id']) ? ' selected' : '' ?>>
                            <?= htmlspecialchars($p['descripcion']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Cliente</label>
                <select name="cliente_id" class="form-select">
                    <option value="">Todos los clientes</option>
                    <?php foreach($clientes as $c): ?>
                        <option value="<?= $c['id'] ?>"<?= (isset($_GET['cliente_id']) && $_GET['cliente_id']==$c['id']) ? ' selected' : '' ?>>
                            <?= htmlspecialchars($c['razon_social']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Tipo de Movimiento</label>
                <select name="tipo" class="form-select">
                    <option value="">Todos los tipos</option>
                    <option value="entrada" <?= (isset($_GET['tipo']) && $_GET['tipo'] == 'entrada') ? 'selected' : '' ?>>Entrada</option>
                    <option value="salida" <?= (isset($_GET['tipo']) && $_GET['tipo'] == 'salida') ? 'selected' : '' ?>>Salida</option>
                    <option value="ajuste" <?= (isset($_GET['tipo']) && $_GET['tipo'] == 'ajuste') ? 'selected' : '' ?>>Ajuste</option>
                    <option value="transferencia" <?= (isset($_GET['tipo']) && $_GET['tipo'] == 'transferencia') ? 'selected' : '' ?>>Transferencia</option>
                </select>
            </div>
            <div class="col-md-12 mt-3">
                <div class="d-flex gap-2 flex-wrap">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-search"></i> Buscar
                    </button>
                    <button type="submit" name="exportar" value="1" class="btn btn-success">
                        <i class="bi bi-file-earmark-excel"></i> Exportar Excel
                    </button>
                    <a href="reportemov.php" class="btn btn-secondary">
                        <i class="bi bi-arrow-clockwise"></i> Limpiar
                    </a>
                    <div class="ms-auto d-flex align-items-center gap-2">
                        <label for="porPagina" class="small text-muted mb-0">Por página</label>
                        <select name="por_pagina" id="porPagina" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                            <?php foreach ([25, 50, 100] as $n): ?>
                                <option value="<?= $n ?>" <?= (int) ($_GET['por_pagina'] ?? 50) === $n ? 'selected' : '' ?>><?= $n ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
        </form>
    </div>
<?php endif; ?>

    <!-- Table Section -->
    <div class="table-container">
        <div class="table-responsive">
            <table class="table align-middle">
                <thead>
                    <tr>
                        <th>Fecha</th>
                        <th>Tipo</th>
                        <th>Remito</th>
                        <th>Producto</th>
                        <th>Cliente</th>
                        <th>Depósito</th>
                        <th>Lugar</th>
                        <th>Lote</th>
                        <th>Vencimiento</th>
                        <th>Cantidad</th>
                        <th>Usuario</th>
                        <th>Observaciones</th>
                        <th>Vol. Unit.</th>
                        <th>Vol. Total</th>
                        <th>Precio Unit.</th>
                        <th>Precio Total</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                foreach ($movs as $m):
                    $cantidad = (float)($m['cantidad_revisada'] ?? $m['cantidad'] ?? 0);
                    $volumen = isset($m['volumen']) ? (float)$m['volumen'] : 0;
                    $precio = isset($m['precio']) ? (float)$m['precio'] : 0;

                    // Volumen/precio con signo según la regla canónica de impacto
                    $impacto = movimiento_impacto($m);
                    $volumen_art = $volumen * $impacto;
                    $precio_art = $precio * $impacto;

                ?>
                    <tr>
                        <td><?= htmlspecialchars($m['fecha'] ?? '') ?></td>
                        <td>
                            <?php if ($m['tipo'] === 'entrada'): ?>
                                <span class="badge-entrada">
                                    <i class="bi bi-arrow-down"></i> Entrada
                                </span>
                            <?php elseif ($m['tipo'] === 'salida'): ?>
                                <span class="badge-salida">
                                    <i class="bi bi-arrow-up"></i> Salida
                                </span>
                            <?php else: ?>
                                <span class="badge bg-secondary">
                                    <?= htmlspecialchars($m['tipo'] ?? '') ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($m['numero_remito'])): ?>
                                <div class="d-flex flex-column gap-1 align-items-start">
                                    <a href="../remitos/genera_remito.php?grupo_operacion=<?= urlencode($m['grupo_operacion']) ?>" target="_blank" class="badge bg-dark text-white text-decoration-none">
                                        <i class="bi bi-file-earmark-pdf"></i> #<?= htmlspecialchars($m['numero_remito']) ?>
                                    </a>
                                    <?php if (!empty($m['remito_estado'])): ?>
                                        <?php
                                        $r_st = $m['remito_estado'];
                                        $st_badge = match($r_st) {
                                            'entregado' => 'bg-success',
                                            'emitido'   => 'bg-primary',
                                            'anulado'   => 'bg-danger',
                                            'borrador'  => 'bg-secondary',
                                            default     => 'bg-light text-dark'
                                        };
                                        ?>
                                        <span class="badge <?= $st_badge ?>" style="font-size: 0.72rem;">
                                            <?= ucfirst(htmlspecialchars($r_st)) ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($m['producto'] ?? '') ?></td>
                        <td><?= htmlspecialchars($m['cliente'] ?? '') ?></td>
                        <td><?= htmlspecialchars($m['deposito'] ?? '') ?></td>
                        <td><?= htmlspecialchars($m['lugar'] ?? '') ?></td>
                        <td><?= htmlspecialchars($m['lote'] ?? '') ?></td>
                        <td><?= htmlspecialchars($m['fecha_vencimiento'] ?? '') ?></td>
                        <td><?= formatearCantidad($cantidad) ?></td>
                        <td><?= htmlspecialchars($m['usuario'] ?? '') ?></td>
                        <td><?= htmlspecialchars($m['observaciones'] ?? '') ?></td>
                        <td><?= formatearVolumen($volumen) ?></td>
                        <!-- Volumen Total: con signo según impacto -->
                        <td class="<?= $volumen_art < 0 ? 'text-danger' : ($volumen_art > 0 ? 'text-success' : '') ?>">
                            <?= formatearVolumen($volumen_art) ?>
                        </td>
                        <td><?= formatearPrecio($precio) ?></td>
                        <!-- Precio Total: con signo según impacto -->
                        <td class="<?= $precio_art < 0 ? 'text-danger' : ($precio_art > 0 ? 'text-success' : '') ?>">
                            <?= formatearPrecio($precio_art) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (count($movs) === 0): ?>
                    <tr>
                        <td colspan="16" class="empty-state">
                            <i class="bi bi-inbox"></i>
                            <div>No hay movimientos para mostrar</div>
                        </td>
                    </tr>
                <?php endif; ?>
                <!-- Totals Row -->
                <?php if (count($movs) > 0): ?>
                <tr class="totals-row">
                    <td colspan="13" class="text-end"><strong>TOTALES NETOS:</strong></td>
                    <td><strong class="<?= $total_volumen < 0 ? 'text-danger' : 'text-success' ?>">
                        <?= formatearVolumen($total_volumen) ?>
                    </strong></td>
                    <td></td>
                    <td><strong class="<?= $total_precio < 0 ? 'text-danger' : 'text-success' ?>">
                        <?= formatearPrecio($total_precio) ?>
                    </strong></td>
                </tr>
                <?php if ($hay_transferencias): ?>
                <tr>
                    <td colspan="16" class="text-end text-muted"><em>Transferencias (neto 0)</em></td>
                </tr>
                <?php endif; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="px-3 pb-3">
            <?php render_paginacion($pag); ?>
        </div>
    </div>

<?php if ($es_directo): ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
<?php endif; ?>
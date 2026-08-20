<?php
require_once __DIR__.'/../includes/auth.php';
require_permission('reportes.ver', $pdo);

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

$sql = "
    SELECT m.*, 
        p.descripcion AS producto,
        c.razon_social AS cliente,
        l.codigo AS lugar,
        d.nombre AS deposito, 
        s.lote, s.fecha_vencimiento,
        u.username AS usuario,
        p.volumen, 
        p.precio
    FROM movimientos_stock m
    LEFT JOIN stock s ON m.stock_id = s.id
    LEFT JOIN productos p ON COALESCE(s.producto_id, m.producto_id) = p.id
    LEFT JOIN clientes c ON COALESCE(s.cliente_id, m.cliente_id) = c.id
    LEFT JOIN lugares l ON COALESCE(s.lugar_id, m.lugar_id) = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    LEFT JOIN usuarios u ON m.usuario_id = u.id
";
if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY m.fecha DESC LIMIT 200";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$movs = $stmt->fetchAll();

// Calcular estadísticas para las tarjetas
$total_movimientos = count($movs);
$entradas = array_filter($movs, function($m) { return $m['tipo'] === 'entrada'; });
$salidas = array_filter($movs, function($m) { return $m['tipo'] === 'salida'; });
$total_entradas = count($entradas);
$total_salidas = count($salidas);

// Exportar a Excel (CSV)
if (isset($_GET['exportar']) && $movs) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=movimientos_stock.csv');
    $output = fopen('php://output', 'w');
    // Cabecera
    fputcsv($output, [
        'Fecha','Tipo','Producto','Cliente','Depósito','Lugar',
        'Lote','Vencimiento','Cantidad','Usuario','Observaciones',
        'Vol. Unit.','Vol. Total','Precio Unit.','Precio Total'
    ]);
    $total_volumen = 0;
    $total_precio = 0;
    foreach ($movs as $m) {
        $cantidad = isset($m['cantidad']) ? (float)$m['cantidad'] : 0;
        $volumen = isset($m['volumen']) ? (float)$m['volumen'] : 0;
        $precio = isset($m['precio']) ? (float)$m['precio'] : 0;
        $volumen_art = $volumen * $cantidad;
        $precio_art = $precio * $cantidad;
        
        // Determinar valores para mostrar en CSV
        $display_volumen_art = $volumen_art;
        $display_precio_art = $precio_art;
        if ($m['tipo'] === 'salida') {
            $display_volumen_art = -$volumen_art;
            $display_precio_art = -$precio_art;
        }
        
        // Cálculo de totales netos (CORREGIDO)
        if ($m['tipo'] === 'entrada') {
            $total_volumen += $volumen_art;
            $total_precio += $precio_art;
        } elseif ($m['tipo'] === 'salida') {
            $total_volumen += $display_volumen_art; // Ya es negativo
            $total_precio += $display_precio_art;   // Ya es negativo
        }
        // Para otros tipos (ajuste, transferencia) se suman normalmente
        elseif ($m['tipo'] === 'ajuste' || $m['tipo'] === 'transferencia') {
            $total_volumen += $volumen_art;
            $total_precio += $precio_art;
        }
        
        fputcsv($output, [
            $m['fecha'] ?? '',
            $m['tipo'] ?? '',
            $m['producto'] ?? '',
            $m['cliente'] ?? '',
            $m['deposito'] ?? '',
            $m['lugar'] ?? '',
            $m['lote'] ?? '',
            $m['fecha_vencimiento'] ?? '',
            formatearCantidad($cantidad),
            $m['usuario'] ?? '',
            $m['observaciones'] ?? '',
            formatearVolumen($volumen),
            formatearVolumen($display_volumen_art),
            formatearPrecio($precio),
            formatearPrecio($display_precio_art)
        ]);
    }
    // Fila totales
    fputcsv($output, array_merge(
        array_fill(0, 12, ''),
        [formatearVolumen($total_volumen), '', formatearPrecio($total_precio)]
    ));
    fclose($output);
    exit;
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
        
        .badge-entrada {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            color: white;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .badge-salida {
            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
            color: white;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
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
                $total_volumen = 0;
                $total_precio = 0;
                foreach ($movs as $m):
                    $cantidad = isset($m['cantidad_revisada']) ? (float)$m['cantidad_revisada'] : (isset($m['cantidad']) ? (float)$m['cantidad'] : 0);
                    $volumen = isset($m['volumen']) ? (float)$m['volumen'] : 0;
                    $precio = isset($m['precio']) ? (float)$m['precio'] : 0;
                    $volumen_art = $volumen * $cantidad;
                    $precio_art = $precio * $cantidad;
                    
                    // Determinar valores para mostrar (negativos para salidas)
                    $display_volumen_art = $volumen_art;
                    $display_precio_art = $precio_art;
                    if ($m['tipo'] === 'salida') {
                        $display_volumen_art = -$volumen_art;
                        $display_precio_art = -$precio_art;
                    }
                    
                    // Cálculo de totales netos usando valores con signo (CORREGIDO)
                    if ($m['tipo'] === 'entrada') {
                        $total_volumen += $volumen_art;
                        $total_precio += $precio_art;
                    } elseif ($m['tipo'] === 'salida') {
                        $total_volumen += $display_volumen_art; // Ya es negativo
                        $total_precio += $display_precio_art;   // Ya es negativo
                    }
                    // Para otros tipos (ajuste, transferencia) se suman normalmente
                    elseif ($m['tipo'] === 'ajuste' || $m['tipo'] === 'transferencia') {
                        $total_volumen += $volumen_art;
                        $total_precio += $precio_art;
                    }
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
                        <!-- Volumen Total: negativo para salidas -->
                        <td class="<?= $m['tipo'] === 'salida' ? 'text-danger' : ($m['tipo'] === 'entrada' ? 'text-success' : '') ?>">
                            <?= formatearVolumen($display_volumen_art) ?>
                        </td>
                        <td><?= formatearPrecio($precio) ?></td>
                        <!-- Precio Total: negativo para salidas -->
                        <td class="<?= $m['tipo'] === 'salida' ? 'text-danger' : ($m['tipo'] === 'entrada' ? 'text-success' : '') ?>">
                            <?= formatearPrecio($display_precio_art) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (count($movs) === 0): ?>
                    <tr>
                        <td colspan="15" class="empty-state">
                            <i class="bi bi-inbox"></i>
                            <div>No hay movimientos para mostrar</div>
                        </td>
                    </tr>
                <?php endif; ?>
                <!-- Totals Row -->
                <?php if (count($movs) > 0): ?>
                <tr class="totals-row">
                    <td colspan="12" class="text-end"><strong>TOTALES NETOS (Entradas - Salidas):</strong></td>
                    <td><strong class="<?= $total_volumen < 0 ? 'text-danger' : 'text-success' ?>">
                        <?= formatearVolumen($total_volumen) ?>
                    </strong></td>
                    <td></td>
                    <td><strong class="<?= $total_precio < 0 ? 'text-danger' : 'text-success' ?>">
                        <?= formatearPrecio($total_precio) ?>
                    </strong></td>
                </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php if ($es_directo): ?>
    <div class="mt-4">
        <div class="d-flex justify-content-between">
            <a href="/stock/list.php" class="btn btn-secondary">
                <i class="bi bi-arrow-left-circle"></i> Volver al Stock
            </a>
            <a href="../public/dashboard.php" class="btn btn-info text-white">
                <i class="bi bi-house-door"></i> Ir al Dashboard
            </a>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
<?php endif; ?>
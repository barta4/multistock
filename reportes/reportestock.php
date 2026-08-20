<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_permission('reportes.ver', $pdo);

$productos = $pdo->query("SELECT id, descripcion FROM productos ORDER BY descripcion")->fetchAll();
$clientes  = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();

$where = [];
$params = [];

if (!empty($_GET['fecha_corte'])) {
    $fecha_corte = $_GET['fecha_corte'];
} else {
    $fecha_corte = date('Y-m-d');
}

$where[] = "s.fecha_ingreso <= ?";
$params[] = $fecha_corte . " 23:59:59";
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
    MAX(s.id) AS id,
    s.producto_id,
    p.descripcion AS producto,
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
            WHEN m.tipo='ajuste' THEN COALESCE(m.cantidad_revisada, m.cantidad) 
            WHEN m.tipo='transferencia' AND m.observaciones LIKE '%Traslado Origen%' THEN -COALESCE(m.cantidad_revisada, m.cantidad)
            WHEN m.tipo='transferencia' AND m.observaciones LIKE '%Traslado Destino%' THEN COALESCE(m.cantidad_revisada, m.cantidad)
            ELSE 0 END
    ) AS cantidad,
    p.volumen,
    p.precio
FROM movimientos_stock m
LEFT JOIN stock s ON m.stock_id = s.id
LEFT JOIN productos p ON s.producto_id = p.id
LEFT JOIN clientes c ON s.cliente_id = c.id
LEFT JOIN lugares l ON s.lugar_id = l.id
LEFT JOIN depositos d ON l.deposito_id = d.id
WHERE " . implode(' AND ', $where) . "
GROUP BY s.producto_id, s.cliente_id, l.codigo, d.nombre, s.lote, s.fecha_vencimiento, p.volumen, p.precio
HAVING cantidad > 0
ORDER BY cliente, producto, deposito, lugar
LIMIT 500
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$stocks = $stmt->fetchAll();

// Calcular totales y métricas
$total_volumen = 0;
$total_precio = 0;
$total_cantidad = 0;
$total_items = count($stocks);
$productos_unicos = [];
$stock_bajo = 0;
$proximos_vencer = 0;

foreach ($stocks as $s) {
    $volumen = (float)($s['volumen'] ?? 0);
    $cantidad = (float)($s['cantidad'] ?? 0);
    $precio = (float)($s['precio'] ?? 0);

    $total_volumen += $volumen * $cantidad;
    $total_precio += $precio * $cantidad;
    $total_cantidad += $cantidad;
    
    // Contar productos únicos
    if (!in_array($s['producto_id'], $productos_unicos)) {
        $productos_unicos[] = $s['producto_id'];
    }
    
    // Stock bajo (menos de 5 unidades)
    if ($cantidad < 5) {
        $stock_bajo++;
    }
    
    // Próximos a vencer (30 días)
    if (!empty($s['fecha_vencimiento'])) {
        $fecha_venc = strtotime($s['fecha_vencimiento']);
        $fecha_limite = strtotime('+30 days');
        if ($fecha_venc <= $fecha_limite && $fecha_venc >= time()) {
            $proximos_vencer++;
        }
    }
}

$total_productos_unicos = count($productos_unicos);

// Detectar si es acceso directo o include
$es_directo = (basename(__FILE__) == basename($_SERVER['SCRIPT_FILENAME']));
?>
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
            background: linear-gradient(135deg, #1e3c72 0%, #2a5298 100%);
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
            background-color: #f8f9ff;
            transform: scale(1.01);
        }
        
        .table-modern td {
            padding: 1rem;
            border: none;
            vertical-align: middle;
        }
        
        .badge-quantity {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            color: white;
            border-radius: 20px;
            padding: 0.5rem 1rem;
            font-weight: 600;
        }
        
        .badge-quantity.low {
            background: linear-gradient(135deg, #ff758c 0%, #ff7eb3 100%);
        }
        
        .badge-expiry {
            background: linear-gradient(135deg, #fa709a 0%, #fee140 100%);
            color: white;
            border-radius: 15px;
            padding: 0.3rem 0.8rem;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .badge-expiry.expired {
            background: linear-gradient(135deg, #ff758c 0%, #ff7eb3 100%);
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
        
        .totals-row {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%) !important;
            color: white !important;
        }
        
        .totals-row td {
            font-weight: 600 !important;
            border: none !important;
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
</head>
<body>
<div class="container-fluid px-4 py-3">
    <!-- Header -->
    <div class="header-card p-4">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <h1 class="mb-0 fw-bold">
                    <i class="bi bi-boxes me-2"></i>
                    Control de Stock Actual
                </h1>
                <p class="mb-0 opacity-75">Gestión y seguimiento de inventario</p>
            </div>
            <a href="../clientes/list.php" class="btn btn-success">
                <i class="bi bi-plus-circle"></i> Clientes
            </a>
        
        </h1>
            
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
                    <div class="stats-label">Cantidad Total</div>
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
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary-modern btn-modern w-100">
                        <i class="bi bi-funnel me-2"></i>Filtrar
                    </button>
                </div>
                <div class="col-md-2">
                    <a href="reportestock.php" class="btn btn-outline-secondary btn-modern w-100">
                        <i class="bi bi-x-circle me-2"></i>Limpiar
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
                <input type="text" class="form-control search-box ps-5" placeholder="Buscar productos, clientes, depósitos..." id="searchInput">
            </div>
        </div>
    </div>
<?php endif; ?>

    <!-- Tabla de Stock -->
    <div class="card table-card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-modern" id="stockTable">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>PRODUCTO</th>
                            <th>CLIENTE</th>
                            <th>DEPÓSITO</th>
                            <th>LUGAR</th>
                            <th>CANTIDAD</th>
                            <th>INGRESO</th>
                            <th>VENCIMIENTO</th>
                            <th>LOTE</th>
                            <th>ACCIONES</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (count($stocks) > 0): ?>
                        <?php $counter = 1; ?>
                        <?php foreach ($stocks as $s): ?>
                            <?php
                                $cantidad = (float)($s['cantidad'] ?? 0);
                                $fecha_venc = $s['fecha_vencimiento'] ?? '';
                                $dias_vencer = '';
                                $clase_vencimiento = '';
                                
                                if (!empty($fecha_venc)) {
                                    $fecha_venc_timestamp = strtotime($fecha_venc);
                                    $dias_restantes = ($fecha_venc_timestamp - time()) / (60 * 60 * 24);
                                    
                                    if ($dias_restantes < 0) {
                                        $dias_vencer = 'Vencido';
                                        $clase_vencimiento = 'expired';
                                    } elseif ($dias_restantes <= 30) {
                                        $dias_vencer = ceil($dias_restantes) . ' días';
                                        $clase_vencimiento = '';
                                    } else {
                                        $dias_vencer = date('d/m/Y', $fecha_venc_timestamp);
                                        $clase_vencimiento = '';
                                    }
                                }
                            ?>
                            <tr>
                                <td><strong><?= $counter ?></strong></td>
                                <td>
                                    <div class="fw-semibold"><?= htmlspecialchars($s['producto'] ?? '') ?></div>
                                </td>
                                <td><?= htmlspecialchars($s['cliente'] ?? '') ?></td>
                                <td><?= htmlspecialchars($s['deposito'] ?? '') ?></td>
                                <td>
                                    <span class="badge bg-primary"><?= htmlspecialchars($s['lugar'] ?? '') ?></span>
                                </td>
                                <td>
                                    <span class="badge-quantity <?= $cantidad < 5 ? 'low' : '' ?>">
                                        <?= number_format($cantidad, 0) ?>
                                    </span>
                                </td>
                                <td><?= !empty($s['fecha_ingreso']) ? date('d/m/Y', strtotime($s['fecha_ingreso'])) : '-' ?></td>
                                <td>
                                    <?php if (!empty($dias_vencer)): ?>
                                        <span class="badge-expiry <?= $clase_vencimiento ?>">
                                            <?= $dias_vencer ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge bg-secondary"><?= htmlspecialchars($s['lote'] ?? '-') ?></span>
                                </td>
                                <td>
                                    <a href="../reportes/movimiento.php?stock_id=<?= $s['id'] ?>" 
                               class="btn btn-outline-primary btn-sm" 
                               title="Ver movimientos">
                                <i class="bi bi-arrow-left-right"></i> Movimientos
                            </a>
                                </td>
                            </tr>
                            <?php $counter++; ?>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="10">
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
                            <td colspan="5" class="text-end fw-bold">TOTALES:</td>
                            <td class="fw-bold"><?= number_format($total_cantidad, 0) ?></td>
                            <td colspan="3" class="text-end fw-bold">VALOR TOTAL:</td>
                            <td class="fw-bold">$<?= number_format($total_precio, 2) ?></td>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            </div>
        </div>
    </div>

<?php if ($es_directo): ?>
    <div class="mt-4">
        <div class="d-flex justify-content-between">
            <a href="../public/dashboard.php" class="btn btn-primary-modern btn-modern">
                <i class="bi bi-house-door me-2"></i> Ir al Dashboard
            </a>
            <a href="/stock/list.php" class="btn btn-outline-secondary btn-modern">
                <i class="bi bi-arrow-left-circle me-2"></i>
                Volver a stock
            </a>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Búsqueda en tiempo real
    document.getElementById('searchInput').addEventListener('input', function() {
        const searchTerm = this.value.toLowerCase();
        const tableRows = document.querySelectorAll('#stockTable tbody tr');
        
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
    });
</script>
</body>
</html>
<?php endif; ?>
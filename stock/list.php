<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

$stmt = $pdo->query("
    SELECT s.*,
        p.descripcion AS producto,
        c.razon_social AS cliente,
        l.codigo AS lugar_codigo,
        d.nombre AS deposito,
        s.fecha_vencimiento,
        s.lote,
        s.cantidad,
        -- Calcular salidas pendientes por lote
        COALESCE((
            SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
            FROM movimientos_stock m
            WHERE m.stock_id = s.id
            AND m.tipo = 'salida'
            AND m.estado IN ('pendiente', 'revisado_operario')
        ), 0) AS salidas_pendientes,
        -- Stock disponible real
        s.cantidad - COALESCE((
            SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
            FROM movimientos_stock m
            WHERE m.stock_id = s.id
            AND m.tipo = 'salida'
            AND m.estado IN ('pendiente', 'revisado_operario')
        ), 0) AS stock_disponible
    FROM stock s
    LEFT JOIN productos p ON s.producto_id = p.id
    LEFT JOIN clientes c ON s.cliente_id = c.id
    LEFT JOIN lugares l ON s.lugar_id = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    ORDER BY d.nombre, l.codigo, p.descripcion
");
$stock = $stmt->fetchAll();

// Calcular estadísticas
$total_items = count($stock);
$total_quantity = array_sum(array_column($stock, 'cantidad'));

// Productos próximos a vencer (30 días)
$proximos_vencer = 0;
$productos_bajo_stock = 0;
$fecha_limite = date('Y-m-d', strtotime('+30 days'));

foreach ($stock as $item) {
    if ($item['fecha_vencimiento'] && $item['fecha_vencimiento'] <= $fecha_limite) {
        $proximos_vencer++;
    }
    if ($item['cantidad'] < LOW_STOCK_THRESHOLD) { // Consideramos bajo stock menos de LOW_STOCK_THRESHOLD unidades
        $productos_bajo_stock++;
    }
}

// Agrupar por depósito para estadísticas
$depositos = [];
foreach ($stock as $item) {
    $dep = $item['deposito'] ?? 'Sin depósito';
    if (!isset($depositos[$dep])) {
        $depositos[$dep] = 0;
    }
    $depositos[$dep] += $item['cantidad'];
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Stock Actual</title>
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
        
        .stat-card.red {
            background: linear-gradient(135deg, #ff6b6b 0%, #ee5a24 100%);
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
        
        .quantity-badge {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            color: white;
            padding: 8px 15px;
            border-radius: 20px;
            font-weight: 600;
            font-size: 0.9rem;
        }
        
        .quantity-badge.low {
            background: linear-gradient(135deg, #ff6b6b 0%, #ee5a24 100%);
        }
        
        .expiry-badge {
            padding: 6px 12px;
            border-radius: 15px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .expiry-soon {
            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
            color: white;
        }
        
        .expiry-normal {
            background: linear-gradient(135deg, #e9ecef 0%, #f8f9fa 100%);
            color: #495057;
        }
        
        .btn {
            border-radius: 10px;
            padding: 12px 20px;
            font-weight: 600;
            transition: all 0.3s ease;
            border: none;
        }
        
        .btn-success {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            box-shadow: 0 4px 15px rgba(17, 153, 142, 0.3);
        }
        
        .btn-success:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(17, 153, 142, 0.4);
        }
        
        .btn-outline-primary {
            border: 2px solid #667eea;
            color: #667eea;
            background: transparent;
        }
        
        .btn-outline-primary:hover {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border-color: transparent;
            color: white;
            transform: translateY(-2px);
        }
        
        .btn-secondary {
            background: linear-gradient(135deg, #6c757d 0%, #495057 100%);
        }
        
        .btn-sm {
            padding: 8px 16px;
            font-size: 0.85rem;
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
        
        .search-box {
            position: relative;
            margin-bottom: 20px;
        }
        
        .search-input {
            border-radius: 25px;
            border: 2px solid #e9ecef;
            padding: 15px 50px 15px 20px;
            font-size: 1rem;
            width: 100%;
            transition: all 0.3s ease;
        }
        
        .search-input:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.15);
            outline: none;
        }
        
        .search-icon {
            position: absolute;
            right: 20px;
            top: 50%;
            transform: translateY(-50%);
            color: #6c757d;
            font-size: 1.2rem;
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
            
            .table-responsive {
                font-size: 0.85rem;
            }
        }
    </style>
</head>
<body>
<div class="main-container">
    <!-- Header Section -->
    <div class="header-section">
        <div class="d-flex justify-content-between align-items-center flex-wrap">
            <h1 class="header-title">
                <i class="bi bi-clipboard-data"></i>
                Control de Stock Actual
            </h1>
            <a href="../clientes/list.php" class="btn btn-success">
                <i class="bi bi-plus-circle"></i> Clientes
            </a>
        </div>
    </div>

    <!-- Stats Cards -->
    <div class="stats-cards">
        <div class="stat-card blue">
            <div class="stat-icon">
                <i class="bi bi-boxes"></i>
            </div>
            <div class="stat-label">Total Items en Stock</div>
            <div class="stat-number"><?= $total_items ?></div>
        </div>
        <div class="stat-card green">
            <div class="stat-icon">
                <i class="bi bi-stack"></i>
            </div>
            <div class="stat-label">Cantidad Total</div>
            <div class="stat-number"><?= number_format($total_quantity) ?></div>
        </div>
        <div class="stat-card orange">
            <div class="stat-icon">
                <i class="bi bi-clock-history"></i>
            </div>
            <div class="stat-label">Próximos a Vencer</div>
            <div class="stat-number"><?= $proximos_vencer ?></div>
        </div>
        <div class="stat-card red">
            <div class="stat-icon">
                <i class="bi bi-exclamation-triangle"></i>
            </div>
            <div class="stat-label">Stock Bajo</div>
            <div class="stat-number"><?= $productos_bajo_stock ?></div>
        </div>
    </div>

    <!-- Search Box -->
    <div class="search-box">
        <input type="text" id="searchInput" class="search-input" placeholder="Buscar productos, clientes, depósitos...">
        <i class="bi bi-search search-icon"></i>
    </div>

    <!-- Table Section -->
    <div class="table-container">
        <div class="table-responsive">
            <table class="table align-middle" id="stockTable">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Producto</th>
                        <th>Cliente</th>
                        <th>Depósito</th>
                        <th>Lugar</th>
                        <th>Stock Físico</th>
                        <th>Pendientes</th>
                        <th>Disponible</th>
                        <th>Ingreso</th>
                        <th>Vencimiento</th>
                        <th>Lote</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($stock as $s): 
                    $cantidad = $s['cantidad'] ?? 0;
                    $fecha_vencimiento = $s['fecha_vencimiento'];
                    $dias_para_vencer = null;
                    $clase_vencimiento = 'expiry-normal';
                    
                    if ($fecha_vencimiento) {
                        $dias_para_vencer = (strtotime($fecha_vencimiento) - time()) / (60 * 60 * 24);
                        if ($dias_para_vencer <= 30) {
                            $clase_vencimiento = 'expiry-soon';
                        }
                    }
                ?>
                    <tr>
                        <td><strong><?= $s['id'] ?></strong></td>
                        <td><?= htmlspecialchars($s['producto'] ?? '') ?></td>
                        <td><?= htmlspecialchars($s['cliente'] ?? '') ?></td>
                        <td><?= htmlspecialchars($s['deposito'] ?? '') ?></td>
                        <td>
                            <code><?= htmlspecialchars($s['lugar_codigo'] ?? '') ?></code>
                        </td>
                        <td>
                            <span class="quantity-badge">
                                <?= number_format($cantidad, 2) ?>
                            </span>
                        </td>
                        <td>
                            <?php
                            $pendientes = floatval($s['salidas_pendientes'] ?? 0);
                            if ($pendientes > 0): ?>
                                <span class="badge bg-warning text-dark" title="Salidas pendientes de aprobación">
                                    -<?= number_format($pendientes, 2) ?>
                                </span>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php
                            $disponible = floatval($s['stock_disponible'] ?? $cantidad);
                            $clase_disponible = '';
                            if ($disponible < LOW_STOCK_THRESHOLD) {
                                $clase_disponible = 'bg-danger';
                            } elseif ($pendientes > 0) {
                                $clase_disponible = 'bg-info';
                            } else {
                                $clase_disponible = 'bg-success';
                            }
                            ?>
                            <span class="badge <?= $clase_disponible ?>" title="Stock disponible (físico - pendientes)">
                                <?= number_format($disponible, 2) ?>
                            </span>
                        </td>
                        <td><?= $s['fecha_ingreso'] ? date('d/m/Y', strtotime($s['fecha_ingreso'])) : '' ?></td>
                        <td>
                            <?php if ($fecha_vencimiento): ?>
                                <span class="expiry-badge <?= $clase_vencimiento ?>">
                                    <?= date('d/m/Y', strtotime($fecha_vencimiento)) ?>
                                    <?php if ($dias_para_vencer !== null && $dias_para_vencer <= 30): ?>
                                        <br><small>(<?= max(0, round($dias_para_vencer)) ?> días)</small>
                                    <?php endif; ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($s['lote']): ?>
                                <span class="badge bg-secondary"><?= htmlspecialchars($s['lote']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <a href="../reportes/movimiento.php?stock_id=<?= $s['id'] ?>" 
                               class="btn btn-outline-primary btn-sm" 
                               title="Ver movimientos">
                                <i class="bi bi-arrow-left-right"></i> Movimientos
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (count($stock) === 0): ?>
                    <tr>
                        <td colspan="10" class="empty-state">
                            <i class="bi bi-inbox"></i>
                            <div>No hay stock registrado</div>
                            <small class="text-muted">Comienza agregando tu primer producto</small>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-4 d-flex gap-2 flex-wrap">
        <a href="../public/dashboard.php" class="btn btn-secondary">
            <i class="bi bi-arrow-left-circle"></i> Volver al Dashboard
        </a>
        <a href="/reportes/reportemov.php" class="btn btn-outline-primary">
            <i class="bi bi-graph-up-arrow"></i> Ver Movimientos
        </a>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Funcionalidad de búsqueda en tiempo real
document.getElementById('searchInput').addEventListener('keyup', function() {
    const searchTerm = this.value.toLowerCase();
    const tableRows = document.querySelectorAll('#stockTable tbody tr');
    
    tableRows.forEach(row => {
        const text = row.textContent.toLowerCase();
        if (text.includes(searchTerm)) {
            row.style.display = '';
        } else {
            row.style.display = 'none';
        }
    });
});

// Animación de entrada para las tarjetas
document.addEventListener('DOMContentLoaded', function() {
    const cards = document.querySelectorAll('.stat-card');
    cards.forEach((card, index) => {
        card.style.opacity = '0';
        card.style.transform = 'translateY(20px)';
        setTimeout(() => {
            card.style.transition = 'all 0.5s ease';
            card.style.opacity = '1';
            card.style.transform = 'translateY(0)';
        }, index * 100);
    });
});
</script>
</body>
</html>
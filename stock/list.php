<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/paginacion.php';
require_login();

// El operador consulta el stock desde su propio panel (sin menús de administración)
if ((int) ($_SESSION['rol_id'] ?? 0) === 1) {
    $qs = $_GET;
    header('Location: /operador/consulta.php' . ($qs ? '?' . http_build_query($qs) : ''));
    exit;
}

// Reservas pendientes con signo real (salidas, ajustes -, transferencias origen)
$signo_reserva = movimientos_signo_sql('m');

$clientes_filtro  = $pdo->query("SELECT id, razon_social, ruc, nombre_fantasia FROM clientes ORDER BY razon_social")->fetchAll(PDO::FETCH_ASSOC);
$depositos_filtro = $pdo->query("SELECT id, nombre FROM depositos ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);
$lugares_filtro   = $pdo->query("SELECT l.id, l.codigo, l.deposito_id, d.nombre AS deposito FROM lugares l LEFT JOIN depositos d ON l.deposito_id = d.id ORDER BY d.nombre, l.codigo")->fetchAll(PDO::FETCH_ASSOC);

$q           = trim($_GET['q'] ?? '');
$f_cliente   = isset($_GET['cliente_id']) && ctype_digit((string)$_GET['cliente_id']) ? intval($_GET['cliente_id']) : 0;
$f_deposito  = isset($_GET['deposito_id']) && ctype_digit((string)$_GET['deposito_id']) ? intval($_GET['deposito_id']) : 0;
$f_lugar     = isset($_GET['lugar_id']) && ctype_digit((string)$_GET['lugar_id']) ? intval($_GET['lugar_id']) : 0;
$f_venc      = trim($_GET['estado_venc'] ?? '');

$conds = [];
$params = [];
if ($q !== '') {
    $like = "%{$q}%";
    $conds[] = "(p.descripcion LIKE ? OR p.codigo LIKE ? OR s.lote LIKE ? OR c.razon_social LIKE ? OR c.nombre_fantasia LIKE ? OR d.nombre LIKE ? OR l.codigo LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like, $like, $like);
}
if ($f_cliente > 0) {
    $conds[] = "s.cliente_id = ?";
    $params[] = $f_cliente;
}
if ($f_deposito > 0) {
    $conds[] = "l.deposito_id = ?";
    $params[] = $f_deposito;
}
if ($f_lugar > 0) {
    $conds[] = "s.lugar_id = ?";
    $params[] = $f_lugar;
}
$hoy_iso = date('Y-m-d');
$prox_30_iso = date('Y-m-d', strtotime('+30 days'));
if ($f_venc === 'vencido') {
    $conds[] = "(s.fecha_vencimiento IS NOT NULL AND s.fecha_vencimiento < ?)";
    $params[] = $hoy_iso;
} elseif ($f_venc === 'proximo') {
    $conds[] = "(s.fecha_vencimiento IS NOT NULL AND s.fecha_vencimiento >= ? AND s.fecha_vencimiento <= ?)";
    $params[] = $hoy_iso;
    $params[] = $prox_30_iso;
} elseif ($f_venc === 'vigente') {
    $conds[] = "(s.fecha_vencimiento IS NOT NULL AND s.fecha_vencimiento > ?)";
    $params[] = $prox_30_iso;
} elseif ($f_venc === 'sin_venc') {
    $conds[] = "s.fecha_vencimiento IS NULL";
}
$where_sql = $conds ? ('WHERE ' . implode(' AND ', $conds)) : '';

$sql_select = "SELECT s.*,
    p.descripcion AS producto,
    p.unidad AS producto_unidad,
    c.razon_social AS cliente,
    l.codigo AS lugar_codigo,
    d.nombre AS deposito,
    s.fecha_vencimiento,
    s.lote,
    s.cantidad,
    -- Calcular salidas/reservas pendientes por lote (con signo real)
    COALESCE((
        SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
        FROM movimientos_stock m
        WHERE m.stock_id = s.id
        AND m.estado IN ('pendiente', 'revisado_operario')
        AND {$signo_reserva} = -1
    ), 0) AS salidas_pendientes,
    -- Stock disponible real
    s.cantidad - COALESCE((
        SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
        FROM movimientos_stock m
        WHERE m.stock_id = s.id
        AND m.estado IN ('pendiente', 'revisado_operario')
        AND {$signo_reserva} = -1
    ), 0) AS stock_disponible";

$sql_from_where = "FROM stock s
    LEFT JOIN productos p ON s.producto_id = p.id
    LEFT JOIN clientes c ON s.cliente_id = c.id
    LEFT JOIN lugares l ON s.lugar_id = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    {$where_sql}
    ORDER BY d.nombre, l.codigo, p.descripcion";

$pag = paginar_query($pdo, $sql_select, $sql_from_where, $params, 25);

// Estadísticas sobre el conjunto completo (sin límite ni paginación)
$stmt_stats = $pdo->prepare("
    SELECT s.cantidad, s.fecha_vencimiento, d.nombre AS deposito
    FROM stock s
    LEFT JOIN productos p ON s.producto_id = p.id
    LEFT JOIN clientes c ON s.cliente_id = c.id
    LEFT JOIN lugares l ON s.lugar_id = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    {$where_sql}
");
$stmt_stats->execute($params);
$stock_stats = $stmt_stats->fetchAll();

// Calcular estadísticas
$total_items = count($stock_stats);
$total_quantity = array_sum(array_column($stock_stats, 'cantidad'));

// Productos próximos a vencer (30 días)
$proximos_vencer = 0;
$productos_bajo_stock = 0;
$fecha_limite = date('Y-m-d', strtotime('+30 days'));

foreach ($stock_stats as $item) {
    if ($item['fecha_vencimiento'] && $item['fecha_vencimiento'] <= $fecha_limite) {
        $proximos_vencer++;
    }
    if ($item['cantidad'] < LOW_STOCK_THRESHOLD) { // Consideramos bajo stock menos de LOW_STOCK_THRESHOLD unidades
        $productos_bajo_stock++;
    }
}

// Agrupar por depósito para estadísticas
$depositos = [];
foreach ($stock_stats as $item) {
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
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'almacen'); ?>

<div class="main-container">
    <!-- Header Section -->
    <div class="header-section">
        <div class="d-flex justify-content-between align-items-center flex-wrap">
            <h1 class="header-title">
                <i class="bi bi-clipboard-data"></i>
                Control de Stock Actual
            </h1>
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="btn btn-outline-light btn-sm rounded-pill px-3 shadow-sm" onclick="toggleStockFullscreen()" id="btnStockFullscreen">
                    <i class="bi bi-arrows-fullscreen me-1"></i> <span id="btnStockFullscreenText">Pantalla Completa</span>
                </button>
                <a href="../clientes/list.php" class="btn btn-success">
                    <i class="bi bi-plus-circle"></i> Clientes
                </a>
            </div>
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

    <!-- Search & Quick Filters -->
    <div class="bg-white p-3 rounded-4 shadow-sm border mb-4">
        <form method="get" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small text-muted mb-1">Buscar (Producto / Código / Lote)</label>
                <input type="text" id="searchInput" name="q" value="<?= htmlspecialchars($q) ?>" class="form-control form-control-sm" placeholder="Texto, código o lote...">
            </div>
            <div class="col-md-3 position-relative">
                <label class="form-label small text-muted mb-1">Empresa / Cliente</label>
                <?php
                    $cliente_sel_nombre = '';
                    if ($f_cliente > 0) {
                        foreach ($clientes_filtro as $cf) {
                            if ((int)$cf['id'] === $f_cliente) {
                                $cliente_sel_nombre = $cf['razon_social'];
                                break;
                            }
                        }
                    }
                ?>
                <div class="input-group input-group-sm">
                    <input type="text" id="clienteSearchInput" class="form-control form-control-sm"
                           value="<?= htmlspecialchars($cliente_sel_nombre) ?>"
                           placeholder="Escribí para elegir empresa..." autocomplete="off">
                    <?php if ($f_cliente > 0): ?>
                        <button type="button" id="clearClienteBtn" class="btn btn-outline-secondary" title="Quitar empresa">&times;</button>
                    <?php endif; ?>
                </div>
                <input type="hidden" name="cliente_id" id="clienteIdHidden" value="<?= $f_cliente > 0 ? $f_cliente : '' ?>">
                <div id="clienteDropdown" class="list-group position-absolute w-100 shadow-lg" style="z-index: 1050; max-height: 240px; overflow-y: auto; display: none;"></div>
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-1">Depósito</label>
                <select name="deposito_id" class="form-select form-select-sm">
                    <option value="">Todos</option>
                    <?php foreach ($depositos_filtro as $df): ?>
                        <option value="<?= $df['id'] ?>" <?= $f_deposito == $df['id'] ? 'selected' : '' ?>><?= htmlspecialchars($df['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-1">Ubicación</label>
                <select name="lugar_id" class="form-select form-select-sm">
                    <option value="">Todas</option>
                    <?php foreach ($lugares_filtro as $lf): ?>
                        <option value="<?= $lf['id'] ?>" <?= $f_lugar == $lf['id'] ? 'selected' : '' ?>><?= htmlspecialchars(($lf['deposito'] ? $lf['deposito'] . ' - ' : '') . $lf['codigo']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-1">Vencimiento</label>
                <select name="estado_venc" class="form-select form-select-sm">
                    <option value="">Todos</option>
                    <option value="vencido" <?= $f_venc === 'vencido' ? 'selected' : '' ?>>Vencidos</option>
                    <option value="proximo" <?= $f_venc === 'proximo' ? 'selected' : '' ?>>Próximos 30 días</option>
                    <option value="vigente" <?= $f_venc === 'vigente' ? 'selected' : '' ?>>Vigentes (&gt;30d)</option>
                    <option value="sin_venc" <?= $f_venc === 'sin_venc' ? 'selected' : '' ?>>Sin vencimiento</option>
                </select>
            </div>
            <div class="col-12 d-flex justify-content-end gap-2 mt-2">
                <button type="submit" class="btn btn-primary btn-sm px-3">
                    <i class="bi bi-funnel me-1"></i> Filtrar
                </button>
                <?php if ($q !== '' || $f_cliente > 0 || $f_deposito > 0 || $f_lugar > 0 || $f_venc !== ''): ?>
                    <a href="list.php" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-x-lg me-1"></i> Limpiar
                    </a>
                <?php endif; ?>
            </div>
        </form>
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
                        <th>Saldo</th>
                        <th>Pendientes</th>
                        <th>Disponible</th>
                        <th>Ingreso</th>
                        <th>Vencimiento</th>
                        <th>Lote</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($pag['datos'] as $s): 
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
                        <td>
                            <?= htmlspecialchars($s['producto'] ?? '') ?>
                            <?php if (!empty($s['producto_unidad'])): ?>
                                <span class="badge bg-light text-dark border ms-1" title="Unidad de presentación">
                                    <?= htmlspecialchars($s['producto_unidad']) ?>
                                </span>
                            <?php endif; ?>
                        </td>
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
                <?php if ($pag['total'] === 0): ?>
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
        <?php render_paginacion($pag); ?>
    </div>

    <div class="mt-4 d-flex gap-2 flex-wrap">
        <a href="/reportes/reportemov.php" class="btn btn-outline-primary">
            <i class="bi bi-graph-up-arrow"></i> Ver Movimientos
        </a>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Buscador autocompletado de Empresas / Clientes para filtrar Control de Stock
const STOCK_CLIENTES = <?= json_encode($clientes_filtro, JSON_UNESCAPED_UNICODE) ?>;
(function() {
    const inp = document.getElementById('clienteSearchInput');
    const hid = document.getElementById('clienteIdHidden');
    const dd  = document.getElementById('clienteDropdown');
    const clearBtn = document.getElementById('clearClienteBtn');
    if (!inp || !hid || !dd) return;

    function renderClientes(term) {
        const q = term.trim().toLowerCase();
        const matches = STOCK_CLIENTES.filter(c => {
            if (!q) return true;
            return (c.razon_social || '').toLowerCase().includes(q)
                || (c.nombre_fantasia || '').toLowerCase().includes(q)
                || (c.ruc || '').toLowerCase().includes(q);
        }).slice(0, 20);

        dd.innerHTML = '';
        if (matches.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'list-group-item text-muted small';
            empty.textContent = 'No se encontraron empresas.';
            dd.appendChild(empty);
        } else {
            matches.forEach(c => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'list-group-item list-group-item-action py-2 px-3 small';
                const extra = c.ruc ? ` <span class="text-muted">(${c.ruc})</span>` : '';
                btn.innerHTML = `<strong>${c.razon_social}</strong>${extra}`;
                btn.addEventListener('click', () => {
                    inp.value = c.razon_social;
                    hid.value = c.id;
                    dd.style.display = 'none';
                    inp.form.submit();
                });
                dd.appendChild(btn);
            });
        }
        dd.style.display = 'block';
    }

    inp.addEventListener('focus', () => renderClientes(inp.value));
    inp.addEventListener('input', () => {
        if (!inp.value.trim()) hid.value = '';
        renderClientes(inp.value);
    });
    if (clearBtn) {
        clearBtn.addEventListener('click', () => {
            inp.value = '';
            hid.value = '';
            inp.form.submit();
        });
    }
    document.addEventListener('click', (e) => {
        if (!dd.contains(e.target) && e.target !== inp) {
            dd.style.display = 'none';
        }
    });
})();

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
<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php'; // Corregido para que apunte al archivo correcto
require_once __DIR__.'/../includes/paginacion.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_permission('reportes.mayores.ver', $pdo);
asegurar_permisos_movimientos($pdo);

$completo = isset($_GET['completo']);
$empresa = $pdo->query("SELECT valor FROM configuracion WHERE clave = 'nombre_empresa' LIMIT 1")->fetchColumn() ?: 'MultiStock';
$qsCompleto = http_build_query(array_merge($_GET, ['completo' => 1]));
$qsVolver = http_build_query(array_diff_key($_GET, ['completo' => 1]));
$urlVolver = 'mayores.php' . ($qsVolver !== '' ? '?' . $qsVolver : '');

if (!function_exists('formatearVolumen')) {
    function formatearVolumen($numero) {
        $numero = (float)$numero;
        if ($numero == 0) return '0';
        if ($numero == round($numero)) {
            return number_format($numero, 0);
        }
        $formatted = number_format($numero, 4, '.', '');
        return rtrim(rtrim($formatted, '0'), '.');
    }
}

$productos = $pdo->query("SELECT id, descripcion FROM productos ORDER BY descripcion")->fetchAll();
$clientes = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();

// Parámetros de filtro
$cliente_id = $_GET['cliente_id'] ?? '';
$producto_id = $_GET['producto_id'] ?? '';
$fecha_desde = $_GET['fecha_desde'] ?? date('Y-m-01'); // Primer día del mes
$fecha_hasta = $_GET['fecha_hasta'] ?? date('Y-m-d'); // Hoy

// Construir consulta con filtros
$where = ["m.fecha BETWEEN ? AND ?"];
$params = [$fecha_desde . ' 00:00:00', $fecha_hasta . ' 23:59:59'];

if (!empty($cliente_id)) {
    $where[] = "m.cliente_id = ?";
    $params[] = intval($cliente_id);
}

if (!empty($producto_id)) {
    $where[] = "m.producto_id = ?";
    $params[] = intval($producto_id);
}

// Paginación por CLIENTE (así no se cortan los saldos acumulados ni los subtotales)
$clientesBase = "
    SELECT c.id AS cliente_id,
           COALESCE(c.razon_social, 'Sin cliente') AS cliente,
           COUNT(*) AS movimientos
    FROM movimientos_stock m
    LEFT JOIN clientes c ON m.cliente_id = c.id
    WHERE " . implode(' AND ', $where) . "
      AND (m.estado IS NULL OR m.estado NOT IN ('pendiente', 'revisado_operario', 'rechazado'))
    GROUP BY c.id, c.razon_social
";
if ($completo) {
    // Modo "reporte completo": todos los clientes, sin paginación (para imprimir/PDF)
    $stmtClientes = $pdo->prepare($clientesBase);
    $stmtClientes->execute($params);
    $clientesPagina = $stmtClientes->fetchAll(PDO::FETCH_ASSOC);
    $pagClientes = [
        'datos' => $clientesPagina,
        'total' => count($clientesPagina),
        'pagina' => 1,
        'paginas' => 1,
        'por_pagina' => max(1, count($clientesPagina)),
        'offset' => 0,
    ];
    $wherePagina = $where;
    $paramsPagina = $params;
} else {
    $pagClientes = paginar_query($pdo, "SELECT *", "FROM ({$clientesBase}) t ORDER BY t.cliente", $params, 10);
    $clientesPagina = $pagClientes['datos'];

    $wherePagina = $where;
    $paramsPagina = $params;
    $idsClientes = [];
    $conClientesNulos = false;
    foreach ($clientesPagina as $cp) {
        if ($cp['cliente_id'] === null) {
            $conClientesNulos = true;
        } else {
            $idsClientes[] = (int) $cp['cliente_id'];
        }
    }
    $condClientes = [];
    if ($idsClientes) {
        $phClientes = implode(',', array_fill(0, count($idsClientes), '?'));
        $condClientes[] = "m.cliente_id IN ({$phClientes})";
        $paramsPagina = array_merge($paramsPagina, $idsClientes);
    }
    if ($conClientesNulos) {
        $condClientes[] = "m.cliente_id IS NULL";
    }
    $wherePagina[] = '(' . ($condClientes ? implode(' OR ', $condClientes) : '1=0') . ')';
}

// Consulta principal para obtener los movimientos
$sql = "
SELECT 
    m.id,
    m.fecha,
    m.tipo,
    m.cantidad,
    m.observaciones,
    m.estado,
    m.cantidad_revisada,
    m.tercero_id,
    m.grupo_operacion,
    p.codigo as producto_codigo,
    p.descripcion as producto_descripcion,
    p.precio as costo_unitario,
    p.volumen as volumen_unitario,
    c.razon_social as cliente,
    c.nombre_fantasia,
    l.codigo as lugar_codigo,
    d.nombre as deposito,
    s.lote,
    s.fecha_vencimiento,
    u.nombre as usuario_nombre,
    -- Información de remitos
    r.numero_remito,
    r.condiciones_entrega,
    r.estado AS estado_remito,
    -- Información de terceros
    t.nombre as tercero_nombre,
    t.apellido as tercero_apellido,
    t.email as tercero_email,
    t.celular as tercero_celular,
    -- Número de documento (remito si existe, sino DOC-ID)
    COALESCE(r.numero_remito, CONCAT('DOC-', LPAD(m.id, 6, '0'))) AS numero_documento
FROM movimientos_stock m
LEFT JOIN productos p ON m.producto_id = p.id
LEFT JOIN clientes c ON m.cliente_id = c.id
LEFT JOIN stock s ON m.stock_id = s.id
LEFT JOIN lugares l ON COALESCE(m.lugar_id, s.lugar_id) = l.id
LEFT JOIN depositos d ON l.deposito_id = d.id
LEFT JOIN usuarios u ON m.usuario_id = u.id
LEFT JOIN remitos r ON m.grupo_operacion = r.grupo_operacion
LEFT JOIN terceros t ON m.tercero_id = t.id
WHERE " . implode(' AND ', $wherePagina) . "
    AND (m.estado IS NULL OR m.estado NOT IN ('pendiente', 'revisado_operario', 'rechazado'))
ORDER BY c.razon_social, p.descripcion, m.fecha ASC, m.id ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($paramsPagina);
$movimientos = $stmt->fetchAll();

// Saldo inicial: impacto canónico de movimientos aprobados anteriores a fecha_desde
$where_inicial = ["m.fecha < ?", "(m.estado IS NULL OR m.estado NOT IN ('pendiente', 'revisado_operario', 'rechazado'))"];
$params_inicial = [$fecha_desde . ' 00:00:00'];

if (!empty($cliente_id)) {
    $where_inicial[] = "m.cliente_id = ?";
    $params_inicial[] = intval($cliente_id);
}
if (!empty($producto_id)) {
    $where_inicial[] = "m.producto_id = ?";
    $params_inicial[] = intval($producto_id);
}

$sql_saldo_inicial = "
SELECT COALESCE(SUM(
    CASE
        WHEN m.tipo='entrada' THEN COALESCE(m.cantidad_revisada, m.cantidad)
        WHEN m.tipo='salida' THEN -COALESCE(m.cantidad_revisada, m.cantidad)
        WHEN m.tipo='ajuste' AND m.observaciones LIKE '%(Ajuste -)%' THEN -COALESCE(m.cantidad_revisada, m.cantidad)
        WHEN m.tipo='ajuste' AND m.observaciones LIKE '%Conteo de inventario%' AND m.cantidad < 0 THEN -ABS(COALESCE(m.cantidad_revisada, m.cantidad))
        WHEN m.tipo='ajuste' THEN COALESCE(m.cantidad_revisada, m.cantidad)
        WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Salida de origen%' OR m.observaciones LIKE '%Traslado Origen%') THEN -COALESCE(m.cantidad_revisada, m.cantidad)
        WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Entrada en destino%' OR m.observaciones LIKE '%Traslado Destino%') THEN COALESCE(m.cantidad_revisada, m.cantidad)
        ELSE 0 END
), 0) AS saldo_inicial
FROM movimientos_stock m
WHERE " . implode(' AND ', $where_inicial);

$stmt_inicial = $pdo->prepare($sql_saldo_inicial);
$stmt_inicial->execute($params_inicial);
$saldo_inicial = (float)($stmt_inicial->fetchColumn() ?: 0);

// Calcular saldos acumulados por producto-cliente
$saldos = [];
$saldos_volumen = [];
$movimientos_procesados = [];

foreach ($movimientos as $mov) {
    $key = $mov['cliente'] . '|' . $mov['producto_descripcion'];
    
    if (!isset($saldos[$key])) {
        $saldos[$key] = 0;
    }
    if (!isset($saldos_volumen[$key])) {
        $saldos_volumen[$key] = 0;
    }
    
    // Usar cantidad_revisada si está disponible, sino cantidad original
    $cantidad_efectiva = (float)($mov['cantidad_revisada'] ?? $mov['cantidad']);
    if ($mov['tipo'] === 'ajuste') {
        $observaciones_ajuste = (string)($mov['observaciones'] ?? '');
        if (strpos($observaciones_ajuste, '(Ajuste -)') !== false) {
            $cantidad_efectiva = -$cantidad_efectiva;
        } elseif (strpos($observaciones_ajuste, 'Conteo de inventario') !== false && (float)$mov['cantidad'] < 0) {
            $cantidad_efectiva = -abs($cantidad_efectiva);
        }
    }
    $volumen_unitario = (float)($mov['volumen_unitario'] ?? 0);
    $costo_unitario = (float)($mov['costo_unitario'] ?? 0);
    
    // Inicializar variables para cada movimiento
    $entrada = 0;
    $salida = 0;
    $volumen_entrada = 0;
    $volumen_salida = 0;
    
    // Calcular el movimiento según el tipo
    // IMPORTANTE: Entradas suman (+), Salidas restan (-)
    switch ($mov['tipo']) {
        case 'entrada':
            $entrada = $cantidad_efectiva;
            $volumen_entrada = $cantidad_efectiva * $volumen_unitario;
            $saldos[$key] += $cantidad_efectiva;
            $saldos_volumen[$key] += $volumen_entrada;
            break;

        case 'salida':
            $salida = $cantidad_efectiva;
            $volumen_salida = $cantidad_efectiva * $volumen_unitario;
            $saldos[$key] -= $cantidad_efectiva;
            $saldos_volumen[$key] -= $volumen_salida;
            break;

        case 'transferencia':
            $observaciones_transf = (string)($mov['observaciones'] ?? '');
            if (strpos($observaciones_transf, 'Salida de origen') !== false || strpos($observaciones_transf, 'Traslado Origen') !== false) {
                // Pierna origen: se comporta como salida
                $salida = $cantidad_efectiva;
                $volumen_salida = $cantidad_efectiva * $volumen_unitario;
                $saldos[$key] -= $cantidad_efectiva;
                $saldos_volumen[$key] -= $volumen_salida;
            } elseif (strpos($observaciones_transf, 'Entrada en destino') !== false || strpos($observaciones_transf, 'Traslado Destino') !== false) {
                // Pierna destino: se comporta como entrada
                $entrada = $cantidad_efectiva;
                $volumen_entrada = $cantidad_efectiva * $volumen_unitario;
                $saldos[$key] += $cantidad_efectiva;
                $saldos_volumen[$key] += $volumen_entrada;
            }
            // Otra transferencia: sin efecto (0)
            break;

        case 'ajuste':
            if ($cantidad_efectiva > 0) {
                $entrada = $cantidad_efectiva;
                $volumen_entrada = $cantidad_efectiva * $volumen_unitario;
            } else if ($cantidad_efectiva < 0) {
                $salida = abs($cantidad_efectiva);
                $volumen_salida = abs($cantidad_efectiva) * $volumen_unitario;
            }
            // El saldo se actualiza con el valor real (positivo o negativo)
            $saldos[$key] += $cantidad_efectiva;
            $saldos_volumen[$key] += ($cantidad_efectiva * $volumen_unitario);
            break;
    }
    
    // Determinar tercero (quien se llevó o entregó la mercadería)
    $tercero = '';
    if (!empty($mov['tercero_nombre']) && !empty($mov['tercero_apellido'])) {
        $tercero = $mov['tercero_nombre'] . ' ' . $mov['tercero_apellido'];
        if (!empty($mov['tercero_celular'])) {
            $tercero .= ' (' . $mov['tercero_celular'] . ')';
        }
    } elseif ($mov['tipo'] == 'salida' || $mov['tipo'] == 'transferencia') {
        $tercero = $mov['observaciones'] ? 'Destino: ' . $mov['observaciones'] : 'Cliente: ' . $mov['cliente'];
    } else {
        $tercero = 'Proveedor/Origen: ' . ($mov['observaciones'] ?: 'Interno');
    }
    
    // Agregar datos calculados al movimiento
    $mov['entrada'] = $entrada;
    $mov['salida'] = $salida;
    $mov['volumen_entrada'] = $volumen_entrada;
    $mov['volumen_salida'] = $volumen_salida;
    $mov['saldo_acumulado'] = $saldos[$key];
    $mov['saldo_volumen_acumulado'] = $saldos_volumen[$key];
    $mov['costo_total'] = ($entrada - $salida) * $costo_unitario;
    $mov['tercero'] = $tercero;
    
    $movimientos_procesados[] = $mov;
}

// Totales globales (todo el filtro, no solo los clientes de la página)
$impactoSql = "CASE
    WHEN m.tipo='entrada' THEN COALESCE(m.cantidad_revisada, m.cantidad, 0)
    WHEN m.tipo='salida' THEN -COALESCE(m.cantidad_revisada, m.cantidad, 0)
    WHEN m.tipo='ajuste' AND m.observaciones LIKE '%(Ajuste -)%' THEN -COALESCE(m.cantidad_revisada, m.cantidad, 0)
    WHEN m.tipo='ajuste' AND m.observaciones LIKE '%Conteo de inventario%' AND m.cantidad < 0 THEN -ABS(COALESCE(m.cantidad_revisada, m.cantidad, 0))
    WHEN m.tipo='ajuste' THEN COALESCE(m.cantidad_revisada, m.cantidad, 0)
    WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Salida de origen%' OR m.observaciones LIKE '%Traslado Origen%') THEN -COALESCE(m.cantidad_revisada, m.cantidad, 0)
    WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Entrada en destino%' OR m.observaciones LIKE '%Traslado Destino%') THEN COALESCE(m.cantidad_revisada, m.cantidad, 0)
    ELSE 0 END";
$stmtTotales = $pdo->prepare("
    SELECT COUNT(*) AS total_movimientos,
           COALESCE(SUM(CASE WHEN ({$impactoSql}) > 0 THEN ({$impactoSql}) ELSE 0 END), 0) AS total_entradas,
           COALESCE(SUM(CASE WHEN ({$impactoSql}) < 0 THEN -({$impactoSql}) ELSE 0 END), 0) AS total_salidas,
           COALESCE(SUM(CASE WHEN ({$impactoSql}) > 0 THEN ({$impactoSql}) * COALESCE(p.volumen, 0) ELSE 0 END), 0) AS total_volumen_entradas,
           COALESCE(SUM(CASE WHEN ({$impactoSql}) < 0 THEN -({$impactoSql}) * COALESCE(p.volumen, 0) ELSE 0 END), 0) AS total_volumen_salidas,
           COALESCE(SUM(({$impactoSql}) * COALESCE(p.precio, 0)), 0) AS total_costo
    FROM movimientos_stock m
    LEFT JOIN productos p ON m.producto_id = p.id
    WHERE " . implode(' AND ', $where) . "
      AND (m.estado IS NULL OR m.estado NOT IN ('pendiente', 'revisado_operario', 'rechazado'))
");
$stmtTotales->execute($params);
$tot = $stmtTotales->fetch(PDO::FETCH_ASSOC) ?: [];
$total_entradas = (float)($tot['total_entradas'] ?? 0);
$total_salidas = (float)($tot['total_salidas'] ?? 0);
$total_volumen_entradas = (float)($tot['total_volumen_entradas'] ?? 0);
$total_volumen_salidas = (float)($tot['total_volumen_salidas'] ?? 0);
$total_costo = (float)($tot['total_costo'] ?? 0);

// Agrupar por cliente para mostrar subtotales
$movimientos_por_cliente = [];
foreach ($movimientos_procesados as $mov) {
    $cliente = $mov['cliente'];
    if (!isset($movimientos_por_cliente[$cliente])) {
        $movimientos_por_cliente[$cliente] = [];
    }
    $movimientos_por_cliente[$cliente][] = $mov;
}

// Calcular estadísticas para las cards (globales)
$total_movimientos = (int)($tot['total_movimientos'] ?? count($movimientos_procesados));
$clientes_activos = (int)$pagClientes['total'];
$saldo_total_unidades = $total_entradas - $total_salidas;
$saldo_total_volumen = $total_volumen_entradas - $total_volumen_salidas;
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reporte de Mayores por Cliente - MultiStock Manager</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/mayores.css">
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'reportes'); ?>

<div class="container-fluid px-4 py-3">
    <div class="print-only mb-3">
        <h4 class="mb-1"><?= htmlspecialchars($empresa) ?> — Reporte de Mayores</h4>
        <div class="small">
            Período: <?= date('d/m/Y', strtotime($fecha_desde)) ?> al <?= date('d/m/Y', strtotime($fecha_hasta)) ?>
            · Generado: <?= date('d/m/Y H:i') ?>
            · Clientes: <?= count($clientesPagina) ?>
            · Movimientos: <?= number_format($total_movimientos) ?>
        </div>
    </div>

    <!-- Header -->
    <div class="header-card p-4">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <h1 class="mb-0 fw-bold">
                    <i class="bi bi-journal-text me-2"></i>
                    Reporte de Mayores por Cliente
                </h1>
                <p class="mb-0 opacity-75">Detalle de movimientos de inventario por cliente</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <button onclick="exportarExcel()" class="btn btn-excel btn-modern">
                    <i class="bi bi-file-earmark-excel me-2"></i>Exportar Excel
                </button>
                <?php if ($completo): ?>
                    <button onclick="window.print()" class="btn btn-light btn-modern">
                        <i class="bi bi-printer me-2"></i>Imprimir / PDF
                    </button>
                    <a href="<?= htmlspecialchars($urlVolver) ?>" class="btn btn-outline-light btn-modern">
                        <i class="bi bi-arrow-left me-2"></i>Volver
                    </a>
                <?php else: ?>
                    <a href="?<?= htmlspecialchars($qsCompleto) ?>" class="btn btn-light btn-modern">
                        <i class="bi bi-printer me-2"></i>Imprimir todo
                    </a>
                    <a href="mayores.php?completo=1&fecha_desde=2000-01-01&fecha_hasta=<?= date('Y-m-d') ?>"
                       class="btn btn-outline-light btn-modern"
                       onclick="return confirm('Esto incluye TODO el historial y puede tardar. ¿Continuar?');">
                        <i class="bi bi-calendar-range me-2"></i>Histórico completo
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($completo): ?>
    <div class="alert alert-info no-print d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <strong>Reporte completo</strong> — <?= count($clientesPagina) ?> clientes, <?= number_format($total_movimientos) ?> movimientos.
        </div>
        <div class="small">Usá <strong>Imprimir / PDF</strong> y elegí “Guardar como PDF”, o <strong>Exportar Excel</strong>.</div>
    </div>
    <?php endif; ?>

    <!-- Stats Cards -->
    <div class="row g-3 mb-4">
        <div class="col">
            <div class="card stats-card primary text-white h-100 position-relative animate-in">
                <div class="card-body p-3">
                    <div class="stats-number"><?= number_format($total_movimientos) ?></div>
                    <div class="stats-label">Total Movimientos</div>
                    <i class="bi bi-arrow-left-right stats-icon"></i>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card stats-card success text-white h-100 position-relative animate-in">
                <div class="card-body p-3">
                    <div class="stats-number"><?= number_format($saldo_total_unidades) ?></div>
                    <div class="stats-label">Saldo Total (Unidades)</div>
                    <i class="bi bi-boxes stats-icon"></i>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card stats-card warning text-white h-100 position-relative animate-in">
                <div class="card-body p-3">
                    <div class="stats-number"><?= formatearVolumen($saldo_total_volumen) ?></div>
                    <div class="stats-label">Saldo Total (Volumen)</div>
                    <i class="bi bi-stack stats-icon"></i>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card stats-card info text-white h-100 position-relative animate-in">
                <div class="card-body p-3">
                    <div class="stats-number"><?= $clientes_activos ?></div>
                    <div class="stats-label">Clientes Activos</div>
                    <i class="bi bi-people stats-icon"></i>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card stats-card danger text-white h-100 position-relative animate-in">
                <div class="card-body p-3">
                    <div class="stats-number">
                        <?= ($total_costo < 0 ? '-$' . number_format(abs($total_costo), 2) : '$' . number_format($total_costo, 2)) ?>
                    </div>
                    <div class="stats-label">Monto Total General</div>
                    <i class="bi bi-cash-coin stats-icon"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Filtros -->
    <div class="card filter-card mb-4">
        <div class="card-body p-4">
            <form method="get" class="row g-3 align-items-end">
                <div class="col-md-2">
                    <label class="form-label fw-semibold">
                        <i class="bi bi-calendar me-1"></i>Fecha desde
                    </label>
                    <input type="date" name="fecha_desde" class="form-control search-box" value="<?= htmlspecialchars($fecha_desde) ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold">
                        <i class="bi bi-calendar-check me-1"></i>Fecha hasta
                    </label>
                    <input type="date" name="fecha_hasta" class="form-control search-box" value="<?= htmlspecialchars($fecha_hasta) ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">
                        <i class="bi bi-person-badge me-1"></i>Cliente
                    </label>
                    <select name="cliente_id" class="form-select search-box">
                        <option value="">Todos los clientes</option>
                        <?php foreach($clientes as $c): ?>
                            <option value="<?= $c['id'] ?>"<?= ($cliente_id == $c['id']) ? ' selected' : '' ?>>
                                <?= htmlspecialchars($c['razon_social']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">
                        <i class="bi bi-box me-1"></i>Producto
                    </label>
                    <select name="producto_id" class="form-select search-box">
                        <option value="">Todos los productos</option>
                        <?php foreach($productos as $p): ?>
                            <option value="<?= $p['id'] ?>"<?= ($producto_id == $p['id']) ? ' selected' : '' ?>>
                                <?= htmlspecialchars($p['descripcion']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary-modern btn-modern w-100">
                        <i class="bi bi-funnel me-2"></i>Filtrar
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Tabla de Movimientos -->
    <div class="card table-card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-modern" id="mayoresTable">
                    <thead>
                        <tr>
                            <th>Fecha</th>
                            <th>Documento/Remito</th>
                            <th>Producto</th>
                            <th>Tipo</th>
                            <th>Tercero/Observaciones</th>
                            <th>Entrada</th>
                            <th>Salida</th>
                            <th>Saldo</th>
                            <th>Vol. Entrada</th>
                            <th>Vol. Salida</th>
                            <th>Vol. Saldo</th>
                            <th>Costo Unit.</th>
                            <th>Costo Total</th>
                            <th>Ubicación</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php $clase_saldo_inicial = $saldo_inicial > 0 ? 'saldo-positivo' : ($saldo_inicial < 0 ? 'saldo-negativo' : 'saldo-cero'); ?>
                    <tr>
                        <td colspan="7" class="text-end fw-bold">
                            SALDO INICIAL (al <?= htmlspecialchars(date('d/m/Y', strtotime($fecha_desde))) ?>):
                        </td>
                        <td>
                            <span class="<?= $clase_saldo_inicial ?>"><?= number_format($saldo_inicial, 2) ?></span>
                        </td>
                        <td colspan="3"></td>
                        <td colspan="2"></td>
                        <td></td>
                    </tr>
                    <?php if (count($movimientos_procesados) > 0): ?>
                        <?php foreach ($movimientos_por_cliente as $cliente => $movs_cliente): ?>
                            <!-- Header del Cliente -->
                            <tr class="cliente-header">
                                <td colspan="14" class="fw-bold">
                                    <i class="bi bi-person-circle me-2"></i>
                                    CLIENTE: <?= htmlspecialchars($cliente) ?>
                                    <small class="opacity-75">(<?= count($movs_cliente) ?> movimientos)</small>
                                </td>
                            </tr>
                            
                            <?php 
                            $subtotal_entradas = 0;
                            $subtotal_salidas = 0;
                            $subtotal_vol_entradas = 0;
                            $subtotal_vol_salidas = 0;
                            $subtotal_costo = 0;
                            ?>
                            
                            <?php foreach ($movs_cliente as $mov): ?>
                                <?php
                                $subtotal_entradas += $mov['entrada'];
                                $subtotal_salidas += $mov['salida'];
                                $subtotal_vol_entradas += $mov['volumen_entrada'];
                                $subtotal_vol_salidas += $mov['volumen_salida'];
                                $subtotal_costo += $mov['costo_total'];
                                
                                // Determinar clase CSS para el saldo
                                $saldo = $mov['saldo_acumulado'];
                                $clase_saldo = $saldo > 0 ? 'saldo-positivo' : ($saldo < 0 ? 'saldo-negativo' : 'saldo-cero');
                                ?>
                                <tr>
                                    <td><?= date('d/m/Y H:i', strtotime($mov['fecha'])) ?></td>
                                    <td>
                                        <div class="documento-ref">
                                            <?= htmlspecialchars($mov['numero_documento']) ?>
                                        </div>
                                        <?php if (!empty($mov['numero_remito'])): ?>
                                            <div>
                                                <small class="text-primary fw-semibold">
                                                    <i class="bi bi-file-earmark-text me-1"></i>Remito: <?= htmlspecialchars($mov['numero_remito']) ?>
                                                </small>
                                                <?php if (!empty($mov['estado_remito'])): 
                                                    $st_r = strtolower($mov['estado_remito']);
                                                    $cls_r = 'bg-secondary';
                                                    if ($st_r === 'emitido') $cls_r = 'bg-primary';
                                                    elseif ($st_r === 'entregado') $cls_r = 'bg-success';
                                                    elseif ($st_r === 'borrador') $cls_r = 'bg-warning text-dark';
                                                    elseif ($st_r === 'anulado') $cls_r = 'bg-danger';
                                                ?>
                                                    <span class="badge <?= $cls_r ?> ms-1" style="font-size: 0.65rem;"><?= ucfirst($st_r) ?></span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if ($mov['estado'] == 'pendiente'): ?>
                                            <br><span class="badge bg-warning text-dark">Pendiente</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="fw-semibold"><?= htmlspecialchars($mov['producto_descripcion']) ?></div>
                                        <small class="text-muted"><?= htmlspecialchars($mov['producto_codigo']) ?></small>
                                    </td>
                                    <td>
                                        <span class="badge-tipo tipo-<?= $mov['tipo'] ?>">
                                            <?= ucfirst($mov['tipo']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div><?= htmlspecialchars($mov['tercero']) ?></div>
                                        <?php if (!empty($mov['condiciones_entrega'])): ?>
                                            <small class="text-info">
                                                <i class="bi bi-info-circle me-1"></i>
                                                <?= htmlspecialchars($mov['condiciones_entrega']) ?>
                                            </small>
                                        <?php endif; ?>
                                        <?php if (!empty($mov['observaciones']) && $mov['observaciones'] != $mov['condiciones_entrega']): ?>
                                            <br><small class="text-muted"><?= htmlspecialchars($mov['observaciones']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($mov['entrada'] > 0): ?>
                                            <span class="cantidad-positiva">+<?= number_format($mov['entrada'], 2) ?></span>
                                        <?php else: ?>
                                            <span class="cantidad-neutral">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($mov['salida'] > 0): ?>
                                            <span class="cantidad-negativa">-<?= number_format($mov['salida'], 2) ?></span>
                                        <?php else: ?>
                                            <span class="cantidad-neutral">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="<?= $clase_saldo ?>">
                                            <?= number_format($mov['saldo_acumulado'], 2) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($mov['volumen_entrada'] > 0): ?>
                                            <span class="cantidad-positiva">+<?= formatearVolumen($mov['volumen_entrada']) ?></span>
                                        <?php else: ?>
                                            <span class="cantidad-neutral">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($mov['volumen_salida'] > 0): ?>
                                            <span class="cantidad-negativa">-<?= formatearVolumen($mov['volumen_salida']) ?></span>
                                        <?php else: ?>
                                            <span class="cantidad-neutral">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= formatearVolumen($mov['saldo_volumen_acumulado']) ?>
                                    </td>
                                    <td>$<?= number_format($mov['costo_unitario'], 2) ?></td>
                                    <td>
                                        <?php if ($mov['costo_total'] > 0): ?>
                                            <span class="cantidad-positiva">+$<?= number_format($mov['costo_total'], 2) ?></span>
                                        <?php elseif ($mov['costo_total'] < 0): ?>
                                            <span class="cantidad-negativa">-$<?= number_format(abs($mov['costo_total']), 2) ?></span>
                                        <?php else: ?>
                                            <span class="cantidad-neutral">$0.00</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <small>
                                            <?= htmlspecialchars($mov['deposito']) ?> - 
                                            <?= htmlspecialchars($mov['lugar_codigo']) ?>
                                            <br><span class="text-muted">Lote: <?= htmlspecialchars($mov['lote'] ?: 'N/A') ?></span>
                                        </small>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            
                            <!-- Subtotal del Cliente -->
                            <tr class="subtotal-row">
                                <td colspan="5" class="text-end">
                                    <strong>SUBTOTAL <?= htmlspecialchars($cliente) ?>:</strong>
                                </td>
                                <td><strong>+<?= number_format($subtotal_entradas, 2) ?></strong></td>
                                <td><strong>-<?= number_format($subtotal_salidas, 2) ?></strong></td>
                                <td><strong><?= number_format($subtotal_entradas - $subtotal_salidas, 2) ?></strong></td>
                                <td><strong>+<?= formatearVolumen($subtotal_vol_entradas) ?></strong></td>
                                <td><strong>-<?= formatearVolumen($subtotal_vol_salidas) ?></strong></td>
                                <td><strong><?= formatearVolumen($subtotal_vol_entradas - $subtotal_vol_salidas) ?></strong></td>
                                <td></td>
                                <td><strong><?= ($subtotal_costo < 0 ? '-$' . number_format(abs($subtotal_costo), 2) : '$' . number_format($subtotal_costo, 2)) ?></strong></td>
                                <td></td>
                            </tr>
                        <?php endforeach; ?>
                        
                        <!-- Total General -->
                        <tr class="total-row">
                            <td colspan="5" class="text-end">
                                <strong><i class="bi bi-calculator me-2"></i>TOTAL GENERAL:</strong>
                            </td>
                            <td><strong>+<?= number_format($total_entradas, 2) ?></strong></td>
                            <td><strong>-<?= number_format($total_salidas, 2) ?></strong></td>
                            <td><strong><?= number_format($saldo_total_unidades, 2) ?></strong></td>
                            <td><strong>+<?= formatearVolumen($total_volumen_entradas) ?></strong></td>
                            <td><strong>-<?= formatearVolumen($total_volumen_salidas) ?></strong></td>
                            <td><strong><?= formatearVolumen($saldo_total_volumen) ?></strong></td>
                            <td></td>
                            <td><strong><?= ($total_costo < 0 ? '-$' . number_format(abs($total_costo), 2) : '$' . number_format($total_costo, 2)) ?></strong></td>
                            <td></td>
                        </tr>
                    <?php else: ?>
                        <tr>
                            <td colspan="14">
                                <div class="empty-state">
                                    <i class="bi bi-inbox"></i>
                                    <h5>No hay movimientos registrados</h5>
                                    <p class="text-muted">No se encontraron movimientos con los filtros aplicados.</p>
                                </div>
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="px-3 pb-3<?= $completo ? ' text-muted small' : '' ?>">
                <?php if ($completo): ?>
                    Reporte completo: <?= count($clientesPagina) ?> clientes, <?= number_format($total_movimientos) ?> movimientos.
                <?php else: ?>
                    <?php render_paginacion($pagClientes, 'clientes'); ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Resumen Final -->
    <?php if (count($movimientos_procesados) > 0): ?>
    <div class="row mt-4">
        <div class="col-md-6">
            <div class="card">
                <div class="card-header bg-primary text-white">
                    <h6 class="mb-0"><i class="bi bi-bar-chart me-2"></i>Resumen de Periodo</h6>
                </div>
                <div class="card-body">
                    <div class="row text-center">
                        <div class="col-4">
                            <div class="border-end">
                                <h4 class="text-success"><?= number_format($total_entradas, 0) ?></h4>
                                <small class="text-muted">Total Entradas</small>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="border-end">
                                <h4 class="text-danger"><?= number_format($total_salidas, 0) ?></h4>
                                <small class="text-muted">Total Salidas</small>
                            </div>
                        </div>
                        <div class="col-4">
                            <h4 class="<?= $saldo_total_unidades >= 0 ? 'text-success' : 'text-danger' ?>">
                                <?= number_format($saldo_total_unidades, 0) ?>
                            </h4>
                            <small class="text-muted">Saldo Neto</small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card">
                <div class="card-header bg-info text-white">
                    <h6 class="mb-0"><i class="bi bi-info-circle me-2"></i>Información del Reporte</h6>
                </div>
                <div class="card-body">
                    <p class="mb-2"><strong>Periodo:</strong> <?= date('d/m/Y', strtotime($fecha_desde)) ?> - <?= date('d/m/Y', strtotime($fecha_hasta)) ?></p>
                    <p class="mb-2"><strong>Generado:</strong> <?= date('d/m/Y H:i:s') ?></p>
                    <p class="mb-2"><strong>Total Movimientos:</strong> <?= number_format($total_movimientos) ?></p>
                    <p class="mb-0"><strong>Clientes Incluidos:</strong> <?= $clientes_activos ?></p>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Búsqueda -->
    <div class="row mt-4 mb-4 no-print">
        <div class="col-md-6">
            <div class="position-relative">
                <i class="bi bi-search position-absolute top-50 start-0 translate-middle-y ms-3 text-muted"></i>
                <input type="text" class="form-control search-box ps-5" placeholder="Buscar en la tabla..." id="searchInput">
            </div>
        </div>
        <div class="col-md-6 text-end">
            <small class="text-muted">
                Mostrando <?= count($movimientos_procesados) ?> movimientos
                <?php if (!empty($cliente_id) || !empty($producto_id)): ?>
                    (filtrados)
                <?php endif; ?>
            </small>
        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Búsqueda en tiempo real
    document.getElementById('searchInput').addEventListener('input', function() {
        const searchTerm = this.value.toLowerCase();
        const tableRows = document.querySelectorAll('#mayoresTable tbody tr');
        
        tableRows.forEach(row => {
            // No ocultar headers de cliente ni subtotales
            if (row.classList.contains('cliente-header') || 
                row.classList.contains('subtotal-row') || 
                row.classList.contains('total-row')) {
                return;
            }
            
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

        // Highlight de filas al hacer hover
        const tableRows = document.querySelectorAll('#mayoresTable tbody tr:not(.cliente-header):not(.subtotal-row):not(.total-row)');
        tableRows.forEach(row => {
            row.addEventListener('mouseenter', function() {
                this.style.backgroundColor = '#f8f9ff';
                this.style.transform = 'scale(1.01)';
            });
            
            row.addEventListener('mouseleave', function() {
                this.style.backgroundColor = '';
                this.style.transform = 'scale(1)';
            });
        });
    });

    // Función para exportar a Excel
    function exportarExcel() {
        // Obtener parámetros actuales de la URL
        const urlParams = new URLSearchParams(window.location.search);
        urlParams.set('export', 'excel');
        
        // Crear URL para exportación
        const exportUrl = '../exports/export_mayores_excel.php?' + urlParams.toString();
        
        // Crear enlace temporal y hacer clic
        const link = document.createElement('a');
        link.href = exportUrl;
        link.download = '';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        
        // Mostrar mensaje de confirmación
        const toast = document.createElement('div');
        toast.className = 'toast show position-fixed top-0 end-0 m-3';
        toast.style.zIndex = '9999';
        toast.innerHTML = `
            <div class="toast-header bg-success text-white">
                <i class="bi bi-check-circle me-2"></i>
                <strong class="me-auto">Exportación</strong>
                <button type="button" class="btn-close btn-close-white" onclick="this.parentElement.parentElement.remove()"></button>
            </div>
            <div class="toast-body">
                El archivo Excel se está descargando...
            </div>
        `;
        document.body.appendChild(toast);
        
        // Remover toast después de 3 segundos
        setTimeout(() => {
            if (document.body.contains(toast)) {
                toast.remove();
            }
        }, 3000);
    }

    // Mostrar/ocultar detalles de productos
    function toggleProductoDetalle(clienteId) {
        const rows = document.querySelectorAll(`[data-cliente="${clienteId}"]`);
        rows.forEach(row => {
            row.style.display = row.style.display === 'none' ? '' : 'none';
        });
    }
</script>
</body>
</html>
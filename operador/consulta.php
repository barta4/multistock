<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/paginacion.php';
require_operador();

// Reservas pendientes con signo real (salidas, ajustes -, transferencias origen)
$signo_reserva = movimientos_signo_sql('m');

$clientes_filtro = $pdo->query("SELECT id, razon_social, ruc, nombre_fantasia FROM clientes ORDER BY razon_social")->fetchAll(PDO::FETCH_ASSOC);

$q = trim($_GET['q'] ?? '');
$f_cliente = isset($_GET['cliente_id']) && ctype_digit((string)$_GET['cliente_id']) ? intval($_GET['cliente_id']) : 0;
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
    COALESCE((
        SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
        FROM movimientos_stock m
        WHERE m.stock_id = s.id
        AND m.estado IN ('pendiente', 'revisado_operario')
        AND {$signo_reserva} = -1
    ), 0) AS salidas_pendientes,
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
    SELECT s.cantidad, s.fecha_vencimiento
    FROM stock s
    LEFT JOIN productos p ON s.producto_id = p.id
    LEFT JOIN clientes c ON s.cliente_id = c.id
    LEFT JOIN lugares l ON s.lugar_id = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    {$where_sql}
");
$stmt_stats->execute($params);
$stock_stats = $stmt_stats->fetchAll();

$total_lotes = count($stock_stats);
$total_unidades = array_sum(array_column($stock_stats, 'cantidad'));
$fecha_limite = date('Y-m-d', strtotime('+30 days'));
$proximos_vencer = 0;
foreach ($stock_stats as $item) {
    if (!empty($item['fecha_vencimiento']) && $item['fecha_vencimiento'] <= $fecha_limite) {
        $proximos_vencer++;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Consulta de Stock - Operador</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/operador.css">
</head>
<body>
<?php require_once __DIR__.'/../includes/navbar.php'; render_navbar($pdo, 'almacen'); ?>

<div class="container-fluid pb-4">
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <h1 class="h4 mb-0"><i class="bi bi-search text-primary"></i> Consulta de Stock</h1>
        <a href="dashboard.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left"></i> Volver al panel
        </a>
    </div>

    <form method="get" class="card card-body shadow-sm border-0 rounded-4 mb-3">
        <div class="row g-2 align-items-end">
            <div class="col-12 col-md-5">
                <label for="q" class="form-label small text-muted mb-1">Buscar</label>
                <input type="text" id="q" name="q" class="form-control"
                       value="<?= htmlspecialchars($q) ?>"
                       placeholder="Producto, código, lote, depósito o lugar">
            </div>
            <div class="col-12 col-md-4 position-relative">
                <label for="clienteSearchInput" class="form-label small text-muted mb-1">Empresa / Cliente</label>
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
                <div class="input-group">
                    <input type="text" id="clienteSearchInput" class="form-control"
                           value="<?= htmlspecialchars($cliente_sel_nombre) ?>"
                           placeholder="Escribí para elegir empresa..." autocomplete="off">
                    <?php if ($f_cliente > 0): ?>
                        <button type="button" id="clearClienteBtn" class="btn btn-outline-secondary" title="Quitar empresa">&times;</button>
                    <?php endif; ?>
                </div>
                <input type="hidden" name="cliente_id" id="clienteIdHidden" value="<?= $f_cliente > 0 ? $f_cliente : '' ?>">
                <div id="clienteDropdown" class="list-group position-absolute w-100 shadow-lg" style="z-index: 1050; max-height: 240px; overflow-y: auto; display: none;"></div>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Buscar</button>
            </div>
            <?php if ($q !== '' || $f_cliente > 0): ?>
            <div class="col-auto">
                <a href="consulta.php" class="btn btn-outline-secondary">Limpiar</a>
            </div>
            <?php endif; ?>
        </div>
    </form>

    <div class="row g-2 mb-3">
        <div class="col-6 col-md-4">
            <div class="card border-0 shadow-sm rounded-4 text-center py-2">
                <small class="text-muted d-block">Lotes</small>
                <strong class="fs-5"><?= number_format($total_lotes, 0, ',', '.') ?></strong>
            </div>
        </div>
        <div class="col-6 col-md-4">
            <div class="card border-0 shadow-sm rounded-4 text-center py-2">
                <small class="text-muted d-block">Unidades</small>
                <strong class="fs-5"><?= number_format($total_unidades, 0, ',', '.') ?></strong>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card border-0 shadow-sm rounded-4 text-center py-2">
                <small class="text-muted d-block">Vencen en 30 días</small>
                <strong class="fs-5 text-warning"><?= number_format($proximos_vencer, 0, ',', '.') ?></strong>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm rounded-4">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Producto</th>
                        <th>Lote</th>
                        <th>Vence</th>
                        <th>Cliente</th>
                        <th>Depósito / Lugar</th>
                        <th class="text-end">Cantidad</th>
                        <th class="text-end">Disponible</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($pag['datos'])): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">
                            <i class="bi bi-inbox fs-4 d-block mb-1"></i>
                            No hay stock<?= $q !== '' ? ' para la búsqueda' : '' ?>.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($pag['datos'] as $row): ?>
                    <?php
                        $vence = $row['fecha_vencimiento'] ?? null;
                        $clase_vence = '';
                        if ($vence !== null && $vence !== '') {
                            if ($vence < date('Y-m-d')) {
                                $clase_vence = 'text-danger fw-bold';
                            } elseif ($vence <= $fecha_limite) {
                                $clase_vence = 'text-warning fw-semibold';
                            }
                        }
                        $disponible = (float) $row['stock_disponible'];
                    ?>
                    <tr>
                        <td>
                            <span class="fw-semibold"><?= htmlspecialchars($row['producto'] ?? '—') ?></span>
                            <?php if (!empty($row['producto_unidad'])): ?>
                                <small class="text-muted">(<?= htmlspecialchars($row['producto_unidad']) ?>)</small>
                            <?php endif; ?>
                            <?php if ((float) $row['cantidad'] < LOW_STOCK_THRESHOLD): ?>
                                <span class="badge bg-warning text-dark ms-1">Bajo stock</span>
                            <?php endif; ?>
                        </td>
                        <td><code><?= htmlspecialchars($row['lote'] ?? '—') ?></code></td>
                        <td class="<?= $clase_vence ?>">
                            <?= $vence ? htmlspecialchars(date('d/m/Y', strtotime($vence))) : '—' ?>
                        </td>
                        <td><?= htmlspecialchars($row['cliente'] ?? '—') ?></td>
                        <td>
                            <?= htmlspecialchars($row['deposito'] ?? 'Sin depósito') ?>
                            <small class="text-muted d-block"><?= htmlspecialchars($row['lugar_codigo'] ?? '') ?></small>
                        </td>
                        <td class="text-end fw-semibold"><?= number_format((float) $row['cantidad'], 2, ',', '.') ?></td>
                        <td class="text-end <?= $disponible <= 0 ? 'text-danger fw-bold' : 'text-success fw-semibold' ?>">
                            <?= number_format($disponible, 2, ',', '.') ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="card-body pt-2">
            <?php render_paginacion($pag, 'lotes'); ?>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
const OP_CLIENTES = <?= json_encode($clientes_filtro, JSON_UNESCAPED_UNICODE) ?>;
(function() {
    const inp = document.getElementById('clienteSearchInput');
    const hid = document.getElementById('clienteIdHidden');
    const dd  = document.getElementById('clienteDropdown');
    const clearBtn = document.getElementById('clearClienteBtn');
    if (!inp || !hid || !dd) return;

    function renderClientes(term) {
        const q = term.trim().toLowerCase();
        const matches = OP_CLIENTES.filter(c => {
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
</script>
</body>
</html>

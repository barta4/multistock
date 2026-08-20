<?php
require_once __DIR__.'/../includes/auth.php';
require_login();
require_permission('remitos.ver', $pdo);

$success_msg = '';
$error_msg   = '';

// --- PROCESAR CAMBIO DE ESTADO MANUAL (Si el usuario tiene permisos) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cambiar_estado'])) {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = "Error de validación CSRF al actualizar el estado.";
    } elseif (can('remitos.crear', $pdo)) {
        $remito_id = intval($_POST['remito_id'] ?? 0);
        $nuevo_estado = trim($_POST['nuevo_estado'] ?? '');
        if ($remito_id > 0 && in_array($nuevo_estado, ['borrador', 'emitido', 'entregado', 'anulado'])) {
            try {
                $stmt_upd = $pdo->prepare("UPDATE remitos SET estado = ?, updated_at = NOW() WHERE id = ?");
                $stmt_upd->execute([$nuevo_estado, $remito_id]);
                $success_msg = "Estado del remito actualizado a '" . ucfirst($nuevo_estado) . "' correctamente.";
            } catch (Exception $e) {
                $error_msg = "Error al actualizar estado: " . $e->getMessage();
            }
        }
    }
}

// --- FILTROS ---
$where = [];
$params = [];

$filtro_estado      = trim($_GET['estado'] ?? '');
$filtro_tipo        = trim($_GET['tipo'] ?? '');
$filtro_cliente     = trim($_GET['cliente_id'] ?? '');
$filtro_tercero     = trim($_GET['tercero_id'] ?? '');
$filtro_numero      = trim($_GET['numero'] ?? '');
$filtro_fecha_desde = trim($_GET['fecha_desde'] ?? '');
$filtro_fecha_hasta = trim($_GET['fecha_hasta'] ?? '');

if ($filtro_estado !== '') {
    $where[] = 'r.estado = ?';
    $params[] = $filtro_estado;
}
if ($filtro_tipo !== '') {
    $where[] = 'm_info.tipo = ?';
    $params[] = $filtro_tipo;
}
if ($filtro_cliente !== '' && ctype_digit($filtro_cliente)) {
    $where[] = '(t.cliente_id = ? OR m_info.cliente_id = ?)';
    $params[] = (int)$filtro_cliente;
    $params[] = (int)$filtro_cliente;
}
if ($filtro_tercero !== '' && ctype_digit($filtro_tercero)) {
    $where[] = 'r.tercero_id = ?';
    $params[] = (int)$filtro_tercero;
}
if ($filtro_numero !== '') {
    $where[] = 'r.numero_remito LIKE ?';
    $params[] = '%' . $filtro_numero . '%';
}
if ($filtro_fecha_desde !== '') {
    $where[] = 'DATE(r.fecha_emision) >= ?';
    $params[] = $filtro_fecha_desde;
}
if ($filtro_fecha_hasta !== '') {
    $where[] = 'DATE(r.fecha_emision) <= ?';
    $params[] = $filtro_fecha_hasta;
}

$sql = "SELECT r.*,
               t.nombre       AS tercero_nombre,
               t.apellido     AS tercero_apellido,
               COALESCE(c_mov.razon_social, c_tercero.razon_social, '—') AS cliente_nombre,
               m_info.tipo    AS tipo_movimiento,
               m_info.total_items
        FROM remitos r
        LEFT JOIN terceros t ON r.tercero_id = t.id
        LEFT JOIN clientes c_tercero ON t.cliente_id = c_tercero.id
        LEFT JOIN (
            SELECT grupo_operacion, 
                   MAX(cliente_id) AS cliente_id, 
                   MAX(tipo) AS tipo, 
                   COUNT(*) as total_items
            FROM movimientos_stock
            WHERE grupo_operacion IS NOT NULL AND grupo_operacion != ''
            GROUP BY grupo_operacion
        ) m_info ON r.grupo_operacion = m_info.grupo_operacion
        LEFT JOIN clientes c_mov ON m_info.cliente_id = c_mov.id "
        . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . '
        ORDER BY r.fecha_emision DESC, r.id DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$remitos = $stmt->fetchAll();

// Listas para desplegables de filtros
$clientes_lista = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();
$estados_lista  = ['borrador', 'emitido', 'entregado', 'anulado'];

$estado_clases = [
    'borrador'   => 'estado-borrador',
    'emitido'    => 'estado-emitido',
    'anulado'    => 'estado-anulado',
    'entregado'  => 'estado-entregado',
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Gestión de Remitos - MultiStock Pro</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
        }

        .navbar-modern {
            background: rgba(255, 255, 255, 0.95) !important;
            backdrop-filter: blur(10px);
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
            box-shadow: 0 8px 32px rgba(0, 0, 0, 0.1);
        }
        .navbar-brand { color: #667eea !important; font-weight: 700; font-size: 1.5rem; }
        .nav-link {
            color: #4a5568 !important; font-weight: 500;
            transition: all 0.3s ease; border-radius: 8px;
            margin: 0 4px; padding: 8px 16px !important;
        }
        .nav-link:hover, .nav-link.active {
            background: linear-gradient(135deg, #667eea, #764ba2);
            color: white !important; transform: translateY(-2px);
        }

        .page-header {
            background: white; border-radius: 20px; padding: 2rem;
            margin-bottom: 2rem; box-shadow: 0 20px 40px rgba(0,0,0,0.1);
            border: 1px solid rgba(255,255,255,0.2);
        }
        .page-title {
            font-size: 2.2rem; font-weight: 700;
            background: linear-gradient(135deg, #667eea, #764ba2);
            -webkit-background-clip: text; -webkit-text-fill-color: transparent;
            margin: 0; display: flex; align-items: center; gap: 1rem;
        }
        .btn-back {
            background: rgba(255,255,255,0.2); border: 2px solid rgba(255,255,255,0.3);
            border-radius: 12px; color: white; padding: 10px 20px;
            font-weight: 600; transition: all 0.3s ease;
            display: inline-flex; align-items: center; gap: 8px; text-decoration: none;
        }
        .btn-back:hover { background: rgba(255,255,255,0.3); color: white; }

        .table-container {
            background: white; border-radius: 20px; padding: 0;
            box-shadow: 0 20px 40px rgba(0,0,0,0.1); overflow: hidden;
        }
        .table-header {
            background: linear-gradient(135deg, #667eea, #764ba2);
            color: white; padding: 1.25rem 1.75rem; margin: 0;
            font-size: 1.1rem; font-weight: 600;
            display: flex; align-items: center; gap: 1rem;
        }

        .modern-table { margin: 0; border: none; }
        .modern-table thead th {
            background: linear-gradient(135deg, #f8fafc, #e2e8f0);
            border: none; padding: 0.9rem; font-weight: 600;
            color: #4a5568; text-transform: uppercase; font-size: 0.8rem;
        }
        .modern-table tbody tr { border: none; transition: all 0.25s ease; }
        .modern-table tbody tr:hover {
            background: linear-gradient(135deg, rgba(102,126,234,0.05), rgba(118,75,162,0.05));
        }
        .modern-table tbody td {
            border: none; padding: 0.85rem;
            border-bottom: 1px solid #f1f5f9; vertical-align: middle;
        }

        .badge-estado {
            padding: 5px 12px; border-radius: 20px; font-size: 0.8rem;
            font-weight: 600; color: white; text-transform: capitalize;
            display: inline-block;
        }
        .estado-borrador     { background: linear-gradient(135deg, #94a3b8, #64748b); }
        .estado-emitido      { background: linear-gradient(135deg, #3b82f6, #2563eb); }
        .estado-anulado      { background: linear-gradient(135deg, #ef4444, #dc2626); }
        .estado-entregado    { background: linear-gradient(135deg, #10b981, #059669); }
        .estado-default      { background: linear-gradient(135deg, #667eea, #764ba2); }

        .badge-tipo {
            padding: 5px 10px; border-radius: 8px; font-size: 0.78rem;
            font-weight: 700; text-transform: uppercase; display: inline-flex; align-items: center; gap: 4px;
        }
        .tipo-entrada { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .tipo-salida  { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        .tipo-otro    { background: #f3f4f6; color: #374151; border: 1px solid #e5e7eb; }

        .btn-pdf {
            background: linear-gradient(135deg, #f43f5e, #e11d48);
            border: none; border-radius: 8px; color: white;
            padding: 6px 12px; font-weight: 600; transition: all 0.25s ease;
            display: inline-flex; align-items: center; gap: 6px;
            text-decoration: none; font-size: 0.85rem;
        }
        .btn-pdf:hover {
            transform: translateY(-2px); color: white;
            box-shadow: 0 6px 18px rgba(244,63,94,0.4);
        }

        .filters-bar {
            background: white; border-radius: 16px; padding: 1.25rem;
            box-shadow: 0 10px 25px rgba(0,0,0,0.08); margin-bottom: 1.5rem;
        }

        .table-responsive { max-height: 75vh; }

        @media (max-width: 768px) {
            .page-title { font-size: 1.6rem; flex-direction: column; }
        }

        .fade-in { animation: fadeIn 0.6s ease-out; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
    </style>
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-modern mb-4">
    <div class="container-fluid">
        <a class="navbar-brand d-flex align-items-center gap-2" href="/public/dashboard.php">
            <i class="bi bi-box-seam fs-3"></i>
            <span>MultiStock Pro</span>
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#menuPrincipal">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="menuPrincipal">
            <ul class="navbar-nav ms-auto mb-2 mb-lg-0">
                <li class="nav-item"><a class="nav-link" href="/public/dashboard.php"><i class="bi bi-house-door"></i> Dashboard</a></li>
                <li class="nav-item"><a class="nav-link" href="/stock/list.php"><i class="bi bi-table"></i> Stock</a></li>
                <li class="nav-item"><a class="nav-link active" href="/remitos/list.php"><i class="bi bi-receipt"></i> Remitos</a></li>
                <li class="nav-item"><a class="nav-link" href="/public/logout.php"><i class="bi bi-box-arrow-right"></i> Salir</a></li>
            </ul>
        </div>
    </div>
</nav>

<div class="container-fluid" style="max-width:1500px; padding: 0 1.5rem;">
    
    <?php if ($success_msg): ?>
        <div class="alert alert-success alert-dismissible fade show rounded-4 shadow-sm" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i> <?= htmlspecialchars($success_msg) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($error_msg): ?>
        <div class="alert alert-danger alert-dismissible fade show rounded-4 shadow-sm" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= htmlspecialchars($error_msg) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="page-header fade-in">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h1 class="page-title">
                    <i class="bi bi-receipt-cutoff"></i>
                    Gestión de Remitos
                </h1>
                <p class="text-muted mb-0 mt-2">
                    Visualización y control de remitos de ingreso y egreso de mercadería.
                </p>
            </div>
            <div class="d-flex gap-2">
                <?php if (can('stock.entrada.crear', $pdo)): ?>
                    <a href="/stock/entrada.php" class="btn btn-success rounded-pill px-3 shadow-sm">
                        <i class="bi bi-box-arrow-in-down me-1"></i> Nueva Entrada
                    </a>
                <?php endif; ?>
                <?php if (can('stock.salida.crear', $pdo)): ?>
                    <a href="/stock/salida.php" class="btn btn-primary rounded-pill px-3 shadow-sm">
                        <i class="bi bi-box-arrow-up me-1"></i> Nueva Salida
                    </a>
                <?php endif; ?>
                <a href="/public/dashboard.php" class="btn-back">
                    <i class="bi bi-arrow-left"></i> Dashboard
                </a>
            </div>
        </div>
    </div>

    <div class="filters-bar fade-in">
        <form method="get" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small text-muted mb-1">Nº Remito</label>
                <input type="text" name="numero" value="<?= htmlspecialchars($filtro_numero) ?>"
                       class="form-control form-control-sm" placeholder="Ej: R000123">
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-1">Tipo Movimiento</label>
                <select name="tipo" class="form-select form-select-sm">
                    <option value="">Todos los tipos</option>
                    <option value="entrada" <?= $filtro_tipo === 'entrada' ? 'selected' : '' ?>>🟢 Entrada (Ingreso)</option>
                    <option value="salida" <?= $filtro_tipo === 'salida' ? 'selected' : '' ?>>🔴 Salida (Egreso)</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-1">Cliente</label>
                <select name="cliente_id" class="form-select form-select-sm">
                    <option value="">Todos los clientes</option>
                    <?php foreach ($clientes_lista as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= $filtro_cliente == $c['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($c['razon_social']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-1">Estado</label>
                <select name="estado" class="form-select form-select-sm">
                    <option value="">Todos los estados</option>
                    <?php foreach ($estados_lista as $est): ?>
                        <option value="<?= $est ?>" <?= $filtro_estado === $est ? 'selected' : '' ?>>
                            <?= ucfirst($est) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-1">Desde</label>
                <input type="date" name="fecha_desde" value="<?= htmlspecialchars($filtro_fecha_desde) ?>"
                       class="form-control form-control-sm">
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-1">Hasta</label>
                <input type="date" name="fecha_hasta" value="<?= htmlspecialchars($filtro_fecha_hasta) ?>"
                       class="form-control form-control-sm">
            </div>
            <div class="col-12 d-flex justify-content-between align-items-center mt-3">
                <span class="text-muted small">
                    <i class="bi bi-info-circle me-1"></i> Remitos encontrados: <strong><?= count($remitos) ?></strong>
                </span>
                <div class="d-flex gap-2">
                    <button class="btn btn-primary btn-sm px-4" type="submit">
                        <i class="bi bi-funnel"></i> Aplicar Filtros
                    </button>
                    <a class="btn btn-outline-secondary btn-sm" href="/remitos/list.php" title="Limpiar filtros">
                        <i class="bi bi-x-lg"></i> Limpiar
                    </a>
                </div>
            </div>
        </form>
    </div>

    <div class="table-container fade-in">
        <div class="table-header d-flex justify-content-between align-items-center">
            <div>
                <i class="bi bi-file-earmark-text me-2"></i>
                Listado Centralizado de Remitos
            </div>
        </div>
        <div class="table-responsive">
            <table class="table modern-table align-middle">
                <thead>
                    <tr>
                        <th>Número</th>
                        <th>Tipo</th>
                        <th>Fecha Emisión</th>
                        <th>Cliente</th>
                        <th>Receptor / Tercero</th>
                        <th>Estado</th>
                        <th>Operación</th>
                        <th style="text-align:center;">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($remitos)): ?>
                    <tr>
                        <td colspan="8" class="text-center text-muted py-5">
                            <i class="bi bi-inbox fs-1 d-block mb-2"></i>
                            No se encontraron remitos con los criterios de búsqueda aplicados.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($remitos as $r): ?>
                        <?php
                            $estado_val = strtolower((string)($r['estado'] ?? ''));
                            $estado_cls = $estado_val ? ($estado_clases[$estado_val] ?? 'estado-default') : 'estado-default';
                            $grupo = $r['grupo_operacion'] ?? '';
                            $tipo = $r['tipo_movimiento'] ?? '';
                        ?>
                        <tr>
                            <td>
                                <span class="badge bg-dark fs-6 font-monospace">
                                    <?= htmlspecialchars($r['numero_remito'] ?? '—') ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($tipo === 'entrada'): ?>
                                    <span class="badge-tipo tipo-entrada">
                                        <i class="bi bi-box-arrow-in-down"></i> Entrada
                                    </span>
                                <?php elseif ($tipo === 'salida'): ?>
                                    <span class="badge-tipo tipo-salida">
                                        <i class="bi bi-box-arrow-up"></i> Salida
                                    </span>
                                <?php else: ?>
                                    <span class="badge-tipo tipo-otro">
                                        <i class="bi bi-arrow-left-right"></i> <?= htmlspecialchars(ucfirst($tipo ?: 'N/A')) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= !empty($r['fecha_emision'])
                                    ? htmlspecialchars(date('d/m/Y H:i', strtotime($r['fecha_emision'])))
                                    : '—' ?>
                            </td>
                            <td>
                                <strong><?= htmlspecialchars($r['cliente_nombre']) ?></strong>
                            </td>
                            <td>
                                <?php if (!empty($r['tercero_nombre'])): ?>
                                    <i class="bi bi-truck me-1 text-muted"></i>
                                    <?= htmlspecialchars(trim($r['tercero_nombre'] . ' ' . $r['tercero_apellido'])) ?>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (can('remitos.crear', $pdo)): ?>
                                    <div class="dropdown">
                                        <button class="badge-estado <?= $estado_cls ?> border-0 dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                            <?= htmlspecialchars($r['estado'] ?? 's/estado') ?>
                                        </button>
                                        <ul class="dropdown-menu shadow-sm">
                                            <li><h6 class="dropdown-header">Cambiar estado a:</h6></li>
                                            <?php foreach ($estados_lista as $op_estado): ?>
                                                <?php if ($op_estado !== $r['estado']): ?>
                                                    <li>
                                                        <form method="post" class="d-inline">
                                                            <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                            <input type="hidden" name="remito_id" value="<?= $r['id'] ?>">
                                                            <input type="hidden" name="nuevo_estado" value="<?= $op_estado ?>">
                                                            <button type="submit" name="cambiar_estado" class="dropdown-item">
                                                                Marcar como <strong><?= ucfirst($op_estado) ?></strong>
                                                            </button>
                                                        </form>
                                                    </li>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </ul>
                                    </div>
                                <?php else: ?>
                                    <span class="badge-estado <?= $estado_cls ?>">
                                        <?= htmlspecialchars($r['estado'] ?? 's/estado') ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($grupo !== ''): ?>
                                    <code class="small text-muted" title="<?= htmlspecialchars($grupo) ?>"><?= htmlspecialchars(substr($grupo, 0, 16)) ?>...</code>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center;">
                                <?php if ($grupo !== ''): ?>
                                    <a href="/remitos/genera_remito.php?grupo_operacion=<?= urlencode($grupo) ?>"
                                       target="_blank" class="btn-pdf" title="Descargar / Imprimir Remito en PDF">
                                        <i class="bi bi-file-earmark-pdf-fill"></i> PDF
                                    </a>
                                <?php else: ?>
                                    <span class="text-muted small">Sin grupo</span>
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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

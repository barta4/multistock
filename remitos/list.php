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
                require_once __DIR__ . '/../includes/audit.php';
                require_once __DIR__ . '/../includes/movimientos_helpers.php';
                asegurar_permisos_movimientos($pdo);

                $stmt_get = $pdo->prepare("SELECT id, numero_remito, estado, grupo_operacion FROM remitos WHERE id = ?");
                $stmt_get->execute([$remito_id]);
                $rem_actual = $stmt_get->fetch(PDO::FETCH_ASSOC);

                if (!$rem_actual) {
                    throw new Exception("El remito indicado no existe.");
                }

                $estado_anterior = $rem_actual['estado'];
                $grp_op = $rem_actual['grupo_operacion'];
                $rem_num = $rem_actual['numero_remito'] ?: ('#' . $remito_id);

                if ($nuevo_estado === $estado_anterior) {
                    // Mismo estado, nada que actualizar
                } elseif ($estado_anterior === 'anulado') {
                    throw new Exception("No es posible modificar un remito que ya ha sido ANULADO.");
                } elseif ($nuevo_estado === 'entregado' && $estado_anterior === 'borrador') {
                    throw new Exception("No se puede marcar como Entregado un remito en Borrador. Debe ser aprobado primero por el supervisor.");
                } elseif ($nuevo_estado === 'emitido' && $estado_anterior === 'borrador' && !empty($grp_op)) {
                    $stmt_chk_grp = $pdo->prepare("
                        SELECT
                            COALESCE(SUM(CASE WHEN estado = 'aprobado' THEN 1 ELSE 0 END), 0) AS aprobados,
                            COALESCE(SUM(CASE WHEN estado IN ('pendiente', 'revisado_operario') THEN 1 ELSE 0 END), 0) AS en_flujo
                        FROM movimientos_stock
                        WHERE grupo_operacion = ?
                    ");
                    $stmt_chk_grp->execute([$grp_op]);
                    $est_grp = $stmt_chk_grp->fetch(PDO::FETCH_ASSOC);
                    if ((int)($est_grp['aprobados'] ?? 0) === 0 || (int)($est_grp['en_flujo'] ?? 0) > 0) {
                        throw new Exception("No se puede marcar manualmente como Emitido un remito con movimientos sin aprobar. Debe aprobarse desde Supervisión.");
                    }
                    $stmt_upd = $pdo->prepare("UPDATE remitos SET estado = 'emitido', updated_at = NOW() WHERE id = ?");
                    $stmt_upd->execute([$remito_id]);
                    registrar_auditoria($pdo, 'REMITO_ESTADO_CAMBIADO', "Remito {$rem_num}: estado cambiado de '{$estado_anterior}' a 'emitido'", (int)$_SESSION['user_id']);
                    $success_msg = "Estado del remito {$rem_num} actualizado a 'Emitido' correctamente.";
                } elseif ($nuevo_estado === 'borrador' && in_array($estado_anterior, ['emitido', 'entregado'], true)) {
                    if ($estado_anterior === 'entregado') {
                        throw new Exception("No se puede volver a Borrador un remito que ya fue marcado como Entregado.");
                    }
                    if (!empty($grp_op)) {
                        $stmt_chk_apr = $pdo->prepare("SELECT COUNT(*) FROM movimientos_stock WHERE grupo_operacion = ? AND estado = 'aprobado'");
                        $stmt_chk_apr->execute([$grp_op]);
                        if ((int)$stmt_chk_apr->fetchColumn() > 0) {
                            throw new Exception("No se puede volver a Borrador un remito cuya operación ya tiene movimientos aprobados.");
                        }
                    }
                    $stmt_upd = $pdo->prepare("UPDATE remitos SET estado = 'borrador', updated_at = NOW() WHERE id = ?");
                    $stmt_upd->execute([$remito_id]);
                    registrar_auditoria($pdo, 'REMITO_ESTADO_CAMBIADO', "Remito {$rem_num}: estado cambiado de '{$estado_anterior}' a 'borrador'", (int)$_SESSION['user_id']);
                    $success_msg = "Estado del remito {$rem_num} actualizado a 'Borrador' correctamente.";
                } elseif ($nuevo_estado === 'anulado') {
                    throw new Exception("Un remito no puede anular operaciones de stock. Para anular el remito, cancele la operación desde Revisión o Supervisión.");
                } elseif ($nuevo_estado === 'entregado') {
                    $stmt_upd = $pdo->prepare("
                        UPDATE remitos 
                        SET estado = 'entregado', 
                            fecha_entrega = NOW(), 
                            usuario_entrega_id = ?, 
                            updated_at = NOW() 
                        WHERE id = ?
                    ");
                    $stmt_upd->execute([(int)$_SESSION['user_id'], $remito_id]);
                    registrar_auditoria($pdo, 'REMITO_ESTADO_CAMBIADO', "Remito {$rem_num}: marcado como ENTREGADO", (int)$_SESSION['user_id']);
                    $success_msg = "Remito {$rem_num} marcado como ENTREGADO exitosamente.";
                } else {
                    $stmt_upd = $pdo->prepare("UPDATE remitos SET estado = ?, updated_at = NOW() WHERE id = ?");
                    $stmt_upd->execute([$nuevo_estado, $remito_id]);
                    registrar_auditoria($pdo, 'REMITO_ESTADO_CAMBIADO', "Remito {$rem_num}: estado cambiado de '{$estado_anterior}' a '{$nuevo_estado}'", (int)$_SESSION['user_id']);
                    $success_msg = "Estado del remito {$rem_num} actualizado a '" . ucfirst($nuevo_estado) . "' correctamente.";
                }
            } catch (Exception $e) {
                $error_msg = "Error al actualizar estado: " . $e->getMessage();
            }
        }
    }
}

// --- FILTROS ---
$where = [];
$params = [];

require_once __DIR__ . '/../includes/movimientos_helpers.php';
asegurar_permisos_movimientos($pdo);

$filtro_estado      = trim($_GET['estado'] ?? '');
$filtro_tipo        = trim($_GET['tipo'] ?? '');
$filtro_cliente     = trim($_GET['cliente_id'] ?? '');
$filtro_tercero     = trim($_GET['tercero_id'] ?? '');
$filtro_agencia     = trim($_GET['agencia_id'] ?? '');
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
if ($filtro_agencia !== '' && ctype_digit($filtro_agencia)) {
    $where[] = 'r.agencia_id = ?';
    $params[] = (int)$filtro_agencia;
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

$sql = "SELECT r.*,
               t.nombre       AS tercero_nombre,
               t.apellido     AS tercero_apellido,
               ag.nombre      AS agencia_nombre,
               u_ent.nombre   AS usuario_entrega_nombre,
               COALESCE(m_info.cliente_id, t.cliente_id, 0) AS cliente_id_resuelto,
               COALESCE(c_mov.razon_social, c_tercero.razon_social, '—') AS cliente_nombre,
               m_info.tipo    AS tipo_movimiento,
               COALESCE(m_info.total_items, 0)    AS total_items,
               COALESCE(m_info.total_cantidad, 0) AS total_cantidad,
               COALESCE(m_info.total_volumen, 0)  AS total_volumen,
               COALESCE(m_info.total_valor, 0)    AS total_valor
        FROM remitos r
        LEFT JOIN terceros t ON r.tercero_id = t.id
        LEFT JOIN agencias ag ON r.agencia_id = ag.id
        LEFT JOIN usuarios u_ent ON r.usuario_entrega_id = u_ent.id
        LEFT JOIN clientes c_tercero ON t.cliente_id = c_tercero.id
        LEFT JOIN (
            SELECT m.grupo_operacion, 
                   MAX(m.cliente_id) AS cliente_id, 
                   MAX(m.tipo) AS tipo, 
                   COUNT(*) AS total_items,
                   SUM(CASE 
                       WHEN m.estado != 'rechazado' THEN COALESCE(NULLIF(m.cantidad_revisada, 0), m.cantidad, 0)
                       ELSE m.cantidad 
                   END) AS total_cantidad,
                   SUM(CASE 
                       WHEN m.estado != 'rechazado' THEN COALESCE(NULLIF(m.cantidad_revisada, 0), m.cantidad, 0) * COALESCE(p.volumen, 0)
                       ELSE m.cantidad * COALESCE(p.volumen, 0)
                   END) AS total_volumen,
                   SUM(CASE 
                       WHEN m.estado != 'rechazado' THEN COALESCE(NULLIF(m.cantidad_revisada, 0), m.cantidad, 0) * COALESCE(p.precio, 0)
                       ELSE m.cantidad * COALESCE(p.precio, 0)
                   END) AS total_valor
            FROM movimientos_stock m
            LEFT JOIN stock s ON m.stock_id = s.id
            LEFT JOIN productos p ON COALESCE(m.producto_id, s.producto_id) = p.id
            WHERE m.grupo_operacion IS NOT NULL AND m.grupo_operacion != ''
            GROUP BY m.grupo_operacion
        ) m_info ON r.grupo_operacion = m_info.grupo_operacion
        LEFT JOIN clientes c_mov ON m_info.cliente_id = c_mov.id "
        . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . '
        ORDER BY r.fecha_emision DESC, r.id DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$remitos = $stmt->fetchAll();

// KPIs acumulados de remitos activos filtrados
$kpi_remitos = count($remitos);
$kpi_volumen = 0.0;
$kpi_valor   = 0.0;
$kpi_bultos  = 0.0;

foreach ($remitos as $r_item) {
    if (($r_item['estado'] ?? '') !== 'anulado') {
        $kpi_volumen += (float)($r_item['total_volumen'] ?? 0);
        $kpi_valor   += (float)($r_item['total_valor'] ?? 0);
        $kpi_bultos  += (float)($r_item['total_cantidad'] ?? 0);
    }
}

// Listas para desplegables de filtros
$clientes_lista = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();
$agencias_lista = $pdo->query("SELECT id, nombre FROM agencias ORDER BY nombre")->fetchAll();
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
            padding: 3px 8px; border-radius: 999px; font-size: 0.72rem;
            font-weight: 700; text-transform: uppercase; display: inline-flex;
            align-items: center; gap: 4px; line-height: 1.2; white-space: nowrap;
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

        .kpi-card {
            background: white; border-radius: 16px; padding: 1.15rem 1.4rem;
            box-shadow: 0 10px 25px rgba(0,0,0,0.06); border: 1px solid rgba(255,255,255,0.8);
            transition: all 0.25s ease;
        }
        .kpi-card:hover { transform: translateY(-3px); box-shadow: 0 14px 28px rgba(0,0,0,0.1); }
        .kpi-icon {
            width: 46px; height: 46px; border-radius: 12px;
            display: inline-flex; align-items: center; justify-content: center;
            font-size: 1.4rem; margin-right: 14px; flex-shrink: 0;
        }
        .kpi-val { font-size: 1.4rem; font-weight: 800; line-height: 1.1; }
        .kpi-label { font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.5px; font-weight: 700; color: #64748b; margin-bottom: 4px; }

        .table-responsive { max-height: 75vh; }

        @media (max-width: 768px) {
            .page-title { font-size: 1.6rem; flex-direction: column; }
        }

        .fade-in { animation: fadeIn 0.6s ease-out; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'operaciones'); ?>



<div class="container-fluid" style="max-width:1600px; padding: 0 1.5rem;">
    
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
                    Visualización, cubicaje en M³ y valorización total por cada remito emitido.
                </p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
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
            </div>
        </div>
    </div>

    <!-- TARJETAS DE INDICADORES LOGÍSTICOS CONSOLIDADOS (M³ Y VALOR) -->
    <div class="row g-3 mb-4 fade-in">
        <div class="col-xl-3 col-sm-6">
            <div class="kpi-card d-flex align-items-center">
                <div class="kpi-icon" style="background:#e0e7ff; color:#4338ca;">
                    <i class="bi bi-receipt"></i>
                </div>
                <div>
                    <div class="kpi-label">Remitos Encontrados</div>
                    <div class="kpi-val text-dark"><?= number_format($kpi_remitos, 0) ?></div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-sm-6">
            <div class="kpi-card d-flex align-items-center">
                <div class="kpi-icon" style="background:#fef3c7; color:#b45309;">
                    <i class="bi bi-boxes"></i>
                </div>
                <div>
                    <div class="kpi-label">Unidades Despachadas</div>
                    <div class="kpi-val text-dark"><?= number_format($kpi_bultos, 0) ?> <span class="fs-6 fw-normal text-muted">u.</span></div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-sm-6">
            <div class="kpi-card d-flex align-items-center">
                <div class="kpi-icon" style="background:#e0f2fe; color:#0284c7;">
                    <i class="bi bi-box-seam"></i>
                </div>
                <div>
                    <div class="kpi-label">Volumen Total (M³)</div>
                    <div class="kpi-val text-primary"><?= formatearVolumen($kpi_volumen) ?> <span class="fs-6 fw-normal text-muted">m³</span></div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-sm-6">
            <div class="kpi-card d-flex align-items-center">
                <div class="kpi-icon" style="background:#dcfce7; color:#15803d;">
                    <i class="bi bi-currency-dollar"></i>
                </div>
                <div>
                    <div class="kpi-label">Valor Declarado Total</div>
                    <div class="kpi-val text-success">$ <?= number_format($kpi_valor, 0, ',', '.') ?></div>
                </div>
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
                <label class="form-label small text-muted mb-1">Agencia Transporte</label>
                <select name="agencia_id" class="form-select form-select-sm">
                    <option value="">Todas las agencias</option>
                    <?php foreach ($agencias_lista as $ag): ?>
                        <option value="<?= $ag['id'] ?>" <?= $filtro_agencia == $ag['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($ag['nombre']) ?>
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
                    <a class="btn btn-outline-secondary btn-sm" href="list.php" title="Limpiar filtros">
                        <i class="bi bi-x-lg"></i> Limpiar
                    </a>
                </div>
            </div>
        </form>
    </div>

    <!-- Barra de acciones para Remito Agrupado (solo salidas del mismo cliente) -->
    <div id="agruparErrorAlert" class="alert alert-danger d-none align-items-center justify-content-between fade-in mb-3" role="alert">
        <div>
            <i class="bi bi-exclamation-octagon-fill me-2"></i>
            <span id="agruparErrorMsg"></span>
        </div>
        <button type="button" class="btn-close" aria-label="Cerrar" onclick="document.getElementById('agruparErrorAlert').classList.add('d-none');"></button>
    </div>

    <div id="barraAgruparRemitos" class="alert alert-primary d-none flex-wrap align-items-center justify-content-between gap-2 shadow-sm mb-3">
        <div class="d-flex align-items-center flex-wrap gap-2">
            <i class="bi bi-files fs-5"></i>
            <span>
                <strong id="agruparCount">0</strong> salidas seleccionadas
                <span class="badge bg-primary-subtle text-primary-emphasis border border-primary-subtle ms-1" id="agruparClienteBadge"></span>
            </span>
        </div>
        <div class="d-flex align-items-center flex-wrap gap-2">
            <select id="agruparFormatoSelect" class="form-select form-select-sm" style="width:auto;" title="Tipo de papel">
                <option value="preimpreso" selected>Preimpreso (Imprenta)</option>
                <option value="completo">Hoja blanca (Completo)</option>
            </select>
            <select id="agruparModoSelect" class="form-select form-select-sm" style="width:auto;" title="Formato del detalle en el PDF">
                <option value="detallado">Detallado por remito</option>
                <option value="consolidado">Sumar productos/lotes iguales</option>
            </select>
            <button type="button" id="btnImprimirAgrupado" class="btn btn-primary btn-sm" disabled>
                <i class="bi bi-file-earmark-pdf-fill me-1"></i> Imprimir Remito Agrupado
            </button>
            <button type="button" id="btnLimpiarAgrupado" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-x-lg"></i> Limpiar
            </button>
        </div>
    </div>

    <div class="table-container fade-in">
        <div class="table-header d-flex justify-content-between align-items-center">
            <div>
                <i class="bi bi-file-earmark-text me-2"></i>
                Listado Centralizado de Remitos
            </div>
            <div class="badge bg-light text-dark fw-normal px-3 py-1">
                <?= count($remitos) ?> remitos listados
            </div>
        </div>
        <div class="table-responsive">
            <table class="table modern-table align-middle">
                <thead>
                    <tr>
                        <th style="width:36px; text-align:center;" title="Seleccionar salidas del mismo cliente para remito agrupado">
                            <input type="checkbox" class="form-check-input" id="checkAllAgrupar" aria-label="Seleccionar salidas para agrupar">
                        </th>
                        <th>Número</th>
                        <th>Tipo</th>
                        <th>Fecha Emisión</th>
                        <th>Cliente</th>
                        <th>Transporte / Destino</th>
                        <th>Carga / Bultos</th>
                        <th>M³ Total</th>
                        <th>Valor Total</th>
                        <th>Estado</th>
                        <th>Operación</th>
                        <th style="text-align:center;">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($remitos)): ?>
                    <tr>
                        <td colspan="12" class="text-center text-muted py-5">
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
                            $es_anulado = ($estado_val === 'anulado');
                            $cliente_id_fila = (int)($r['cliente_id_resuelto'] ?? 0);
                            $agrupable = ($tipo === 'salida' && in_array($estado_val, ['emitido', 'entregado'], true) && $grupo !== '' && $cliente_id_fila > 0);
                            $motivo_no_agrupable = '';
                            if (!$agrupable) {
                                if ($tipo !== 'salida') $motivo_no_agrupable = 'Solo se pueden agrupar remitos de salida';
                                elseif (!in_array($estado_val, ['emitido', 'entregado'], true)) $motivo_no_agrupable = 'Solo se pueden agrupar remitos emitidos o entregados';
                                else $motivo_no_agrupable = 'Sin cliente u operación válida para agrupar';
                            }
                        ?>
                        <tr>
                            <td style="text-align:center;">
                                <?php if ($agrupable): ?>
                                    <input type="checkbox"
                                           class="form-check-input chk-agrupar-remito"
                                           value="<?= (int)$r['id'] ?>"
                                           data-cliente-id="<?= $cliente_id_fila ?>"
                                           data-cliente-nombre="<?= htmlspecialchars($r['cliente_nombre'], ENT_QUOTES, 'UTF-8') ?>"
                                           data-numero="<?= htmlspecialchars($r['numero_remito'] ?? ('#' . $r['id']), ENT_QUOTES, 'UTF-8') ?>"
                                           title="Seleccionar para remito agrupado">
                                <?php else: ?>
                                    <input type="checkbox" class="form-check-input" disabled title="<?= htmlspecialchars($motivo_no_agrupable, ENT_QUOTES, 'UTF-8') ?>">
                                <?php endif; ?>
                            </td>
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
                                <?php if (!empty($r['agencia_nombre'])): ?>
                                    <div>
                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1">
                                            <i class="bi bi-truck me-1"></i> <?= htmlspecialchars($r['agencia_nombre']) ?>
                                        </span>
                                        <?php if (!empty($r['numero_guia'])): ?>
                                            <div class="small text-muted mt-1 font-monospace"><i class="bi bi-upc-scan me-1"></i>Guía: <?= htmlspecialchars($r['numero_guia']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                <?php elseif (!empty($r['tercero_nombre'])): ?>
                                    <div>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle px-2 py-1">
                                            <i class="bi bi-person-badge me-1"></i> <?= htmlspecialchars(trim($r['tercero_nombre'] . ' ' . $r['tercero_apellido'])) ?>
                                        </span>
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted small"><i class="bi bi-building me-1"></i> Directo Cliente</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div>
                                    <span class="fw-bold <?= $es_anulado ? 'text-decoration-line-through text-muted' : 'text-dark' ?>">
                                        <?= number_format((float)$r['total_cantidad'], 0) ?>
                                    </span> <span class="small text-muted">u.</span>
                                </div>
                                <span class="badge bg-light text-secondary border" style="font-size:0.7rem;">
                                    <?= (int)$r['total_items'] ?> <?= (int)$r['total_items'] === 1 ? 'renglón' : 'renglones' ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($es_anulado): ?>
                                    <span class="badge bg-light text-muted border text-decoration-line-through font-monospace" title="Remito anulado">
                                        <?= formatearVolumen($r['total_volumen']) ?> m³
                                    </span>
                                <?php elseif ((float)$r['total_volumen'] > 0): ?>
                                    <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle font-monospace px-2 py-1">
                                        <i class="bi bi-box me-1"></i><?= formatearVolumen($r['total_volumen']) ?> m³
                                    </span>
                                <?php else: ?>
                                    <span class="text-muted small">0 m³</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($es_anulado): ?>
                                    <span class="badge bg-light text-muted border text-decoration-line-through font-monospace" title="Remito anulado">
                                        $ <?= number_format((float)$r['total_valor'], 0, ',', '.') ?>
                                    </span>
                                <?php elseif ((float)$r['total_valor'] > 0): ?>
                                    <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle font-monospace px-2 py-1 fw-bold">
                                        $ <?= number_format((float)$r['total_valor'], 0, ',', '.') ?>
                                    </span>
                                <?php else: ?>
                                    <span class="text-muted small">$ 0</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php
                                    $opciones_estado_ui = [];
                                    if (can('remitos.crear', $pdo) && !$es_anulado) {
                                        foreach ($estados_lista as $op_estado) {
                                            if ($op_estado === $estado_val) continue;
                                            // El remito nunca anula operaciones (solo refleja el estado de la operación)
                                            if ($op_estado === 'anulado') continue;
                                            if ($estado_val === 'borrador' && $op_estado === 'entregado') continue;
                                            if ($estado_val === 'borrador' && $op_estado === 'emitido' && !empty($grupo)) continue;
                                            if (in_array($estado_val, ['emitido', 'entregado'], true) && $op_estado === 'borrador') continue;
                                            $opciones_estado_ui[] = $op_estado;
                                        }
                                    }
                                ?>
                                <?php if (!empty($opciones_estado_ui)): ?>
                                    <div class="dropdown">
                                        <button class="badge-estado <?= $estado_cls ?> border-0 dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                            <?= htmlspecialchars($r['estado'] ?? 's/estado') ?>
                                        </button>
                                        <ul class="dropdown-menu shadow-sm">
                                            <li><h6 class="dropdown-header">Cambiar estado a:</h6></li>
                                            <?php foreach ($opciones_estado_ui as $op_estado): ?>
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
                                            <?php endforeach; ?>
                                        </ul>
                                    </div>
                                <?php else: ?>
                                    <span class="badge-estado <?= $estado_cls ?>">
                                        <?= htmlspecialchars($r['estado'] ?? 's/estado') ?>
                                    </span>
                                <?php endif; ?>

                                <?php if ($r['estado'] === 'entregado' && !empty($r['fecha_entrega'])): ?>
                                    <div class="small text-muted mt-1" style="font-size: 0.72rem; line-height: 1.2;">
                                        <i class="bi bi-check2-circle text-success me-1"></i><?= date('d/m H:i', strtotime($r['fecha_entrega'])) ?>
                                        <?php if (!empty($r['usuario_entrega_nombre'])): ?>
                                            <br><i class="bi bi-person text-secondary me-1"></i><?= htmlspecialchars($r['usuario_entrega_nombre']) ?>
                                        <?php endif; ?>
                                    </div>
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
                                    <div class="d-inline-flex gap-1 align-items-center justify-content-center flex-wrap">
                                        <?php if (in_array($tipo, ['salida', 'entrada'], true)): ?>
                                            <a href="/remitos/genera_remito.php?grupo_operacion=<?= urlencode($grupo) ?>&formato=preimpreso"
                                               target="_blank"
                                               class="btn btn-sm text-white fw-semibold"
                                               style="background:#0b4f30; border-radius:8px; padding:0.35rem 0.65rem; font-size:0.8rem;"
                                               title="<?= $tipo === 'entrada' ? 'Imprimir en hoja preimpresa de Recepción (A4)' : (!empty($r['agencia_nombre']) ? 'Imprimir en hoja preimpresa de Despacho/Envío (A4)' : 'Imprimir en hoja preimpresa de Salida (A4)') ?>">
                                                <i class="bi bi-printer-fill"></i> Imprenta
                                            </a>
                                        <?php endif; ?>
                                        <a href="/remitos/genera_remito.php?grupo_operacion=<?= urlencode($grupo) ?>"
                                           target="_blank" class="btn-pdf" title="Descargar / Imprimir Remito completo en hoja blanca">
                                            <i class="bi bi-file-earmark-pdf-fill"></i> PDF
                                        </a>
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted small">Sin grupo</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
                <?php if (!empty($remitos)): ?>
                <tfoot>
                    <tr class="table-light fw-bold" style="border-top: 2px solid #cbd5e1;">
                        <td colspan="6" class="text-end text-muted small text-uppercase py-3">
                            <i class="bi bi-calculator me-1"></i> Totales Acumulados (Remitos Activos):
                        </td>
                        <td class="py-3">
                            <span class="text-dark fw-bold"><?= number_format($kpi_bultos, 0) ?> u.</span>
                        </td>
                        <td class="py-3">
                            <span class="badge bg-primary text-white font-monospace px-2 py-1">
                                <?= formatearVolumen($kpi_volumen) ?> m³
                            </span>
                        </td>
                        <td class="py-3">
                            <span class="badge bg-success text-white font-monospace px-2 py-1">
                                $ <?= number_format($kpi_valor, 0, ',', '.') ?>
                            </span>
                        </td>
                        <td colspan="3" class="py-3"></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const checkboxes = Array.from(document.querySelectorAll('.chk-agrupar-remito'));
    const checkAll = document.getElementById('checkAllAgrupar');
    const barra = document.getElementById('barraAgruparRemitos');
    const countEl = document.getElementById('agruparCount');
    const clienteBadge = document.getElementById('agruparClienteBadge');
    const btnImprimir = document.getElementById('btnImprimirAgrupado');
    const btnLimpiar = document.getElementById('btnLimpiarAgrupado');
    const modoSelect = document.getElementById('agruparModoSelect');
    const formatoSelect = document.getElementById('agruparFormatoSelect');
    const errorAlert = document.getElementById('agruparErrorAlert');
    const errorMsg = document.getElementById('agruparErrorMsg');

    function mostrarErrorAgrupar(msg) {
        if (!errorAlert || !errorMsg) return;
        errorMsg.textContent = msg;
        errorAlert.classList.remove('d-none');
        errorAlert.classList.add('d-flex');
    }

    function ocultarErrorAgrupar() {
        if (!errorAlert) return;
        errorAlert.classList.add('d-none');
        errorAlert.classList.remove('d-flex');
    }

    function obtenerSeleccionados() {
        return checkboxes.filter(cb => cb.checked);
    }

    function actualizarBarra() {
        const sel = obtenerSeleccionados();
        if (sel.length === 0) {
            barra.classList.add('d-none');
            barra.classList.remove('d-flex');
            btnImprimir.disabled = true;
            if (checkAll) checkAll.checked = false;
            return;
        }

        const cliNombre = sel[0].dataset.clienteNombre || '';
        countEl.textContent = String(sel.length);
        clienteBadge.textContent = 'Cliente: ' + cliNombre;
        barra.classList.remove('d-none');
        barra.classList.add('d-flex');
        btnImprimir.disabled = sel.length < 2;
        btnImprimir.title = sel.length < 2
            ? 'Seleccioná al menos 2 salidas del mismo cliente'
            : 'Generar PDF del remito agrupado';
    }

    checkboxes.forEach(cb => {
        cb.addEventListener('change', function () {
            if (this.checked) {
                const otros = checkboxes.filter(o => o.checked && o !== this);
                if (otros.length > 0) {
                    const cliActivo = otros[0].dataset.clienteId;
                    const cliActivoNombre = otros[0].dataset.clienteNombre || '';
                    if (this.dataset.clienteId !== cliActivo) {
                        this.checked = false;
                        mostrarErrorAgrupar(
                            `No se pueden mezclar clientes distintos. Ya tenés seleccionadas salidas de "${cliActivoNombre}" y elegiste una de "${this.dataset.clienteNombre}".`
                        );
                        actualizarBarra();
                        return;
                    }
                }
                ocultarErrorAgrupar();
            }
            actualizarBarra();
        });
    });

    if (checkAll) {
        checkAll.addEventListener('change', function () {
            if (!this.checked) {
                checkboxes.forEach(cb => cb.checked = false);
                ocultarErrorAgrupar();
                actualizarBarra();
                return;
            }
            if (checkboxes.length === 0) {
                this.checked = false;
                return;
            }
            const selActual = obtenerSeleccionados();
            let clienteObjetivo = selActual.length > 0 ? selActual[0].dataset.clienteId : null;
            if (!clienteObjetivo) {
                const clientesUnicos = new Set(checkboxes.map(cb => cb.dataset.clienteId));
                if (clientesUnicos.size > 1) {
                    this.checked = false;
                    mostrarErrorAgrupar('Hay salidas de distintos clientes en pantalla. Filtrá por un cliente o tildá primero una salida del cliente que querés agrupar.');
                    return;
                }
                clienteObjetivo = checkboxes[0].dataset.clienteId;
            }
            checkboxes.forEach(cb => {
                cb.checked = (cb.dataset.clienteId === clienteObjetivo);
            });
            ocultarErrorAgrupar();
            actualizarBarra();
        });
    }

    if (btnLimpiar) {
        btnLimpiar.addEventListener('click', function () {
            checkboxes.forEach(cb => cb.checked = false);
            ocultarErrorAgrupar();
            actualizarBarra();
        });
    }

    if (btnImprimir) {
        btnImprimir.addEventListener('click', function () {
            const sel = obtenerSeleccionados();
            if (sel.length < 2) {
                mostrarErrorAgrupar('Debés seleccionar al menos 2 salidas del mismo cliente para imprimir el remito agrupado.');
                return;
            }
            const clientesUnicos = new Set(sel.map(cb => cb.dataset.clienteId));
            if (clientesUnicos.size !== 1) {
                mostrarErrorAgrupar('Todos los remitos seleccionados deben pertenecer a un mismo cliente.');
                return;
            }
            ocultarErrorAgrupar();
            const ids = sel.map(cb => cb.value).join(',');
            const modo = encodeURIComponent(modoSelect ? modoSelect.value : 'detallado');
            const formato = encodeURIComponent(formatoSelect ? formatoSelect.value : 'preimpreso');
            window.open(`/remitos/genera_remito_agrupado.php?ids=${encodeURIComponent(ids)}&modo=${modo}&formato=${formato}`, '_blank');
        });
    }
});
</script>
</body>
</html>

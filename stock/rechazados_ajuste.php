<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
require_login();
require_permission('stock.pendientes.ver', $pdo);
asegurar_permisos_movimientos($pdo);
asegurar_esquema_lotes($pdo);

$ver_archivados = !empty($_GET['ver_archivados']);
$error = "";
$msg = "";

// Validación CSRF para todas las acciones POST de esta página
$csrf_valido = ($_SERVER['REQUEST_METHOD'] !== 'POST')
    || validate_csrf_token($_POST['csrf_token'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$csrf_valido) {
    $error = "Error de validación de seguridad (CSRF). Por favor reintente.";
}

// 1. Archivar / marcar como revisado un movimiento rechazado (sin borrar historial)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrf_valido && isset($_POST['archivar_movimiento'])) {
    $movimiento_id = intval($_POST['movimiento_id'] ?? 0);
    try {
        $stmt_arch = $pdo->prepare("UPDATE movimientos_stock SET rechazo_resuelto = 1 WHERE id = ? AND estado = 'rechazado'");
        $stmt_arch->execute([$movimiento_id]);
        header("Location: " . $_SERVER['PHP_SELF'] . "?archivado=1");
        exit;
    } catch (Exception $e) {
        $error = "Error al archivar movimiento: " . $e->getMessage();
    }
}

// 2. Reenviar un movimiento rechazado nuevamente a Pendiente de Revisión
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrf_valido && isset($_POST['reactivar_movimiento'])) {
    $movimiento_id = intval($_POST['movimiento_id'] ?? 0);
    try {
        $pdo->beginTransaction();
        $stmt_mov = $pdo->prepare("SELECT * FROM movimientos_stock WHERE id = ? AND estado = 'rechazado' FOR UPDATE");
        $stmt_mov->execute([$movimiento_id]);
        $mov_react = $stmt_mov->fetch(PDO::FETCH_ASSOC);
        if (!$mov_react) {
            throw new Exception("Movimiento no encontrado o ya no está en estado rechazado.");
        }

        // Si descuenta de un lote físico, verificar que exista saldo disponible antes de reactivar la reserva
        if (movimiento_direccion($mov_react) === -1 && !empty($mov_react['stock_id'])) {
            $signo_rsv_re = movimientos_signo_sql('rm');
            $stmt_stk_re = $pdo->prepare("
                SELECT s.cantidad - COALESCE((
                    SELECT SUM(COALESCE(rm.cantidad_revisada, rm.cantidad))
                    FROM movimientos_stock rm
                    WHERE rm.stock_id = s.id AND rm.estado IN ('pendiente', 'revisado_operario')
                      AND {$signo_rsv_re} = -1
                ), 0) AS disponible
                FROM stock s
                WHERE s.id = ?
                FOR UPDATE
            ");
            $stmt_stk_re->execute([$mov_react['stock_id']]);
            $disp_re = $stmt_stk_re->fetchColumn();
            if ($disp_re === false || floatval($disp_re) < floatval($mov_react['cantidad'])) {
                throw new Exception("Stock disponible insuficiente (" . floatval($disp_re ?: 0) . ") para reactivar la salida de " . floatval($mov_react['cantidad']) . " unidades.");
            }
        }

        $nota_re = "[REACTIVADO A REVISIÓN " . date('d/m/Y H:i') . "]";
        $pdo->prepare("
            UPDATE movimientos_stock
            SET estado = 'pendiente',
                rechazo_resuelto = 0,
                cantidad_revisada = NULL,
                fecha_revision_operario = NULL,
                revisor_operario_id = NULL,
                comentario_supervisor = CONCAT(COALESCE(comentario_supervisor, ''), IF(comentario_supervisor IS NULL OR comentario_supervisor = '', '', ' | '), ?)
            WHERE id = ?
        ")->execute([$nota_re, $movimiento_id]);

        if (!empty($mov_react['grupo_operacion'])) {
            sincronizar_estado_grupo_operacion($pdo, (string)$mov_react['grupo_operacion']);
        }

        $pdo->commit();
        header("Location: " . $_SERVER['PHP_SELF'] . "?reactivado=1");
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = "Error al reenviar a revisión: " . $e->getMessage();
    }
}

// Procesar eliminación de movimientos
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrf_valido && isset($_POST['eliminar_movimiento'])) {
    $movimiento_id = intval($_POST['movimiento_id']);
    $usuario_id = $_SESSION['user_id'];
    
    try {
        $pdo->beginTransaction();
        
        // Verificar que el movimiento existe y está rechazado
        $stmt_check = $pdo->prepare("SELECT * FROM movimientos_stock WHERE id = ? AND estado = 'rechazado'");
        $stmt_check->execute([$movimiento_id]);
        $movimiento = $stmt_check->fetch();
        
        if (!$movimiento) {
            throw new Exception("Movimiento no encontrado o no está rechazado");
        }
        
        // Eliminar el movimiento
        $stmt_delete = $pdo->prepare("DELETE FROM movimientos_stock WHERE id = ?");
        $stmt_delete->execute([$movimiento_id]);
        
        $pdo->commit();
        $msg = "Movimiento eliminado correctamente. ID: {$movimiento_id}";
        
        // Recargar para mostrar cambios
        header("Location: " . $_SERVER['PHP_SELF'] . "?eliminado=1");
        exit;
        
    } catch (Exception $e) {
        $pdo->rollBack();
        $error = "Error al eliminar movimiento: " . $e->getMessage();
    }
}

// Procesamiento de ajustes múltiples
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrf_valido && isset($_POST['ajustar_multiple'])) {
    $ajustes = $_POST['ajustes'] ?? [];
    $observaciones_general = trim($_POST['observaciones_general'] ?? '');
    $usuario_id = $_SESSION['user_id'];
    $procesados = 0;
    $errores = [];

    if (!can('stock.ajuste.crear', $pdo)) {
        $error = "No tiene permisos para crear ajustes de stock.";
    } elseif (empty($ajustes)) {
        $error = "Debe seleccionar al menos un stock para ajustar.";
    } else {
        try {
            $pdo->beginTransaction();
            $grupo_operacion = date('Ymd_His') . '_AJUSTE_' . $usuario_id . '_' . uniqid();
            $signo_rsv_aj = movimientos_signo_sql('rm');
            
            foreach ($ajustes as $stock_id => $data) {
                // Verificar que está seleccionado
                if (!isset($data['seleccionado']) || $data['seleccionado'] != '1') {
                    continue;
                }
                
                $cantidad_ajuste = floatval($data['cantidad'] ?? 0);
                $obs_individual = trim($data['observaciones'] ?? '');
                
                if ($cantidad_ajuste == 0) {
                    $errores[] = "Stock ID {$stock_id}: Cantidad no puede ser cero";
                    continue;
                }
                
                // Verificar que el stock existe y obtener metadatos completos (con lock)
                $stmt_check = $pdo->prepare("
                    SELECT s.*,
                           s.cantidad - COALESCE((
                               SELECT SUM(COALESCE(rm.cantidad_revisada, rm.cantidad))
                               FROM movimientos_stock rm
                               WHERE rm.stock_id = s.id AND rm.estado IN ('pendiente', 'revisado_operario')
                                 AND {$signo_rsv_aj} = -1
                           ), 0) AS disponible_actual
                    FROM stock s
                    WHERE s.id = ?
                    FOR UPDATE
                ");
                $stmt_check->execute([$stock_id]);
                $stock_row = $stmt_check->fetch(PDO::FETCH_ASSOC);
                if (!$stock_row) {
                    $errores[] = "Stock ID {$stock_id}: No existe";
                    continue;
                }

                if ($cantidad_ajuste < 0 && abs($cantidad_ajuste) > floatval($stock_row['disponible_actual'])) {
                    $errores[] = "Stock ID {$stock_id}: Stock disponible insuficiente (" . floatval($stock_row['disponible_actual']) . ") para restar " . abs($cantidad_ajuste);
                    continue;
                }
                
                $marcador_aj = ($cantidad_ajuste > 0) ? '(Ajuste +)' : '(Ajuste -)';
                $partes_obs = array_filter([$observaciones_general, $obs_individual, $marcador_aj], static fn($v) => $v !== '');
                $observaciones_final = implode(' | ', $partes_obs);
                
                // Registrar movimiento de ajuste PENDIENTE (sin tocar stock directo: evita doble impacto;
                // el stock físico se actualizará una sola vez cuando el supervisor apruebe).
                $hoy_aj = date('Y-m-d');
                $stmt2 = $pdo->prepare("
                    INSERT INTO movimientos_stock 
                    (stock_id, producto_id, cliente_id, lugar_id, lote, lote_id,
                     fecha_ingreso, fecha_vencimiento, fecha_fabricacion, fecha,
                     tipo, cantidad, usuario_id, observaciones, estado, fecha_creacion, grupo_operacion) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'ajuste', ?, ?, ?, 'pendiente', NOW(), ?)
                ");
                $resultado2 = $stmt2->execute([
                    $stock_id,
                    $stock_row['producto_id'],
                    $stock_row['cliente_id'],
                    $stock_row['lugar_id'],
                    $stock_row['lote'] ?? '',
                    $stock_row['lote_id'] ?? null,
                    $hoy_aj,
                    $stock_row['fecha_vencimiento'] ?? null,
                    $stock_row['fecha_fabricacion'] ?? null,
                    fecha_movimiento_sql($hoy_aj),
                    abs($cantidad_ajuste),
                    $usuario_id,
                    $observaciones_final,
                    $grupo_operacion
                ]);
                
                if (!$resultado2) {
                    $errores[] = "Error al crear movimiento para stock ID {$stock_id}";
                    continue;
                }

                // Marcar los rechazados de este lote como resueltos al generar su ajuste
                $pdo->prepare("UPDATE movimientos_stock SET rechazo_resuelto = 1 WHERE stock_id = ? AND estado = 'rechazado'")
                    ->execute([$stock_id]);
                
                $procesados++;
            }
            
            if (empty($errores)) {
                $pdo->commit();
                $msg = "Se procesaron {$procesados} ajuste(s) correctamente y están pendientes de revisión.";
                header("Location: " . $_SERVER['PHP_SELF'] . "?success=1");
                exit;
            } else {
                $pdo->rollBack();
                $error = "Errores encontrados: " . implode('; ', $errores);
            }
            
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = "Error al procesar ajustes: " . $e->getMessage();
        }
    }
}

// Procesamiento de ajuste individual
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrf_valido && isset($_POST['ajustar'])) {
    $stock_id = intval($_POST['stock_id']);
    $cantidad_ajuste = floatval($_POST['cantidad_ajuste']);
    $observaciones = trim($_POST['observaciones']);
    $usuario_id = $_SESSION['user_id'];

    if (!can('stock.ajuste.crear', $pdo)) {
        $error = "No tiene permisos para crear ajustes de stock.";
    } elseif ($cantidad_ajuste == 0) {
        $error = "Debe ingresar una cantidad diferente de cero para ajustar.";
    } else {
        try {
            $pdo->beginTransaction();
            $signo_rsv_aj = movimientos_signo_sql('rm');
            
            // Verificar que el stock existe y su disponible actual (con lock)
            $stmt_check = $pdo->prepare("
                SELECT s.*,
                       s.cantidad - COALESCE((
                           SELECT SUM(COALESCE(rm.cantidad_revisada, rm.cantidad))
                           FROM movimientos_stock rm
                           WHERE rm.stock_id = s.id AND rm.estado IN ('pendiente', 'revisado_operario')
                             AND {$signo_rsv_aj} = -1
                       ), 0) AS disponible_actual
                FROM stock s
                WHERE s.id = ?
                FOR UPDATE
            ");
            $stmt_check->execute([$stock_id]);
            $stock_row = $stmt_check->fetch(PDO::FETCH_ASSOC);
            if (!$stock_row) {
                throw new Exception("Stock no encontrado");
            }

            if ($cantidad_ajuste < 0 && abs($cantidad_ajuste) > floatval($stock_row['disponible_actual'])) {
                throw new Exception("Stock disponible insuficiente (" . floatval($stock_row['disponible_actual']) . ") para restar " . abs($cantidad_ajuste));
            }
            
            // Registrar movimiento de ajuste PENDIENTE sin tocar stock directo (evita doble impacto)
            $marcador_aj = ($cantidad_ajuste > 0) ? '(Ajuste +)' : '(Ajuste -)';
            $obs_final_ind = implode(' | ', array_filter([$observaciones, $marcador_aj], static fn($v) => $v !== ''));
            $grupo_op_ind = date('Ymd_His') . '_AJUSTE_' . $usuario_id . '_' . uniqid();
            $hoy_aj = date('Y-m-d');
            $stmt2 = $pdo->prepare("
                INSERT INTO movimientos_stock 
                (stock_id, producto_id, cliente_id, lugar_id, lote, lote_id,
                 fecha_ingreso, fecha_vencimiento, fecha_fabricacion, fecha,
                 tipo, cantidad, usuario_id, observaciones, estado, fecha_creacion, grupo_operacion) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'ajuste', ?, ?, ?, 'pendiente', NOW(), ?)
            ");
            $stmt2->execute([
                $stock_id,
                $stock_row['producto_id'],
                $stock_row['cliente_id'],
                $stock_row['lugar_id'],
                $stock_row['lote'] ?? '',
                $stock_row['lote_id'] ?? null,
                $hoy_aj,
                $stock_row['fecha_vencimiento'] ?? null,
                $stock_row['fecha_fabricacion'] ?? null,
                fecha_movimiento_sql($hoy_aj),
                abs($cantidad_ajuste),
                $usuario_id,
                $obs_final_ind,
                $grupo_op_ind
            ]);
            
            // Marcar rechazados asociados a este lote como resueltos
            $pdo->prepare("UPDATE movimientos_stock SET rechazo_resuelto = 1 WHERE stock_id = ? AND estado = 'rechazado'")
                ->execute([$stock_id]);

            $pdo->commit();
            $msg = "Ajuste registrado correctamente y pendiente de revisión.";
            
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = "Error al registrar ajuste: " . $e->getMessage();
        }
    }
}

// Mensajes de redirección
if (isset($_GET['success'])) {
    $msg = "Ajustes procesados correctamente.";
}
if (isset($_GET['eliminado'])) {
    $msg = "Movimiento eliminado correctamente.";
}
if (isset($_GET['archivado'])) {
    $msg = "Movimiento marcado como revisado/archivado.";
}
if (isset($_GET['reactivado'])) {
    $msg = "Movimiento devuelto a Pendientes de Revisión correctamente.";
}

// Obtener movimientos rechazados con información completa (después de procesar POST para reflejar el estado fresco)
$filtro_resuelto_sql = $ver_archivados ? "" : "AND COALESCE(m.rechazo_resuelto, 0) = 0";
$stmt = $pdo->query("
    SELECT m.*,
           COALESCE(s.lote, m.lote) AS lote,
           COALESCE(s.cantidad, 0) AS cantidad_stock,
           COALESCE(p.descripcion, CONCAT('Producto #', COALESCE(m.producto_id, s.producto_id, 0))) AS producto,
           p.codigo AS producto_codigo,
           COALESCE(c.razon_social, 'Sin cliente') AS cliente,
           c.nombre_fantasia,
           l.codigo AS lugar,
           l.descripcion AS lugar_desc,
           d.nombre AS deposito,
           COALESCE(s.fecha_vencimiento, m.fecha_vencimiento) AS fecha_vencimiento
    FROM movimientos_stock m
    LEFT JOIN stock s ON m.stock_id = s.id
    LEFT JOIN productos p ON COALESCE(m.producto_id, s.producto_id) = p.id
    LEFT JOIN clientes c ON COALESCE(m.cliente_id, s.cliente_id) = c.id
    LEFT JOIN lugares l ON COALESCE(m.lugar_id, s.lugar_id) = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    WHERE m.estado = 'rechazado' {$filtro_resuelto_sql}
    ORDER BY m.fecha_aprobacion DESC, m.id DESC
");
$rechazados = $stmt->fetchAll();

// Agrupar para ajustes múltiples ÚNICAMENTE aquellos con stock_id físico existente (> 0)
$grupos_stock = [];
foreach ($rechazados as $mov) {
    $stock_id = intval($mov['stock_id'] ?? 0);
    if ($stock_id <= 0) {
        continue;
    }
    if (!isset($grupos_stock[$stock_id])) {
        $grupos_stock[$stock_id] = [
            'info' => $mov,
            'movimientos' => [],
            'total_impacto' => 0,
            'count' => 0
        ];
    }
    $grupos_stock[$stock_id]['movimientos'][] = $mov;
    $grupos_stock[$stock_id]['total_impacto'] += ($mov['tipo'] == 'entrada' ? $mov['cantidad'] : -$mov['cantidad']);
    $grupos_stock[$stock_id]['count']++;
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Movimientos Rechazados y Ajustes</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        body { 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            font-size: 0.95rem;
        }
        
        .main-container {
            max-width: 1200px;
            margin: 30px auto;
            padding: 0 15px;
        }
        
        .header-card {
            background: rgba(255,255,255,0.15);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255,255,255,0.2);
            border-radius: 25px;
            padding: 40px 30px;
            text-align: center;
            color: white;
            margin-bottom: 25px;
            box-shadow: 0 8px 32px rgba(0,0,0,0.1);
        }
        
        .content-card {
            background: white;
            border-radius: 25px;
            padding: 30px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.15);
            border: 1px solid rgba(0,0,0,0.05);
        }
        
        .empty-state {
            background: linear-gradient(135deg, #e3f2fd 0%, #f3e5f5 100%);
            border: 2px solid rgba(103,126,234,0.2);
            border-radius: 20px;
            padding: 60px 40px;
            text-align: center;
            color: #5e72e4;
            margin: 20px 0;
            border-left: 6px solid #5e72e4;
        }
        
        .btn-custom {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border: none;
            border-radius: 15px;
            color: white;
            padding: 12px 30px;
            font-weight: 500;
            transition: all 0.3s ease;
            box-shadow: 0 4px 15px rgba(102,126,234,0.3);
        }
        
        .btn-custom:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(102,126,234,0.4);
            color: white;
        }
        
        .btn-danger-custom {
            background: linear-gradient(135deg, #ff6b6b 0%, #ee5a52 100%);
            border: none;
            border-radius: 10px;
            color: white;
            padding: 8px 16px;
            font-weight: 500;
            transition: all 0.3s ease;
            box-shadow: 0 2px 10px rgba(255,107,107,0.3);
        }
        
        .btn-danger-custom:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 15px rgba(255,107,107,0.4);
            color: white;
        }
        
        .table {
            border-radius: 15px;
            overflow: hidden;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
        }
        
        .table thead th {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            font-weight: 500;
            padding: 15px 12px;
        }
        
        .table tbody tr {
            border-bottom: 1px solid #f1f3f6;
            transition: all 0.3s ease;
        }
        
        .table tbody tr:hover {
            background-color: #f8f9fe;
            transform: scale(1.002);
        }
        
        .table td {
            padding: 15px 12px;
            vertical-align: middle;
            border: none;
        }
        
        .badge {
            border-radius: 12px;
            padding: 8px 12px;
            font-weight: 500;
            font-size: 0.85em;
        }
        
        .ajuste-form {
            background: linear-gradient(135deg, #fff9e6 0%, #f0f8ff 100%);
            border: 2px solid #e8f4f8;
            border-radius: 15px;
            padding: 20px;
            margin: 10px 0;
        }
        
        .ajuste-multiple {
            background: linear-gradient(135deg, #e8f5e8 0%, #f0fff0 100%);
            border: 2px solid #4caf50;
            border-radius: 20px;
            padding: 25px;
            margin: 25px 0;
        }
        
        .form-control, .form-select {
            border-radius: 12px;
            border: 2px solid #e9ecef;
            padding: 10px 15px;
            transition: all 0.3s ease;
        }
        
        .form-control:focus, .form-select:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102,126,234,0.25);
        }
        
        .alert {
            border-radius: 15px;
            border: none;
            padding: 15px 20px;
            margin-bottom: 20px;
        }
        
        .alert-success {
            background: linear-gradient(135deg, #d4edda 0%, #e8f5e8 100%);
            color: #155724;
            border-left: 4px solid #28a745;
        }
        
        .alert-danger {
            background: linear-gradient(135deg, #f8d7da 0%, #ffeaa7 100%);
            color: #721c24;
            border-left: 4px solid #dc3545;
        }
        
        .stock-negativo { color: #e74c3c; font-weight: 600; }
        .stock-positivo { color: #27ae60; font-weight: 600; }
        
        .grupo-stock {
            background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
            border-left: 4px solid #667eea;
            border-radius: 15px;
            padding: 15px;
            margin: 10px 0;
            box-shadow: 0 2px 10px rgba(0,0,0,0.05);
        }
        
        .movimiento-detalle {
            background: white;
            border-radius: 10px;
            padding: 12px 15px;
            margin: 8px 0;
            border-left: 3px solid #dee2e6;
            font-size: 0.9em;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .acciones-movimiento {
            display: flex;
            gap: 8px;
            align-items: center;
        }
        
        @media (max-width: 768px) {
            .main-container { margin: 15px auto; padding: 0 10px; }
            .header-card { padding: 25px 20px; }
            .content-card { padding: 20px; }
            .empty-state { padding: 40px 20px; }
            .movimiento-detalle { flex-direction: column; gap: 10px; }
            .acciones-movimiento { width: 100%; justify-content: center; }
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'operaciones'); ?>

<div class="main-container">
    <!-- Header moderno con gradiente -->
    <div class="header-card">
        <h1 class="mb-2"><i class="bi bi-exclamation-triangle-fill"></i> Movimientos Rechazados y Ajustes</h1>
        <p class="mb-0 opacity-90">Revisa y ajusta las operaciones de stock rechazadas en el sistema</p>
    </div>

    <div class="content-card">
        <?php if($msg): ?>
            <div class="alert alert-success alert-dismissible fade show">
                <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($msg) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>
        
        <?php if($error): ?>
            <div class="alert alert-danger alert-dismissible fade show">
                <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($error) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div class="text-muted small">
                <i class="bi bi-funnel me-1"></i>
                <?= $ver_archivados ? 'Mostrando todos los rechazados (incluye anulados/archivados).' : 'Mostrando solo discrepancias pendientes de revisar (las operaciones anuladas quedan archivadas automáticamente).' ?>
            </div>
            <div>
                <?php if ($ver_archivados): ?>
                    <a href="rechazados_ajuste.php" class="btn btn-sm btn-outline-primary rounded-pill px-3">
                        <i class="bi bi-eye-slash me-1"></i> Ocultar archivados / anulados
                    </a>
                <?php else: ?>
                    <a href="rechazados_ajuste.php?ver_archivados=1" class="btn btn-sm btn-outline-secondary rounded-pill px-3">
                        <i class="bi bi-archive me-1"></i> Ver historial archivado / anulado
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <?php if(!$rechazados): ?>
            <div class="empty-state">
                <i class="bi bi-info-circle fs-1 d-block mb-4"></i>
                <h4 class="mb-3">No hay movimientos rechazados pendientes de ajuste.</h4>
                <p class="mb-4">Todas las operaciones están al día. ¡Excelente trabajo!</p>
            </div>
        <?php else: ?>

        <?php if (!empty($grupos_stock)): ?>
        <!-- Formulario de ajustes múltiples -->
        <div class="ajuste-multiple">
            <h4 class="text-success mb-4">
                <i class="bi bi-gear-fill me-2"></i>Ajustes Múltiples
            </h4>
            <form method="post" id="form-multiple">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                <div class="row mb-4">
                    <div class="col-md-8">
                        <label class="form-label fw-bold">Observaciones generales</label>
                        <textarea name="observaciones_general" class="form-control" rows="3" 
                            placeholder="Observaciones que se aplicarán a todos los ajustes seleccionados..."></textarea>
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <div class="d-grid w-100 gap-2">
                            <button type="button" class="btn btn-outline-primary" onclick="seleccionarTodos()">
                                <i class="bi bi-check-all me-1"></i> Seleccionar Todo
                            </button>
                            <button type="submit" name="ajustar_multiple" class="btn btn-success">
                                <i class="bi bi-arrow-repeat me-1"></i> Procesar Seleccionados
                            </button>
                        </div>
                    </div>
                </div>

                <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th width="50">Sel.</th>
                            <th>Producto</th>
                            <th>Lote</th>
                            <th>Cliente</th>
                            <th>Lugar</th>
                            <th>Movimientos</th>
                            <th>Stock Actual</th>
                            <th>Impacto Total</th>
                            <th>Ajuste</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($grupos_stock as $stock_id => $grupo): ?>
                        <tr>
                            <td class="text-center">
                                <input type="checkbox" class="form-check-input" style="transform: scale(1.3);"
                                       name="ajustes[<?= $stock_id ?>][seleccionado]" value="1">
                            </td>
                            <td>
                                <div class="fw-bold"><?= htmlspecialchars($grupo['info']['producto']) ?></div>
                                <?php if($grupo['info']['producto_codigo']): ?>
                                    <small class="text-muted"><?= htmlspecialchars($grupo['info']['producto_codigo']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div><?= htmlspecialchars($grupo['info']['lote']) ?></div>
                                <?php if($grupo['info']['fecha_vencimiento']): ?>
                                    <small class="text-muted">Vence: <?= date('d/m/Y', strtotime($grupo['info']['fecha_vencimiento'])) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div><?= htmlspecialchars($grupo['info']['cliente']) ?></div>
                                <?php if($grupo['info']['nombre_fantasia']): ?>
                                    <small class="text-muted"><?= htmlspecialchars($grupo['info']['nombre_fantasia']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div><?= htmlspecialchars($grupo['info']['deposito']) ?> - <?= htmlspecialchars($grupo['info']['lugar']) ?></div>
                                <?php if($grupo['info']['lugar_desc']): ?>
                                    <small class="text-muted"><?= htmlspecialchars($grupo['info']['lugar_desc']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge bg-info"><?= $grupo['count'] ?> movimiento(s)</span>
                                <button type="button" class="btn btn-sm btn-outline-info ms-2" 
                                        onclick="toggleDetalles('det_<?= $stock_id ?>')">
                                    <i class="bi bi-eye"></i>
                                </button>
                                <div id="det_<?= $stock_id ?>" style="display:none;" class="mt-3">
                                    <?php foreach($grupo['movimientos'] as $mov): ?>
                                        <div class="movimiento-detalle">
                                            <div>
                                                <span class="badge <?= $mov['tipo']=='salida'?'bg-danger':($mov['tipo']=='entrada'?'bg-success':'bg-warning text-dark') ?> me-2">
                                                    <?= ucfirst($mov['tipo']) ?>
                                                </span>
                                                <strong>Cant:</strong> <?= number_format($mov['cantidad'],3) ?> | 
                                                <strong>ID:</strong> <?= $mov['id'] ?>
                                                <div class="mt-1">
                                                    <small><strong>Supervisor:</strong> <?= htmlspecialchars($mov['comentario_supervisor']) ?></small>
                                                </div>
                                            </div>
                                            <div class="acciones-movimiento">
                                                <form method="post" style="display: inline;" onsubmit="return confirmarEliminar(<?= $mov['id'] ?>)">
                                                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                    <input type="hidden" name="movimiento_id" value="<?= $mov['id'] ?>">
                                                    <button type="submit" name="eliminar_movimiento" class="btn btn-danger-custom btn-sm">
                                                        <i class="bi bi-trash"></i> Eliminar
                                                    </button>
                                                </form>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td>
                                <span class="<?= $grupo['info']['cantidad_stock'] < 0 ? 'stock-negativo' : 'stock-positivo' ?>">
                                    <?= number_format($grupo['info']['cantidad_stock'], 3) ?>
                                </span>
                            </td>
                            <td>
                                <span class="<?= $grupo['total_impacto'] < 0 ? 'stock-negativo' : 'stock-positivo' ?>">
                                    <?= number_format($grupo['total_impacto'], 3) ?>
                                </span>
                            </td>
                            <td>
                                <div class="row g-2">
                                    <div class="col-12">
                                        <input type="number" step="0.001" name="ajustes[<?= $stock_id ?>][cantidad]" 
                                               class="form-control form-control-sm" placeholder="Cantidad ajuste" required>
                                    </div>
                                    <div class="col-12">
                                        <input type="text" name="ajustes[<?= $stock_id ?>][observaciones]" 
                                               class="form-control form-control-sm" placeholder="Obs. específicas">
                                    </div>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <!-- Tabla individual -->
        <h4 class="text-primary mb-4">
            <i class="bi bi-list-ul me-2"></i>Ajustes Individuales
        </h4>
        <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Producto</th>
                    <th>Lote</th>
                    <th>Cliente</th>
                    <th>Lugar</th>
                    <th>Tipo</th>
                    <th>Cant. original</th>
                    <th>Comentario Supervisor</th>
                    <th>Estado</th>
                    <th>Acciones</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach($rechazados as $r): ?>
                <tr>
                    <td><span class="badge bg-secondary"><?= $r['id'] ?></span></td>
                    <td>
                        <div class="fw-bold"><?= htmlspecialchars($r['producto']) ?></div>
                        <?php if($r['producto_codigo']): ?>
                            <small class="text-muted"><?= htmlspecialchars($r['producto_codigo']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div><?= htmlspecialchars($r['lote']) ?></div>
                        <?php if($r['fecha_vencimiento']): ?>
                            <small class="text-muted"><?= date('d/m/Y', strtotime($r['fecha_vencimiento'])) ?></small>
                        <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($r['cliente']) ?></td>
                    <td><?= htmlspecialchars($r['lugar']) ?></td>
                    <td>
                        <span class="badge <?= $r['tipo']=='salida'?'bg-danger':($r['tipo']=='entrada'?'bg-success':'bg-warning text-dark') ?>">
                            <?= ucfirst($r['tipo']) ?>
                        </span>
                    </td>
                    <td class="fw-bold"><?= number_format($r['cantidad'],3) ?></td>
                    <td><?= htmlspecialchars($r['comentario_supervisor']) ?></td>
                    <td><span class="badge bg-danger">Rechazado</span></td>
                    <td>
                        <?php if (!empty($r['stock_id'])): ?>
                        <!-- Formulario de ajuste (solo si existe lote de stock vinculado) -->
                        <form method="post" class="ajuste-form mb-2">
                            <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                            <input type="hidden" name="stock_id" value="<?= (int)$r['stock_id'] ?>">
                            <div class="mb-2">
                                <label class="form-label fw-bold">
                                    Cantidad de ajuste <span class="text-danger">*</span>
                                </label>
                                <input type="number" step="0.001" name="cantidad_ajuste" class="form-control" required placeholder="Ej: -3 o 3">
                                <div class="form-text">Positiva para sumar, negativa para restar stock</div>
                            </div>
                            <div class="mb-2">
                                <label class="form-label">Observaciones del ajuste</label>
                                <input type="text" name="observaciones" class="form-control" placeholder="Motivo del ajuste">
                            </div>
                            <button type="submit" name="ajustar" class="btn btn-custom w-100">
                                <i class="bi bi-arrow-repeat me-1"></i> Registrar ajuste
                            </button>
                        </form>
                        <?php endif; ?>

                        <div class="d-grid gap-2">
                            <!-- Reenviar a Pendiente de Revisión -->
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                <input type="hidden" name="movimiento_id" value="<?= (int)$r['id'] ?>">
                                <button type="submit" name="reactivar_movimiento" class="btn btn-outline-primary btn-sm w-100">
                                    <i class="bi bi-arrow-counterclockwise me-1"></i> Devolver a Pendiente de Revisión
                                </button>
                            </form>

                            <?php if (empty($r['rechazo_resuelto'])): ?>
                            <!-- Archivar sin borrar historial -->
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                <input type="hidden" name="movimiento_id" value="<?= (int)$r['id'] ?>">
                                <button type="submit" name="archivar_movimiento" class="btn btn-outline-secondary btn-sm w-100">
                                    <i class="bi bi-check2-circle me-1"></i> Marcar revisado / Archivar
                                </button>
                            </form>
                            <?php endif; ?>

                            <?php if (puede_eliminar_movimiento($pdo)): ?>
                            <!-- Botón de eliminar (solo Admin) -->
                            <form method="post" onsubmit="return confirmarEliminar(<?= (int)$r['id'] ?>)">
                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                <input type="hidden" name="movimiento_id" value="<?= (int)$r['id'] ?>">
                                <button type="submit" name="eliminar_movimiento" class="btn btn-danger-custom btn-sm w-100">
                                    <i class="bi bi-trash me-1"></i> Eliminar Movimiento
                                </button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>

        <div class="alert alert-info mt-4">
            <h6><i class="bi bi-info-circle me-2"></i>Información importante:</h6>
            <ul class="mb-0">
                <li>Los ajustes múltiples agrupan movimientos por stock para mayor eficiencia</li>
                <li>Use cantidades <strong>positivas</strong> para aumentar stock y <strong>negativas</strong> para disminuir</li>
                <li>Todos los ajustes crearán nuevos movimientos pendientes de revisión</li>
                <li><strong>Eliminar:</strong> Borra definitivamente el movimiento de la base de datos - Use solo si quiere rehacer el movimiento</li>
            </ul>
        </div>

        <?php endif; ?>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
function seleccionarTodos() {
    const checkboxes = document.querySelectorAll('input[name*="[seleccionado]"]');
    checkboxes.forEach(cb => cb.checked = true);
}

function toggleDetalles(id) {
    const elemento = document.getElementById(id);
    const boton = event.target.closest('button');
    
    if (elemento.style.display === 'none') {
        elemento.style.display = 'block';
        boton.innerHTML = '<i class="bi bi-eye-slash"></i>';
    } else {
        elemento.style.display = 'none';
        boton.innerHTML = '<i class="bi bi-eye"></i>';
    }
}

function confirmarEliminar(movimientoId) {
    return confirm(`¿Está seguro de eliminar el movimiento ID ${movimientoId}?\n\nEsta acción es IRREVERSIBLE y borrará definitivamente el registro de la base de datos.\n\nUse esta opción solo si desea rehacer completamente el movimiento.`);
}

// Validación del formulario múltiple
document.getElementById('form-multiple').addEventListener('submit', function(e) {
    const checkboxes = document.querySelectorAll('input[name*="[seleccionado]"]:checked');
    
    if (checkboxes.length === 0) {
        e.preventDefault();
        alert('Debe seleccionar al menos un stock para ajustar.');
        return false;
    }
    
    let hasErrors = false;
    checkboxes.forEach(function(cb) {
        const stockId = cb.name.match(/\[(\d+)\]/)[1];
        const cantidadInput = document.querySelector(`input[name="ajustes[${stockId}][cantidad]"]`);
        
        if (!cantidadInput.value || parseFloat(cantidadInput.value) === 0) {
            cantidadInput.style.borderColor = '#e74c3c';
            cantidadInput.style.boxShadow = '0 0 0 0.2rem rgba(231,76,60,0.25)';
            hasErrors = true;
        } else {
            cantidadInput.style.borderColor = '';
            cantidadInput.style.boxShadow = '';
        }
    });
    
    if (hasErrors) {
        e.preventDefault();
        alert('Todos los stocks seleccionados deben tener una cantidad de ajuste válida (diferente de cero).');
        return false;
    }
    
    return confirm(`¿Confirma procesar ${checkboxes.length} ajuste(s)?\n\nSe modificará el stock y se crearán nuevos movimientos pendientes de revisión.`);
});

// Limpiar estilos de error cuando el usuario escribe
document.addEventListener('input', function(e) {
    if (e.target.type === 'number' && e.target.name && e.target.name.includes('cantidad')) {
        e.target.style.borderColor = '';
        e.target.style.boxShadow = '';
    }
});

// Debug para ajustes múltiples
document.getElementById('form-multiple').addEventListener('submit', function(e) {
    console.log('Formulario enviado');
    const formData = new FormData(this);
    for (let [key, value] of formData.entries()) {
        console.log(key + ': ' + value);
    }
});
</script>
</body>
</html>
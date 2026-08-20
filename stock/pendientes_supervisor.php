<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/notificaciones.php';
require_permission('stock.revision.supervisor', $pdo);

// Establecer encoding correcto
header('Content-Type: text/html; charset=UTF-8');
mb_internal_encoding('UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';
    $comentario_supervisor = trim($_POST['comentario_supervisor'] ?? '');
    $grupo_operacion = $_POST['grupo_operacion'] ?? '';
    $movimiento_id = isset($_POST['movimiento_id']) ? intval($_POST['movimiento_id']) : 0;
    $csrf_token = $_POST['csrf_token'] ?? '';
    $fecha_ingreso_manual = $_POST['fecha_ingreso_manual'] ?? '';

    // Determinar si es acción de grupo o individual
    if (!empty($grupo_operacion) && in_array($accion, ['aprobar', 'rechazar'])) {
        $nuevo_estado = ($accion === 'aprobar') ? 'aprobado' : 'pendiente';
        
        $pdo->beginTransaction();
        try {
            if (!validate_csrf_token($csrf_token)) {
                throw new Exception("Error de validación CSRF.");
            }
            // Regenerar token para el siguiente request
            generate_csrf_token();

            if ($nuevo_estado === 'aprobado') {
                $stmt_grupo = $pdo->prepare("
                    SELECT * FROM movimientos_stock 
                    WHERE grupo_operacion = ? AND estado = 'revisado_operario'
                ");
                $stmt_grupo->execute([$grupo_operacion]);
                $movimientos_grupo = $stmt_grupo->fetchAll();
                
                foreach ($movimientos_grupo as $mov) {
                    $cantidad_final = $mov['cantidad_revisada'] ?? $mov['cantidad'];
                    $fecha_para_stock = !empty($fecha_ingreso_manual) ? $fecha_ingreso_manual : date('Y-m-d');

                    // VALIDACIÓN CRÍTICA: Verificar stock disponible antes de aprobar cualquier resta (salida, ajuste negativo, transferencia origen)
                    if ($mov['stock_id']) {
                        $stmt_check_stock = $pdo->prepare("
                            SELECT 
                                s.cantidad - COALESCE((
                                    SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
                                    FROM movimientos_stock m
                                    WHERE m.stock_id = s.id AND m.estado IN ('pendiente', 'revisado_operario') AND m.id != ?
                                ), 0) as stock_disponible
                            FROM stock s WHERE s.id = ?
                            FOR UPDATE
                        "); // FOR UPDATE bloquea la fila para evitar race conditions
                        $stmt_check_stock->execute([$mov['id'], $mov['stock_id']]);
                        $stock_disponible = $stmt_check_stock->fetchColumn();
                        if ($stock_disponible === false || $cantidad_final > $stock_disponible) {
                            throw new Exception("Stock insuficiente para el movimiento ID {$mov['id']}. Disponible: " . ($stock_disponible ?: 0) . ", Solicitado: {$cantidad_final}. La operación no puede ser aprobada.");
                        }
                        
                        // Es una resta (salida, ajuste negativo, o salida por transferencia)
                        $stmt_stock = $pdo->prepare("SELECT cantidad FROM stock WHERE id = ?");
                        $stmt_stock->execute([$mov['stock_id']]);
                        $stock_actual = $stmt_stock->fetchColumn();
                        
                        if ($stock_actual !== false) {
                            $nueva_cantidad = $stock_actual - $cantidad_final;
                            $stmt_update = $pdo->prepare("UPDATE stock SET cantidad = ? WHERE id = ?");
                            $stmt_update->execute([$nueva_cantidad, $mov['stock_id']]);
                        }
                    } else {
                        // Es una suma (entrada, ajuste positivo, o entrada por transferencia)
                        $lote_buscar = $mov['lote'] ?: '';
                        
                        $stmt_stock = $pdo->prepare("
                            SELECT id, cantidad FROM stock 
                            WHERE producto_id = ? AND cliente_id = ? AND lugar_id = ? AND lote = ?
                        ");
                        $stmt_stock->execute([$mov['producto_id'], $mov['cliente_id'], $mov['lugar_id'], $lote_buscar]);
                        $stock_existente = $stmt_stock->fetch();
                        
                        if ($stock_existente) {
                            $nueva_cantidad = $stock_existente['cantidad'] + $cantidad_final;
                            $stmt_update = $pdo->prepare("
                                UPDATE stock SET cantidad = ?, fecha_ingreso = ? WHERE id = ?
                            ");
                            $stmt_update->execute([$nueva_cantidad, $fecha_para_stock, $stock_existente['id']]);
                            $stock_id = $stock_existente['id'];
                        } else {
                            $stmt_create = $pdo->prepare("
                                INSERT INTO stock (producto_id, cliente_id, lugar_id, cantidad, fecha_ingreso, fecha_vencimiento, lote) 
                                VALUES (?, ?, ?, ?, ?, ?, ?)
                            ");
                            $stmt_create->execute([
                                $mov['producto_id'], 
                                $mov['cliente_id'], 
                                $mov['lugar_id'], 
                                $cantidad_final,
                                $fecha_para_stock,
                                $mov['fecha_vencimiento'], 
                                $lote_buscar
                            ]);
                            $stock_id = $pdo->lastInsertId();
                        }
                        
                        $stmt_mov = $pdo->prepare("UPDATE movimientos_stock SET stock_id = ? WHERE id = ?");
                        $stmt_mov->execute([$stock_id, $mov['id']]);
                    }
                }
            }
            
            $stmt_update = $pdo->prepare("
                UPDATE movimientos_stock 
                SET estado=?, comentario_supervisor=?, fecha_aprobacion=NOW() 
                WHERE grupo_operacion=? AND estado='revisado_operario'
            ");
            $stmt_update->execute([$nuevo_estado, $comentario_supervisor, $grupo_operacion]);

            // Si se aprueba, actualizar estado del remito a 'emitido'
            if ($nuevo_estado === 'aprobado') {
                $stmt_remito_upd = $pdo->prepare("UPDATE remitos SET estado = 'emitido', updated_at = NOW() WHERE grupo_operacion = ? AND estado = 'borrador'");
                $stmt_remito_upd->execute([$grupo_operacion]);
            }

            // Notificar al operario si se devuelve
            if ($accion === 'rechazar' && !empty($movimientos_grupo)) {
                $operario_id = $movimientos_grupo[0]['usuario_id']; // Asumimos que el grupo es de un solo operario
                $mensaje = "La operación '{$grupo_operacion}' fue devuelta a revisión. Motivo: " . ($comentario_supervisor ?: 'Sin comentario');
                $url = '/stock/pendientes_operario.php';
                crear_notificacion($pdo, $operario_id, $mensaje, $url, 'danger');
            }
            
            $pdo->commit();
            header("Location: pendientes_supervisor.php?ok=1");
            exit;
            
        } catch (Exception $e) {
            $pdo->rollBack();
            header("Location: pendientes_supervisor.php?error=1&msg=" . urlencode($e->getMessage()));
            exit;
        }
    } elseif ($movimiento_id > 0 && in_array($accion, ['aprobar', 'rechazar'])) {
        // Lógica para movimiento individual
        $nuevo_estado = ($accion === 'aprobar') ? 'aprobado' : 'pendiente';
        
        $pdo->beginTransaction();
        try {
            if (!validate_csrf_token($csrf_token)) {
                throw new Exception("Error de validación CSRF.");
            }
            // Regenerar token para el siguiente request
            generate_csrf_token();

            $stmt_mov = $pdo->prepare("SELECT * FROM movimientos_stock WHERE id = ? AND estado = 'revisado_operario'");
            $stmt_mov->execute([$movimiento_id]);
            $mov = $stmt_mov->fetch();

            if (!$mov) {
                throw new Exception("Movimiento no encontrado o ya procesado.");
            }

            if ($nuevo_estado === 'aprobado') {
                // Aquí iría la misma lógica de actualización de stock que para un movimiento de grupo
                // (La he omitido por brevedad, pero sería idéntica a la de arriba, solo para $mov)
                $cantidad_final = $mov['cantidad_revisada'] ?? $mov['cantidad'];
                $fecha_para_stock = !empty($fecha_ingreso_manual) ? $fecha_ingreso_manual : date('Y-m-d');

                if ($mov['stock_id']) {
                    // VALIDACIÓN CRÍTICA CON BLOQUEO PARA MOVIMIENTO INDIVIDUAL (Restas)
                    $stmt_check_stock = $pdo->prepare("
                        SELECT 
                            s.cantidad - COALESCE((
                                SELECT SUM(COALESCE(ms.cantidad_revisada, ms.cantidad))
                                FROM movimientos_stock ms
                                WHERE ms.stock_id = s.id AND ms.estado IN ('pendiente', 'revisado_operario') AND ms.id != ?
                            ), 0) as stock_disponible
                        FROM stock s WHERE s.id = ?
                        FOR UPDATE
                    ");
                    $stmt_check_stock->execute([$mov['id'], $mov['stock_id']]);
                    $stock_disponible = $stmt_check_stock->fetchColumn();
                    if ($stock_disponible === false || $cantidad_final > $stock_disponible) {
                        throw new Exception("Stock insuficiente para el movimiento ID {$mov['id']}. Disponible: " . ($stock_disponible ?: 0) . ", Solicitado: {$cantidad_final}. La operación no puede ser aprobada.");
                    }

                    $stmt_update_stock = $pdo->prepare("UPDATE stock SET cantidad = cantidad - ? WHERE id = ?");
                    $stmt_update_stock->execute([$cantidad_final, $mov['stock_id']]);
                } else {
                    // Lógica para movimiento sin stock_id (Sumas)
                    $lote_buscar = $mov['lote'] ?: '';

                    $stmt_stock = $pdo->prepare("SELECT id, cantidad FROM stock WHERE producto_id = ? AND cliente_id = ? AND lugar_id = ? AND lote = ?");
                    $stmt_stock->execute([$mov['producto_id'], $mov['cliente_id'], $mov['lugar_id'], $lote_buscar]);
                    $stock_existente = $stmt_stock->fetch();

                    if ($stock_existente) {
                        $nueva_cantidad = $stock_existente['cantidad'] + $cantidad_final;
                        $stmt_update = $pdo->prepare("UPDATE stock SET cantidad = ?, fecha_ingreso = ? WHERE id = ?");
                        $stmt_update->execute([$nueva_cantidad, $fecha_para_stock, $stock_existente['id']]);
                        $stock_id = $stock_existente['id'];
                    } else {
                        $stmt_create = $pdo->prepare("INSERT INTO stock (producto_id, cliente_id, lugar_id, cantidad, fecha_ingreso, fecha_vencimiento, lote) VALUES (?, ?, ?, ?, ?, ?, ?)");
                        $stmt_create->execute([$mov['producto_id'], $mov['cliente_id'], $mov['lugar_id'], $cantidad_final, $fecha_para_stock, $mov['fecha_vencimiento'], $lote_buscar]);
                        $stock_id = $pdo->lastInsertId();
                    }
                    $stmt_mov_upd = $pdo->prepare("UPDATE movimientos_stock SET stock_id = ? WHERE id = ?");
                    $stmt_mov_upd->execute([$stock_id, $mov['id']]);
                }
            }

            $stmt_update = $pdo->prepare("
                UPDATE movimientos_stock 
                SET estado=?, comentario_supervisor=?, fecha_aprobacion=NOW() 
                WHERE id=? AND estado='revisado_operario'
            ");
            $stmt_update->execute([$nuevo_estado, $comentario_supervisor, $movimiento_id]);

            // Si se aprueba y tiene grupo_operacion, actualizar estado del remito a 'emitido'
            if ($nuevo_estado === 'aprobado' && !empty($mov['grupo_operacion'])) {
                $stmt_remito_upd = $pdo->prepare("UPDATE remitos SET estado = 'emitido', updated_at = NOW() WHERE grupo_operacion = ? AND estado = 'borrador'");
                $stmt_remito_upd->execute([$mov['grupo_operacion']]);
            }

            // Notificar al operario si se devuelve
            if ($accion === 'rechazar') {
                $operario_id = $mov['usuario_id'];
                $mensaje = "El movimiento #{$movimiento_id} fue devuelto a revisión. Motivo: " . ($comentario_supervisor ?: 'Sin comentario');
                $url = '/stock/pendientes_operario.php';
                crear_notificacion($pdo, $operario_id, $mensaje, $url, 'danger');
            }
            
            $pdo->commit();
            header("Location: pendientes_supervisor.php?ok=1");
            exit;
            
        } catch (Exception $e) {
            $pdo->rollBack();
            header("Location: pendientes_supervisor.php?error=1&msg=" . urlencode($e->getMessage()));
            exit;
        }
    }
}

$stmt_operaciones = $pdo->query("
    SELECT 
        m.grupo_operacion,
        COUNT(*) as total_movimientos,
        GROUP_CONCAT(DISTINCT m.tipo) as tipos,
        SUM(m.cantidad) as cantidad_total,
        SUM(COALESCE(m.cantidad_revisada, m.cantidad)) as cantidad_revisada_total,
        GROUP_CONCAT(DISTINCT p.descripcion SEPARATOR ', ') as productos,
        GROUP_CONCAT(DISTINCT c.razon_social SEPARATOR ', ') as clientes,
        GROUP_CONCAT(DISTINCT COALESCE(s.lote, m.lote) SEPARATOR ', ') as lotes,
        GROUP_CONCAT(DISTINCT CONCAT(d.nombre, ' - ', l.codigo) SEPARATOR ', ') as lugares,
        MAX(m.comentario_operario) as comentario_operario,
        MIN(m.id) as primer_mov_id,
        MIN(m.fecha_creacion) as fecha_creacion, 
        MAX(m.fecha_revision_operario) as fecha_revision_operario
    FROM movimientos_stock m
    LEFT JOIN stock s ON m.stock_id = s.id
    LEFT JOIN productos p ON m.producto_id = p.id
    LEFT JOIN clientes c ON m.cliente_id = c.id
    LEFT JOIN lugares l ON m.lugar_id = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    WHERE m.estado = 'revisado_operario' 
    AND m.grupo_operacion IS NOT NULL 
    AND m.grupo_operacion != ''
    GROUP BY m.grupo_operacion

    UNION ALL

    SELECT
        NULL as grupo_operacion,
        1 as total_movimientos,
        m.tipo as tipos,
        m.cantidad as cantidad_total,
        COALESCE(m.cantidad_revisada, m.cantidad) as cantidad_revisada_total,
        p.descripcion as productos,
        c.razon_social as clientes,
        COALESCE(s.lote, m.lote) as lotes,
        CONCAT(d.nombre, ' - ', l.codigo) as lugares,
        m.comentario_operario,
        m.id as primer_mov_id,
        m.fecha_creacion,
        m.fecha_revision_operario
    FROM movimientos_stock m
    LEFT JOIN stock s ON m.stock_id = s.id
    LEFT JOIN productos p ON m.producto_id = p.id
    LEFT JOIN clientes c ON m.cliente_id = c.id
    LEFT JOIN lugares l ON m.lugar_id = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    WHERE m.estado = 'revisado_operario'
    AND (m.grupo_operacion IS NULL OR m.grupo_operacion = '')

    ORDER BY fecha_revision_operario ASC
");
$operaciones = $stmt_operaciones->fetchAll();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Aprobación de Movimientos (Supervisor)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --success-gradient: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);
            --danger-gradient: linear-gradient(135deg, #ff6b6b 0%, #ee5a24 100%);
            --warning-gradient: linear-gradient(135deg, #ffc107 0%, #ff8f00 100%);
            --card-shadow: 0 20px 60px -10px rgba(13, 28, 39, 0.4);
            --transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        body {
            background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
            font-family: 'Inter', sans-serif;
            min-height: 100vh;
            padding: 20px 0;
        }

        .main-card {
            max-width: 1200px;
            margin: 0 auto;
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(20px);
            border-radius: 24px;
            box-shadow: var(--card-shadow);
            border: 1px solid rgba(255, 255, 255, 0.2);
            overflow: hidden;
        }

        .header-section {
            background: var(--primary-gradient);
            color: white;
            padding: 2.5rem;
            text-align: center;
        }

        .header-title {
            font-size: 2rem;
            font-weight: 700;
            margin: 0;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .header-subtitle {
            margin: 0.5rem 0 0 0;
            opacity: 0.9;
            font-size: 1.1rem;
        }

        .content-section {
            padding: 2.5rem;
        }

        .section-header {
            display: flex;
            align-items: center;
            gap: 1rem;
            margin-bottom: 2rem;
            padding-bottom: 1rem;
            border-bottom: 2px solid #f8f9fa;
        }

        .section-header h4 {
            margin: 0;
            font-weight: 600;
        }

        .grupo-card {
            background: rgba(255, 255, 255, 0.8);
            border-radius: 16px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            border: 1px solid rgba(0, 0, 0, 0.1);
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.08);
            transition: var(--transition);
        }

        .grupo-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.12);
        }

        .grupo-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 2rem;
        }

        .grupo-info {
            flex: 1;
            min-width: 0; /* Fix para que el text-truncate funcione dentro de un flex container */
            overflow-wrap: break-word;
        }

        .grupo-info h5 {
            color: #2c3e50;
            margin-bottom: 1rem;
            font-weight: 600;
        }

        .grupo-details p {
            margin-bottom: 0.5rem;
            color: #495057;
            line-height: 1.5;
        }

        .diferencia-importante {
            background: linear-gradient(135deg, rgba(255, 193, 7, 0.1) 0%, rgba(255, 133, 27, 0.1) 100%);
            border: 1px solid rgba(255, 193, 7, 0.3);
            border-radius: 8px;
            padding: 1rem;
            margin: 1rem 0;
            display: flex;
            align-items: flex-start;
            gap: 0.5rem;
        }

        .form-section {
            min-width: 320px;
        }

        .alert {
            border-radius: 12px;
            border: none;
            padding: 1.25rem 1.5rem;
            margin-bottom: 2rem;
            font-weight: 500;
        }

        .alert-success {
            background: linear-gradient(135deg, rgba(79, 172, 254, 0.1) 0%, rgba(0, 242, 254, 0.1) 100%);
            color: #198754;
            border-left: 4px solid #198754;
        }

        .alert-danger {
            background: linear-gradient(135deg, rgba(255, 107, 107, 0.1) 0%, rgba(238, 90, 36, 0.1) 100%);
            color: #dc3545;
            border-left: 4px solid #dc3545;
        }

        .alert-info {
            background: linear-gradient(135deg, rgba(33, 150, 243, 0.1) 0%, rgba(21, 101, 192, 0.1) 100%);
            color: #0d6efd;
            border-left: 4px solid #0d6efd;
        }

        .btn {
            border-radius: 10px;
            padding: 0.75rem 1.5rem;
            font-weight: 600;
            transition: var(--transition);
            border: none;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
        }

        .btn-success {
            background: var(--success-gradient);
            color: white;
        }

        .btn-danger {
            background: var(--danger-gradient);
            color: white;
        }

        .btn-secondary {
            background: linear-gradient(135deg, #6c757d 0%, #495057 100%);
            color: white;
        }

        .btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.2);
        }

        .form-control {
            border: 2px solid #e9ecef;
            border-radius: 8px;
            padding: 0.75rem;
            transition: var(--transition);
        }

        .form-control:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        }

        .status-badge {
            display: inline-block;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.85rem;
            font-weight: 600;
            background: var(--warning-gradient);
            color: white;
        }

        @media (max-width: 768px) {
            .grupo-header {
                flex-direction: column;
                gap: 1rem;
            }
            
            .form-section {
                min-width: auto;
                width: 100%;
            }
            
            .content-section {
                padding: 1.5rem;
            }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="main-card">
        <div class="header-section">
            <h1 class="header-title">
                <i class="bi bi-shield-check me-3"></i>
                Aprobación de Movimientos
            </h1>
            <p class="header-subtitle">
                Revisa y aprueba las operaciones de stock revisadas por los operarios
            </p>
        </div>
        
        <div class="content-section">
            <?php if(isset($_GET['ok'])): ?>
                <div class="alert alert-success">
                    <i class="bi bi-check-circle-fill me-2"></i>
                    ¡Operación realizada exitosamente! El stock ha sido actualizado correctamente.
                </div>
            <?php endif; ?>
            
            <?php if(isset($_GET['error'])): ?>
                <div class="alert alert-danger">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                    <strong>Error:</strong> <?= htmlspecialchars($_GET['msg'] ?? 'Error desconocido') ?>
                </div>
            <?php endif; ?>

            <?php if($operaciones): ?>
                <div class="section-header">
                    <i class="bi bi-collection text-warning"></i>
                    <h4 class="text-warning">Operaciones Revisadas por Operarios (<?= count($operaciones) ?>)</h4>
                </div>
                
                <?php foreach($operaciones as $op): ?>
                    <div class="grupo-card">
                        <div class="grupo-header">
                            <div class="grupo-info">
                                <h5>
                                    <strong><?= $op['grupo_operacion'] ? 'Grupo:' : 'Movimiento Individual:' ?></strong> <?= htmlspecialchars($op['grupo_operacion'] ?: '#' . $op['primer_mov_id']) ?>
                                    <span class="status-badge ms-2">REVISADO POR OPERARIO</span>
                                </h5>
                                <div class="grupo-details">
                                    <p>
                                        <strong><i class="bi bi-arrow-repeat me-1"></i>Movimientos:</strong> <?= $op['total_movimientos'] ?> |
                                        <strong><i class="bi bi-tag me-1"></i>Tipos:</strong> <?= htmlspecialchars($op['tipos']) ?>
                                    </p>
                                    <p title="<?= htmlspecialchars($op['productos']) ?>">
                                        <strong><i class="bi bi-box me-1"></i>Productos:</strong> 
                                        <?= htmlspecialchars($op['productos']) ?>
                                    </p>
                                    <p>
                                        <strong><i class="bi bi-people me-1"></i>Clientes:</strong> 
                                        <?= htmlspecialchars($op['clientes']) ?>
                                    </p>
                                    <?php if(!empty($op['lotes'])): ?>
                                    <p>
                                        <strong><i class="bi bi-tags me-1"></i>Lotes:</strong> 
                                        <span class="badge bg-secondary"><?= htmlspecialchars($op['lotes']) ?></span>
                                    </p>
                                    <?php endif; ?>
                                    <p>
                                        <strong><i class="bi bi-geo-alt me-1"></i>Lugares:</strong> 
                                        <?= htmlspecialchars($op['lugares']) ?>
                                    </p>
                                    <p>
                                        <strong><i class="bi bi-calculator me-1"></i>Cantidad Total:</strong> 
                                        <?= number_format((float)$op['cantidad_total'], 3, '.', ',') ?>
                                        
                                        <?php if(number_format((float)$op['cantidad_revisada_total'], 3) != number_format((float)$op['cantidad_total'], 3)): ?>
                                            → <strong>Revisada:</strong> 
                                            <span class="text-danger fw-bold">
                                                <?= number_format((float)$op['cantidad_revisada_total'], 3, '.', ',') ?>
                                            </span>
                                        <?php endif; ?>
                                    </p>
                                    <p>
                                        <strong><i class="bi bi-calendar me-1"></i>Fecha Registro:</strong> 
                                        <?= date('d/m/Y H:i', strtotime($op['fecha_creacion'])) ?>
                                    </p>
                                    <p>
                                        <strong><i class="bi bi-calendar-check me-1"></i>Fecha Revisión:</strong> 
                                        <?= date('d/m/Y H:i', strtotime($op['fecha_revision_operario'])) ?>
                                    </p>
                                    
                                    <?php if(number_format((float)$op['cantidad_revisada_total'], 3) != number_format((float)$op['cantidad_total'], 3)): ?>
                                        <div class="diferencia-importante">
                                            <i class="bi bi-exclamation-triangle-fill text-warning"></i>
                                            <div>
                                                <strong>¡ATENCIÓN!</strong> La cantidad revisada difiere de la original.<br>
                                                <strong>Diferencia:</strong> <?= number_format((float)($op['cantidad_revisada_total'] - $op['cantidad_total']), 3, '.', ',') ?><br>
                                                <small class="text-muted">Al aprobar se aplicará la cantidad REVISADA al stock.</small>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <?php if($op['comentario_operario']): ?>
                                        <p>
                                            <strong><i class="bi bi-chat-text me-1"></i>Comentario Operario:</strong> 
                                            <em><?= htmlspecialchars($op['comentario_operario']) ?></em>
                                        </p>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <div class="form-section">
                                <form method="post" class="d-flex flex-column gap-3">
                                    <?php if ($op['grupo_operacion']): ?>
                                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                                        <input type="hidden" name="grupo_operacion" value="<?= htmlspecialchars($op['grupo_operacion']) ?>">
                                    <?php else: ?>
                                        <input type="hidden" name="movimiento_id" value="<?= $op['primer_mov_id'] ?>">
                                    <?php endif; ?>
                                    
                                    <div>
                                        <label class="form-label fw-semibold">
                                            <i class="bi bi-calendar-date me-1"></i>Fecha de Ingreso (Opcional)
                                        </label>
                                        <input type="date" name="fecha_ingreso_manual" class="form-control" 
                                               value="<?= date('Y-m-d') ?>"
                                               title="Fecha real de ingreso del producto al depósito">
                                        <small class="text-muted">Si no se cambia, se usa la fecha actual</small>
                                    </div>
                                    
                                    <div>
                                        <label class="form-label fw-semibold">
                                            <i class="bi bi-chat-square-text me-1"></i>Comentario del Supervisor
                                        </label>
                                        <textarea name="comentario_supervisor" class="form-control" 
                                                placeholder="Ingrese sus observaciones..." rows="3"></textarea>
                                    </div>
                                    
                                    <div class="d-flex gap-2">
                                        <button type="submit" name="accion" value="aprobar" 
                                                class="btn btn-success flex-fill">
                                            <i class="bi bi-check-circle"></i> Aprobar
                                        </button>
                                        <button type="submit" name="accion" value="rechazar" 
                                                class="btn btn-danger flex-fill">
                                            <i class="bi bi-x-circle"></i> Rechazar
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="alert alert-info text-center">
                    <i class="bi bi-info-circle-fill me-2"></i>
                    <div>
                        <strong>No hay operaciones revisadas pendientes de aprobación.</strong><br>
                        <small class="text-muted">Los operarios no han enviado operaciones para supervisión o todas han sido procesadas.</small>
                    </div>
                </div>
            <?php endif; ?>

            <div class="text-center mt-4">
                <a href="../public/dashboard.php" class="btn btn-secondary btn-lg">
                    <i class="bi bi-house-door"></i> Ir al Dashboard
                </a>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
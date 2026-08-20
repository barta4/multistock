<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();
require_once __DIR__.'/../includes/notificaciones.php';

// Obtenemos el movimiento o grupo a revisar
$mov_id = intval($_GET['mov_id'] ?? 0);
$grupo = $_GET['grupo'] ?? '';

if ($mov_id <= 0 && empty($grupo)) {
    echo "Movimiento o grupo inválido.";
    exit; 
}

$movimientos = [];
$es_grupo = false;

if (!empty($grupo)) {
    // Si se provee un grupo, obtener todos sus movimientos pendientes
    $stmt = $pdo->prepare("
        SELECT m.*, 
               p.descripcion AS producto, 
               p.unidad,
               c.razon_social AS cliente, 
               CONCAT(d.nombre, ' - ', l.codigo) AS lugar_completo,
               l.codigo AS lugar
        FROM movimientos_stock m
        JOIN productos p ON m.producto_id = p.id
        LEFT JOIN clientes c ON m.cliente_id = c.id
        LEFT JOIN lugares l ON m.lugar_id = l.id
        LEFT JOIN depositos d ON l.deposito_id = d.id
        WHERE m.grupo_operacion = ? AND m.estado = 'pendiente'
        ORDER BY p.descripcion, m.lote
    ");
    $stmt->execute([$grupo]);
    $movimientos = $stmt->fetchAll();
    $es_grupo = true;
} elseif ($mov_id > 0) {
    // Si se provee un mov_id, primero buscar ese movimiento para ver si pertenece a un grupo
    $stmt_check_group = $pdo->prepare("SELECT grupo_operacion FROM movimientos_stock WHERE id = ?");
    $stmt_check_group->execute([$mov_id]);
    $grupo_encontrado = $stmt_check_group->fetchColumn();
    
    if ($grupo_encontrado) {
        // Si pertenece a un grupo, cargamos todo el grupo
        header("Location: revision_operario.php?grupo=" . urlencode($grupo_encontrado));
        exit;
    } else {
        // Si es un movimiento individual sin grupo
        $stmt = $pdo->prepare("
            SELECT m.*, 
                   p.descripcion AS producto, p.unidad, 
                   c.razon_social AS cliente, 
                   CONCAT(d.nombre, ' - ', l.codigo) AS lugar_completo, 
                   l.codigo AS lugar
            FROM movimientos_stock m 
            JOIN productos p ON m.producto_id = p.id 
            LEFT JOIN clientes c ON m.cliente_id = c.id 
            LEFT JOIN lugares l ON m.lugar_id = l.id 
            LEFT JOIN depositos d ON l.deposito_id = d.id 
            WHERE m.id = ?");
        $stmt->execute([$mov_id]);
        $mov = $stmt->fetch();
        $movimientos = $mov ? [$mov] : [];
        $es_grupo = true;
    }
}

// Solución segura para obtener lotes de salidas sin romper la consulta principal
foreach ($movimientos as $key => $movimiento) {
    if ($movimiento['tipo'] === 'salida' && !empty($movimiento['stock_id'])) {
        $stmt_lote = $pdo->prepare("SELECT lote FROM stock WHERE id = ?");
        $stmt_lote->execute([$movimiento['stock_id']]);
        $lote_salida = $stmt_lote->fetchColumn();
        if ($lote_salida) {
            // Añadimos el lote al array del movimiento para usarlo en la vista
            $movimientos[$key]['lote_salida'] = $lote_salida;
        }
    }
}

if (!$movimientos) { 
    echo "Movimiento(s) no encontrado(s)."; 
    exit; 
}

// Para compatibilidad con código existente
$mov = $movimientos[0];
$tipo_operacion = $mov['tipo'];
$cantidad_total = array_sum(array_column($movimientos, 'cantidad'));

// Función para determinar urgencia
function getUrgencyStatus($fecha_proxima, $fecha_vencimiento) {
    $hoy = new DateTime();
    $urgency = ['class' => '', 'text' => '', 'icon' => ''];
    
    if ($fecha_proxima) {
        $fecha_llegada = new DateTime($fecha_proxima);
        $diff_llegada = $hoy->diff($fecha_llegada);
        $dias_llegada = $diff_llegada->days * ($fecha_llegada < $hoy ? -1 : 1);
        
        if ($dias_llegada < 0) {
            $urgency = ['class' => 'text-danger fw-bold', 'text' => 'Llegada vencida', 'icon' => 'bi-exclamation-triangle-fill'];
        } elseif ($dias_llegada <= 1) {
            $urgency = ['class' => 'text-warning fw-bold', 'text' => 'Llegada urgente', 'icon' => 'bi-clock-fill'];
        } elseif ($dias_llegada <= 3) {
            $urgency = ['class' => 'text-info fw-bold', 'text' => 'Llegada próxima', 'icon' => 'bi-info-circle-fill'];
        }
    }
    
    if ($fecha_vencimiento) {
        $fecha_venc = new DateTime($fecha_vencimiento);
        $diff_venc = $hoy->diff($fecha_venc);
        $dias_venc = $diff_venc->days * ($fecha_venc < $hoy ? -1 : 1);
        
        if ($dias_venc < 0) {
            $urgency = ['class' => 'text-danger fw-bold blink', 'text' => 'VENCIDO', 'icon' => 'bi-exclamation-triangle-fill'];
        } elseif ($dias_venc <= 3) {
            $urgency = ['class' => 'text-danger fw-bold', 'text' => 'Por vencer', 'icon' => 'bi-exclamation-triangle-fill'];
        } elseif ($dias_venc <= 7) {
            $urgency = ['class' => 'text-warning fw-bold', 'text' => 'Vence pronto', 'icon' => 'bi-exclamation-circle-fill'];
        }
    }
    
    return $urgency;
}

// Función para formatear fechas
function formatDate($fecha) {
    if (!$fecha) return '<span class="text-muted">No definida</span>';
    $date = new DateTime($fecha);
    $hoy = new DateTime();
    $diff = $hoy->diff($date);
    $dias = $diff->days * ($date < $hoy ? -1 : 1);
    
    $formatted = $date->format('d/m/Y');
    
    if ($dias < 0) {
        return '<span class="text-danger fw-bold">' . $formatted . ' <small>(Hace ' . abs($dias) . ' días)</small></span>';
    } elseif ($dias == 0) {
        return '<span class="text-warning fw-bold">' . $formatted . ' <small>(HOY)</small></span>';
    } elseif ($dias <= 7) {
        return '<span class="text-info fw-bold">' . $formatted . ' <small>(En ' . $dias . ' días)</small></span>';
    }
    
    return '<span>' . $formatted . '</span>';
}

$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
    } else {
        generate_csrf_token();
        if ($es_grupo) {
            // Procesar múltiples movimientos
            $cantidades_revisadas = $_POST['cantidad_revisada'] ?? [];
            $comentarios = $_POST['comentario_operario'] ?? [];
            $comentario_general = trim($_POST['comentario_general'] ?? '');

            $errores = [];
            foreach ($movimientos as $i => $movimiento) {
                $cantidad_revisada = floatval($cantidades_revisadas[$i] ?? 0);
                if ($cantidad_revisada < 0) {
                    $errores[] = "La cantidad del producto '" . $movimiento['producto'] . "' no puede ser negativa.";
                }
                // VALIDACIÓN CRÍTICA: Para salidas, la cantidad revisada no puede ser mayor a la original.
                if ($movimiento['tipo'] === 'salida' && $cantidad_revisada > $movimiento['cantidad']) {
                    $errores[] = "Para el producto '" . $movimiento['producto'] . "', la cantidad revisada (" . $cantidad_revisada . ") no puede ser mayor que la cantidad de salida original (" . $movimiento['cantidad'] . ").";
                }
            }

            if (!empty($errores)) {
                $error = implode('<br>', $errores);
            } else {
                $pdo->beginTransaction();
                try {
                    foreach ($movimientos as $i => $movimiento) {
                        $cantidad_revisada = floatval($cantidades_revisadas[$i] ?? 0);
                        $comentario_individual = trim($comentarios[$i] ?? '');
                        
                        $comentario_final = $comentario_individual;
                        if ($comentario_general) {
                            $comentario_final = $comentario_general . ($comentario_individual ? ' | ' . $comentario_individual : '');
                        }

                        $stmt_update = $pdo->prepare("
                            UPDATE movimientos_stock 
                            SET cantidad_revisada = ?, comentario_operario = ?, estado = 'revisado_operario', fecha_revision_operario = NOW(), revisor_operario_id = ?
                            WHERE id = ?
                        ");
                        $stmt_update->execute([$cantidad_revisada, $comentario_final, $_SESSION['user_id'], $movimiento['id']]);
                    }

                    $pdo->commit();

                    // --- CREAR NOTIFICACIÓN ---
                    // 1. Obtener IDs de supervisores y admins
                    $stmt_users = $pdo->query("SELECT u.id FROM usuarios u JOIN roles r ON u.rol_id = r.id WHERE r.nombre IN ('admin', 'supervisor')");
                    $supervisores_ids = $stmt_users->fetchAll(PDO::FETCH_COLUMN);

                    // 2. Crear el mensaje y la URL
                    $nombre_operario = $_SESSION['username'] ?? 'Un operario';
                    $mensaje = "{$nombre_operario} ha enviado una operación para su aprobación.";
                    $url = '/stock/pendientes_supervisor.php';

                    // 3. Llamar a la función para crear la notificación
                    crear_notificacion($pdo, $supervisores_ids, $mensaje, $url, 'warning');

                    header("Location: pendientes_operario.php?ok=1");
                    exit;
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $error = "Error al procesar la revisión: " . $e->getMessage();
                }
            }
        } else {
            // Procesar movimiento individual
            $cantidad_revisada = floatval($_POST['cantidad_revisada']);
            $comentario_operario = trim($_POST['comentario_operario']);

        if ($mov['tipo'] === 'salida' && $cantidad_revisada > $mov['cantidad']) {
            $error = "La cantidad revisada (" . $cantidad_revisada . ") no puede ser mayor que la cantidad de salida original (" . $mov['cantidad'] . ").";
        } elseif ($cantidad_revisada < 0) {
            $error = "La cantidad no puede ser negativa.";
        } else {
            $stmt = $pdo->prepare("
                UPDATE movimientos_stock 
                SET cantidad_revisada=?, comentario_operario=?, estado='revisado_operario', fecha_revision_operario=NOW(), revisor_operario_id=?
                WHERE id=?
            ");
            $stmt->execute([$cantidad_revisada, $comentario_operario, $_SESSION['user_id'], $mov['id']]);
            header("Location: pendientes_operario.php?ok=1");
            exit;
        }
    }
}
}

// Para formulario individual
$cantidad_revisada = $mov['cantidad_revisada'] ?? $mov['cantidad'];
$comentario_operario = $mov['comentario_operario'] ?? '';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $es_grupo ? 'Revisión de Operación Multi-producto' : 'Revisión de Movimiento' ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="../css/revision.css" rel="stylesheet">
</head>
<body>
    <div class="container">
        <div class="main-card">
            <div class="card-header">
                <h2>
                    <i class="bi bi-clipboard-check me-2"></i>
                    <?= $es_grupo ? 'Revisión de Operación Multi-producto' : 'Revisión de Movimiento' ?>
                </h2>
                <?php if($es_grupo): ?>
                    <p>Revisa y confirma todos los productos de la operación</p>
                <?php endif; ?>
            </div>
            
            <div class="card-body">

                <?php 
                // Determinar si hay urgencias en el grupo/movimiento
                $hay_urgencias = false;
                $tipo_urgencia = '';
                $mensaje_urgencia = '';

                if ($es_grupo) {
                    foreach ($movimientos as $movimiento) {
                        $urgency = getUrgencyStatus($movimiento['fecha_proxima_llegada'], $movimiento['fecha_vencimiento']);
                        if ($urgency['text']) {
                            $hay_urgencias = true;
                            if (strpos($urgency['text'], 'vencid') !== false) {
                                $tipo_urgencia = 'urgency-alert';
                                $mensaje_urgencia = '¡ATENCIÓN CRÍTICA! Hay productos vencidos o con llegadas atrasadas en esta operación.';
                                break;
                            } elseif (strpos($urgency['text'], 'urgente') !== false || strpos($urgency['text'], 'vencer') !== false) {
                                $tipo_urgencia = 'urgency-warning';
                                $mensaje_urgencia = '¡ATENCIÓN! Hay productos con fechas críticas en esta operación.';
                            } elseif (!$tipo_urgencia && strpos($urgency['text'], 'próxima') !== false) {
                                $tipo_urgencia = 'urgency-info';
                                $mensaje_urgencia = 'Información: Hay productos con fechas próximas en esta operación.';
                            }
                        }
                    }
                } else {
                    $urgency = getUrgencyStatus($mov['fecha_proxima_llegada'], $mov['fecha_vencimiento']);
                    if ($urgency['text']) {
                        $hay_urgencias = true;
                        if (strpos($urgency['text'], 'vencid') !== false) {
                            $tipo_urgencia = 'urgency-alert';
                            $mensaje_urgencia = '¡ATENCIÓN CRÍTICA! Este producto está vencido o tiene llegada atrasada.';
                        } elseif (strpos($urgency['text'], 'urgente') !== false || strpos($urgency['text'], 'vencer') !== false) {
                            $tipo_urgencia = 'urgency-warning';
                            $mensaje_urgencia = '¡ATENCIÓN! Este producto tiene fechas críticas.';
                        } else {
                            $tipo_urgencia = 'urgency-info';
                            $mensaje_urgencia = 'Información: Este producto tiene fechas próximas.';
                        }
                    }
                }
                ?>

                <?php if($hay_urgencias): ?>
                    <div class="<?= $tipo_urgencia ?>">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <?= $mensaje_urgencia ?>
                    </div>
                <?php endif; ?>

                <?php if($error): ?>
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <?= $error ?>
                    </div>
                <?php endif; ?>

                <?php if($es_grupo): ?>
                    <!-- Información del Grupo -->
                    <div class="info-group">
                        <h5>
                            <i class="bi bi-info-circle"></i>Información de la Operación
                        </h5>
                        <div class="info-row">
                            <span class="info-label">Tipo de Operación:</span>
                            <span class="info-value">
                                <span class="badge badge-<?= $tipo_operacion ?>">
                                    <i class="bi bi-<?= $tipo_operacion == 'entrada' ? 'box-arrow-in-down' : ($tipo_operacion == 'salida' ? 'box-arrow-up' : 'arrow-repeat') ?>"></i>
                                    <?= ucfirst($tipo_operacion) ?>
                                </span>
                            </span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">ID de Grupo:</span>
                            <span class="info-value"><code><?= htmlspecialchars($grupo) ?></code></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Total de Productos:</span>
                            <span class="info-value"><strong><?= count($movimientos) ?></strong> productos</span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Cantidad Total:</span>
                            <span class="info-value"><strong><?= number_format($cantidad_total, 3) ?></strong></span>
                        </div>
                    </div>

                    <form method="post" autocomplete="off" id="revisionForm">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                        <!-- Tabla de Productos -->
                        <div class="table-container">
                            <div class="table-responsive">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th>Producto</th>
                                            <th>Cliente</th>
                                            <th>Lote</th>
                                            <th>Cant. Reg.</th>
                                            <th>Cant. Rev.</th>
                                            <th>Fechas</th>
                                            <th>Doc.</th>
                                            <th>Observaciones</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($movimientos as $i => $movimiento): ?>
                                        <?php 
                                        $urgency = getUrgencyStatus($movimiento['fecha_proxima_llegada'], $movimiento['fecha_vencimiento']);
                                        $fecha_class = '';
                                        if (strpos($urgency['class'], 'danger') !== false) {
                                            $fecha_class = 'fecha-urgente';
                                        } elseif (strpos($urgency['class'], 'warning') !== false) {
                                            $fecha_class = 'fecha-advertencia';
                                        } elseif (strpos($urgency['class'], 'info') !== false) {
                                            $fecha_class = 'fecha-info';
                                        }
                                        ?>
                                        <tr>
                                            <td>
                                                <div class="producto-info">
                                                    <div class="producto-nombre">
                                                        <?= htmlspecialchars($movimiento['producto']) ?>
                                                    </div>
                                                    <div class="producto-detalles">
                                                        <i class="bi bi-geo-alt"></i> <?= htmlspecialchars($movimiento['lugar_completo']) ?>
                                                    </div>
                                                </div>
                                            </td>
                                            <td>
                                                <small><?= htmlspecialchars($movimiento['cliente']) ?></small>
                                            </td>
                                            <td>
                                                <span class="badge bg-light">
                                                    <?php
                                                    // Priorizar el lote de salida si existe, si no, el lote de entrada
                                                    $lote_a_mostrar = $movimiento['lote_salida'] ?? $movimiento['lote'];
                                                    echo htmlspecialchars($lote_a_mostrar ?: 'Sin lote');
                                                    ?>
                                                </span>
                                            </td>
                                            <td class="text-center">
                                                <strong><?= number_format($movimiento['cantidad'], 2) ?></strong>
                                            </td>
                                            <td>
                                                <input 
                                                    type="number" 
                                                    name="cantidad_revisada[]" 
                                                    required 
                                                    step="0.001" 
                                                    min="0" 
                                                    class="form-control cantidad-input"
                                                    value="<?= floatval($movimiento['cantidad_revisada'] ?? $movimiento['cantidad']) ?>">
                                            </td>
                                            <td class="fecha-cell <?= $fecha_class ?>">
                                                <?php if($movimiento['fecha_vencimiento']): ?>
                                                    <div class="fecha-detalle">
                                                        <i class="bi bi-calendar-x"></i>
                                                        <strong>Venc:</strong> <?= formatDate($movimiento['fecha_vencimiento']) ?>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if($movimiento['fecha_proxima_llegada']): ?>
                                                    <div class="fecha-detalle">
                                                        <i class="bi bi-calendar-event"></i>
                                                        <strong>Lleg:</strong> <?= formatDate($movimiento['fecha_proxima_llegada']) ?>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if($urgency['text']): ?>
                                                    <div class="<?= $urgency['class'] ?>" style="font-size: 0.7rem;">
                                                        <i class="<?= $urgency['icon'] ?>"></i>
                                                        <?= $urgency['text'] ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if($movimiento['numero_documento_cliente']): ?>
                                                    <span class="documento-cliente">
                                                        <?= htmlspecialchars($movimiento['numero_documento_cliente']) ?>
                                                    </span>
                                                <?php else: ?>
                                                    <small class="text-muted">-</small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <input 
                                                    type="text" 
                                                    name="comentario_operario[]" 
                                                    class="form-control" 
                                                    value="<?= htmlspecialchars($movimiento['comentario_operario'] ?? '') ?>" 
                                                    maxlength="255" 
                                                    placeholder="Observaciones">
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Comentario General -->
                        <div class="info-group">
                            <h6>
                                <i class="bi bi-chat-text"></i>Comentario General
                            </h6>
                            <textarea 
                                name="comentario_general" 
                                class="form-control" 
                                rows="3" 
                                maxlength="500"
                                placeholder="Comentario general para toda la operación..."></textarea>
                            <small class="text-muted">Este comentario se aplicará a todos los productos de la operación</small>
                        </div>

                        <div class="form-actions">
                            <?php if (can('stock.revision.supervisor', $pdo)): ?>
                                <a href="../public/dashboard.php" class="btn btn-secondary">
                                    <i class="bi bi-house-door"></i> Volver al Dashboard
                                </a>
                            <?php else: ?>
                                <a href="pendientes_operario.php" class="btn btn-secondary">
                                    <i class="bi bi-arrow-left-circle"></i> Volver
                                </a>
                            <?php endif; ?>
                            <button type="submit" class="btn btn-success">
                                <i class="bi bi-check-circle"></i> Confirmar Revisión Completa
                            </button>
                            <?php
                            // --- LÓGICA CORREGIDA ---
                            // Mostrar el botón si existe un remito para este grupo de operación,
                            // independientemente de si tiene un tercero asignado o no.
                            $mostrar_remito = false;
                            if ($es_grupo && !empty($grupo)) {
                                $stmt_remito_check = $pdo->prepare("SELECT id FROM remitos WHERE grupo_operacion = ? LIMIT 1");
                                $stmt_remito_check->execute([$grupo]);
                                if ($stmt_remito_check->fetch()) $mostrar_remito = true;
                            }
                            if ($mostrar_remito) :
                            ?>
                                <a href="../remitos/genera_remito.php?grupo_operacion=<?= urlencode($grupo) ?>" class="btn btn-info" target="_blank">
                                    <i class="bi bi-printer"></i> Generar Remito
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>

                <?php else: ?>
                    <!-- Movimiento Individual -->
                    <div class="info-group">
                        <h5>
                            <i class="bi bi-box"></i>Información del Producto
                        </h5>
                        <div class="info-row">
                            <span class="info-label">Producto:</span>
                            <span class="info-value"><strong><?= htmlspecialchars($mov['producto']) ?></strong></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Cliente:</span>
                            <span class="info-value"><?= htmlspecialchars($mov['cliente']) ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Lugar:</span>
                            <span class="info-value"><?= htmlspecialchars($mov['lugar_completo'] ?? $mov['lugar']) ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Lote:</span>
                            <span class="info-value">
                                <span class="badge bg-light">
                                    <?php
                                    $lote_a_mostrar = $mov['lote_salida'] ?? $mov['lote'];
                                    echo htmlspecialchars($lote_a_mostrar ?: 'Sin lote');
                                    ?>
                                </span>
                            </span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Tipo:</span>
                            <span class="info-value">
                                <span class="badge badge-<?= $mov['tipo'] ?>">
                                    <i class="bi bi-<?= $mov['tipo'] == 'entrada' ? 'box-arrow-in-down' : ($mov['tipo'] == 'salida' ? 'box-arrow-up' : 'arrow-repeat') ?>"></i>
                                    <?= ucfirst($mov['tipo']) ?>
                                </span>
                            </span>
                        </div>
                        <?php if($mov['fecha_proxima_llegada']): ?>
                        <div class="info-row">
                            <span class="info-label">Fecha Próxima Llegada:</span>
                            <span class="info-value"><?= formatDate($mov['fecha_proxima_llegada']) ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if($mov['fecha_vencimiento']): ?>
                        <div class="info-row">
                            <span class="info-label">Fecha Vencimiento:</span>
                            <span class="info-value"><?= formatDate($mov['fecha_vencimiento']) ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if($mov['numero_documento_cliente']): ?>
                        <div class="info-row">
                            <span class="info-label">Documento Cliente:</span>
                            <span class="info-value">
                                <span class="documento-cliente"><?= htmlspecialchars($mov['numero_documento_cliente']) ?></span>
                            </span>
                        </div>
                        <?php endif; ?>
                        <?php if(!empty($mov['grupo_operacion'])): ?>
                        <div class="info-row">
                            <span class="info-label">Grupo Operación:</span>
                            <span class="info-value"><small><code><?= htmlspecialchars($mov['grupo_operacion']) ?></code></small></span>
                        </div>
                        <?php endif; ?>
                    </div>

                    <form method="post" autocomplete="off" id="revisionForm">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                        <div class="info-group">
                            <h6>
                                <i class="bi bi-calculator"></i>Cantidades
                            </h6>
                            <div class="info-row">
                                <span class="info-label">Cantidad registrada:</span>
                                <span class="info-value"><strong><?= number_format($mov['cantidad'], 3) ?></strong></span>
                            </div>
                            <div class="info-row">
                                <span class="info-label">Cantidad revisada <span class="text-danger">*</span>:</span>
                                <span class="info-value">
                                    <div class="d-flex align-items-center gap-2">
                                        <input 
                                            type="number" 
                                            name="cantidad_revisada" 
                                            required 
                                            step="0.001" 
                                            min="0" 
                                            class="form-control cantidad-input"
                                            value="<?= floatval($cantidad_revisada) ?>">
                                        <small class="text-muted">(editar si es diferente)</small>
                                    </div>
                                </span>
                            </div>
                        </div>

                        <div class="info-group">
                            <h6>
                                <i class="bi bi-chat-text"></i>Observaciones
                            </h6>
                            <textarea 
                                name="comentario_operario" 
                                class="form-control" 
                                rows="3" 
                                maxlength="255"
                                placeholder="Observaciones o comentarios sobre la revisión..."><?= htmlspecialchars($comentario_operario) ?></textarea>
                        </div>

                        <div class="form-actions">
                            <?php if (can('stock.revision.supervisor', $pdo)): ?>
                                <a href="../public/dashboard.php" class="btn btn-secondary">
                                    <i class="bi bi-house-door"></i> Volver al Dashboard
                                </a>
                            <?php else: ?>
                                <a href="pendientes_operario.php" class="btn btn-secondary">
                                    <i class="bi bi-arrow-left-circle"></i> Volver a Pendientes
                                </a>
                            <?php endif; ?>
                            <button type="submit" class="btn btn-success">
                                <i class="bi bi-check-circle"></i> Registrar Revisi�n
                            </button>
                            <?php
                            // Botón de remito para movimiento individual si tiene tercero
                            if (!$es_grupo && !empty($mov['tercero_id']) && !empty($mov['grupo_operacion'])) :
                            ?>
                                <a href="../remitos/genera_remito.php?grupo_operacion=<?= urlencode($mov['grupo_operacion']) ?>" class="btn btn-info" target="_blank">
                                    <i class="bi bi-printer"></i> Generar Remito
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Inicialización cuando se carga la página
        document.addEventListener('DOMContentLoaded', function() {
            initializeRevisionPage();
        });

        function initializeRevisionPage() {
            // Añadir efectos visuales para campos urgentes
            addUrgencyEffects();
            
            // Auto-focus en el primer campo crítico
            autoFocusFirstCritical();
            
            // Validaci�n en tiempo real de cantidades
            setupQuantityValidation();
            
            // Prevenir envío accidental del formulario
            setupFormValidation();
        }

        function addUrgencyEffects() {
            const celdasUrgentes = document.querySelectorAll('.fecha-urgente');
            celdasUrgentes.forEach(celda => {
                celda.style.animation = 'pulseRed 2s infinite';
            });

            const celdasAdvertencia = document.querySelectorAll('.fecha-advertencia');
            celdasAdvertencia.forEach(celda => {
                celda.style.boxShadow = '0 0 8px rgba(255, 193, 7, 0.4)';
            });
        }

        function autoFocusFirstCritical() {
            const urgencyAlert = document.querySelector('.urgency-alert');
            if (urgencyAlert) {
                const firstQuantityInput = document.querySelector('input[name="cantidad_revisada"], input[name="cantidad_revisada[]"]');
                if (firstQuantityInput) {
                    setTimeout(() => {
                        firstQuantityInput.focus();
                        firstQuantityInput.select();
                    }, 500);
                }
            }
        }

        function setupQuantityValidation() {
            const cantidadInputs = document.querySelectorAll('input[name="cantidad_revisada"], input[name="cantidad_revisada[]"]');
            
            cantidadInputs.forEach(input => {
                input.addEventListener('input', function() {
                    validateQuantityInput(this);
                });
                
                input.addEventListener('blur', function() {
                    formatQuantityInput(this);
                });
            });
        }

        function validateQuantityInput(input) {
            const valor = parseFloat(input.value);
            
            // Remover clases anteriores
            input.classList.remove('is-invalid', 'is-valid');
            
            if (isNaN(valor) || valor < 0) {
                input.classList.add('is-invalid');
                showInputError(input, 'La cantidad debe ser un número positivo');
            } else {
                input.classList.add('is-valid');
                hideInputError(input);
                
                // Auto-corrección visual después de un momento
                setTimeout(() => {
                    input.classList.remove('is-valid');
                }, 2000);
            }
        }

        function formatQuantityInput(input) {
            const valor = parseFloat(input.value);
            if (!isNaN(valor) && valor >= 0) {
                input.value = valor.toFixed(3);
            }
        }

        function showInputError(input, message) {
            let errorDiv = input.parentNode.querySelector('.invalid-feedback');
            if (!errorDiv) {
                errorDiv = document.createElement('div');
                errorDiv.className = 'invalid-feedback';
                input.parentNode.appendChild(errorDiv);
            }
            errorDiv.textContent = message;
        }

        function hideInputError(input) {
            const errorDiv = input.parentNode.querySelector('.invalid-feedback');
            if (errorDiv) {
                errorDiv.remove();
            }
        }

        function setupFormValidation() {
            const form = document.getElementById('revisionForm');
            if (form) {
                form.addEventListener('submit', function(e) {
                    if (!validateForm()) {
                        e.preventDefault();
                        return false;
                    }
                    
                    // Confirmación para operaciones críticas
                    const urgencyAlert = document.querySelector('.urgency-alert');
                    if (urgencyAlert) {
                        if (!confirm('¡ATENCIÓN! Esta operación contiene productos críticos. ¿Está seguro de confirmar la revisión?')) {
                            e.preventDefault();
                            return false;
                        }
                    }
                    
                    // Deshabilitar botón para evitar doble envío
                    const submitBtn = form.querySelector('button[type="submit"]');
                    if (submitBtn) {
                        submitBtn.disabled = true;
                        submitBtn.innerHTML = '<i class="bi bi-hourglass-split"></i> Procesando...';
                    }
                });
            }
        }

        function validateForm() {
            const cantidadInputs = document.querySelectorAll('input[name="cantidad_revisada"], input[name="cantidad_revisada[]"]');
            let isValid = true;
            
            cantidadInputs.forEach(input => {
                const valor = parseFloat(input.value);
                if (isNaN(valor) || valor < 0) {
                    validateQuantityInput(input);
                    isValid = false;
                }
            });
            
            if (!isValid) {
                alert('Por favor, corrija los errores en las cantidades antes de continuar.');
                return false;
            }
            
            return true;
        }

        // Añadir animación CSS dinámicamente
        const style = document.createElement('style');
        style.textContent = `
            @keyframes pulseRed {
                0% { box-shadow: 0 0 5px rgba(220, 53, 69, 0.3); }
                50% { box-shadow: 0 0 15px rgba(220, 53, 69, 0.6); }
                100% { box-shadow: 0 0 5px rgba(220, 53, 69, 0.3); }
            }
            
            .invalid-feedback {
                display: block;
                font-size: 0.75rem;
                color: #dc3545;
                margin-top: 0.25rem;
            }
        `;
        document.head.appendChild(style);
    </script>
</body>
</html>
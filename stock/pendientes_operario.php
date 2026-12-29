<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_permission('stock.pendientes.ver', $pdo);

// AJAX check for new tasks
if (isset($_GET['ajax']) && $_GET['ajax'] == '1') {
    header('Content-Type: text/plain');
    $stmt_groups = $pdo->query("SELECT COUNT(DISTINCT grupo_operacion) FROM movimientos_stock WHERE estado = 'pendiente' AND grupo_operacion IS NOT NULL AND grupo_operacion != ''");
    $count_groups = $stmt_groups->fetchColumn() ?: 0;

    $stmt_ind = $pdo->query("SELECT COUNT(*) FROM movimientos_stock WHERE estado = 'pendiente' AND (grupo_operacion IS NULL OR grupo_operacion = '')");
    $count_ind = $stmt_ind->fetchColumn() ?: 0;

    echo $count_groups + $count_ind;
    exit;
}


// Establecer encoding correcto
header('Content-Type: text/html; charset=UTF-8');
mb_internal_encoding('UTF-8');

// OPTIMIZACIÓN: Unificar consultas de grupos e individuales en una sola para mejor rendimiento.
$stmt = $pdo->query("
    SELECT 
        m.grupo_operacion,
        COUNT(*) as num_productos,
        m.tipo,
        SUM(m.cantidad) as cantidad_total,
        MIN(m.fecha_creacion) as fecha_operacion,
        MIN(m.fecha) as fecha_movimiento,
        MIN(m.id) as primer_mov_id,
        GROUP_CONCAT(DISTINCT c.razon_social ORDER BY c.razon_social SEPARATOR ', ') as clientes,
        GROUP_CONCAT(DISTINCT CONCAT(d.nombre, ' - ', l.codigo) ORDER BY d.nombre, l.codigo SEPARATOR ', ') as lugares,
        GROUP_CONCAT(DISTINCT p.descripcion ORDER BY p.descripcion SEPARATOR '|') as productos_lista,
        m.observaciones,
        u.nombre as usuario_nombre,
        m.tercero_id,
        CONCAT(t.nombre, ' ', t.apellido) as tercero_nombre,
        MIN(m.fecha_proxima_llegada) as fecha_proxima_llegada_min,
        MAX(COALESCE(m.fecha_vencimiento, s.fecha_vencimiento)) as fecha_vencimiento_max,
        GROUP_CONCAT(DISTINCT m.numero_documento_cliente ORDER BY m.numero_documento_cliente SEPARATOR ', ') as documentos_cliente
    FROM movimientos_stock m
    LEFT JOIN stock s ON m.stock_id = s.id
    LEFT JOIN productos p ON COALESCE(m.producto_id, s.producto_id) = p.id
    LEFT JOIN clientes c ON COALESCE(m.cliente_id, s.cliente_id) = c.id
    LEFT JOIN lugares l ON COALESCE(m.lugar_id, s.lugar_id) = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    LEFT JOIN usuarios u ON m.usuario_id = u.id
    LEFT JOIN terceros t ON m.tercero_id = t.id
    WHERE m.estado = 'pendiente' 
    AND m.grupo_operacion IS NOT NULL 
    AND m.grupo_operacion != ''
    GROUP BY m.grupo_operacion, m.tipo, m.observaciones, u.nombre, m.tercero_id, t.nombre, t.apellido
    
    UNION ALL
    
    SELECT
        NULL as grupo_operacion,
        1 as num_productos,
        m.tipo,
        m.cantidad as cantidad_total,
        m.fecha_creacion as fecha_operacion,
        m.fecha as fecha_movimiento,
        m.id as primer_mov_id,
        c.razon_social as clientes,
        CONCAT(d.nombre, ' - ', l.codigo) as lugares,
        p.descripcion as productos_lista,
        m.observaciones,
        u.nombre as usuario_nombre,
        m.tercero_id,
        CONCAT(t.nombre, ' ', t.apellido) as tercero_nombre,
        m.fecha_proxima_llegada as fecha_proxima_llegada_min,
        COALESCE(m.fecha_vencimiento, s.fecha_vencimiento) as fecha_vencimiento_max,
        m.numero_documento_cliente as documentos_cliente
    FROM movimientos_stock m
    LEFT JOIN stock s ON m.stock_id = s.id
    LEFT JOIN productos p ON COALESCE(m.producto_id, s.producto_id) = p.id
    LEFT JOIN clientes c ON COALESCE(m.cliente_id, s.cliente_id) = c.id
    LEFT JOIN lugares l ON COALESCE(m.lugar_id, s.lugar_id) = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    LEFT JOIN usuarios u ON m.usuario_id = u.id
    LEFT JOIN terceros t ON m.tercero_id = t.id
    WHERE m.estado = 'pendiente' 
    AND (m.grupo_operacion IS NULL OR m.grupo_operacion = '')

    ORDER BY 
        CASE 
            WHEN fecha_proxima_llegada_min IS NOT NULL AND fecha_proxima_llegada_min < CURDATE() THEN 1
            WHEN fecha_vencimiento_max IS NOT NULL AND fecha_vencimiento_max <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) THEN 2
            WHEN fecha_proxima_llegada_min IS NOT NULL AND fecha_proxima_llegada_min <= DATE_ADD(CURDATE(), INTERVAL 3 DAY) THEN 3
            ELSE 4
        END,
        fecha_proxima_llegada_min ASC,
        fecha_operacion ASC
");
$operaciones_pendientes = $stmt->fetchAll();


// Función para determinar el estado de urgencia por fecha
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
        return $formatted . ' <small class="text-danger">(' . abs($dias) . ' días atrás)</small>';
    } elseif ($dias == 0) {
        return $formatted . ' <small class="text-warning">(HOY)</small>';
    } elseif ($dias <= 7) {
        return $formatted . ' <small class="text-info">(en ' . $dias . ' días)</small>';
    }
    
    return $formatted;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Movimientos pendientes de revisión</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="../css/pendientes.css" rel="stylesheet">
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'operaciones'); ?>

    <div class="background-pattern"></div>
    
    <div class="container">
        <div class="main-card">
            <div class="card-header">
                <h2><i class="bi bi-hourglass-split me-3"></i>Movimientos Pendientes de Revisión</h2>
                <p>Revisa y confirma las operaciones de stock en el depósito - Ordenado por urgencia</p>
            </div>
            
            <div class="card-body">
                <?php if(isset($_GET['ok'])): ?>
                    <div class="alert alert-success">
                        <i class="bi bi-check-circle-fill me-2"></i>
                        ¡Revisión registrada correctamente! El movimiento ha sido enviado al supervisor para aprobación final.
                    </div>
                <?php endif; ?>
                <?php if(isset($_GET['ok_anulado'])): ?>
                    <div class="alert alert-warning">
                        <i class="bi bi-x-circle-fill me-2"></i>
                        ¡Operación anulada correctamente! El remito ha sido cancelado y el stock reservado quedó liberado.
                    </div>
                <?php endif; ?>

                <div class="info-box">
                    <i class="bi bi-info-circle-fill me-2"></i>
                    <strong>Tu función como operario:</strong> Revisar físicamente las operaciones y confirmar las cantidades reales que llegaron al depósito. 
                    Los movimientos están ordenados por urgencia basándose en fechas de llegada y vencimiento.
                </div>

                <!-- Leyenda de Urgencia -->
                <div class="urgency-legend">
                    <h6>
                        <i class="bi bi-palette"></i>Código de Colores por Urgencia
                    </h6>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="legend-item">
                                <div class="legend-color vencido"></div>
                                <span><strong class="text-danger">Vencido/Llegada atrasada</strong> - Atencion inmediata</span>
                            </div>
                            <div class="legend-item">
                                <div class="legend-color por-vencer"></div>
                                <span><strong class="text-warning">Por vencer/Llegada urgente</strong> - Prioridad alta</span>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="legend-item">
                                <div class="legend-color proximo"></div>
                                <span><strong class="text-info">Próximo a vencer/llegar</strong> - Atención próxima</span>
                            </div>
                            <div class="legend-item">
                                <div class="legend-color normal"></div>
                                <span><strong class="text-success">Normal</strong> - Sin urgencia</span>
                            </div>
                        </div>
                    </div>
                </div>

                <?php 
                $total_operaciones = count($operaciones_pendientes);
                $total_productos = array_sum(array_column($operaciones_pendientes, 'num_productos'));

                // Contar urgencias
                $urgencias = ['vencido' => 0, 'por_vencer' => 0, 'proximo' => 0, 'normal' => 0];
                foreach ($operaciones_pendientes as $operacion) {
                    $urgency = getUrgencyStatus($operacion['fecha_proxima_llegada_min'], $operacion['fecha_vencimiento_max']);
                    if (strpos($urgency['class'], 'danger') !== false && strpos($urgency['text'], 'vencid') !== false) {
                        $urgencias['vencido']++;
                    } elseif (strpos($urgency['class'], 'danger') !== false || strpos($urgency['class'], 'warning') !== false) {
                        $urgencias['por_vencer']++;
                    } elseif (strpos($urgency['class'], 'info') !== false) {
                        $urgencias['proximo']++;
                    } else {
                        $urgencias['normal']++;
                    }
                }
                ?>

                <?php if($urgencias['vencido'] > 0): ?>
                    <div class="urgency-banner">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <strong>¡ATENCIÓN!</strong> Hay <?= $urgencias['vencido'] ?> operación(es) con productos vencidos o llegadas atrasadas que requieren atención inmediata.
                    </div>
                <?php endif; ?>

                <?php if($total_operaciones == 0): ?>
                    <div class="alert alert-info text-center">
                        <i class="bi bi-info-circle-fill me-3"></i>
                        <strong>No hay movimientos pendientes de revisión.</strong><br>
                        Todas las operaciones están al día. ¡Excelente trabajo!
                    </div>
                <?php else: ?>
                    <!-- Estadísticas -->
                    <div class="stats-section">
                        <div class="stats-row">
                            <div class="stat-card">
                                <div class="stat-icon">
                                    <i class="bi bi-list-task"></i>
                                </div>
                                <div class="stat-number"><?= $total_operaciones ?></div>
                                <div class="stat-label">Operaciones Pendientes</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-icon">
                                    <i class="bi bi-boxes"></i>
                                </div>
                                <div class="stat-number"><?= $total_productos ?></div>
                                <div class="stat-label">Productos Totales</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-icon" style="background: var(--danger-gradient);">
                                    <i class="bi bi-exclamation-triangle-fill"></i>
                                </div>
                                <div class="stat-number" style="color: #dc3545;"><?= $urgencias['vencido'] + $urgencias['por_vencer'] ?></div>
                                <div class="stat-label">Urgentes</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-icon" style="background: var(--info-gradient);">
                                    <i class="bi bi-clock"></i>
                                </div>
                                <div class="stat-number" style="color: #0dcaf0;"><?= $urgencias['proximo'] ?></div>
                                <div class="stat-label">Próximos</div>
                            </div>
                        </div>
                    </div>

                    <!-- Operaciones -->
                    <?php if($operaciones_pendientes): ?>
                        <?php foreach($operaciones_pendientes as $operacion): ?>
                            <?php 
                            $urgency = getUrgencyStatus($operacion['fecha_proxima_llegada_min'], $operacion['fecha_vencimiento_max']);
                            $urgency_class = '';
                            if (strpos($urgency['class'], 'danger') !== false) {
                                $urgency_class = 'urgente';
                            } elseif (strpos($urgency['class'], 'warning') !== false) {
                                $urgency_class = 'advertencia';
                            } elseif (strpos($urgency['class'], 'info') !== false) {
                                $urgency_class = 'info';
                            }
                            ?>
                            <div class="operacion-group <?= $urgency_class ?>">
                                <div class="operacion-header">
                                    <div class="operacion-info">
                                        <div class="operacion-title">
                                            <div class="d-flex justify-content-between align-items-center w-100">
                                            <span class="cliente-name"><?= htmlspecialchars($operacion['clientes'] ?: 'Sin cliente', ENT_QUOTES, 'UTF-8') ?></span>
                                            <span class="badge badge-<?= $operacion['tipo'] ?>">
                                                <i class="bi bi-<?= $operacion['tipo'] == 'entrada' ? 'box-arrow-in-down' : ($operacion['tipo'] == 'salida' ? 'box-arrow-up' : 'arrow-repeat') ?>"></i>
                                                <?= strtoupper($operacion['tipo']) ?>
                                                </span>
                                            </div>
                                            
                                            <?php if ($urgency['text']): ?>
                                                <div class="mt-2">
                                                    <span class="urgency-badge <?= 
                                                        strpos($urgency['text'], 'vencid') !== false ? 'vencido' : 
                                                        (strpos($urgency['text'], 'urgente') !== false || strpos($urgency['text'], 'vencer') !== false ? 'por-vencer' : 'proximo') 
                                                    ?>">
                                                        <i class="<?= $urgency['icon'] ?>"></i>
                                                        <?= $urgency['text'] ?>
                                                    </span>
                                                </div>
                                            <?php endif; ?>
                                        </div>

                                        <!-- Lista de Productos -->
                                        <?php if($operacion['productos_lista']): ?>
                                        <div class="productos-list">
                                            <div class="productos-list-title">
                                                <i class="bi bi-list-ul"></i>
                                                Productos:
                                            </div>
                                            <div class="productos-items-vertical">
                                                <?php 
                                                $productos = explode('|', $operacion['productos_lista']);
                                                $productos = array_unique($productos);
                                                $contador = 1;
                                                foreach($productos as $producto): ?>
                                                    <div class="producto-item-vertical">
                                                        <?= $contador ?>. <?= htmlspecialchars(trim($producto), ENT_QUOTES, 'UTF-8') ?>
                                                    </div>
                                                <?php 
                                                $contador++;
                                                endforeach; ?>
                                            </div>
                                        </div>
                                        <?php endif; ?>

                                        <!-- Cantidad Total simplificada -->
                                        <div class="cantidad-total-simple">
                                            <strong>Cantidad Total: <?= number_format($operacion['cantidad_total'], 0) ?></strong>
                                        </div>

                                        <div class="operacion-meta">
                                            <strong>Fecha del movimiento:</strong> <?= !empty($operacion['fecha_movimiento']) ? date('d/m/Y', strtotime($operacion['fecha_movimiento'])) : '—' ?> | 
                                            <strong>Cargado:</strong> <?= date('d/m/Y H:i', strtotime($operacion['fecha_operacion'])) ?> | 
                                            <strong>Usuario:</strong> <?= htmlspecialchars($operacion['usuario_nombre'] ?? 'N/A', ENT_QUOTES, 'UTF-8') ?><br>
                                            <?php if($operacion['grupo_operacion']): ?>
                                                <strong>ID Grupo:</strong> <code><?= htmlspecialchars($operacion['grupo_operacion'], ENT_QUOTES, 'UTF-8') ?></code>
                                            <?php else: ?>
                                                <strong>ID Movimiento:</strong> <code>#<?= htmlspecialchars($operacion['primer_mov_id'], ENT_QUOTES, 'UTF-8') ?></code>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <?php if($operacion['fecha_proxima_llegada_min'] || $operacion['fecha_vencimiento_max'] || $operacion['documentos_cliente'] || $operacion['tercero_id'] || $operacion['observaciones']): ?>
                                <div class="operacion-details">
                                    <?php if($operacion['fecha_proxima_llegada_min']): ?>
                                    <div class="detail-item fecha-info">
                                        <div class="detail-label">
                                            <i class="bi bi-calendar-event"></i>
                                            Fecha Próxima Llegada
                                        </div>
                                        <div class="detail-value">
                                            <span class="<?= $urgency['class'] ?>"><?= formatDate($operacion['fecha_proxima_llegada_min']) ?></span>
                                        </div>
                                    </div>
                                    <?php endif; ?>

                                    <?php if($operacion['fecha_vencimiento_max']): ?>
                                    <div class="detail-item fecha-info">
                                        <div class="detail-label">
                                            <i class="bi bi-calendar-x"></i>
                                            Fecha Vencimiento
                                        </div>
                                        <div class="detail-value">
                                            <span class="<?= $urgency['class'] ?>"><?= formatDate($operacion['fecha_vencimiento_max']) ?></span>
                                        </div>
                                    </div>
                                    <?php endif; ?>

                                    <?php if($operacion['documentos_cliente']): ?>
                                    <div class="detail-item documento-info">
                                        <div class="detail-label">
                                            <i class="bi bi-file-text"></i>
                                            Documentos Cliente
                                        </div>
                                        <div class="detail-value"><?= htmlspecialchars($operacion['documentos_cliente'], ENT_QUOTES, 'UTF-8') ?></div>
                                    </div>
                                    <?php endif; ?>
                                    
                                    <?php if($operacion['tercero_id']): ?>
                                    <div class="detail-item">
                                        <div class="detail-label">
                                            <i class="bi bi-person-check"></i>
                                            Destinatario
                                        </div>
                                        <div class="detail-value"><?= htmlspecialchars($operacion['tercero_nombre'], ENT_QUOTES, 'UTF-8') ?></div>
                                    </div>
                                    <?php endif; ?>
                                    
                                    <?php if($operacion['observaciones']): ?>
                                    <div class="detail-item" style="grid-column: 1 / -1;">
                                        <div class="detail-label">
                                            <i class="bi bi-chat-text"></i>
                                            Observaciones
                                        </div>
                                        <div class="detail-value"><?= htmlspecialchars($operacion['observaciones'], ENT_QUOTES, 'UTF-8') ?></div>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>

                                <div class="operacion-footer">
                                    <a href="revision_operario.php?<?= $operacion['grupo_operacion'] ? 'grupo=' . urlencode($operacion['grupo_operacion']) : 'mov_id=' . $operacion['primer_mov_id'] ?>" 
                                       class="btn btn-primary <?= $urgency_class == 'urgente' ? 'pulse' : '' ?>">
                                        <i class="bi bi-clipboard-check"></i> 
                                        <?= $urgency_class == 'urgente' ? '¡Revisar URGENTE!' : ($operacion['grupo_operacion'] ? 'Revisar Operación Completa' : 'Revisar Movimiento') ?>
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>

                <?php endif; ?>

            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Auto-ocultar alertas de éxito/error
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('.alert-success, .alert-danger').forEach(alert => {
                setTimeout(() => {
                    new bootstrap.Alert(alert).close();
                }, 5000);
            });

            // Agregar efectos de hover a las operaciones urgentes
            const operacionesUrgentes = document.querySelectorAll('.operacion-group.urgente');
            operacionesUrgentes.forEach(operacion => {
                // Añadir efecto de parpadeo sutil
                operacion.style.animation = 'pulseUrgent 3s infinite';

                // Hacer que el botón sea más prominente
                const boton = operacion.querySelector('.btn-primary');
                if (boton) {
                    boton.style.background = 'linear-gradient(135deg, #dc3545 0%, #c82333 100%)';
                    boton.style.boxShadow = '0 8px 25px rgba(220, 53, 69, 0.4)';
                }
            });

            // Añadir CSS dinámico para la animación de urgencia
            const style = document.createElement('style');
            style.textContent = `
                @keyframes pulseUrgent {
                    0% { box-shadow: 0 0 0 0 rgba(220, 53, 69, 0.5); }
                    70% { box-shadow: 0 0 0 12px rgba(220, 53, 69, 0); }
                    100% { box-shadow: 0 0 0 0 rgba(220, 53, 69, 0); }
                }
            `;
            document.head.appendChild(style);
        });

        // --- Verificación automática de nuevas tareas ---
        setInterval(function() {
            // Solo recargar si no hay modales abiertos o formularios siendo editados
            if (!document.querySelector('.modal.show') && !document.activeElement.matches('input, textarea, select')) {
                // Verificar si hay nuevos pendientes sin recargar toda la página
                fetch(window.location.href + '&ajax=1')
                    .then(response => response.text())
                    .then(data => {
                        const currentOperations = document.querySelectorAll('.operacion-group').length;
                        const newOperations = parseInt(data, 10);
                        
                        if (!isNaN(newOperations) && newOperations !== currentOperations && !document.getElementById('new-tasks-notification')) {
                            // Mostrar notificación de nuevos pendientes
                            const notification = document.createElement('div');
                            notification.id = 'new-tasks-notification';
                            notification.className = 'alert alert-info position-fixed top-0 start-50 translate-middle-x mt-3 shadow-lg';
                            notification.style.zIndex = '9999';
                            notification.innerHTML = `
                                <i class="bi bi-info-circle-fill me-2"></i>
                                Hay nuevas operaciones pendientes. <a href="#" onclick="window.location.reload(true)" class="alert-link fw-bold">Recargar página</a>
                            `;
                            document.body.appendChild(notification);
                            
                            // Auto-ocultar después de 10 segundos
                            setTimeout(() => {
                                if (notification) {
                                    notification.remove();
                                }
                            }, 20000); // 20 segundos para dar tiempo a verla
                        }
                    })
                    .catch(error => {
                        console.log('Error checking for updates:', error);
                    });
            }
        }, 30000); // 30 segundos
    </script>
</body>
</html>
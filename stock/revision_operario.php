<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();
require_permission('stock.revision.operario', $pdo);
require_once __DIR__.'/../includes/notificaciones.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
asegurar_permisos_movimientos($pdo);
asegurar_esquema_lotes($pdo);

// El operador (rol 1) vuelve a su panel; admin/supervisor a la cola principal
$es_operador_sesion = ((int)($_SESSION['rol_id'] ?? 0) === 1);
$destino_ok = $es_operador_sesion ? '/operador/pendientes.php' : 'pendientes_operario.php';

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
    // Usa LEFT JOIN con stock y COALESCE para soportar movimientos que solo tenían stock_id
    $stmt = $pdo->prepare("
        SELECT m.*, 
               COALESCE(m.producto_id, s.producto_id) AS producto_id,
               COALESCE(m.cliente_id, s.cliente_id) AS cliente_id,
               COALESCE(m.lugar_id, s.lugar_id) AS lugar_id,
               COALESCE(NULLIF(m.lote, ''), s.lote) AS lote,
               COALESCE(m.lote_id, s.lote_id) AS lote_id,
               COALESCE(m.fecha_vencimiento, s.fecha_vencimiento) AS fecha_vencimiento,
               COALESCE(m.fecha_fabricacion, s.fecha_fabricacion) AS fecha_fabricacion,
               COALESCE(p.descripcion, CONCAT('Producto #', COALESCE(m.producto_id, s.producto_id, 0), ' (sin catálogo)')) AS producto, 
               p.codigo AS producto_codigo,
               p.unidad,
               COALESCE(c.razon_social, 'Sin cliente') AS cliente, 
               CONCAT(d.nombre, ' - ', l.codigo) AS lugar_completo,
               l.codigo AS lugar
        FROM movimientos_stock m
        LEFT JOIN stock s ON m.stock_id = s.id
        LEFT JOIN productos p ON COALESCE(m.producto_id, s.producto_id) = p.id
        LEFT JOIN clientes c ON COALESCE(m.cliente_id, s.cliente_id) = c.id
        LEFT JOIN lugares l ON COALESCE(m.lugar_id, s.lugar_id) = l.id
        LEFT JOIN depositos d ON l.deposito_id = d.id
        WHERE m.grupo_operacion = ? AND m.estado = 'pendiente'
        ORDER BY p.descripcion, COALESCE(NULLIF(m.lote, ''), s.lote)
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
        // Si es un movimiento individual sin grupo (incluye movimientos creados solo con stock_id)
        $stmt = $pdo->prepare("
            SELECT m.*, 
                   COALESCE(m.producto_id, s.producto_id) AS producto_id,
                   COALESCE(m.cliente_id, s.cliente_id) AS cliente_id,
                   COALESCE(m.lugar_id, s.lugar_id) AS lugar_id,
                   COALESCE(NULLIF(m.lote, ''), s.lote) AS lote,
                   COALESCE(m.lote_id, s.lote_id) AS lote_id,
                   COALESCE(m.fecha_vencimiento, s.fecha_vencimiento) AS fecha_vencimiento,
                   COALESCE(m.fecha_fabricacion, s.fecha_fabricacion) AS fecha_fabricacion,
                   COALESCE(p.descripcion, CONCAT('Producto #', COALESCE(m.producto_id, s.producto_id, 0), ' (sin catálogo)')) AS producto, 
                   p.codigo AS producto_codigo,
                   p.unidad, 
                   COALESCE(c.razon_social, 'Sin cliente') AS cliente, 
                   CONCAT(d.nombre, ' - ', l.codigo) AS lugar_completo, 
                   l.codigo AS lugar
            FROM movimientos_stock m 
            LEFT JOIN stock s ON m.stock_id = s.id
            LEFT JOIN productos p ON COALESCE(m.producto_id, s.producto_id) = p.id 
            LEFT JOIN clientes c ON COALESCE(m.cliente_id, s.cliente_id) = c.id 
            LEFT JOIN lugares l ON COALESCE(m.lugar_id, s.lugar_id) = l.id 
            LEFT JOIN depositos d ON l.deposito_id = d.id 
            WHERE m.id = ? AND m.estado = 'pendiente'");
        $stmt->execute([$mov_id]);
        $mov = $stmt->fetch();
        $movimientos = $mov ? [$mov] : [];
        $es_grupo = false;
    }
}

// Solución segura para obtener lotes de salidas y estado inmutable del maestro de lotes
foreach ($movimientos as $key => $movimiento) {
    $movimientos[$key]['lote_maestro'] = null;
    if ($movimiento['tipo'] === 'salida' && !empty($movimiento['stock_id'])) {
        $stmt_lote = $pdo->prepare("SELECT lote, fecha_vencimiento, fecha_fabricacion FROM stock WHERE id = ?");
        $stmt_lote->execute([$movimiento['stock_id']]);
        $stock_info = $stmt_lote->fetch(PDO::FETCH_ASSOC);
        if ($stock_info) {
            if ($stock_info['lote']) {
                $movimientos[$key]['lote_salida'] = $stock_info['lote'];
            }
            if (empty($movimiento['fecha_vencimiento']) && !empty($stock_info['fecha_vencimiento'])) {
                $movimientos[$key]['fecha_vencimiento'] = $stock_info['fecha_vencimiento'];
            }
            if (empty($movimiento['fecha_fabricacion']) && !empty($stock_info['fecha_fabricacion'])) {
                $movimientos[$key]['fecha_fabricacion'] = $stock_info['fecha_fabricacion'];
            }
        }
    } elseif (movimiento_direccion($movimiento) === 1 && lote_normalizar_codigo($movimiento['lote'] ?? '') !== '') {
        $movimientos[$key]['lote_maestro'] = lote_buscar_maestro(
            $pdo,
            (int) $movimiento['producto_id'],
            (string) $movimiento['lote']
        );
    }
}

if (!$movimientos) { 
    echo "Movimiento(s) no encontrado(s) o ya han sido revisados."; 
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
            $urgency = ['class' => 'text-danger fw-bold', 'text' => 'Por vencer (' . $dias_venc . 'd)', 'icon' => 'bi-exclamation-triangle-fill'];
        } elseif ($dias_venc <= 7) {
            $urgency = ['class' => 'text-warning fw-bold', 'text' => 'Vence pronto (' . $dias_venc . 'd)', 'icon' => 'bi-exclamation-circle-fill'];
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
        return '<span class="text-danger fw-bold">' . $formatted . ' <small>(Hace ' . abs($dias) . ' d)</small></span>';
    } elseif ($dias == 0) {
        return '<span class="text-warning fw-bold">' . $formatted . ' <small>(HOY)</small></span>';
    } elseif ($dias <= 7) {
        return '<span class="text-info fw-bold">' . $formatted . ' <small>(En ' . $dias . ' d)</small></span>';
    }
    
    return '<span>' . $formatted . '</span>';
}

$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
    } else {
        generate_csrf_token();
        $accion = $_POST['accion'] ?? 'confirmar_revision';

        // 1. ANULACIÓN DIRECTA DE LA OPERACIÓN / MOVIMIENTO
        if ($accion === 'anular_operacion') {
            if (!puede_cancelar_movimiento($pdo)) {
                $error = "No tienes permisos para anular esta operación.";
            } else {
                $motivo = trim($_POST['motivo_anulacion'] ?? '');
                if (empty($motivo)) {
                    $error = "Debes ingresar un motivo obligatorio para anular la operación.";
                } else {
                    try {
                        cancelar_operacion_stock(
                            $pdo,
                            $es_grupo ? $grupo : null,
                            (int)$_SESSION['user_id'],
                            $motivo,
                            !$es_grupo ? $mov['id'] : null
                        );
                        $destino = $es_operador_sesion ? '/operador/pendientes.php' : (can('stock.revision.supervisor', $pdo) ? 'pendientes_supervisor.php' : 'pendientes_operario.php');
                        header("Location: {$destino}?ok_anulado=1");
                        exit;
                    } catch (Exception $e) {
                        $error = "Error al anular la operación: " . $e->getMessage();
                    }
                }
            }
        } elseif ($es_grupo) {
            // Procesar múltiples movimientos
            $cantidades_revisadas = $_POST['cantidad_revisada'] ?? [];
            $fechas_vencimiento = $_POST['fecha_vencimiento'] ?? [];
            $fechas_fabricacion = $_POST['fecha_fabricacion'] ?? [];
            $comentarios = $_POST['comentario_operario'] ?? [];
            $comentario_general = trim($_POST['comentario_general'] ?? '');

            $errores = [];
            $suma_cantidades = 0;
            $fechas_validadas = [];
            $lotes_del_grupo = [];
            foreach ($movimientos as $i => $movimiento) {
                $raw_rev = trim(strval($cantidades_revisadas[$i] ?? '0'));
                if (strpos($raw_rev, '.') !== false || strpos($raw_rev, ',') !== false || !ctype_digit($raw_rev) || intval($raw_rev) < 0) {
                    $errores[] = "La cantidad del producto '" . htmlspecialchars($movimiento['producto']) . "' debe ser un número entero (sin decimales). Se recibió '{$raw_rev}'.";
                }
                $cantidad_revisada = intval($raw_rev);
                // VALIDACIÓN: Para salidas, la cantidad revisada no puede ser mayor a la original.
                if ($movimiento['tipo'] === 'salida' && $cantidad_revisada > intval($movimiento['cantidad'])) {
                    $errores[] = "Para el producto '" . htmlspecialchars($movimiento['producto']) . "', la cantidad revisada (" . $cantidad_revisada . ") no puede ser mayor que la cantidad de salida original (" . intval($movimiento['cantidad']) . ").";
                }
                $suma_cantidades += $cantidad_revisada;

                $venc_raw = array_key_exists($i, $fechas_vencimiento) ? $fechas_vencimiento[$i] : ($movimiento['fecha_vencimiento'] ?? null);
                $fab_raw  = array_key_exists($i, $fechas_fabricacion) ? $fechas_fabricacion[$i] : ($movimiento['fecha_fabricacion'] ?? null);

                try {
                    [$venc_norm, $fab_norm] = lote_validar_fechas($venc_raw, $fab_raw);
                    if (movimiento_direccion($movimiento) === 1 && $cantidad_revisada > 0) {
                        lote_validar_en_batch($lotes_del_grupo, (int)$movimiento['producto_id'], $movimiento['lote'], $venc_norm, $fab_norm);
                        lote_validar_consistencia($pdo, (int)$movimiento['producto_id'], $movimiento['lote'], $venc_norm, $fab_norm, (int)$movimiento['id'], $grupo);
                    }
                    $fechas_validadas[$i] = [$venc_norm, $fab_norm];
                } catch (Exception $e_lote) {
                    $errores[] = "Producto '" . htmlspecialchars($movimiento['producto']) . "': " . htmlspecialchars($e_lote->getMessage());
                }
            }

            if (!empty($errores)) {
                $error = implode('<br>', $errores);
            } elseif ($suma_cantidades == 0) {
                // CASO SALDO 0: Todas las líneas se dejaron en 0 -> equivale a anular la operación
                if (!puede_cancelar_movimiento($pdo)) {
                    $error = "Todas las cantidades están en 0. No tienes permisos para anular esta operación.";
                } else {
                    $motivo_cero = $comentario_general ?: trim($comentarios[0] ?? '') ?: 'Cantidades revisadas en 0 (Mercadería no entregada / Operación llevada a saldo 0)';
                    $ids_revisados_cero = array_map('intval', array_column($movimientos, 'id'));
                    try {
                        cancelar_operacion_stock($pdo, $grupo, (int)$_SESSION['user_id'], $motivo_cero, null, $ids_revisados_cero);
                        $destino = $es_operador_sesion ? '/operador/pendientes.php' : (can('stock.revision.supervisor', $pdo) ? 'pendientes_supervisor.php' : 'pendientes_operario.php');
                        header("Location: {$destino}?ok_anulado=1");
                        exit;
                    } catch (Exception $e) {
                        $error = "Error al procesar la anulación por saldo 0: " . $e->getMessage();
                    }
                }
            } else {
                $pdo->beginTransaction();
                try {
                    foreach ($movimientos as $i => $movimiento) {
                        $cantidad_revisada = intval($cantidades_revisadas[$i] ?? 0);
                        [$fecha_venc_item, $fecha_fab_item] = $fechas_validadas[$i] ?? [null, null];
                        $comentario_individual = trim($comentarios[$i] ?? '');
                        
                        $comentario_final = $comentario_individual;
                        if ($comentario_general) {
                            $comentario_final = $comentario_general . ($comentario_individual ? ' | ' . $comentario_individual : '');
                        }

                        $stmt_update = $pdo->prepare("
                            UPDATE movimientos_stock
                            SET producto_id = COALESCE(producto_id, ?),
                                cliente_id = COALESCE(cliente_id, ?),
                                lugar_id = COALESCE(lugar_id, ?),
                                lote = COALESCE(NULLIF(lote, ''), ?),
                                lote_id = COALESCE(lote_id, ?),
                                cantidad_revisada = ?,
                                fecha_vencimiento = ?,
                                fecha_fabricacion = ?,
                                comentario_operario = ?,
                                estado = 'revisado_operario',
                                fecha_revision_operario = NOW(),
                                revisor_operario_id = ?
                            WHERE id = ? AND estado = 'pendiente'
                        ");
                        $stmt_update->execute([
                            $movimiento['producto_id'] ?: null,
                            $movimiento['cliente_id'] ?: null,
                            $movimiento['lugar_id'] ?: null,
                            $movimiento['lote'] ?? null,
                            $movimiento['lote_id'] ?: null,
                            $cantidad_revisada,
                            $fecha_venc_item,
                            $fecha_fab_item,
                            $comentario_final,
                            $_SESSION['user_id'],
                            $movimiento['id']
                        ]);
                        if ($stmt_update->rowCount() === 0) {
                            throw new Exception("El movimiento #{$movimiento['id']} ya fue procesado por otro operario.");
                        }
                    }

                    $pdo->commit();

                    // --- CREAR NOTIFICACIÓN ---
                    $stmt_users = $pdo->query("SELECT u.id FROM usuarios u JOIN roles r ON u.rol_id = r.id WHERE r.nombre IN ('admin', 'supervisor')");
                    $supervisores_ids = $stmt_users->fetchAll(PDO::FETCH_COLUMN);

                    $nombre_operario = $_SESSION['username'] ?? 'Un operario';
                    $mensaje = "{$nombre_operario} ha enviado una operación para su aprobación.";
                    $url = '/stock/pendientes_supervisor.php';

                    crear_notificacion($pdo, $supervisores_ids, $mensaje, $url, 'warning');

                    header("Location: {$destino_ok}?ok=1");
                    exit;
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $error = "Error al procesar la revisión: " . $e->getMessage();
                }
            }
        } else {
            // Procesar movimiento individual
            $raw_single = trim(strval($_POST['cantidad_revisada'] ?? '0'));
            if (strpos($raw_single, '.') !== false || strpos($raw_single, ',') !== false || !ctype_digit($raw_single)) {
                $error = "La cantidad revisada debe ser un número entero (sin decimales). Se recibió '{$raw_single}'.";
            } else {
                $cantidad_revisada = intval($raw_single);
            }
            $venc_raw = array_key_exists('fecha_vencimiento', $_POST) ? $_POST['fecha_vencimiento'] : ($mov['fecha_vencimiento'] ?? null);
            $fab_raw  = array_key_exists('fecha_fabricacion', $_POST) ? $_POST['fecha_fabricacion'] : ($mov['fecha_fabricacion'] ?? null);
            $fecha_vencimiento = null;
            $fecha_fabricacion = null;
            $comentario_operario = trim($_POST['comentario_operario'] ?? '');

            if (empty($error)) {
                try {
                    [$fecha_vencimiento, $fecha_fabricacion] = lote_validar_fechas($venc_raw, $fab_raw);
                    if (movimiento_direccion($mov) === 1 && $cantidad_revisada > 0) {
                        lote_validar_consistencia($pdo, (int)$mov['producto_id'], $mov['lote'], $fecha_vencimiento, $fecha_fabricacion, (int)$mov['id']);
                    }
                } catch (Exception $e_lote) {
                    $error = $e_lote->getMessage();
                }
            }

            if (empty($error) && $mov['tipo'] === 'salida' && $cantidad_revisada > intval($mov['cantidad'])) {
                $error = "La cantidad revisada (" . $cantidad_revisada . ") no puede ser mayor que la cantidad de salida original (" . intval($mov['cantidad']) . ").";
            } elseif (empty($error) && $cantidad_revisada < 0) {
                $error = "La cantidad no puede ser negativa.";
            } elseif (empty($error) && $cantidad_revisada == 0) {
                // Caso individual en 0: anular movimiento
                if (!puede_cancelar_movimiento($pdo)) {
                    $error = "La cantidad está en 0. No tienes permisos para anular este movimiento.";
                } else {
                    $motivo_cero = $comentario_operario ?: 'Cantidad revisada en 0 (Mercadería no entregada / Saldo 0)';
                    try {
                        cancelar_operacion_stock($pdo, null, (int)$_SESSION['user_id'], $motivo_cero, $mov['id']);
                        $destino = $es_operador_sesion ? '/operador/pendientes.php' : (can('stock.revision.supervisor', $pdo) ? 'pendientes_supervisor.php' : 'pendientes_operario.php');
                        header("Location: {$destino}?ok_anulado=1");
                        exit;
                    } catch (Exception $e) {
                        $error = "Error al anular el movimiento: " . $e->getMessage();
                    }
                }
            } elseif (empty($error)) {
                $stmt = $pdo->prepare("
                    UPDATE movimientos_stock
                    SET producto_id = COALESCE(producto_id, ?),
                        cliente_id = COALESCE(cliente_id, ?),
                        lugar_id = COALESCE(lugar_id, ?),
                        lote = COALESCE(NULLIF(lote, ''), ?),
                        lote_id = COALESCE(lote_id, ?),
                        cantidad_revisada = ?,
                        fecha_vencimiento = ?,
                        fecha_fabricacion = ?,
                        comentario_operario = ?,
                        estado = 'revisado_operario',
                        fecha_revision_operario = NOW(),
                        revisor_operario_id = ?
                    WHERE id = ? AND estado = 'pendiente'
                ");
                $stmt->execute([
                    $mov['producto_id'] ?: null,
                    $mov['cliente_id'] ?: null,
                    $mov['lugar_id'] ?: null,
                    $mov['lote'] ?? null,
                    $mov['lote_id'] ?: null,
                    $cantidad_revisada,
                    $fecha_vencimiento,
                    $fecha_fabricacion,
                    $comentario_operario,
                    $_SESSION['user_id'],
                    $mov['id']
                ]);

                if ($stmt->rowCount() === 0) {
                    $error = "El movimiento #{$mov['id']} ya fue procesado por otro operario.";
                } else {
                    // Notificar a supervisores
                    $stmt_users = $pdo->query("SELECT u.id FROM usuarios u JOIN roles r ON u.rol_id = r.id WHERE r.nombre IN ('admin', 'supervisor')");
                    $supervisores_ids = $stmt_users->fetchAll(PDO::FETCH_COLUMN);
                    $nombre_operario = $_SESSION['username'] ?? 'Un operario';
                    crear_notificacion($pdo, $supervisores_ids, "{$nombre_operario} ha revisado el movimiento #{$mov['id']}.", '/stock/pendientes_supervisor.php', 'warning');

                    header("Location: {$destino_ok}?ok=1");
                    exit;
                }
            }
        }
    }
}

// Para formulario individual
$cantidad_revisada = $mov['cantidad_revisada'] ?? $mov['cantidad'];
$comentario_operario = $mov['comentario_operario'] ?? '';
$fecha_vencimiento_val = $mov['fecha_vencimiento'] ?? '';
$fecha_fabricacion_val = $mov['fecha_fabricacion'] ?? '';
$lote_es_inmutable_single = !empty($mov['lote_maestro']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $es_grupo ? 'Revisión de Operación Multi-producto' : 'Revisión de Movimiento Individual' ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="../css/revision.css" rel="stylesheet">
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'operaciones'); ?>

    <div class="container py-3">
        <div class="main-card shadow-lg border-0 rounded-4">
            <div class="card-header">
                <h2>
                    <i class="bi bi-clipboard-check me-2"></i>
                    <?= $es_grupo ? 'Revisión de Operación Multi-producto' : 'Revisión de Movimiento Individual' ?>
                </h2>
                <p class="mb-0 text-white-50">
                    <?= $es_grupo ? 'Verifica cantidades físicas, edita fechas de vencimiento de lote y registra observaciones de cada producto' : 'Confirma los datos físicos del movimiento antes de enviarlo al supervisor' ?>
                </p>
            </div>
            
            <div class="card-body p-4">

                <?php 
                // Determinar si hay urgencias en el grupo/movimiento
                $hay_urgencias = false;
                $tipo_urgencia = '';
                $mensaje_urgencia = '';

                foreach ($movimientos as $movimiento) {
                    $urgency = getUrgencyStatus($movimiento['fecha_proxima_llegada'], $movimiento['fecha_vencimiento']);
                    if ($urgency['text']) {
                        $hay_urgencias = true;
                        if (strpos($urgency['text'], 'vencid') !== false || strpos($urgency['text'], 'VENCIDO') !== false) {
                            $tipo_urgencia = 'urgency-alert';
                            $mensaje_urgencia = '¡ATENCIÓN CRÍTICA! Hay productos con lote vencido o llegada atrasada en esta operación.';
                            break;
                        } elseif (strpos($urgency['text'], 'urgente') !== false || strpos($urgency['text'], 'vencer') !== false) {
                            $tipo_urgencia = 'urgency-warning';
                            $mensaje_urgencia = '¡ATENCIÓN! Hay productos con fechas críticas o próximas a vencer.';
                        } elseif (!$tipo_urgencia && strpos($urgency['text'], 'próxima') !== false) {
                            $tipo_urgencia = 'urgency-info';
                            $mensaje_urgencia = 'Información: Hay productos con fechas próximas de llegada.';
                        }
                    }
                }
                ?>

                <?php if($hay_urgencias): ?>
                    <div class="<?= $tipo_urgencia ?> mb-3">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <?= $mensaje_urgencia ?>
                    </div>
                <?php endif; ?>

                <?php if($error): ?>
                    <div class="alert alert-danger shadow-sm">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <?= $error ?>
                    </div>
                <?php endif; ?>

                <?php if($es_grupo): ?>
                    <!-- Resumen de la Operación -->
                    <div class="info-group mb-4">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h5 class="mb-0 text-primary">
                                <i class="bi bi-info-circle me-1"></i> Resumen de la Operación
                            </h5>
                            <span class="badge badge-<?= $tipo_operacion ?> px-3 py-2 fs-6">
                                <i class="bi bi-<?= $tipo_operacion == 'entrada' ? 'box-arrow-in-down' : ($tipo_operacion == 'salida' ? 'box-arrow-up' : 'arrow-repeat') ?> me-1"></i>
                                <?= ucfirst($tipo_operacion) ?>
                            </span>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-3 col-sm-6">
                                <div class="p-2 bg-light rounded-3 border">
                                    <small class="text-muted d-block">ID de Grupo</small>
                                    <code class="fw-bold text-dark"><?= htmlspecialchars($grupo) ?></code>
                                </div>
                            </div>
                            <div class="col-md-3 col-sm-6">
                                <div class="p-2 bg-light rounded-3 border">
                                    <small class="text-muted d-block">Total Productos</small>
                                    <strong class="text-primary"><?= count($movimientos) ?> items</strong>
                                </div>
                            </div>
                            <div class="col-md-3 col-sm-6">
                                <div class="p-2 bg-light rounded-3 border">
                                    <small class="text-muted d-block">Cantidad Total Registrada</small>
                                    <strong class="text-dark"><?= number_format($cantidad_total, 3) ?></strong>
                                </div>
                            </div>
                            <div class="col-md-3 col-sm-6">
                                <div class="p-2 bg-light rounded-3 border">
                                    <small class="text-muted d-block">Cliente Principal</small>
                                    <span class="text-dark fw-semibold text-truncate d-block" title="<?= htmlspecialchars($mov['cliente'] ?? '') ?>">
                                        <?= htmlspecialchars($mov['cliente'] ?? 'Varios') ?>
                                    </span>
                                </div>
                            </div>
                            <div class="col-md-3 col-sm-6">
                                <div class="p-2 bg-light rounded-3 border">
                                    <small class="text-muted d-block">Fecha del Movimiento</small>
                                    <strong class="text-dark">
                                        <?= !empty($mov['fecha']) ? date('d/m/Y', strtotime($mov['fecha'])) : '—' ?>
                                    </strong>
                                    <?php if ($tipo_operacion === 'entrada' && !empty($mov['fecha_ingreso'])): ?>
                                        <small class="text-muted d-block">Ingreso: <?= date('d/m/Y', strtotime($mov['fecha_ingreso'])) ?></small>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <form method="post" autocomplete="off" id="revisionForm">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                        
                        <!-- Tabla Detallada Producto por Producto -->
                        <div class="table-container mb-4">
                            <div class="d-flex justify-content-between align-items-center p-3 bg-light border-bottom">
                                <h6 class="mb-0 fw-bold text-dark">
                                    <i class="bi bi-boxes me-2 text-primary"></i>Detalle de Productos y Lotes
                                </h6>
                                <span class="badge bg-white text-secondary border">
                                    Edita la cantidad revisada y la fecha de vencimiento si difieren del físico
                                </span>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0" id="tabla_revision">
                                    <thead>
                                        <tr>
                                            <th style="width: 5%;">#</th>
                                            <th style="min-width: 200px;">Producto & Ubicación</th>
                                            <th style="min-width: 130px;">Cliente</th>
                                            <th style="min-width: 100px;">Lote</th>
                                            <th style="min-width: 100px;" class="text-center">Cant. Reg.</th>
                                            <th style="min-width: 140px;" class="text-center">Cant. Revisada</th>
                                            <th style="min-width: 180px;">F. Vencimiento (Editable)</th>
                                            <th style="min-width: 120px;">Doc. / Llegada</th>
                                            <th style="min-width: 180px;">Obs. Producto</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($movimientos as $i => $movimiento): ?>
                                        <?php 
                                        $lote_a_mostrar = $movimiento['lote_salida'] ?? $movimiento['lote'];
                                        $cant_reg = floatval($movimiento['cantidad']);
                                        $cant_rev = floatval($movimiento['cantidad_revisada'] ?? $movimiento['cantidad']);
                                        $diff = $cant_rev - $cant_reg;
                                        ?>
                                        <tr data-row-index="<?= $i ?>">
                                            <td class="text-muted fw-semibold text-center"><?= $i + 1 ?></td>
                                            <td>
                                                <div class="producto-info">
                                                    <div class="producto-nombre fw-semibold text-primary">
                                                        <?= htmlspecialchars($movimiento['producto']) ?>
                                                        <?php if(!empty($movimiento['unidad'])): ?>
                                                            <span class="badge bg-light text-dark border ms-1"><?= htmlspecialchars($movimiento['unidad']) ?></span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <div class="producto-detalles small text-muted">
                                                        <i class="bi bi-geo-alt-fill text-danger me-1"></i><?= htmlspecialchars($movimiento['lugar_completo'] ?? $movimiento['lugar']) ?>
                                                    </div>
                                                </div>
                                            </td>
                                            <td>
                                                <small class="fw-semibold text-secondary"><?= htmlspecialchars($movimiento['cliente']) ?></small>
                                            </td>
                                            <td>
                                                <span class="badge bg-light text-dark border font-monospace px-2 py-1">
                                                    <?= htmlspecialchars($lote_a_mostrar ?: 'Sin lote') ?>
                                                </span>
                                            </td>
                                            <td class="text-center">
                                                <strong class="fs-6 text-dark"><?= number_format($cant_reg, 3) ?></strong>
                                            </td>
                                            <td>
                                                <div class="d-flex flex-column align-items-center gap-1">
                                                    <input 
                                                        type="number" 
                                                        name="cantidad_revisada[]" 
                                                        required 
                                                        step="1" 
                                                        min="0" 
                                                        class="form-control form-control-sm text-center fw-bold cantidad-input shadow-none"
                                                        data-original="<?= $cant_reg ?>"
                                                        value="<?= intval($cant_rev) ?>"
                                                        onkeydown="if(event.key === '.' || event.key === ',' || event.key === 'e' || event.key === 'E' || event.key === '-' || event.key === '+') event.preventDefault();"
                                                        oninput="this.value = this.value.replace(/[^0-9]/g, ''); updateRowDiff(this)">
                                                    <span class="diff-badge badge <?= abs($diff) < 0.0001 ? 'bg-light text-muted border' : ($diff < 0 ? 'bg-warning text-dark' : 'bg-info text-dark') ?>" style="font-size: 0.68rem;">
                                                        <?= abs($diff) < 0.0001 ? 'Sin cambios' : ($diff > 0 ? '+'.number_format($diff, 3) : number_format($diff, 3)) ?>
                                                    </span>
                                                </div>
                                            </td>
                                            <td>
                                                <?php $lote_inm = !empty($movimiento['lote_maestro']); ?>
                                                <div class="d-flex flex-column gap-1">
                                                    <input 
                                                        type="date" 
                                                        name="fecha_vencimiento[]" 
                                                        class="form-control form-control-sm fecha-venc-input <?= $lote_inm ? 'bg-light' : '' ?>"
                                                        value="<?= htmlspecialchars($movimiento['fecha_vencimiento'] ?? '') ?>"
                                                        <?= $lote_inm ? 'readonly' : 'onchange="updateVencStatus(this)"' ?>
                                                        title="<?= $lote_inm ? 'Lote existente en el maestro: fecha inmutable' : 'Modificar fecha de vencimiento si el lote físico indica otra' ?>">
                                                    <input 
                                                        type="date" 
                                                        name="fecha_fabricacion[]" 
                                                        class="form-control form-control-sm <?= $lote_inm ? 'bg-light' : '' ?>"
                                                        value="<?= htmlspecialchars($movimiento['fecha_fabricacion'] ?? '') ?>"
                                                        <?= $lote_inm ? 'readonly' : '' ?>
                                                        title="<?= $lote_inm ? 'Lote existente en el maestro: fecha de fabricación inmutable' : 'Fecha de fabricación del lote (opcional)' ?>"
                                                        placeholder="Fabricación">
                                                    <div class="venc-status-container">
                                                        <?php if($movimiento['fecha_vencimiento']): ?>
                                                            <?= formatDate($movimiento['fecha_vencimiento']) ?>
                                                        <?php else: ?>
                                                            <small class="text-muted">Sin vencimiento</small>
                                                        <?php endif; ?>
                                                        <?php if ($lote_inm): ?>
                                                            <span class="badge bg-secondary-subtle text-secondary border ms-1" style="font-size: 0.65rem;"><i class="bi bi-lock-fill"></i> Inmutable</span>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            </td>
                                            <td>
                                                <?php if($movimiento['numero_documento_cliente']): ?>
                                                    <span class="documento-cliente mb-1 d-inline-block">
                                                        <i class="bi bi-file-earmark-text me-1"></i><?= htmlspecialchars($movimiento['numero_documento_cliente']) ?>
                                                    </span>
                                                <?php endif; ?>
                                                <?php if($movimiento['fecha_proxima_llegada']): ?>
                                                    <div class="small text-muted">
                                                        <i class="bi bi-calendar-event me-1"></i>Llegada: <?= date('d/m/Y', strtotime($movimiento['fecha_proxima_llegada'])) ?>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if(!$movimiento['numero_documento_cliente'] && !$movimiento['fecha_proxima_llegada']): ?>
                                                    <span class="text-muted small">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <input 
                                                    type="text" 
                                                    name="comentario_operario[]" 
                                                    class="form-control form-control-sm" 
                                                    value="<?= htmlspecialchars($movimiento['comentario_operario'] ?? '') ?>" 
                                                    maxlength="255" 
                                                    placeholder="Observación...">
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Comentario General para toda la Operación -->
                        <div class="info-group mb-4">
                            <h6 class="text-primary fw-semibold mb-2">
                                <i class="bi bi-chat-left-text me-1"></i> Comentario General de la Revisión (Opcional)
                            </h6>
                            <textarea 
                                name="comentario_general" 
                                class="form-control" 
                                rows="2" 
                                maxlength="500"
                                placeholder="Escribe un comentario general que aplicará a toda la operación (ej: Inspección visual conforme, pallet precintado)..."></textarea>
                        </div>
                        <div class="form-actions d-flex justify-content-end align-items-center flex-wrap gap-2">
                            <div class="d-flex gap-2 align-items-center flex-wrap">
                                <?php if (puede_cancelar_movimiento($pdo)): ?>
                                    <button type="button" class="btn btn-outline-danger shadow-sm" data-bs-toggle="modal" data-bs-target="#modalAnularOperacion">
                                        <i class="bi bi-x-circle me-1"></i> Anular Operación
                                    </button>
                                <?php endif; ?>

                                <?php
                                $remito_info = null;
                                if ($es_grupo && !empty($grupo)) {
                                    $stmt_remito_check = $pdo->prepare("SELECT id, numero_remito, estado FROM remitos WHERE grupo_operacion = ? LIMIT 1");
                                    $stmt_remito_check->execute([$grupo]);
                                    $remito_info = $stmt_remito_check->fetch(PDO::FETCH_ASSOC);
                                }
                                if ($remito_info) :
                                    $r_st = $remito_info['estado'] ?? 'borrador';
                                    $st_badge = match($r_st) {
                                        'entregado' => 'bg-success',
                                        'emitido'   => 'bg-primary',
                                        'anulado'   => 'bg-danger',
                                        'borrador'  => 'bg-secondary',
                                        default     => 'bg-light text-dark'
                                    };
                                ?>
                                    <div class="d-inline-flex align-items-center gap-1">
                                        <a href="../remitos/genera_remito.php?grupo_operacion=<?= urlencode($grupo) ?>" class="btn btn-info text-white shadow-sm" target="_blank">
                                            <i class="bi bi-printer me-1"></i> Imprimir Remito #<?= htmlspecialchars($remito_info['numero_remito']) ?>
                                        </a>
                                        <span class="badge <?= $st_badge ?> py-2 px-2" style="font-size: 0.8rem;">
                                            <?= ucfirst(htmlspecialchars($r_st)) ?>
                                        </span>
                                    </div>
                                <?php endif; ?>

                                <button type="submit" name="accion" value="confirmar_revision" class="btn btn-success shadow-sm px-4">
                                    <i class="bi bi-check-circle me-1"></i> Confirmar Revisión Completa
                                </button>
                            </div>
                        </div>
                    </form>

                <?php else: ?>
                    <!-- Movimiento Individual -->
                    <div class="row g-4">
                        <div class="col-lg-5">
                            <div class="info-group h-100">
                                <h5 class="text-primary mb-3">
                                    <i class="bi bi-box me-1"></i> Información del Producto
                                </h5>
                                <div class="info-row">
                                    <span class="info-label">Producto:</span>
                                    <span class="info-value fw-bold text-dark"><?= htmlspecialchars($mov['producto']) ?></span>
                                </div>
                                <div class="info-row">
                                    <span class="info-label">Cliente:</span>
                                    <span class="info-value"><?= htmlspecialchars($mov['cliente']) ?></span>
                                </div>
                                <div class="info-row">
                                    <span class="info-label">Ubicación:</span>
                                    <span class="info-value"><?= htmlspecialchars($mov['lugar_completo'] ?? $mov['lugar']) ?></span>
                                </div>
                                <div class="info-row">
                                    <span class="info-label">Lote:</span>
                                    <span class="info-value">
                                        <span class="badge bg-light text-dark border font-monospace">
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
                                <div class="info-row">
                                    <span class="info-label">Fecha del Movimiento:</span>
                                    <span class="info-value">
                                        <?= !empty($mov['fecha']) ? formatDate(date('Y-m-d', strtotime($mov['fecha']))) : '—' ?>
                                        <?php if ($mov['tipo'] === 'entrada' && !empty($mov['fecha_ingreso'])): ?>
                                            <small class="text-muted">(ingreso: <?= formatDate($mov['fecha_ingreso']) ?>)</small>
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <?php if($mov['fecha_proxima_llegada']): ?>
                                <div class="info-row">
                                    <span class="info-label">Próxima Llegada:</span>
                                    <span class="info-value"><?= formatDate($mov['fecha_proxima_llegada']) ?></span>
                                </div>
                                <?php endif; ?>
                                <?php if($mov['numero_documento_cliente']): ?>
                                <div class="info-row">
                                    <span class="info-label">Doc. Cliente:</span>
                                    <span class="info-value">
                                        <span class="documento-cliente"><?= htmlspecialchars($mov['numero_documento_cliente']) ?></span>
                                    </span>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="col-lg-7">
                            <form method="post" autocomplete="off" id="revisionForm" class="h-100 d-flex flex-column justify-content-between">
                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                                
                                <div class="info-group mb-3">
                                    <h5 class="text-primary mb-3">
                                        <i class="bi bi-pencil-square me-1"></i> Datos de la Revisión Física
                                    </h5>
                                    
                                    <div class="row g-3 mb-3">
                                        <div class="col-sm-6">
                                            <label class="form-label fw-semibold text-muted small mb-1">Cantidad Registrada</label>
                                            <div class="p-2 bg-light rounded border text-center fs-5 fw-bold text-dark">
                                                <?= number_format((float)$mov['cantidad'], 3) ?>
                                            </div>
                                        </div>
                                        <div class="col-sm-6">
                                            <label class="form-label fw-semibold text-primary small mb-1">Cantidad Revisada Físicamente *</label>
                                            <input 
                                                type="number" 
                                                name="cantidad_revisada" 
                                                required 
                                                step="1" 
                                                min="0" 
                                                class="form-control text-center fw-bold fs-5 border-primary shadow-none"
                                                data-original="<?= floatval($mov['cantidad']) ?>"
                                                value="<?= intval($cantidad_revisada) ?>"
                                                onkeydown="if(event.key === '.' || event.key === ',' || event.key === 'e' || event.key === 'E' || event.key === '-' || event.key === '+') event.preventDefault();"
                                                oninput="this.value = this.value.replace(/[^0-9]/g, ''); updateSingleDiff(this)">
                                            <div id="singleDiffBadge" class="mt-1 text-center"></div>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label class="form-label fw-semibold text-dark small mb-1">
                                            <i class="bi bi-calendar-check me-1 text-primary"></i>Fecha de Vencimiento del Lote
                                            <?php if ($lote_es_inmutable_single): ?>
                                                <span class="badge bg-secondary-subtle text-secondary border ms-1"><i class="bi bi-lock-fill"></i> Lote existente (inmutable)</span>
                                            <?php endif; ?>
                                        </label>
                                        <div class="input-group">
                                            <input 
                                                type="date" 
                                                name="fecha_vencimiento" 
                                                class="form-control <?= $lote_es_inmutable_single ? 'bg-light' : '' ?>"
                                                value="<?= htmlspecialchars($fecha_vencimiento_val) ?>"
                                                <?= $lote_es_inmutable_single ? 'readonly' : 'onchange="updateSingleVenc(this)"' ?>>
                                            <?php if (!$lote_es_inmutable_single): ?>
                                            <button type="button" class="btn btn-outline-secondary" onclick="this.previousElementSibling.value=''; updateSingleVenc(this.previousElementSibling);" title="Limpiar fecha">
                                                <i class="bi bi-x-lg"></i>
                                            </button>
                                            <?php endif; ?>
                                        </div>
                                        <div id="singleVencBadge" class="mt-1">
                                            <?= $fecha_vencimiento_val ? formatDate($fecha_vencimiento_val) : '<small class="text-muted">Sin vencimiento especificado</small>' ?>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label class="form-label fw-semibold text-dark small mb-1">
                                            <i class="bi bi-calendar-plus me-1 text-primary"></i>Fecha de Fabricación del Lote
                                        </label>
                                        <input 
                                            type="date" 
                                            name="fecha_fabricacion" 
                                            class="form-control <?= $lote_es_inmutable_single ? 'bg-light' : '' ?>"
                                            value="<?= htmlspecialchars($fecha_fabricacion_val) ?>"
                                            <?= $lote_es_inmutable_single ? 'readonly' : '' ?>>
                                    </div>

                                    <div class="mb-2">
                                        <label class="form-label fw-semibold text-dark small mb-1">Observaciones del Operario</label>
                                        <textarea 
                                            name="comentario_operario" 
                                            class="form-control" 
                                            rows="3" 
                                            maxlength="255"
                                            placeholder="Observaciones sobre estado del producto, lote o diferencias encontradas..."><?= htmlspecialchars($comentario_operario) ?></textarea>
                                    </div>
                                </div>
                                <div class="form-actions d-flex justify-content-end align-items-center gap-2 mt-auto flex-wrap">
                                    <div class="d-flex gap-2 align-items-center">
                                        <?php if (puede_cancelar_movimiento($pdo)): ?>
                                            <button type="button" class="btn btn-outline-danger shadow-sm" data-bs-toggle="modal" data-bs-target="#modalAnularOperacion">
                                                <i class="bi bi-x-circle me-1"></i> Anular Movimiento
                                            </button>
                                        <?php endif; ?>

                                        <button type="submit" name="accion" value="confirmar_revision" class="btn btn-success px-4 shadow-sm">
                                            <i class="bi bi-check-circle me-1"></i> Registrar Revisión
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Modal Anular Operación -->
    <div class="modal fade" id="modalAnularOperacion" tabindex="-1" aria-labelledby="modalAnularOperacionLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content shadow-lg border-0 rounded-4">
                <form method="post" id="formAnularOperacion">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="accion" value="anular_operacion">
                    
                    <div class="modal-header bg-danger text-white rounded-top-4">
                        <h5 class="modal-title d-flex align-items-center" id="modalAnularOperacionLabel">
                            <i class="bi bi-exclamation-triangle-fill me-2 fs-5"></i>
                            <?= $es_grupo ? 'Anular Operación y Remito' : 'Anular Movimiento' ?>
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    
                    <div class="modal-body p-4">
                        <div class="alert alert-warning border-0 d-flex align-items-start mb-3" style="background: #fff3cd; color: #664d03;">
                            <i class="bi bi-shield-exclamation fs-4 me-2 flex-shrink-0"></i>
                            <div class="small">
                                <strong>Atención:</strong> Esta acción cancelará definitivamente la operación, marcará el remito como <strong>anulado</strong> y <strong>liberará inmediatamente el stock reservado</strong> para otros movimientos.
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="motivo_anulacion" class="form-label fw-semibold text-dark">
                                Motivo de la Anulación / Cancelación <span class="text-danger">*</span>
                            </label>
                            <textarea 
                                class="form-control" 
                                id="motivo_anulacion" 
                                name="motivo_anulacion" 
                                rows="3" 
                                required 
                                minlength="4"
                                placeholder="Indique detalladamente por qué no se entregó o despachó la mercadería (ej: El cliente canceló el pedido, transporte ausente, mercadería dañada)..."></textarea>
                            <div class="form-text text-muted">Este motivo se guardará en auditoría y en el remito.</div>
                        </div>
                    </div>
                    
                    <div class="modal-footer bg-light rounded-bottom-4">
                        <button type="button" class="btn btn-secondary px-3" data-bs-dismiss="modal">
                            <i class="bi bi-arrow-left me-1"></i> Volver
                        </button>
                        <button type="submit" class="btn btn-danger px-4 shadow-sm" id="btnConfirmarAnulacion">
                            <i class="bi bi-x-circle-fill me-1"></i> Confirmar Anulación
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Funciones en tiempo real para diferencias y validaciones
        function updateRowDiff(input) {
            const orig = parseFloat(input.dataset.original) || 0;
            const val = parseFloat(input.value) || 0;
            const diff = val - orig;
            const row = input.closest('tr');
            const badge = row.querySelector('.diff-badge');
            
            if (badge) {
                badge.className = 'diff-badge badge';
                if (Math.abs(diff) < 0.0001) {
                    badge.classList.add('bg-light', 'text-muted', 'border');
                    badge.textContent = 'Sin cambios';
                } else if (diff < 0) {
                    badge.classList.add('bg-warning', 'text-dark');
                    badge.textContent = diff.toFixed(3);
                } else {
                    badge.classList.add('bg-info', 'text-dark');
                    badge.textContent = '+' + diff.toFixed(3);
                }
            }
        }

        function updateVencStatus(input) {
            const val = input.value;
            const container = input.nextElementSibling;
            if (!val) {
                container.innerHTML = '<small class="text-muted">Sin vencimiento</small>';
                return;
            }
            const vencDate = new Date(val + 'T00:00:00');
            const today = new Date();
            today.setHours(0, 0, 0, 0);
            
            const diffTime = vencDate - today;
            const diffDays = Math.ceil(diffTime / (1000 * 60 * 60 * 24));
            
            const formatted = vencDate.toLocaleDateString('es-AR');
            if (diffDays < 0) {
                container.innerHTML = `<span class="text-danger fw-bold">${formatted} <small>(Vencido hace ${Math.abs(diffDays)}d)</small></span>`;
            } else if (diffDays === 0) {
                container.innerHTML = `<span class="text-warning fw-bold">${formatted} <small>(VENCE HOY)</small></span>`;
            } else if (diffDays <= 7) {
                container.innerHTML = `<span class="text-warning fw-bold">${formatted} <small>(En ${diffDays}d)</small></span>`;
            } else {
                container.innerHTML = `<span class="text-success">${formatted}</span>`;
            }
        }

        function updateSingleDiff(input) {
            const orig = parseFloat(input.dataset.original) || 0;
            const val = parseFloat(input.value) || 0;
            const diff = val - orig;
            const container = document.getElementById('singleDiffBadge');
            if (container) {
                if (Math.abs(diff) < 0.0001) {
                    container.innerHTML = '<span class="badge bg-light text-muted border">Sin cambios respecto al registro inicial</span>';
                } else if (diff < 0) {
                    container.innerHTML = `<span class="badge bg-warning text-dark">Diferencia: ${diff.toFixed(3)} unidades</span>`;
                } else {
                    container.innerHTML = `<span class="badge bg-info text-dark">Diferencia: +${diff.toFixed(3)} unidades</span>`;
                }
            }
        }

        function updateSingleVenc(input) {
            const val = input.value;
            const container = document.getElementById('singleVencBadge');
            if (!val) {
                container.innerHTML = '<small class="text-muted">Sin vencimiento especificado</small>';
                return;
            }
            const vencDate = new Date(val + 'T00:00:00');
            const today = new Date();
            today.setHours(0, 0, 0, 0);
            const diffTime = vencDate - today;
            const diffDays = Math.ceil(diffTime / (1000 * 60 * 60 * 24));
            const formatted = vencDate.toLocaleDateString('es-AR');
            if (diffDays < 0) {
                container.innerHTML = `<span class="text-danger fw-bold">${formatted} <small>(Vencido hace ${Math.abs(diffDays)} días)</small></span>`;
            } else if (diffDays === 0) {
                container.innerHTML = `<span class="text-warning fw-bold">${formatted} <small>(VENCE HOY)</small></span>`;
            } else if (diffDays <= 7) {
                container.innerHTML = `<span class="text-warning fw-bold">${formatted} <small>(En ${diffDays} días)</small></span>`;
            } else {
                container.innerHTML = `<span class="text-success fw-semibold">${formatted}</span>`;
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            // Inicializar badges de diferencia
            document.querySelectorAll('input[name="cantidad_revisada[]"]').forEach(updateRowDiff);
            const singleInput = document.querySelector('input[name="cantidad_revisada"]');
            if (singleInput) updateSingleDiff(singleInput);

            // Interceptar cuando todas las cantidades están en 0 al hacer submit
            const forms = document.querySelectorAll('form:not(#formAnularOperacion)');
            forms.forEach(form => {
                form.addEventListener('submit', function(e) {
                    const submitter = e.submitter;
                    if (submitter && submitter.getAttribute('name') === 'accion' && submitter.value === 'confirmar_revision') {
                        const inputs = form.querySelectorAll('input[name="cantidad_revisada[]"], input[name="cantidad_revisada"]');
                        let allZero = true;
                        let count = 0;
                        inputs.forEach(inp => {
                            count++;
                            if (parseFloat(inp.value) > 0) {
                                allZero = false;
                            }
                        });

                        if (count > 0 && allZero) {
                            e.preventDefault();
                            const modalEl = document.getElementById('modalAnularOperacion');
                            if (modalEl) {
                                const motivoInput = document.getElementById('motivo_anulacion');
                                if (motivoInput && !motivoInput.value.trim()) {
                                    const obs = form.querySelector('textarea[name="comentario_general"], textarea[name="comentario_operario"]');
                                    motivoInput.value = (obs && obs.value.trim()) ? obs.value.trim() : 'Mercadería no entregada / Operación llevada a saldo 0';
                                }
                                const modal = new bootstrap.Modal(modalEl);
                                modal.show();
                            } else if (confirm('Has ingresado cantidad 0 para todos los productos (saldo 0). ¿Deseas anular la operación completa?')) {
                                form.submit();
                            }
                        }
                    }
                });
            });
        });
    </script>
</body>
</html>
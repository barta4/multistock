<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
require_once __DIR__.'/../includes/notificaciones.php';
require_permission('stock.revision.supervisor', $pdo);
asegurar_permisos_movimientos($pdo);
asegurar_esquema_lotes($pdo);

// Establecer encoding correcto
header('Content-Type: text/html; charset=UTF-8');
mb_internal_encoding('UTF-8');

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
    if (!$fecha) return '<span class="text-muted small">Sin fecha</span>';
    $date = new DateTime($fecha);
    $hoy = new DateTime();
    $diff = $hoy->diff($date);
    $dias = $diff->days * ($date < $hoy ? -1 : 1);
    
    $formatted = $date->format('d/m/Y');
    
    if ($dias < 0) {
        return '<span class="text-danger fw-bold">' . $formatted . ' <small>(Hace ' . abs($dias) . 'd)</small></span>';
    } elseif ($dias == 0) {
        return '<span class="text-warning fw-bold">' . $formatted . ' <small>(HOY)</small></span>';
    } elseif ($dias <= 7) {
        return '<span class="text-info fw-bold">' . $formatted . ' <small>(En ' . $dias . 'd)</small></span>';
    }
    
    return '<span>' . $formatted . '</span>';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';
    $comentario_supervisor = trim($_POST['comentario_supervisor'] ?? '');
    $grupo_operacion = $_POST['grupo_operacion'] ?? '';
    $movimiento_id = isset($_POST['movimiento_id']) ? intval($_POST['movimiento_id']) : 0;
    $csrf_token = $_POST['csrf_token'] ?? '';
    // Vacío = usar la fecha con la que se cargó la entrada
    $fecha_ingreso_manual = trim($_POST['fecha_ingreso_manual'] ?? '');
    $fecha_ingreso_original = trim($_POST['fecha_ingreso_original'] ?? '');
    $fecha_manual_cambiada = ($fecha_ingreso_manual !== '' && ($fecha_ingreso_original === '' || $fecha_ingreso_manual !== $fecha_ingreso_original));
    
    // Arrays de edición por fila
    $fechas_vencimiento_post = $_POST['fecha_vencimiento'] ?? [];
    $fechas_fabricacion_post = $_POST['fecha_fabricacion'] ?? [];
    $cantidades_revisadas_post = $_POST['cantidad_revisada'] ?? [];

    if (!in_array($accion, ['aprobar', 'rechazar', 'anular', 'eliminar'])) {
        header("Location: pendientes_supervisor.php?error=1&msg=" . urlencode("Acción no permitida."));
        exit;
    }

    $pdo->beginTransaction();
    try {
        if (!validate_csrf_token($csrf_token)) {
            throw new Exception("Error de validación de seguridad (CSRF). Por favor reintente.");
        }
        generate_csrf_token();

        // 1. Obtener los movimientos a procesar
        if (!empty($grupo_operacion)) {
            $stmt_movs = $pdo->prepare("SELECT * FROM movimientos_stock WHERE grupo_operacion = ? AND estado = 'revisado_operario'");
            $stmt_movs->execute([$grupo_operacion]);
            $movimientos_a_procesar = $stmt_movs->fetchAll();
        } elseif ($movimiento_id > 0) {
            $stmt_movs = $pdo->prepare("SELECT * FROM movimientos_stock WHERE id = ? AND estado = 'revisado_operario'");
            $stmt_movs->execute([$movimiento_id]);
            $movimientos_a_procesar = $stmt_movs->fetchAll();
        } else {
            throw new Exception("No se especificó la operación a procesar.");
        }

        if (empty($movimientos_a_procesar)) {
            throw new Exception("La operación no existe o ya fue procesada anteriormente.");
        }

        if ($accion === 'aprobar') {
            $suma_cant_finales = 0;

            if ($fecha_manual_cambiada && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_ingreso_manual)) {
                throw new Exception("La fecha de ingreso manual ('{$fecha_ingreso_manual}') no es válida.");
            }

            foreach ($movimientos_a_procesar as $mov) {
                $m_id = $mov['id'];
                $direccion = movimiento_direccion($mov);

                // Completar metadatos desde stock si el movimiento legacy solo tenía stock_id
                if (!empty($mov['stock_id']) && (empty($mov['producto_id']) || empty($mov['cliente_id']) || empty($mov['lugar_id']))) {
                    $stmt_stk_ref = $pdo->prepare("SELECT producto_id, cliente_id, lugar_id, lote, lote_id, fecha_vencimiento, fecha_fabricacion, fecha_ingreso FROM stock WHERE id = ?");
                    $stmt_stk_ref->execute([$mov['stock_id']]);
                    $stk_ref = $stmt_stk_ref->fetch(PDO::FETCH_ASSOC);
                    if ($stk_ref) {
                        $mov['producto_id']       = $mov['producto_id'] ?: $stk_ref['producto_id'];
                        $mov['cliente_id']        = $mov['cliente_id'] ?: $stk_ref['cliente_id'];
                        $mov['lugar_id']          = $mov['lugar_id'] ?: $stk_ref['lugar_id'];
                        $mov['lote']              = ($mov['lote'] !== null && $mov['lote'] !== '') ? $mov['lote'] : $stk_ref['lote'];
                        $mov['lote_id']           = $mov['lote_id'] ?: $stk_ref['lote_id'];
                        $mov['fecha_vencimiento'] = $mov['fecha_vencimiento'] ?: $stk_ref['fecha_vencimiento'];
                        $mov['fecha_fabricacion'] = $mov['fecha_fabricacion'] ?: $stk_ref['fecha_fabricacion'];
                    }
                }

                // Fecha de ingreso real de ESTA recepción: se respeta la fecha cargada en
                // cada línea. El campo manual del supervisor solo la sobrescribe si fue
                // modificado explícitamente.
                $fecha_para_stock = $fecha_manual_cambiada
                    ? $fecha_ingreso_manual
                    : (!empty($mov['fecha_ingreso']) ? $mov['fecha_ingreso'] : date('Y-m-d'));

                // Cantidad efectiva (siempre como MAGNITUD positiva)
                $cant_raw = isset($cantidades_revisadas_post[$m_id]) ? $cantidades_revisadas_post[$m_id] : ($mov['cantidad_revisada'] ?? $mov['cantidad']);
                $cant_final = intval($cant_raw);
                if ($cant_final < 0 && $direccion === -1) {
                    // Compatibilidad legacy: ajustes con el signo cargado en la cantidad
                    $cant_final = abs($cant_final);
                }
                if ($cant_final < 0) {
                    throw new Exception("La cantidad para el movimiento #{$m_id} no puede ser negativa.");
                }
                $suma_cant_finales += $cant_final;

                $fecha_venc_raw = array_key_exists($m_id, $fechas_vencimiento_post)
                    ? $fechas_vencimiento_post[$m_id]
                    : ($mov['fecha_vencimiento'] ?? null);
                $fecha_fab_raw = array_key_exists($m_id, $fechas_fabricacion_post)
                    ? $fechas_fabricacion_post[$m_id]
                    : ($mov['fecha_fabricacion'] ?? null);

                [$fecha_venc_final, $fecha_fab_final] = lote_validar_fechas($fecha_venc_raw, $fecha_fab_raw);

                $comentario_final = $comentario_supervisor;
                $lote_id_final = !empty($mov['lote_id']) ? (int)$mov['lote_id'] : null;

                if ($direccion === 1) {
                    // ==================== SUMAS ====================
                    // Entradas, ajustes positivos y pierna de destino de transferencias
                    if ($cant_final > 0) {
                        $lote_buscar = lote_normalizar_codigo($mov['lote'] ?? '');

                        // REGLA WMS 1: validar contra el maestro `lotes` (FOR UPDATE) sin sobrescribir
                        // jamás vencimiento ni fabricación de un lote existente.
                        $lote_maestro = lote_obtener_o_crear(
                            $pdo,
                            (int)$mov['producto_id'],
                            (int)$mov['cliente_id'],
                            $lote_buscar,
                            $fecha_venc_final,
                            $fecha_fab_final
                        );
                        $lote_id_final = $lote_maestro ? (int)$lote_maestro['id'] : null;
                        if ($lote_maestro) {
                            $fecha_venc_final = $lote_maestro['fecha_vencimiento'];
                            $fecha_fab_final  = $lote_maestro['fecha_fabricacion'];
                        }

                        $stmt_stock = $pdo->prepare("
                            SELECT id, cantidad, fecha_vencimiento, fecha_fabricacion, fecha_ingreso, lote_id FROM stock
                            WHERE producto_id = ? AND cliente_id = ? AND lugar_id = ? AND lote = ?
                            FOR UPDATE
                        ");
                        $stmt_stock->execute([$mov['producto_id'], $mov['cliente_id'], $mov['lugar_id'], $lote_buscar]);
                        $stock_existente = $stmt_stock->fetch(PDO::FETCH_ASSOC);

                        if ($stock_existente) {
                            $nueva_cantidad = floatval($stock_existente['cantidad']) + $cant_final;

                            // REGLA WMS 2: en entregas parciales del mismo lote NO se pisa
                            // fecha_ingreso original ni se mutan vencimiento/fabricación.
                            $stmt_update_stk = $pdo->prepare("
                                UPDATE stock
                                SET cantidad = ?,
                                    lote_id = COALESCE(lote_id, ?)
                                WHERE id = ?
                            ");
                            $stmt_update_stk->execute([$nueva_cantidad, $lote_id_final, $stock_existente['id']]);
                            $stock_id_final = $stock_existente['id'];
                        } else {
                            $stmt_create = $pdo->prepare("
                                INSERT INTO stock (producto_id, cliente_id, lugar_id, cantidad, fecha_ingreso, fecha_vencimiento, fecha_fabricacion, lote, lote_id)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                            ");
                            $stmt_create->execute([
                                $mov['producto_id'],
                                $mov['cliente_id'],
                                $mov['lugar_id'],
                                $cant_final,
                                $fecha_para_stock,
                                $fecha_venc_final,
                                $fecha_fab_final,
                                $lote_buscar,
                                $lote_id_final
                            ]);
                            $stock_id_final = $pdo->lastInsertId();
                        }
                    } else {
                        // Cantidad 0: no altera tabla stock
                        $stock_id_final = $mov['stock_id'] ?? null;
                        $comentario_final = trim($comentario_final . ($comentario_final ? ' | ' : '') . 'Ingreso en saldo 0 (sin impacto físico)');
                    }
                } else {
                    // ==================== RESTAS ====================
                    // Salidas, ajustes negativos y pierna de origen de transferencias
                    if ($cant_final > 0) {
                        if ($mov['stock_id']) {
                            // Validación transaccional: disponible = físico - reservas pendientes (con signo real)
                            $signo_rm = movimientos_signo_sql('rm');
                            $stmt_check_stock = $pdo->prepare("
                                SELECT s.cantidad - COALESCE((
                                    SELECT SUM(COALESCE(rm.cantidad_revisada, rm.cantidad))
                                    FROM movimientos_stock rm
                                    WHERE rm.stock_id = s.id
                                      AND rm.estado IN ('pendiente', 'revisado_operario')
                                      AND rm.id != ?
                                      AND {$signo_rm} = -1
                                ), 0) as stock_disponible
                                FROM stock s WHERE s.id = ?
                                FOR UPDATE
                            ");
                            $stmt_check_stock->execute([$mov['id'], $mov['stock_id']]);
                            $stock_disponible = $stmt_check_stock->fetchColumn();
                            if ($stock_disponible === false || $cant_final > $stock_disponible) {
                                throw new Exception("Stock insuficiente para el movimiento ID {$mov['id']}. Disponible: " . ($stock_disponible ?: 0) . ", Solicitado: {$cant_final}. La operación no puede ser aprobada.");
                            }

                            $stmt_update_stk = $pdo->prepare("
                                UPDATE stock SET cantidad = cantidad - ? WHERE id = ?
                            ");
                            $stmt_update_stk->execute([$cant_final, $mov['stock_id']]);

                            $stock_id_final = $mov['stock_id'];
                        } else {
                            // Resta sin lote asignado (ej.: conteo de inventario):
                            // aplicar ahora contra lotes por FEFO, con lock pesimista.
                            $stmt_lotes = $pdo->prepare("
                                SELECT s.id, s.lote, s.cantidad
                                FROM stock s
                                WHERE s.producto_id = ? AND s.cliente_id = ? AND s.lugar_id = ? AND s.cantidad > 0
                                ORDER BY CASE WHEN s.fecha_vencimiento IS NULL THEN 1 ELSE 0 END,
                                         s.fecha_vencimiento ASC, s.fecha_ingreso ASC, s.id ASC
                                FOR UPDATE
                            ");
                            $stmt_lotes->execute([$mov['producto_id'], $mov['cliente_id'], $mov['lugar_id']]);
                            $lotes_afectables = $stmt_lotes->fetchAll(PDO::FETCH_ASSOC);

                            $total_disponible = array_sum(array_column($lotes_afectables, 'cantidad'));
                            if ($total_disponible < $cant_final) {
                                throw new Exception("Stock insuficiente para el ajuste del movimiento ID {$mov['id']}. Disponible: {$total_disponible}, Solicitado: {$cant_final}.");
                            }

                            $restante = $cant_final;
                            $stock_id_final = null;
                            $detalles = [];
                            foreach ($lotes_afectables as $lote) {
                                if ($restante <= 0) break;
                                $aplicar = min($restante, floatval($lote['cantidad']));
                                $stmt_desc = $pdo->prepare("UPDATE stock SET cantidad = cantidad - ? WHERE id = ?");
                                $stmt_desc->execute([$aplicar, $lote['id']]);
                                $detalles[] = '#' . $lote['id'] . ($lote['lote'] !== '' ? " ({$lote['lote']})" : '') . ": -{$aplicar}";
                                if ($stock_id_final === null) $stock_id_final = $lote['id'];
                                $restante -= $aplicar;
                            }
                            if ($stock_id_final === null) {
                                throw new Exception("No se encontró stock para aplicar el ajuste del movimiento ID {$mov['id']}.");
                            }
                            if ($detalles) {
                                $comentario_final = trim($comentario_final . ($comentario_final ? ' | ' : '') . 'Aplicado contra lotes: ' . implode(', ', $detalles));
                            }
                        }
                    } else {
                        // Cantidad 0: no altera stock
                        $stock_id_final = $mov['stock_id'] ?? null;
                        $comentario_final = trim($comentario_final . ($comentario_final ? ' | ' : '') . 'Salida no despachada (saldo 0)');
                    }
                }

                // Actualizar movimiento_stock con valores aprobados finales
                // Si la cantidad final aprobada es 0, queda como 'rechazado' para no afectar balances
                $estado_mov_final = ($cant_final == 0 ? 'rechazado' : 'aprobado');

                // Fecha de negocio del movimiento: las entradas usan la fecha de ingreso
                // de esta recepción (respetando el override manual si el supervisor lo cambió).
                $fecha_mov_final = $mov['fecha'];
                $fecha_ingreso_mov_final = $mov['fecha_ingreso'];
                if ($direccion === 1) {
                    $fecha_ingreso_mov_final = $fecha_para_stock;
                    $fecha_mov_final = fecha_movimiento_sql($fecha_para_stock);
                }

                $stmt_mov_upd = $pdo->prepare("
                    UPDATE movimientos_stock
                    SET stock_id = COALESCE(?, stock_id),
                        lote_id = COALESCE(?, lote_id),
                        cantidad_revisada = ?,
                        fecha_ingreso = COALESCE(?, fecha_ingreso),
                        fecha_vencimiento = ?,
                        fecha_fabricacion = ?,
                        fecha = ?,
                        comentario_supervisor = ?,
                        estado = ?,
                        fecha_aprobacion = NOW()
                    WHERE id = ?
                ");
                $stmt_mov_upd->execute([
                    $stock_id_final,
                    $lote_id_final,
                    $cant_final,
                    $fecha_ingreso_mov_final,
                    $fecha_venc_final,
                    $fecha_fab_final,
                    $fecha_mov_final,
                    $comentario_final,
                    $estado_mov_final,
                    $m_id
                ]);
            }

            // Sincronizar remito y pedido asociado según los estados reales del grupo
            // (emite si hay aprobados y 0 en flujo; anula solo si todos quedaron rechazados sin backorders ni pendientes)
            if (!empty($grupo_operacion)) {
                sincronizar_estado_grupo_operacion($pdo, $grupo_operacion, $comentario_supervisor ?: 'Saldo 0');
            }
        } elseif ($accion === 'anular') {
            // Anulación definitiva de la operación y remito
            cancelar_operacion_stock(
                $pdo,
                $grupo_operacion ?: null,
                (int)$_SESSION['user_id'],
                $comentario_supervisor ?: 'Anulación definitiva por Supervisor',
                $movimiento_id ?: null
            );
        } elseif ($accion === 'eliminar') {
            // Eliminación física definitiva (Admin)
            if (!puede_eliminar_movimiento($pdo)) {
                throw new Exception("No tienes permisos de Administrador para eliminar registros de la base de datos.");
            }
            eliminar_operacion_stock(
                $pdo,
                $grupo_operacion ?: null,
                (int)$_SESSION['user_id'],
                $comentario_supervisor ?: 'Eliminación física por Administrador',
                $movimiento_id ?: null
            );
        } elseif ($accion === 'rechazar') {
            // Devolver a pendiente para que el operario lo revise y corrija
            foreach ($movimientos_a_procesar as $mov) {
                $m_id = $mov['id'];
                $fecha_venc_raw = array_key_exists($m_id, $fechas_vencimiento_post)
                    ? $fechas_vencimiento_post[$m_id]
                    : ($mov['fecha_vencimiento'] ?? null);
                $fecha_fab_raw = array_key_exists($m_id, $fechas_fabricacion_post)
                    ? $fechas_fabricacion_post[$m_id]
                    : ($mov['fecha_fabricacion'] ?? null);
                [$fecha_venc_final, $fecha_fab_final] = lote_validar_fechas($fecha_venc_raw, $fecha_fab_raw);
                if (movimiento_direccion($mov) === 1) {
                    lote_validar_consistencia($pdo, (int)$mov['producto_id'], $mov['lote'], $fecha_venc_final, $fecha_fab_final, (int)$m_id, $grupo_operacion ?: null);
                }

                $stmt_rej = $pdo->prepare("
                    UPDATE movimientos_stock 
                    SET estado = 'pendiente', 
                        fecha_vencimiento = ?,
                        fecha_fabricacion = ?,
                        comentario_supervisor = ?, 
                        fecha_revision_operario = NULL,
                        revisor_operario_id = NULL
                    WHERE id = ?
                ");
                $stmt_rej->execute([$fecha_venc_final, $fecha_fab_final, $comentario_supervisor, $m_id]);
            }

            // Notificar al operario
            $operario_id = $movimientos_a_procesar[0]['revisor_operario_id'] ?? $movimientos_a_procesar[0]['usuario_id'];
            if ($operario_id) {
                $identificador = $grupo_operacion ? "Operación '{$grupo_operacion}'" : "Movimiento #{$movimiento_id}";
                $mensaje = "{$identificador} fue devuelto a revisión. Motivo: " . ($comentario_supervisor ?: 'Requiere corrección');
                $url = '/stock/pendientes_operario.php';
                crear_notificacion($pdo, $operario_id, $mensaje, $url, 'danger');
            }
        }

        $pdo->commit();
        if ($accion === 'eliminar') {
            header("Location: pendientes_supervisor.php?ok_eliminado=1");
        } elseif ($accion === 'anular') {
            header("Location: pendientes_supervisor.php?ok_anulado=1");
        } else {
            header("Location: pendientes_supervisor.php?ok=1");
        }
        exit;
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        header("Location: pendientes_supervisor.php?error=1&msg=" . urlencode($e->getMessage()));
        exit;
    }
}

// -------------------------------------------------------------------------------------------------
// CONSULTA DETALLADA PRODUCTO POR PRODUCTO PARA SUPERVISIÓN
// -------------------------------------------------------------------------------------------------
$stmt_movimientos = $pdo->query("
    SELECT 
        m.*,
        COALESCE(m.producto_id, s.producto_id) AS producto_id,
        COALESCE(m.cliente_id, s.cliente_id) AS cliente_id,
        COALESCE(m.lugar_id, s.lugar_id) AS lugar_id,
        COALESCE(m.fecha_vencimiento, s.fecha_vencimiento) AS fecha_vencimiento,
        COALESCE(m.fecha_fabricacion, s.fecha_fabricacion) AS fecha_fabricacion,
        COALESCE(p.descripcion, CONCAT('Producto #', COALESCE(m.producto_id, s.producto_id, 0), ' (sin catálogo)')) AS producto,
        p.codigo AS producto_codigo,
        p.unidad AS producto_unidad,
        COALESCE(c.razon_social, 'Sin cliente') AS cliente,
        CONCAT(d.nombre, ' - ', l.codigo) AS lugar_completo,
        l.codigo AS lugar_codigo,
        u_orig.nombre AS usuario_creador,
        u_rev.nombre AS usuario_revisor,
        t.nombre AS tercero_nombre,
        t.apellido AS tercero_apellido,
        ag.nombre AS agencia_nombre,
        m.numero_guia,
        COALESCE(s.lote, m.lote) AS lote_efectivo,
        lm.id AS lote_maestro_id,
        rem.numero_remito,
        rem.estado AS remito_estado
    FROM movimientos_stock m
    LEFT JOIN stock s ON m.stock_id = s.id
    LEFT JOIN productos p ON COALESCE(m.producto_id, s.producto_id) = p.id
    LEFT JOIN clientes c ON COALESCE(m.cliente_id, s.cliente_id) = c.id
    LEFT JOIN lugares l ON COALESCE(m.lugar_id, s.lugar_id) = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    LEFT JOIN usuarios u_orig ON m.usuario_id = u_orig.id
    LEFT JOIN usuarios u_rev ON m.revisor_operario_id = u_rev.id
    LEFT JOIN terceros t ON m.tercero_id = t.id
    LEFT JOIN agencias ag ON m.agencia_id = ag.id
    LEFT JOIN lotes lm ON lm.producto_id = COALESCE(m.producto_id, s.producto_id)
                      AND lm.codigo = TRIM(COALESCE(NULLIF(m.lote, ''), s.lote))
                      AND COALESCE(NULLIF(m.lote, ''), s.lote) IS NOT NULL
                      AND TRIM(COALESCE(NULLIF(m.lote, ''), s.lote)) <> ''
    LEFT JOIN remitos rem ON m.grupo_operacion = rem.grupo_operacion
    WHERE m.estado = 'revisado_operario'
    ORDER BY COALESCE(m.fecha_revision_operario, m.fecha_creacion) ASC, m.id ASC
");
$all_movimientos = $stmt_movimientos->fetchAll(PDO::FETCH_ASSOC);

// Agrupar movimientos por grupo de operación o individual
$operaciones = [];
foreach ($all_movimientos as $m_item) {
    $key = !empty($m_item['grupo_operacion']) ? 'grp_' . $m_item['grupo_operacion'] : 'mov_' . $m_item['id'];
    if (!isset($operaciones[$key])) {
        $operaciones[$key] = [
            'key' => $key,
            'es_grupo' => !empty($m_item['grupo_operacion']),
            'grupo_operacion' => $m_item['grupo_operacion'] ?? null,
            'movimiento_id' => $m_item['id'],
            'tipo' => $m_item['tipo'],
            'fecha_ingreso' => $m_item['fecha_ingreso'] ?? null,
            'cliente' => $m_item['cliente'],
            'usuario_creador' => $m_item['usuario_creador'],
            'usuario_revisor' => $m_item['usuario_revisor'],
            'fecha_creacion' => $m_item['fecha_creacion'],
            'fecha' => $m_item['fecha'] ?? null,
            'fecha_revision_operario' => $m_item['fecha_revision_operario'],
            'comentario_operario_general' => $m_item['comentario_operario'],
            'tercero' => trim(($m_item['tercero_nombre'] ?? '') . ' ' . ($m_item['tercero_apellido'] ?? '')),
            'agencia' => trim((string)($m_item['agencia_nombre'] ?? '')),
            'numero_guia' => trim((string)($m_item['numero_guia'] ?? '')),
            'numero_remito' => $m_item['numero_remito'] ?? null,
            'remito_estado' => $m_item['remito_estado'] ?? null,
            'items' => []
        ];
    }
    $operaciones[$key]['items'][] = $m_item;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Aprobación y Supervisión de Stock</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="../css/revision.css" rel="stylesheet">
    <style>
        :root {
            --primary-gradient: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
            --success-gradient: linear-gradient(135deg, #059669 0%, #10b981 100%);
            --danger-gradient: linear-gradient(135deg, #dc2626 0%, #ef4444 100%);
            --warning-gradient: linear-gradient(135deg, #d97706 0%, #f59e0b 100%);
        }
        body {
            background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 100%);
            font-family: 'Inter', sans-serif;
            min-height: 100vh;
        }
        .main-card {
            max-width: 1320px;
            margin: 0 auto;
            background: rgba(255, 255, 255, 0.98);
            border-radius: 20px;
            box-shadow: 0 15px 35px -5px rgba(0, 0, 0, 0.1);
        }
        .header-section {
            background: var(--primary-gradient);
            color: white;
            padding: 2rem 2.5rem;
            border-radius: 20px 20px 0 0;
        }
        .op-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            margin-bottom: 2rem;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
            transition: all 0.2s ease;
            overflow: hidden;
        }
        .op-card:hover {
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.08);
            border-color: #cbd5e1;
        }
        .op-card-header {
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            padding: 1.25rem 1.5rem;
        }
        .op-card-body {
            padding: 1.5rem;
        }
        .table-custom {
            font-size: 0.85rem;
            margin-bottom: 0;
        }
        .table-custom thead th {
            background: #f1f5f9;
            color: #475569;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.72rem;
            letter-spacing: 0.5px;
            padding: 0.75rem 0.75rem;
            border-bottom: 2px solid #cbd5e1;
            white-space: nowrap;
        }
        .table-custom tbody td {
            padding: 0.85rem 0.75rem;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
        }
        .diff-tag-changed {
            background: #fef3c7;
            color: #b45309;
            border: 1px solid #fde68a;
            font-weight: 700;
            padding: 0.2rem 0.5rem;
            border-radius: 6px;
            font-size: 0.72rem;
        }
        .diff-tag-same {
            background: #f8fafc;
            color: #64748b;
            border: 1px solid #e2e8f0;
            font-weight: 500;
            padding: 0.2rem 0.5rem;
            border-radius: 6px;
            font-size: 0.72rem;
        }
        .approval-panel {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 1.25rem;
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'operaciones'); ?>

<div class="container py-4">
    <div class="main-card shadow-lg border-0">
        <!-- Header -->
        <div class="header-section">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                <div>
                    <h1 class="h3 fw-bold mb-1 d-flex align-items-center">
                        <i class="bi bi-shield-check me-2"></i> Aprobación y Supervisión de Stock
                    </h1>
                    <p class="mb-0 text-white-50">
                        Inspecciona producto por producto, edita fechas de vencimiento de lote y confirma los cambios realizados por operarios.
                    </p>
                </div>
                <div class="d-flex gap-2">
                    <span class="badge bg-white text-primary px-3 py-2 fs-6 shadow-sm">
                        <i class="bi bi-hourglass-split me-1"></i> <?= count($operaciones) ?> operaciones pendientes
                    </span>
                </div>
            </div>
        </div>

        <div class="p-4">
            <!-- Mensajes de feedback -->
            <?php if(isset($_GET['ok'])): ?>
                <div class="alert alert-success d-flex align-items-center shadow-sm mb-4">
                    <i class="bi bi-check-circle-fill fs-4 me-3"></i>
                    <div>
                        <strong>¡Operación procesada con éxito!</strong><br>
                        El estado del movimiento y el stock físico han sido actualizados en el sistema.
                    </div>
                </div>
            <?php endif; ?>

            <?php if(isset($_GET['ok_eliminado'])): ?>
                <div class="alert alert-success d-flex align-items-center shadow-sm mb-4">
                    <i class="bi bi-trash3-fill fs-4 me-3"></i>
                    <div>
                        <strong>¡Operación eliminada con éxito!</strong><br>
                        Los registros han sido eliminados definitivamente de la base de datos.
                    </div>
                </div>
            <?php endif; ?>

            <?php if(isset($_GET['ok_anulado'])): ?>
                <div class="alert alert-warning d-flex align-items-center shadow-sm mb-4">
                    <i class="bi bi-x-circle-fill fs-4 me-3"></i>
                    <div>
                        <strong>¡Operación anulada con éxito!</strong><br>
                        La operación fue cancelada y el stock reservado ha sido liberado.
                    </div>
                </div>
            <?php endif; ?>

            <?php if(isset($_GET['error'])): ?>
                <div class="alert alert-danger d-flex align-items-center shadow-sm mb-4">
                    <i class="bi bi-exclamation-triangle-fill fs-4 me-3"></i>
                    <div>
                        <strong>Error al procesar:</strong><br>
                        <?= htmlspecialchars($_GET['msg'] ?? 'Ocurrió un error inesperado.') ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if(!empty($operaciones)): ?>
                <?php foreach($operaciones as $op): ?>
                    <?php
                    $total_items = count($op['items']);
                    $cant_total_reg = array_sum(array_column($op['items'], 'cantidad'));
                    $cant_total_rev = 0;
                    $has_modifications = false;
                    $has_critical_dates = false;

                    foreach ($op['items'] as $it) {
                        $c_rev = floatval($it['cantidad_revisada'] ?? $it['cantidad']);
                        $cant_total_rev += $c_rev;
                        if (abs($c_rev - floatval($it['cantidad'])) > 0.0001) {
                            $has_modifications = true;
                        }
                        $urg = getUrgencyStatus($it['fecha_proxima_llegada'], $it['fecha_vencimiento']);
                        if ($urg['text']) $has_critical_dates = true;
                    }
                    $delta_total = $cant_total_rev - $cant_total_reg;
                    ?>
                    
                    <div class="op-card" id="op_<?= htmlspecialchars($op['key']) ?>">
                        <form method="post" autocomplete="off">
                            <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                            <?php if($op['es_grupo']): ?>
                                <input type="hidden" name="grupo_operacion" value="<?= htmlspecialchars($op['grupo_operacion']) ?>">
                            <?php else: ?>
                                <input type="hidden" name="movimiento_id" value="<?= $op['movimiento_id'] ?>">
                            <?php endif; ?>

                            <!-- Encabezado de la Operación -->
                            <div class="op-card-header">
                                <div class="row align-items-center g-3">
                                    <div class="col-md-6">
                                        <div class="d-flex align-items-center gap-2 mb-1">
                                            <span class="badge badge-<?= $op['tipo'] ?> px-2 py-1 fs-6">
                                                <i class="bi bi-<?= $op['tipo'] == 'entrada' ? 'box-arrow-in-down' : ($op['tipo'] == 'salida' ? 'box-arrow-up' : 'arrow-repeat') ?> me-1"></i>
                                                <?= ucfirst($op['tipo']) ?>
                                            </span>
                                            <h5 class="mb-0 fw-bold text-dark">
                                                <?= $op['es_grupo'] ? 'Grupo: ' . htmlspecialchars($op['grupo_operacion']) : 'Movimiento Individual #' . $op['movimiento_id'] ?>
                                            </h5>
                                        </div>
                                        <div class="small text-muted">
                                            <strong>Cliente:</strong> <span class="text-dark fw-semibold"><?= htmlspecialchars($op['cliente'] ?: 'Varios') ?></span>
                                            <?php if(!empty($op['agencia'])): ?>
                                                | <span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-truck me-1"></i>Agencia: <?= htmlspecialchars($op['agencia']) ?><?= !empty($op['numero_guia']) ? ' (Guía: ' . htmlspecialchars($op['numero_guia']) . ')' : '' ?></span>
                                            <?php elseif(!empty($op['tercero'])): ?>
                                                | <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle"><i class="bi bi-person-badge me-1"></i>Tercero: <?= htmlspecialchars($op['tercero']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    
                                    <div class="col-md-6 text-md-end">
                                        <div class="small text-muted mb-1">
                                            <i class="bi bi-person me-1"></i> Creado por: <strong><?= htmlspecialchars($op['usuario_creador'] ?: 'Desconocido') ?></strong> 
                                            (<?= date('d/m/Y H:i', strtotime($op['fecha_creacion'])) ?>)
                                        </div>
                                        <div class="small text-primary">
                                            <i class="bi bi-check-all me-1"></i> Revisado por: <strong><?= htmlspecialchars($op['usuario_revisor'] ?: 'Operario') ?></strong>
                                            <?php if($op['fecha_revision_operario']): ?>
                                                (<?= date('d/m/Y H:i', strtotime($op['fecha_revision_operario'])) ?>)
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <!-- Barra de Resumen / KPIs -->
                                <div class="d-flex flex-wrap align-items-center gap-2 mt-3 pt-2 border-top">
                                    <span class="badge bg-light text-dark border px-2 py-1">
                                        <i class="bi bi-boxes me-1"></i> <?= $total_items ?> <?= $total_items == 1 ? 'producto' : 'productos' ?>
                                    </span>
                                    <span class="badge bg-light text-dark border px-2 py-1">
                                        Cant. Registrada: <strong><?= number_format($cant_total_reg, 3) ?></strong>
                                    </span>
                                    <span class="badge bg-light text-dark border px-2 py-1">
                                        Cant. Revisada: <strong><?= number_format($cant_total_rev, 3) ?></strong>
                                    </span>
                                    <?php if (!empty($op['fecha'])): ?>
                                    <span class="badge bg-light text-dark border px-2 py-1">
                                        <i class="bi bi-calendar-event me-1"></i> Fecha: <strong><?= date('d/m/Y', strtotime($op['fecha'])) ?></strong>
                                    </span>
                                    <?php endif; ?>

                                    <?php if($has_modifications): ?>
                                        <span class="badge bg-warning text-dark px-2 py-1">
                                            <i class="bi bi-exclamation-circle-fill me-1"></i> Ajuste en revisión: <?= $delta_total > 0 ? '+'.number_format($delta_total, 3) : number_format($delta_total, 3) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1">
                                            <i class="bi bi-check-circle me-1"></i> Cantidades conformes (sin diferencias)
                                        </span>
                                    <?php endif; ?>

                                    <?php if($has_critical_dates): ?>
                                        <span class="badge bg-danger text-white px-2 py-1">
                                            <i class="bi bi-calendar-x-fill me-1"></i> Fechas críticas de lote detectadas
                                        </span>
                                    <?php endif; ?>

                                    <?php if($op['es_grupo'] && !empty($op['grupo_operacion'])): ?>
                                        <div class="ms-auto d-flex align-items-center gap-2">
                                            <a href="../remitos/genera_remito.php?grupo_operacion=<?= urlencode($op['grupo_operacion']) ?>" target="_blank" class="badge bg-info text-white text-decoration-none px-2 py-1">
                                                <i class="bi bi-printer me-1"></i> <?= !empty($op['numero_remito']) ? 'Remito #' . htmlspecialchars($op['numero_remito']) : 'Ver Remito' ?>
                                            </a>
                                            <?php if(!empty($op['remito_estado'])): ?>
                                                <?php
                                                $r_st = $op['remito_estado'];
                                                $st_badge = match($r_st) {
                                                    'entregado' => 'bg-success text-white',
                                                    'emitido'   => 'bg-primary text-white',
                                                    'anulado'   => 'bg-danger text-white',
                                                    'borrador'  => 'bg-secondary text-white',
                                                    default     => 'bg-light text-dark'
                                                };
                                                ?>
                                                <span class="badge <?= $st_badge ?> px-2 py-1" style="font-size: 0.75rem;">
                                                    <?= ucfirst(htmlspecialchars($r_st)) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <!-- Cuerpo con Desglose Producto por Producto -->
                            <div class="op-card-body">
                                <div class="table-responsive rounded-3 border mb-3">
                                    <table class="table table-custom table-hover align-middle">
                                        <thead>
                                            <tr>
                                                <th style="width: 4%;">#</th>
                                                <th style="min-width: 220px;">Producto & Ubicación</th>
                                                <th style="min-width: 100px;">Lote</th>
                                                <th style="min-width: 90px;" class="text-center">Cant. Reg.</th>
                                                <th style="min-width: 110px;" class="text-center">Cant. Operario</th>
                                                <th style="min-width: 120px;" class="text-center">Cant. Final Aprobada</th>
                                                <th style="min-width: 170px;">F. Vencimiento Lote (Editable)</th>
                                                <th style="min-width: 110px;">Doc. / Llegada</th>
                                                <th style="min-width: 160px;">Obs. Operario</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach($op['items'] as $idx => $item): ?>
                                                <?php
                                                $i_reg = floatval($item['cantidad']);
                                                $i_rev = floatval($item['cantidad_revisada'] ?? $item['cantidad']);
                                                $i_diff = $i_rev - $i_reg;
                                                $i_urg = getUrgencyStatus($item['fecha_proxima_llegada'], $item['fecha_vencimiento']);
                                                ?>
                                                <tr>
                                                    <td class="text-muted text-center fw-bold"><?= $idx + 1 ?></td>
                                                    <td>
                                                        <div class="fw-bold text-dark">
                                                            <?= htmlspecialchars($item['producto']) ?>
                                                            <?php if(!empty($item['producto_unidad'])): ?>
                                                                <span class="badge bg-light text-dark border ms-1"><?= htmlspecialchars($item['producto_unidad']) ?></span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="small text-muted">
                                                            <i class="bi bi-geo-alt-fill text-danger me-1"></i><?= htmlspecialchars($item['lugar_completo'] ?? $item['lugar_codigo'] ?? 'Sin ubicación') ?>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-light text-dark border font-monospace px-2 py-1">
                                                            <?= htmlspecialchars($item['lote_efectivo'] ?: 'Sin lote') ?>
                                                        </span>
                                                    </td>
                                                    <td class="text-center text-muted fw-semibold">
                                                        <?= number_format($i_reg, 3) ?>
                                                    </td>
                                                    <td class="text-center">
                                                        <div class="fw-bold <?= abs($i_diff) > 0.0001 ? 'text-danger' : 'text-dark' ?>">
                                                            <?= number_format($i_rev, 3) ?>
                                                        </div>
                                                        <div>
                                                            <?php if(abs($i_diff) < 0.0001): ?>
                                                                <span class="diff-tag-same">Sin cambios</span>
                                                            <?php else: ?>
                                                                <span class="diff-tag-changed">
                                                                    <?= $i_diff > 0 ? '+'.number_format($i_diff, 3) : number_format($i_diff, 3) ?>
                                                                </span>
                                                            <?php endif; ?>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <input 
                                                            type="number" 
                                                            name="cantidad_revisada[<?= $item['id'] ?>]" 
                                                            step="1" 
                                                            min="0" 
                                                            class="form-control form-control-sm text-center fw-bold border-primary shadow-none mx-auto" 
                                                            style="max-width: 100px;"
                                                            value="<?= intval($i_rev) ?>"
                                                            onkeydown="if(event.key === '.' || event.key === ',' || event.key === 'e' || event.key === 'E' || event.key === '-' || event.key === '+') event.preventDefault();"
                                                            oninput="this.value = this.value.replace(/[^0-9]/g, '');"
                                                            title="Cantidad final entera que impactará en el stock">
                                                    </td>
                                                    <td>
                                                        <?php $lote_inm_sup = !empty($item['lote_maestro_id']) && movimiento_direccion($item) === 1; ?>
                                                        <div class="d-flex flex-column gap-1">
                                                            <input 
                                                                type="date" 
                                                                name="fecha_vencimiento[<?= $item['id'] ?>]" 
                                                                class="form-control form-control-sm supervisor-venc-input <?= $lote_inm_sup ? 'bg-light' : '' ?>" 
                                                                value="<?= htmlspecialchars($item['fecha_vencimiento'] ?? '') ?>"
                                                                <?= $lote_inm_sup ? 'readonly' : 'onchange="updateSupervisorVenc(this)"' ?>
                                                                title="<?= $lote_inm_sup ? 'Lote existente en el maestro: fecha inmutable' : 'Puedes editar la fecha de vencimiento del lote antes de aprobar' ?>">
                                                            <input 
                                                                type="date" 
                                                                name="fecha_fabricacion[<?= $item['id'] ?>]" 
                                                                class="form-control form-control-sm <?= $lote_inm_sup ? 'bg-light' : '' ?>" 
                                                                value="<?= htmlspecialchars($item['fecha_fabricacion'] ?? '') ?>"
                                                                <?= $lote_inm_sup ? 'readonly' : '' ?>
                                                                title="<?= $lote_inm_sup ? 'Lote existente en el maestro: fabricación inmutable' : 'Fecha de fabricación del lote (opcional)' ?>">
                                                            <div class="venc-status-pill">
                                                                <?= formatDate($item['fecha_vencimiento']) ?>
                                                                <?php if ($lote_inm_sup): ?>
                                                                    <span class="badge bg-secondary-subtle text-secondary border ms-1" style="font-size: 0.65rem;"><i class="bi bi-lock-fill"></i> Maestro</span>
                                                                <?php endif; ?>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <?php if(!empty($item['numero_documento_cliente'])): ?>
                                                            <div class="small fw-semibold text-dark">
                                                                <i class="bi bi-file-text me-1"></i><?= htmlspecialchars($item['numero_documento_cliente']) ?>
                                                            </div>
                                                        <?php endif; ?>
                                                        <?php if(!empty($item['fecha_proxima_llegada'])): ?>
                                                            <div class="small text-muted">
                                                                Lleg: <?= date('d/m/Y', strtotime($item['fecha_proxima_llegada'])) ?>
                                                            </div>
                                                        <?php endif; ?>
                                                        <?php if(empty($item['numero_documento_cliente']) && empty($item['fecha_proxima_llegada'])): ?>
                                                            <span class="text-muted small">-</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <?php if(!empty($item['comentario_operario'])): ?>
                                                            <div class="small text-dark bg-light p-1 rounded border">
                                                                <?= htmlspecialchars($item['comentario_operario']) ?>
                                                            </div>
                                                        <?php else: ?>
                                                            <span class="text-muted small">Sin obs.</span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>

                                <!-- Panel de Resolución del Supervisor -->
                                <div class="approval-panel">
                                    <div class="row g-3 align-items-center">
                                        <div class="col-lg-3 col-md-4">
                                            <label class="form-label fw-semibold text-dark small mb-1">
                                                <i class="bi bi-calendar-check text-primary me-1"></i> Fecha Ingreso Real al Stock
                                            </label>
                                            <input type="hidden" name="fecha_ingreso_original" value="<?= htmlspecialchars($op['fecha_ingreso'] ?? date('Y-m-d')) ?>">
                                            <input 
                                                type="date" 
                                                name="fecha_ingreso_manual" 
                                                class="form-control form-control-sm bg-white" 
                                                value="<?= htmlspecialchars($op['fecha_ingreso'] ?? date('Y-m-d')) ?>"
                                                title="Fecha efectiva que se registrará en el stock">
                                            <small class="text-muted" style="font-size: 0.7rem;">Por defecto: fecha cargada en la entrada</small>
                                        </div>

                                        <div class="col-lg-5 col-md-8">
                                            <label class="form-label fw-semibold text-dark small mb-1">
                                                <i class="bi bi-chat-dots text-primary me-1"></i> Comentario / Resolución del Supervisor
                                            </label>
                                            <input 
                                                type="text" 
                                                name="comentario_supervisor" 
                                                class="form-control form-control-sm bg-white" 
                                                placeholder="Ej: Aprobado conforme inspección física / Rechazado por lote..."
                                                maxlength="255">
                                        </div>

                                        <div class="col-lg-4 col-md-12 d-flex justify-content-end gap-2 mt-auto flex-wrap">
                                            <button 
                                                type="submit" 
                                                name="accion" 
                                                value="rechazar" 
                                                class="btn btn-outline-warning btn-sm px-2 shadow-sm"
                                                onclick="return confirm('¿Devolver esta operación al operario para su corrección?');"
                                                title="Devolver al operario para corregir datos">
                                                <i class="bi bi-arrow-counterclockwise me-1"></i> Devolver
                                            </button>
                                            <button 
                                                type="submit" 
                                                name="accion" 
                                                value="anular" 
                                                class="btn btn-danger btn-sm px-3 shadow-sm"
                                                onclick="return confirm('¿Confirma la ANULACIÓN DEFINITIVA de esta operación? Se cancelará el remito y se liberará el stock reservado.');"
                                                title="Cancelar definitivamente la operación y remito">
                                                <i class="bi bi-x-circle-fill me-1"></i> Anular
                                            </button>
                                            <?php if (puede_eliminar_movimiento($pdo)): ?>
                                                <button 
                                                    type="submit" 
                                                    name="accion" 
                                                    value="eliminar" 
                                                    class="btn btn-outline-danger btn-sm px-2 shadow-sm"
                                                    onclick="return confirm('ATENCIÓN ADMIN: ¿Desea ELIMINAR FÍSICAMENTE estos registros de la base de datos? Esta acción es irreversible.');"
                                                    title="Eliminar registros de la base de datos definitivamente (Solo Admin)">
                                                    <i class="bi bi-trash3 me-1"></i> Eliminar
                                                </button>
                                            <?php endif; ?>
                                            <button 
                                                type="submit" 
                                                name="accion" 
                                                value="aprobar" 
                                                class="btn btn-success btn-sm px-3 shadow-sm"
                                                onclick="return confirm('¿Confirma la APROBACIÓN de esta operación y la actualización inmediata del stock?');">
                                                <i class="bi bi-check-circle-fill me-1"></i> Aprobar
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </form>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="text-center py-5 bg-light rounded-4 border">
                    <i class="bi bi-clipboard-check text-muted" style="font-size: 3.5rem;"></i>
                    <h5 class="text-dark fw-bold mt-3 mb-1">No hay operaciones pendientes de supervisión</h5>
                    <p class="text-muted small mb-3">
                        Todas las operaciones revisadas por los operarios han sido procesadas o no se han enviado revisiones aún.
                    </p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
    function updateSupervisorVenc(input) {
        const val = input.value;
        const container = input.nextElementSibling;
        if (!val) {
            container.innerHTML = '<span class="text-muted small">Sin fecha</span>';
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
            container.innerHTML = `<span class="text-success fw-semibold">${formatted}</span>`;
        }
    }
</script>
</body>
</html>
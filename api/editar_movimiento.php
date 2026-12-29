<?php
/**
 * API: Editar movimiento con auditoría completa
 * POST: movimiento_id, admin_password, nota_edicion,
 *       cantidad (opcional), cantidad_revisada (opcional),
 *       estado (opcional), observaciones_extra (opcional)
 */
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
require_permission('stock.ajuste.crear', $pdo);
asegurar_permisos_movimientos($pdo);
asegurar_esquema_lotes($pdo);

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'error' => 'Método no permitido.']);
    exit;
}

if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
    echo json_encode(['ok' => false, 'error' => 'Token CSRF inválido o ausente.']);
    exit;
}

$movimiento_id      = intval($_POST['movimiento_id'] ?? 0);
$admin_password     = $_POST['admin_password'] ?? '';
$nota_edicion       = trim($_POST['nota_edicion'] ?? '');
$nueva_cantidad     = isset($_POST['cantidad']) && $_POST['cantidad'] !== '' ? floatval($_POST['cantidad']) : null;
$nueva_cant_rev     = isset($_POST['cantidad_revisada']) && $_POST['cantidad_revisada'] !== '' ? floatval($_POST['cantidad_revisada']) : null;
$nuevo_estado       = trim($_POST['estado'] ?? '');
$obs_extra          = trim($_POST['observaciones_extra'] ?? '');

$nuevo_producto_id  = isset($_POST['producto_id']) && $_POST['producto_id'] !== '' ? intval($_POST['producto_id']) : null;
$nuevo_lote         = isset($_POST['lote']) && $_POST['lote'] !== '' ? trim($_POST['lote']) : null;
$nueva_f_ingreso    = isset($_POST['fecha_ingreso']) && $_POST['fecha_ingreso'] !== '' ? trim($_POST['fecha_ingreso']) : null;
$nueva_f_venc       = isset($_POST['fecha_vencimiento']) && $_POST['fecha_vencimiento'] !== '' ? trim($_POST['fecha_vencimiento']) : null;
$nueva_f_fab        = isset($_POST['fecha_fabricacion']) && $_POST['fecha_fabricacion'] !== '' ? trim($_POST['fecha_fabricacion']) : null;
$nueva_f_llegada    = isset($_POST['fecha_proxima_llegada']) && $_POST['fecha_proxima_llegada'] !== '' ? trim($_POST['fecha_proxima_llegada']) : null;
$nuevo_doc          = isset($_POST['numero_documento_cliente']) && $_POST['numero_documento_cliente'] !== '' ? trim($_POST['numero_documento_cliente']) : null;

// Validaciones básicas
if ($movimiento_id <= 0) {
    echo json_encode(['ok' => false, 'error' => 'ID de movimiento inválido.']);
    exit;
}
if (empty($admin_password)) {
    echo json_encode(['ok' => false, 'error' => 'Contraseña requerida.']);
    exit;
}
if (strlen($nota_edicion) < 10) {
    echo json_encode(['ok' => false, 'error' => 'La nota debe tener al menos 10 caracteres.']);
    exit;
}
if (($nueva_cantidad !== null && $nueva_cantidad <= 0) || ($nueva_cant_rev !== null && $nueva_cant_rev < 0)) {
    echo json_encode(['ok' => false, 'error' => 'Las cantidades deben ser positivas.']);
    exit;
}

$estados_validos = ['pendiente', 'revisado_operario', 'aprobado', 'rechazado'];
if (!empty($nuevo_estado) && !in_array($nuevo_estado, $estados_validos)) {
    echo json_encode(['ok' => false, 'error' => 'Estado inválido.']);
    exit;
}

try {
    // 1. Verificar contraseña: primero contra el usuario ACTUAL, luego contra admins.
    // La auditoría se atribuye al usuario que ejecuta la edición.
    $stmt = $pdo->prepare("SELECT id, password_hash FROM usuarios WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $usuario_actual = $stmt->fetch(PDO::FETCH_ASSOC);

    $verificada = false;
    if ($usuario_actual && password_verify($admin_password, $usuario_actual['password_hash'])) {
        $verificada = true;
        $admin_id = $usuario_actual['id'];
    }

    if (!$verificada) {
        $stmt = $pdo->prepare("
            SELECT u.id, u.password_hash
            FROM usuarios u
            JOIN roles r ON u.rol_id = r.id
            WHERE r.nombre = 'admin'
        ");
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $admin) {
            if (password_verify($admin_password, $admin['password_hash'])) {
                $verificada = true;
                $admin_id = $admin['id'];
                break;
            }
        }
    }

    if (!$verificada) {
        echo json_encode(['ok' => false, 'error' => 'Contraseña de administrador incorrecta.']);
        exit;
    }

    // 2. Obtener movimiento actual
    $stmt = $pdo->prepare("SELECT * FROM movimientos_stock WHERE id = ?");
    $stmt->execute([$movimiento_id]);
    $mov_actual = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$mov_actual) {
        echo json_encode(['ok' => false, 'error' => 'Movimiento no encontrado.']);
        exit;
    }

    // No se permite cambiar el producto de un movimiento existente:
    // rompería la relación con el stock y con los demás movimientos del lote.
    if ($nuevo_producto_id !== null && intval($mov_actual['producto_id']) !== $nuevo_producto_id) {
        echo json_encode(['ok' => false, 'error' => 'No está permitido cambiar el producto de un movimiento. Cree un ajuste o anule y reingrese.']);
        exit;
    }

    if ($nuevo_estado === 'aprobado' && $mov_actual['estado'] !== 'aprobado' && empty($mov_actual['stock_id'])) {
        echo json_encode(['ok' => false, 'error' => 'No se puede forzar estado aprobado en un movimiento sin lote de stock vinculado. Apruebe la operación desde Supervisión.']);
        exit;
    }

    // Si se rechaza el movimiento sin especificar cantidad_revisada, llevarla a 0 para liberar reserva limpia
    if ($nuevo_estado === 'rechazado' && $mov_actual['estado'] !== 'rechazado' && $nueva_cant_rev === null) {
        if ($mov_actual['cantidad_revisada'] !== null && (float)$mov_actual['cantidad_revisada'] != 0.0) {
            $nueva_cant_rev = 0.0;
        }
    }

    $pdo->beginTransaction();

    $cambios = [];

    // 3. Detectar qué cambios se van a aplicar
    if ($nueva_cantidad !== null && $nueva_cantidad != $mov_actual['cantidad']) {
        $cambios[] = [
            'campo'    => 'cantidad',
            'anterior' => $mov_actual['cantidad'],
            'nuevo'    => $nueva_cantidad
        ];
    }
    if ($nueva_cant_rev !== null && $nueva_cant_rev != $mov_actual['cantidad_revisada']) {
        $cambios[] = [
            'campo'    => 'cantidad_revisada',
            'anterior' => $mov_actual['cantidad_revisada'],
            'nuevo'    => $nueva_cant_rev
        ];
    }
    if (!empty($nuevo_estado) && $nuevo_estado !== $mov_actual['estado']) {
        $cambios[] = [
            'campo'    => 'estado',
            'anterior' => $mov_actual['estado'],
            'nuevo'    => $nuevo_estado
        ];
    }
    if (!empty($obs_extra)) {
        $obs_nueva = $mov_actual['observaciones'] 
            ? $mov_actual['observaciones'] . ' | [EDICIÓN ADMIN]: ' . $obs_extra 
            : '[EDICIÓN ADMIN]: ' . $obs_extra;
        $cambios[] = [
            'campo'    => 'observaciones',
            'anterior' => $mov_actual['observaciones'],
            'nuevo'    => $obs_nueva
        ];
    }
    
    // Campos de texto y fecha directos
    $campos_directos = [
        'producto_id'              => $nuevo_producto_id,
        'lote'                     => $nuevo_lote,
        'fecha_ingreso'            => $nueva_f_ingreso,
        'fecha_vencimiento'        => $nueva_f_venc,
        'fecha_fabricacion'        => $nueva_f_fab,
        'fecha_proxima_llegada'    => $nueva_f_llegada,
        'numero_documento_cliente' => $nuevo_doc
    ];

    // Validar reglas WMS de lote (fechas válidas y consistencia con el maestro de lotes)
    $lote_efectivo_edit = lote_normalizar_codigo($nuevo_lote !== null ? $nuevo_lote : ($mov_actual['lote'] ?? ''));
    $venc_efectiva_edit = $nueva_f_venc !== null ? $nueva_f_venc : ($mov_actual['fecha_vencimiento'] ?? null);
    $fab_efectiva_edit  = $nueva_f_fab !== null ? $nueva_f_fab : ($mov_actual['fecha_fabricacion'] ?? null);

    try {
        [$venc_efectiva_edit, $fab_efectiva_edit] = lote_validar_fechas($venc_efectiva_edit, $fab_efectiva_edit);
        if ($lote_efectivo_edit !== '' && movimiento_direccion($mov_actual) === 1) {
            $es_pendiente_edit = in_array($mov_actual['estado'], ['pendiente', 'revisado_operario'], true);
            $cambio_codigo_lote = ($nuevo_lote !== null && lote_normalizar_codigo($nuevo_lote) !== lote_normalizar_codigo($mov_actual['lote'] ?? ''));
            if ($es_pendiente_edit || $cambio_codigo_lote) {
                lote_validar_consistencia(
                    $pdo,
                    (int)$mov_actual['producto_id'],
                    $lote_efectivo_edit,
                    $venc_efectiva_edit,
                    $fab_efectiva_edit,
                    (int)$movimiento_id
                );
            }
        }
    } catch (Exception $e_lote_edit) {
        $pdo->rollBack();
        echo json_encode(['ok' => false, 'error' => $e_lote_edit->getMessage()]);
        exit;
    }

    foreach ($campos_directos as $campo => $valor_nuevo) {
        if ($valor_nuevo !== null && $valor_nuevo != $mov_actual[$campo]) {
            $cambios[] = [
                'campo'    => $campo,
                'anterior' => $mov_actual[$campo],
                'nuevo'    => $valor_nuevo
            ];
        }
    }

    if (empty($cambios)) {
        $pdo->rollBack();
        echo json_encode(['ok' => false, 'error' => 'No se detectaron cambios.']);
        exit;
    }

    // 4. Aplicar cambios al movimiento
    $sets = [];
    $params = [];
    $campos_permitidos = [
        'producto_id', 'cliente_id', 'lugar_id', 'tercero_id', 
        'lote', 'fecha_ingreso', 'fecha_vencimiento', 'fecha_fabricacion', 'fecha_proxima_llegada', 
        'numero_documento_cliente', 'tipo', 'cantidad', 'cantidad_revisada', 
        'observaciones', 'comentario_operario', 'comentario_supervisor', 'estado'
    ];

    foreach ($cambios as $c) {
        if (!in_array($c['campo'], $campos_permitidos)) {
            continue; // Ignorar campos no permitidos
        }
        $sets[] = $c['campo'] . ' = ?';
        $params[] = $c['nuevo'];
    }

    if (empty($sets)) {
        $pdo->rollBack();
        echo json_encode(['ok' => false, 'error' => 'No hay campos válidos para actualizar.']);
        exit;
    }

    $params[] = $movimiento_id;

    $pdo->prepare("UPDATE movimientos_stock SET " . implode(', ', $sets) . " WHERE id = ?")
        ->execute($params);

    // 4.5. Propagar metadatos de vencimiento/fabricación de manera atómica desde el
    // maestro `lotes` hacia todas las ubicaciones/movimientos del mismo lote (fuente única),
    // sin alterar nunca `fecha_ingreso` ni `lote` en otras recepciones.
    if (($nueva_f_venc !== null || $nueva_f_fab !== null) && $mov_actual['stock_id']) {
        $lote_id_sync = !empty($mov_actual['lote_id']) ? (int)$mov_actual['lote_id'] : null;
        if (!$lote_id_sync) {
            $stmt_lid = $pdo->prepare("SELECT lote_id FROM stock WHERE id = ?");
            $stmt_lid->execute([$mov_actual['stock_id']]);
            $lid_val = $stmt_lid->fetchColumn();
            $lote_id_sync = $lid_val ? (int)$lid_val : null;
        }

        $campos_meta = [];
        $params_meta = [];
        if ($nueva_f_venc !== null) { $campos_meta[] = "fecha_vencimiento = ?"; $params_meta[] = $venc_efectiva_edit; }
        if ($nueva_f_fab !== null)  { $campos_meta[] = "fecha_fabricacion = ?"; $params_meta[] = $fab_efectiva_edit; }

        if (!empty($campos_meta)) {
            if ($lote_id_sync) {
                $pdo->prepare("UPDATE lotes SET " . implode(', ', $campos_meta) . " WHERE id = ?")
                    ->execute(array_merge($params_meta, [$lote_id_sync]));
                $pdo->prepare("UPDATE stock SET " . implode(', ', $campos_meta) . " WHERE lote_id = ?")
                    ->execute(array_merge($params_meta, [$lote_id_sync]));
                $pdo->prepare("UPDATE movimientos_stock SET " . implode(', ', $campos_meta) . " WHERE lote_id = ?")
                    ->execute(array_merge($params_meta, [$lote_id_sync]));
            } else {
                $pdo->prepare("UPDATE stock SET " . implode(', ', $campos_meta) . " WHERE id = ?")
                    ->execute(array_merge($params_meta, [$mov_actual['stock_id']]));
            }
        }
    }

    // 5. Recalcular stock.cantidad si cambió la cantidad o el estado de un movimiento con impacto en stock
    $cambio_cantidad = array_filter($cambios, fn($c) => in_array($c['campo'], ['cantidad', 'cantidad_revisada'], true));
    $cambio_estado   = array_filter($cambios, fn($c) => $c['campo'] === 'estado');
    $estado_final_mov = !empty($nuevo_estado) ? $nuevo_estado : $mov_actual['estado'];
    $impacta_stock = ($mov_actual['estado'] === 'aprobado' || $estado_final_mov === 'aprobado');

    if ((!empty($cambio_cantidad) || !empty($cambio_estado)) && !empty($mov_actual['stock_id']) && $impacta_stock) {
        $stock_id = (int)$mov_actual['stock_id'];

        // Recalcular total con la REGLA CANÓNICA de signos
        $stmt_recalc = $pdo->prepare("
            SELECT COALESCE(SUM(
                CASE
                    WHEN estado IN ('pendiente','revisado_operario','rechazado','anulado','backorder') THEN 0
                    WHEN tipo = 'entrada' THEN COALESCE(cantidad_revisada, cantidad)
                    WHEN tipo = 'salida' THEN -COALESCE(cantidad_revisada, cantidad)
                    WHEN tipo = 'ajuste' AND observaciones LIKE '%(Ajuste -)%' THEN -COALESCE(cantidad_revisada, cantidad)
                    WHEN tipo = 'ajuste' AND observaciones LIKE '%Conteo de inventario%' AND cantidad < 0 THEN -ABS(COALESCE(cantidad_revisada, cantidad))
                    WHEN tipo = 'ajuste' THEN COALESCE(cantidad_revisada, cantidad)
                    WHEN tipo = 'transferencia' AND (observaciones LIKE '%Salida de origen%' OR observaciones LIKE '%Traslado Origen%') THEN -COALESCE(cantidad_revisada, cantidad)
                    WHEN tipo = 'transferencia' AND (observaciones LIKE '%Entrada en destino%' OR observaciones LIKE '%Traslado Destino%') THEN COALESCE(cantidad_revisada, cantidad)
                    ELSE 0
                END
            ), 0) AS total
            FROM movimientos_stock
            WHERE stock_id = ?
        ");
        $stmt_recalc->execute([$stock_id]);
        $nuevo_total = (float)($stmt_recalc->fetchColumn() ?? 0);

        if ($nuevo_total < -0.0001) {
            $pdo->rollBack();
            echo json_encode(['ok' => false, 'error' => "La edición dejaría el stock físico del lote en negativo ({$nuevo_total})."]);
            exit;
        }

        $pdo->prepare("UPDATE stock SET cantidad = ? WHERE id = ?")
            ->execute([max(0, $nuevo_total), $stock_id]);
    }

    // 5.5. Sincronizar estado de remito y pedido asociados al grupo_operacion
    if (!empty($mov_actual['grupo_operacion'])) {
        sincronizar_estado_grupo_operacion($pdo, (string)$mov_actual['grupo_operacion'], $nota_edicion);
    }

    // 6. Registrar auditoría (una fila por campo modificado)
    $stmt_audit = $pdo->prepare("
        INSERT INTO ediciones_movimiento 
            (movimiento_id, admin_id, nota, campo_editado, valor_anterior, valor_nuevo)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    foreach ($cambios as $c) {
        if (!in_array($c['campo'], $campos_permitidos)) continue;
        $stmt_audit->execute([
            $movimiento_id,
            $admin_id,
            $nota_edicion,
            $c['campo'],
            $c['anterior'],
            $c['nuevo']
        ]);
    }

    $pdo->commit();

    echo json_encode([
        'ok'      => true,
        'mensaje' => count($cambios) . ' campo(s) actualizado(s) correctamente.',
        'cambios' => $cambios
    ]);

} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log("Error BD en editar_movimiento.php: " . $e->getMessage());
    echo json_encode(['ok' => false, 'error' => 'Error al procesar la actualización en la base de datos.']);
}

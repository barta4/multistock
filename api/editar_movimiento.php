<?php
/**
 * API: Editar movimiento con auditoría completa
 * POST: movimiento_id, admin_password, nota_edicion,
 *       cantidad (opcional), cantidad_revisada (opcional),
 *       estado (opcional), observaciones_extra (opcional)
 */
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_permission('stock.ajuste.crear', $pdo);

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'error' => 'Método no permitido.']);
    exit;
}

$movimiento_id      = intval($_POST['movimiento_id'] ?? 0);
$admin_password     = $_POST['admin_password'] ?? '';
$nota_edicion       = trim($_POST['nota_edicion'] ?? '');
$nueva_cantidad     = $_POST['cantidad'] !== '' ? floatval($_POST['cantidad']) : null;
$nueva_cant_rev     = $_POST['cantidad_revisada'] !== '' ? floatval($_POST['cantidad_revisada']) : null;
$nuevo_estado       = trim($_POST['estado'] ?? '');
$obs_extra          = trim($_POST['observaciones_extra'] ?? '');

$nuevo_producto_id  = isset($_POST['producto_id']) && $_POST['producto_id'] !== '' ? intval($_POST['producto_id']) : null;
$nuevo_lote         = isset($_POST['lote']) && $_POST['lote'] !== '' ? trim($_POST['lote']) : null;
$nueva_f_ingreso    = isset($_POST['fecha_ingreso']) && $_POST['fecha_ingreso'] !== '' ? trim($_POST['fecha_ingreso']) : null;
$nueva_f_venc       = isset($_POST['fecha_vencimiento']) && $_POST['fecha_vencimiento'] !== '' ? trim($_POST['fecha_vencimiento']) : null;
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

$estados_validos = ['pendiente', 'revisado_operario', 'aprobado', 'rechazado'];
if (!empty($nuevo_estado) && !in_array($nuevo_estado, $estados_validos)) {
    echo json_encode(['ok' => false, 'error' => 'Estado inválido.']);
    exit;
}

try {
    // 1. Verificar contraseña admin (doble check en servidor)
    $stmt = $pdo->prepare("
        SELECT u.id, u.password_hash 
        FROM usuarios u 
        JOIN roles r ON u.rol_id = r.id 
        WHERE r.nombre = 'admin' 
        LIMIT 1
    ");
    $stmt->execute();
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$admin || !password_verify($admin_password, $admin['password_hash'])) {
        echo json_encode(['ok' => false, 'error' => 'Contraseña de administrador incorrecta.']);
        exit;
    }
    $admin_id = $admin['id'];

    // 2. Obtener movimiento actual
    $stmt = $pdo->prepare("SELECT * FROM movimientos_stock WHERE id = ?");
    $stmt->execute([$movimiento_id]);
    $mov_actual = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$mov_actual) {
        echo json_encode(['ok' => false, 'error' => 'Movimiento no encontrado.']);
        exit;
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
        'fecha_proxima_llegada'    => $nueva_f_llegada,
        'numero_documento_cliente' => $nuevo_doc
    ];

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
        'lote', 'fecha_ingreso', 'fecha_vencimiento', 'fecha_proxima_llegada', 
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

    // 4.5. Propagar cambios a la tabla de Stock principal (si aplica)
    if ($mov_actual['stock_id']) {
        $campos_stock = [];
        $params_stock = [];
        
        // Mapear lo que vino en el POST directamente para forzar sincronía
        if ($nuevo_lote !== null) { $campos_stock[] = "lote = ?"; $params_stock[] = $nuevo_lote; }
        if ($nueva_f_ingreso !== null) { $campos_stock[] = "fecha_ingreso = ?"; $params_stock[] = $nueva_f_ingreso; }
        if ($nueva_f_venc !== null) { $campos_stock[] = "fecha_vencimiento = ?"; $params_stock[] = $nueva_f_venc; }
        if ($nuevo_producto_id !== null) { $campos_stock[] = "producto_id = ?"; $params_stock[] = $nuevo_producto_id; }

        if (!empty($campos_stock)) {
            $params_stock[] = $mov_actual['stock_id'];
            $pdo->prepare("UPDATE stock SET " . implode(', ', $campos_stock) . " WHERE id = ?")
                ->execute($params_stock);
        }
    }

    // 5. Recalcular stock.cantidad si cambió la cantidad del movimiento
    $cambio_cantidad = array_filter($cambios, fn($c) => $c['campo'] === 'cantidad');
    if (!empty($cambio_cantidad) && $mov_actual['stock_id']) {
        $stock_id = $mov_actual['stock_id'];

        // Recalcular total desde movimientos aprobados
        $stmt_recalc = $pdo->prepare("
            SELECT SUM(
                CASE
                    WHEN estado IN ('pendiente','revisado_operario','rechazado') THEN 0
                    WHEN tipo = 'entrada' THEN COALESCE(cantidad_revisada, cantidad)
                    WHEN tipo IN ('salida','transferencia') THEN -COALESCE(cantidad_revisada, cantidad)
                    WHEN tipo = 'ajuste' THEN COALESCE(cantidad_revisada, cantidad)
                    ELSE 0
                END
            ) AS total
            FROM movimientos_stock
            WHERE stock_id = ?
        ");
        $stmt_recalc->execute([$stock_id]);
        $nuevo_total = (float)($stmt_recalc->fetchColumn() ?? 0);

        $pdo->prepare("UPDATE stock SET cantidad = ? WHERE id = ?")
            ->execute([max(0, $nuevo_total), $stock_id]);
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

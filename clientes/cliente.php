<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/audit.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
require_login();
asegurar_esquema_lotes($pdo);

if (!empty($_GET['cliente_id'])) {
    $cliente_id = intval($_GET['cliente_id']);
    $_SESSION['cliente_id'] = $cliente_id;
} elseif (!empty($_SESSION['cliente_id'])) {
    $cliente_id = $_SESSION['cliente_id'];
} else {
    $first = $pdo->query("SELECT id FROM clientes ORDER BY razon_social LIMIT 1")->fetch();
    $cliente_id = $first ? $first['id'] : null;
    $_SESSION['cliente_id'] = $cliente_id;
}

if (!$cliente_id) die("No hay clientes cargados.");

// Traer datos cliente
$stmt = $pdo->prepare("SELECT * FROM clientes WHERE id = ?");
$stmt->execute([$cliente_id]);
$cliente = $stmt->fetch();
if (!$cliente) die("Cliente no encontrado.");

$isAdmin = can('admin.configuracion', $pdo) || user_has_role(['admin', 'administrador', 'superadmin'], $pdo);

// Subida de imagen segura
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_FILES['foto_cliente'])) {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = "Error de validación CSRF al subir la imagen.";
        header("Location: cliente.php?cliente_id=$cliente_id");
        exit;
    }
    $file = $_FILES['foto_cliente'];
    if ($file['error'] === 0 && $file['size'] > 0 && $file['size'] <= 2*1024*1024) {
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        
        // Verificar extensión y que sea una imagen real mediante getimagesize
        $check_img = @getimagesize($file['tmp_name']);
        if (in_array($ext, $allowed_exts) && $check_img !== false) {
            $destDir = __DIR__ . "/../img/clientes/";
            if (!is_dir($destDir)) { mkdir($destDir, 0755, true); }
            $dest = $destDir . "cliente_{$cliente_id}." . $ext;
            if (move_uploaded_file($file['tmp_name'], $dest)) {
                // Guardar path en DB
                $stmt = $pdo->prepare("UPDATE clientes SET foto=? WHERE id=?");
                $stmt->execute(["cliente_{$cliente_id}.".$ext, $cliente_id]);
                header("Location: cliente.php?cliente_id=$cliente_id");
                exit;
            }
        }
    }
}

// =============================================================================
// GESTIÓN DE LOTES (CRUD ADMIN - LA CANTIDAD FÍSICA NO SE EDITA DIRECTAMENTE)
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion_lote'])) {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = "Error de validación CSRF. Recargá la página e intentá nuevamente.";
        header("Location: cliente.php?cliente_id=$cliente_id#seccion-lotes");
        exit;
    }
    if (!$isAdmin) {
        $_SESSION['flash_error'] = "No tienes permisos de Administrador para modificar lotes.";
        header("Location: cliente.php?cliente_id=$cliente_id#seccion-lotes");
        exit;
    }

    $accion = $_POST['accion_lote'];

    // 1. EDITAR LOTE
    if ($accion === 'editar') {
        $stock_id = intval($_POST['stock_id'] ?? 0);
        $lote = lote_normalizar_codigo($_POST['lote'] ?? '');
        $producto_id = intval($_POST['producto_id'] ?? 0);
        $lugar_id = intval($_POST['lugar_id'] ?? 0);
        $fecha_ingreso = trim($_POST['fecha_ingreso'] ?? '');
        $fecha_vencimiento_raw = $_POST['fecha_vencimiento'] ?? null;
        $fecha_fabricacion_raw = $_POST['fecha_fabricacion'] ?? null;
        $fecha_proxima_llegada = !empty($_POST['fecha_proxima_llegada']) ? trim($_POST['fecha_proxima_llegada']) : null;
        $numero_documento_cliente = !empty($_POST['numero_documento_cliente']) ? trim($_POST['numero_documento_cliente']) : null;

        if ($stock_id <= 0 || $lote === '' || $producto_id <= 0 || $lugar_id <= 0 || empty($fecha_ingreso)) {
            $_SESSION['flash_error'] = "Por favor completa todos los campos requeridos del lote (Código, Producto, Ubicación y Fecha de Ingreso).";
            header("Location: cliente.php?cliente_id=$cliente_id#seccion-lotes");
            exit;
        }

        // Verificar que el lote exista y pertenezca al cliente actual
        $stmtCheck = $pdo->prepare("SELECT * FROM stock WHERE id = ? AND cliente_id = ?");
        $stmtCheck->execute([$stock_id, $cliente_id]);
        $stockActual = $stmtCheck->fetch();

        if (!$stockActual) {
            $_SESSION['flash_error'] = "El lote indicado no existe o no pertenece a este cliente.";
            header("Location: cliente.php?cliente_id=$cliente_id#seccion-lotes");
            exit;
        }

        try {
            [$fecha_vencimiento, $fecha_fabricacion] = lote_validar_fechas($fecha_vencimiento_raw, $fecha_fabricacion_raw);

            $pdo->beginTransaction();

            // Impedir duplicado en stock para la misma combinación (cliente, producto, lugar, lote)
            $stmtDup = $pdo->prepare("
                SELECT id FROM stock
                WHERE cliente_id = ? AND producto_id = ? AND lugar_id = ? AND lote = ? AND id <> ?
                LIMIT 1
            ");
            $stmtDup->execute([$cliente_id, $producto_id, $lugar_id, $lote, $stock_id]);
            if ($stmtDup->fetch()) {
                throw new Exception("Ya existe otro registro de stock con el lote '{$lote}' para ese producto y ubicación.");
            }

            $mismo_prod_y_codigo = ((int)$stockActual['producto_id'] === $producto_id)
                && (mb_strtolower(lote_normalizar_codigo($stockActual['lote'] ?? ''), 'UTF-8') === mb_strtolower($lote, 'UTF-8'));
            $lote_id_actual = !empty($stockActual['lote_id']) ? (int)$stockActual['lote_id'] : null;

            if ($mismo_prod_y_codigo && $lote_id_actual) {
                // Corrección administrativa sobre el maestro `lotes`: propaga a todas las ubicaciones del lote
                $pdo->prepare("
                    UPDATE lotes
                    SET fecha_vencimiento = ?, fecha_fabricacion = ?
                    WHERE id = ?
                ")->execute([$fecha_vencimiento, $fecha_fabricacion, $lote_id_actual]);
                $lote_id_final = $lote_id_actual;
            } else {
                // Cambio de código o producto: si el código destino ya existe en el maestro, debe coincidir en fechas
                $lote_maestro = lote_obtener_o_crear($pdo, $producto_id, $cliente_id, $lote, $fecha_vencimiento, $fecha_fabricacion);
                $lote_id_final = $lote_maestro ? (int)$lote_maestro['id'] : null;
            }

            // REGLA ESTRICTA: La cantidad física NO se modifica en esta operación. Permanece intacta.
            $stmtUpd = $pdo->prepare("
                UPDATE stock
                SET lote = ?,
                    lote_id = ?,
                    producto_id = ?,
                    lugar_id = ?,
                    fecha_ingreso = ?,
                    fecha_vencimiento = ?,
                    fecha_fabricacion = ?,
                    fecha_proxima_llegada = ?,
                    numero_documento_cliente = ?
                WHERE id = ? AND cliente_id = ?
            ");
            $stmtUpd->execute([
                $lote,
                $lote_id_final,
                $producto_id,
                $lugar_id,
                $fecha_ingreso,
                $fecha_vencimiento,
                $fecha_fabricacion,
                $fecha_proxima_llegada,
                $numero_documento_cliente,
                $stock_id,
                $cliente_id
            ]);

            // Mantener vencimiento y fabricación sincronizados en todas las ubicaciones del mismo lote maestro
            if ($lote_id_final) {
                $pdo->prepare("
                    UPDATE stock
                    SET fecha_vencimiento = ?, fecha_fabricacion = ?
                    WHERE lote_id = ? AND id <> ?
                ")->execute([$fecha_vencimiento, $fecha_fabricacion, $lote_id_final, $stock_id]);
            }

            // Sincronizar metadatos del lote en los registros vinculados en movimientos_stock (sin tocar fecha_ingreso)
            $stmtSync = $pdo->prepare("
                UPDATE movimientos_stock
                SET lote = ?,
                    lote_id = ?,
                    producto_id = ?,
                    lugar_id = ?,
                    fecha_vencimiento = ?,
                    fecha_fabricacion = ?,
                    fecha_proxima_llegada = ?,
                    numero_documento_cliente = ?
                WHERE stock_id = ? AND cliente_id = ?
            ");
            $stmtSync->execute([
                $lote,
                $lote_id_final,
                $producto_id,
                $lugar_id,
                $fecha_vencimiento,
                $fecha_fabricacion,
                $fecha_proxima_llegada,
                $numero_documento_cliente,
                $stock_id,
                $cliente_id
            ]);

            if ($lote_id_final) {
                $pdo->prepare("
                    UPDATE movimientos_stock
                    SET fecha_vencimiento = ?, fecha_fabricacion = ?
                    WHERE lote_id = ? AND (stock_id IS NULL OR stock_id <> ?)
                ")->execute([$fecha_vencimiento, $fecha_fabricacion, $lote_id_final, $stock_id]);
            }

            $username = $_SESSION['username'] ?? 'Admin';
            registrar_auditoria(
                $pdo,
                'LOTE_EDITADO',
                "El usuario {$username} editó los metadatos del lote ID: {$stock_id} (Código: '{$lote}') del cliente ID: {$cliente_id}. La cantidad física se mantuvo protegida en {$stockActual['cantidad']}."
            );

            $pdo->commit();
            $_SESSION['flash_success'] = "Lote '{$lote}' actualizado con éxito. (La cantidad física permanece inalterada y protegida).";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['flash_error'] = "Error al actualizar el lote: " . $e->getMessage();
        }

        header("Location: cliente.php?cliente_id=$cliente_id#seccion-lotes");
        exit;
    }

    // 2. CREAR LOTE (Saldo inicial 0)
    if ($accion === 'crear') {
        $lote = lote_normalizar_codigo($_POST['lote'] ?? '');
        $producto_id = intval($_POST['producto_id'] ?? 0);
        $lugar_id = intval($_POST['lugar_id'] ?? 0);
        $fecha_ingreso = !empty($_POST['fecha_ingreso']) ? trim($_POST['fecha_ingreso']) : date('Y-m-d');
        $fecha_vencimiento_raw = $_POST['fecha_vencimiento'] ?? null;
        $fecha_fabricacion_raw = $_POST['fecha_fabricacion'] ?? null;
        $fecha_proxima_llegada = !empty($_POST['fecha_proxima_llegada']) ? trim($_POST['fecha_proxima_llegada']) : null;
        $numero_documento_cliente = !empty($_POST['numero_documento_cliente']) ? trim($_POST['numero_documento_cliente']) : null;

        if ($lote === '' || $producto_id <= 0 || $lugar_id <= 0) {
            $_SESSION['flash_error'] = "Por favor completa el código de lote, producto y ubicación.";
            header("Location: cliente.php?cliente_id=$cliente_id#seccion-lotes");
            exit;
        }

        try {
            [$fecha_vencimiento, $fecha_fabricacion] = lote_validar_fechas($fecha_vencimiento_raw, $fecha_fabricacion_raw);
            lote_validar_consistencia($pdo, $producto_id, $lote, $fecha_vencimiento, $fecha_fabricacion);

            $pdo->beginTransaction();

            $stmtDup = $pdo->prepare("
                SELECT id FROM stock
                WHERE cliente_id = ? AND producto_id = ? AND lugar_id = ? AND lote = ?
                LIMIT 1
            ");
            $stmtDup->execute([$cliente_id, $producto_id, $lugar_id, $lote]);
            if ($stmtDup->fetch()) {
                throw new Exception("Ya existe el lote '{$lote}' para ese producto en la ubicación seleccionada.");
            }

            $lote_maestro = lote_obtener_o_crear($pdo, $producto_id, $cliente_id, $lote, $fecha_vencimiento, $fecha_fabricacion);
            $lote_id_final = $lote_maestro ? (int)$lote_maestro['id'] : null;

            $stmtInsert = $pdo->prepare("
                INSERT INTO stock (cliente_id, producto_id, lugar_id, lote, lote_id, cantidad, fecha_ingreso, fecha_vencimiento, fecha_fabricacion, fecha_proxima_llegada, numero_documento_cliente)
                VALUES (?, ?, ?, ?, ?, 0.000, ?, ?, ?, ?, ?)
            ");
            $stmtInsert->execute([
                $cliente_id,
                $producto_id,
                $lugar_id,
                $lote,
                $lote_id_final,
                $fecha_ingreso,
                $fecha_vencimiento,
                $fecha_fabricacion,
                $fecha_proxima_llegada,
                $numero_documento_cliente
            ]);

            $nuevo_id = $pdo->lastInsertId();
            $username = $_SESSION['username'] ?? 'Admin';
            registrar_auditoria(
                $pdo,
                'LOTE_CREADO',
                "El usuario {$username} creó el lote ID: {$nuevo_id} (Código: '{$lote}') con saldo inicial 0 para el cliente ID: {$cliente_id}."
            );

            $pdo->commit();
            $_SESSION['flash_success'] = "Nuevo lote '{$lote}' registrado con éxito con saldo 0. Puedes recepcionar stock mediante Nueva Entrada.";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['flash_error'] = "Error al crear el lote: " . $e->getMessage();
        }

        header("Location: cliente.php?cliente_id=$cliente_id#seccion-lotes");
        exit;
    }

    // 3. ELIMINAR LOTE (Solo si saldo = 0)
    if ($accion === 'eliminar') {
        $stock_id = intval($_POST['stock_id'] ?? 0);

        $stmtCheck = $pdo->prepare("SELECT * FROM stock WHERE id = ? AND cliente_id = ?");
        $stmtCheck->execute([$stock_id, $cliente_id]);
        $stockActual = $stmtCheck->fetch();

        if (!$stockActual) {
            $_SESSION['flash_error'] = "El lote a eliminar no fue encontrado.";
            header("Location: cliente.php?cliente_id=$cliente_id#seccion-lotes");
            exit;
        }

        // Regla estricta: No se puede eliminar si cantidad > 0
        if (floatval($stockActual['cantidad']) > 0) {
            $_SESSION['flash_error'] = "Acción denegada: No se puede eliminar el lote '{$stockActual['lote']}' porque tiene existencias activas (" . number_format($stockActual['cantidad'], 2) . " unidades). Debe realizar una salida o ajuste de stock para dejarlo en saldo 0.";
            header("Location: cliente.php?cliente_id=$cliente_id#seccion-lotes");
            exit;
        }

        // Verificar si tiene movimientos pendientes
        $stmtPend = $pdo->prepare("SELECT COUNT(*) FROM movimientos_stock WHERE stock_id = ? AND estado = 'pendiente'");
        $stmtPend->execute([$stock_id]);
        if ($stmtPend->fetchColumn() > 0) {
            $_SESSION['flash_error'] = "No se puede eliminar el lote porque posee movimientos pendientes de revisión u operación.";
            header("Location: cliente.php?cliente_id=$cliente_id#seccion-lotes");
            exit;
        }

        try {
            $pdo->beginTransaction();
            // Desvincular de movimientos_stock para preservar historial de auditoría
            $pdo->prepare("UPDATE movimientos_stock SET stock_id = NULL WHERE stock_id = ?")->execute([$stock_id]);
            $pdo->prepare("DELETE FROM stock WHERE id = ? AND cliente_id = ?")->execute([$stock_id, $cliente_id]);

            $username = $_SESSION['username'] ?? 'Admin';
            registrar_auditoria(
                $pdo,
                'LOTE_ELIMINADO',
                "El usuario {$username} eliminó el lote ID: {$stock_id} (Código: '{$stockActual['lote']}') con saldo 0 del cliente ID: {$cliente_id}."
            );

            $pdo->commit();
            $_SESSION['flash_success'] = "Lote '{$stockActual['lote']}' eliminado exitosamente.";
        } catch (Exception $e) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Error al eliminar el lote: " . $e->getMessage();
        }

        header("Location: cliente.php?cliente_id=$cliente_id#seccion-lotes");
        exit;
    }
}

// Traer path foto
$foto = null;
if (!empty($cliente['foto']) && file_exists(__DIR__."/../img/clientes/{$cliente['foto']}")) {
    $foto = "../img/clientes/{$cliente['foto']}";
}

// Rango fechas movimientos para exportar (predeterminado: últimos 30 días)
$desde = $_GET['desde'] ?? date('Y-m-d', strtotime('-30 days'));
$hasta = $_GET['hasta'] ?? date('Y-m-d');

// Traer lotes asociados al cliente
$stmt_lotes = $pdo->prepare("
    SELECT 
        s.id,
        s.lote,
        s.lote_id,
        s.cantidad,
        s.fecha_ingreso,
        s.fecha_vencimiento,
        s.fecha_fabricacion,
        s.fecha_proxima_llegada,
        s.numero_documento_cliente,
        s.created_at,
        p.id AS producto_id,
        p.codigo AS producto_codigo,
        p.descripcion AS producto_descripcion,
        p.unidad AS producto_unidad,
        l.id AS lugar_id,
        l.codigo AS lugar_codigo,
        d.id AS deposito_id,
        d.nombre AS deposito_nombre,
        COALESCE(pend.salidas_pendientes, 0) AS salidas_pendientes,
        (s.cantidad - COALESCE(pend.salidas_pendientes, 0)) AS cantidad_disponible
    FROM stock s
    JOIN productos p ON s.producto_id = p.id
    JOIN lugares l ON s.lugar_id = l.id
    LEFT JOIN depositos d ON l.deposito_id = d.id
    LEFT JOIN (
        SELECT stock_id, SUM(COALESCE(cantidad_revisada, cantidad)) AS salidas_pendientes
        FROM movimientos_stock
        WHERE tipo = 'salida' AND estado = 'pendiente'
        GROUP BY stock_id
    ) pend ON pend.stock_id = s.id
    WHERE s.cliente_id = ?
    ORDER BY s.id DESC
");
$stmt_lotes->execute([$cliente_id]);
$lotes_cliente = $stmt_lotes->fetchAll();

// Traer catálogos para selects de lotes
$productos_todos = $pdo->query("SELECT id, codigo, descripcion, COALESCE(unidad, 'u') AS unidad FROM productos ORDER BY descripcion ASC")->fetchAll();
$lugares_todos = $pdo->query("
    SELECT l.id, l.codigo, d.nombre AS deposito_nombre 
    FROM lugares l 
    LEFT JOIN depositos d ON l.deposito_id = d.id 
    ORDER BY d.nombre ASC, l.codigo ASC
")->fetchAll();

// Mensajes flash
$flash_success = $_SESSION['flash_success'] ?? null;
$flash_error = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// Traer remitos asociados al cliente
$canViewRemitos = can('remitos.ver', $pdo);
$remitos_cliente = [];
if ($canViewRemitos) {
    $stmt_remitos_cliente = $pdo->prepare("
        SELECT r.id,
               r.numero_remito,
               r.grupo_operacion,
               r.fecha_emision,
               r.condiciones_entrega,
               r.estado,
               t.nombre AS tercero_nombre,
               t.apellido AS tercero_apellido,
               m_info.tipo AS tipo_movimiento,
               m_info.total_items,
               m_info.total_unidades,
               m_info.numero_documento_cliente
        FROM remitos r
        LEFT JOIN terceros t ON r.tercero_id = t.id
        LEFT JOIN (
            SELECT grupo_operacion,
                   MAX(cliente_id) AS cliente_id,
                   MAX(tipo) AS tipo,
                   COUNT(*) AS total_items,
                   SUM(COALESCE(cantidad_revisada, cantidad)) AS total_unidades,
                   GROUP_CONCAT(DISTINCT numero_documento_cliente SEPARATOR ', ') AS numero_documento_cliente
            FROM movimientos_stock
            WHERE grupo_operacion IS NOT NULL AND grupo_operacion != ''
            GROUP BY grupo_operacion
        ) m_info ON r.grupo_operacion = m_info.grupo_operacion
        WHERE m_info.cliente_id = ? OR t.cliente_id = ?
        ORDER BY r.fecha_emision DESC, r.id DESC
    ");
    $stmt_remitos_cliente->execute([$cliente_id, $cliente_id]);
    $remitos_cliente = $stmt_remitos_cliente->fetchAll();
}
?>

<!DOCTYPE html>
<html>
<head>
    <title>Panel Cliente: <?php echo htmlspecialchars($cliente['razon_social']); ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <!-- Bootstrap & Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body { 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
        }

        /* Navbar moderna */
        .navbar-modern {
            background: rgba(255, 255, 255, 0.95) !important;
            backdrop-filter: blur(10px);
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
            box-shadow: 0 8px 32px rgba(0, 0, 0, 0.1);
        }

        .navbar-brand {
            color: #667eea !important;
            font-weight: 700;
            font-size: 1.5rem;
        }

        .nav-link {
            color: #4a5568 !important;
            font-weight: 500;
            transition: all 0.3s ease;
            border-radius: 8px;
            margin: 0 4px;
            padding: 8px 16px !important;
        }

        .nav-link:hover, .nav-link.active {
            background: linear-gradient(135deg, #667eea, #764ba2);
            color: white !important;
            transform: translateY(-2px);
        }

        /* Header del cliente */
        .client-header {
            background: white;
            border-radius: 20px;
            padding: 2rem;
            margin-bottom: 2rem;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .cliente-foto {
            width: 120px; 
            height: 120px; 
            border-radius: 50%;
            background: linear-gradient(135deg, #667eea, #764ba2);
            display: flex; 
            align-items: center;
            justify-content: center; 
            margin: 0 auto 16px auto; 
            overflow: hidden; 
            position: relative;
            box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
            border: 4px solid white;
        }

        .cliente-foto img { 
            width: 100%; 
            height: 100%; 
            object-fit: cover; 
        }

        .btn-cambiar-foto {
            position: absolute;
            bottom: -5px;
            left: 50%;
            transform: translateX(-50%);
            background: #667eea;
            color: white;
            border: none;
            border-radius: 20px;
            padding: 4px 12px;
            font-size: 0.8rem;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.4);
        }

        .btn-cambiar-foto:hover {
            background: #5a67d8;
            transform: translateX(-50%) translateY(-2px);
        }

        .cliente-nombre { 
            font-size: 2.5rem; 
            font-weight: 700; 
            margin-bottom: 1rem;
            background: linear-gradient(135deg, #667eea, #764ba2);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            text-align: center;
        }

        .cliente-info { 
            color: #4a5568; 
            margin-bottom: 8px;
            font-size: 1.1rem;
            text-align: center;
        }

        /* Botones de acción modernos y compactos */
        .action-buttons {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(145px, 1fr));
            gap: 0.85rem;
            margin: 1.25rem 0 1.75rem 0;
        }

        .action-btn {
            background: white;
            border: 1px solid rgba(226, 232, 240, 0.9);
            border-radius: 14px;
            padding: 0.85rem 0.65rem;
            text-decoration: none;
            transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 0.45rem;
            color: #334155;
            font-weight: 600;
            font-size: 0.84rem;
            text-align: center;
        }

        .action-btn:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 24px rgba(102, 126, 234, 0.18);
            color: #4f46e5;
            border-color: #cbd5e1;
        }

        .action-btn i {
            font-size: 1.35rem;
            border-radius: 12px;
            width: 44px;
            height: 44px;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 4px 10px rgba(0, 0, 0, 0.08);
            transition: transform 0.25s ease;
        }

        .action-btn:hover i {
            transform: scale(1.08);
        }

        .action-btn.entrada i {
            background: linear-gradient(135deg, #22c55e, #16a34a);
            color: white;
        }

        .action-btn.salida i {
            background: linear-gradient(135deg, #f97316, #ea580c);
            color: white;
        }

        .action-btn.lotes i {
            background: linear-gradient(135deg, #8b5cf6, #6366f1);
            color: white;
        }

        .action-btn.vencimientos i {
            background: linear-gradient(135deg, #6366f1, #4f46e5);
            color: white;
        }

        .action-btn.movimientos i {
            background: linear-gradient(135deg, #ec4899, #d946ef);
            color: white;
        }

        .action-btn.remitos i {
            background: linear-gradient(135deg, #0ea5e9, #2563eb);
            color: white;
        }

        /* Tabla moderna y badges */
        .modern-table {
            border-collapse: separate;
            border-spacing: 0;
            width: 100%;
        }

        .modern-table thead th {
            background: #f8fafc;
            color: #475569;
            font-weight: 700;
            font-size: 0.8rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            padding: 12px 14px;
            border-bottom: 2px solid #e2e8f0;
            white-space: nowrap;
        }

        .modern-table tbody td {
            padding: 11px 14px;
            border-bottom: 1px solid #f1f5f9;
            font-size: 0.88rem;
            vertical-align: middle;
        }

        .modern-table tbody tr:hover td {
            background-color: #f8fafc;
        }

        /* Cards de contenido */
        .content-card {
            background: white;
            border-radius: 20px;
            padding: 2rem;
            margin-bottom: 2rem;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .section-title {
            font-size: 1.5rem;
            font-weight: 700;
            margin-bottom: 1.5rem;
            color: #2d3748;
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .section-title::before {
            content: '';
            width: 4px;
            height: 2rem;
            background: linear-gradient(135deg, #667eea, #764ba2);
            border-radius: 2px;
        }

        /* Formulario de exportación */
        .export-panel {
            background: linear-gradient(135deg, #f7fafc, #edf2f7);
            border-radius: 16px;
            padding: 1.5rem;
            margin-bottom: 1rem;
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .export-form {
            display: flex;
            align-items: center;
            gap: 1rem;
            flex-wrap: wrap;
            justify-content: flex-end;
        }

        .export-form label {
            font-weight: 600;
            color: #4a5568;
            margin: 0;
        }

        .export-form input[type=date] {
            border: 2px solid #e2e8f0;
            border-radius: 10px;
            padding: 8px 12px;
            transition: all 0.3s ease;
            background: white;
        }

        .export-form input[type=date]:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
            outline: none;
        }

        .export-btn {
            background: linear-gradient(135deg, #48bb78, #38a169);
            color: white;
            border: none;
            border-radius: 12px;
            padding: 10px 20px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .export-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(72, 187, 120, 0.4);
        }

        /* Botón cambiar cliente */
        .btn-cambiar-cliente {
            background: linear-gradient(135deg, #667eea, #764ba2);
            border: none;
            border-radius: 12px;
            color: white;
            padding: 12px 24px;
            font-weight: 600;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .btn-cambiar-cliente:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(102, 126, 234, 0.4);
            color: white;
        }

        /* Responsive */
        @media (max-width: 768px) {
            .client-header {
                padding: 1.5rem;
            }
            
            .cliente-nombre {
                font-size: 2rem;
            }
            
            .action-buttons {
                grid-template-columns: 1fr;
            }
            
            .export-form {
                justify-content: center;
                flex-direction: column;
                gap: 1rem;
            }
        }

        /* Animaciones */
        .fade-in {
            animation: fadeIn 0.8s ease-out;
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(30px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .slide-up {
            animation: slideUp 0.6s ease-out;
        }

        @keyframes slideUp {
            from {
                opacity: 0;
                transform: translateY(50px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'maestros'); ?>

<!-- Menú principal superior -->


<div class="container-fluid px-3 px-xl-4 py-2">
    <!-- Header del cliente -->
    <div class="client-header fade-in">
        <div class="row align-items-center">
            <div class="col-md-8">
                <div class="d-flex align-items-center gap-4 flex-wrap justify-content-center justify-content-md-start">
                    <div class="cliente-foto">
                        <?php if ($foto): ?>
                            <img src="<?php echo htmlspecialchars($foto); ?>" alt="Foto cliente">
                        <?php else: ?>
                            <span style="font-size:3.2em;color:white;">👤</span>
                        <?php endif; ?>
                        <form method="post" enctype="multipart/form-data">
                            <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                            <input type="file" name="foto_cliente" accept="image/*" style="display:none;" id="input_foto_cliente" onchange="this.form.submit()">
                            <label for="input_foto_cliente" class="btn-cambiar-foto">Cambiar</label>
                        </form>
                    </div>
                    <div class="flex-grow-1">
                        <div class="cliente-nombre"><?php echo htmlspecialchars($cliente['razon_social']); ?></div>
                        <div class="cliente-info"><i class="bi bi-geo-alt me-2"></i><?php echo htmlspecialchars($cliente['direccion'] ?? 'Sin dirección'); ?></div>
                        <div class="cliente-info">
                            <i class="bi bi-check-circle me-2" style="color: #48bb78;"></i>
                            <span style="color:#48bb78;font-weight:600;"><?php echo htmlspecialchars($cliente['estado'] ?? 'Activo'); ?></span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-4 text-end">
                <a href="/clientes/list.php" class="btn-cambiar-cliente text-decoration-none">
                    <i class="bi bi-arrow-left-circle"></i> Cambiar Cliente
                </a>
            </div>
        </div>
    </div>

    <?php if (!empty($flash_success)): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm rounded-4 mb-4" role="alert">
            <i class="bi bi-check-circle-fill me-2 fs-5 align-middle"></i>
            <?= htmlspecialchars($flash_success) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>
    <?php if (!empty($flash_error)): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm rounded-4 mb-4" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2 fs-5 align-middle"></i>
            <?= htmlspecialchars($flash_error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- Botones de acción compactos -->
    <div class="action-buttons slide-up">
        <a href="/stock/entrada.php?cliente_id=<?php echo $cliente_id; ?>" class="action-btn entrada text-decoration-none">
            <i class="bi bi-plus-circle"></i>
            <span>Nueva Entrada</span>
        </a>
        <a href="/stock/salida.php?cliente_id=<?php echo $cliente_id; ?>" class="action-btn salida text-decoration-none">
            <i class="bi bi-dash-circle"></i>
            <span>Nueva Salida</span>
        </a>
        <a href="#seccion-lotes" class="action-btn lotes text-decoration-none">
            <i class="bi bi-layers"></i>
            <span>Lotes (<?= count($lotes_cliente) ?>)</span>
        </a>
        <?php if ($canViewRemitos): ?>
        <a href="#seccion-remitos" class="action-btn remitos text-decoration-none">
            <i class="bi bi-receipt"></i>
            <span>Remitos (<?= count($remitos_cliente) ?>)</span>
        </a>
        <?php endif; ?>
        <a href="#seccion-stock" class="action-btn stock text-decoration-none">
            <i class="bi bi-boxes" style="background: linear-gradient(135deg, #3b82f6, #1d4ed8); color: white;"></i>
            <span>Stock Actual</span>
        </a>
        <a href="/reportes/reportevencimiento.php?cliente_id=<?php echo $cliente_id; ?>" class="action-btn vencimientos text-decoration-none">
            <i class="bi bi-calendar-event"></i>
            <span>Ver Vencimientos</span>
        </a>
        <a href="/reportes/movimiento.php?cliente_id=<?php echo $cliente_id; ?>" class="action-btn movimientos text-decoration-none">
            <i class="bi bi-arrow-repeat"></i>
            <span>Movimientos Internos</span>
        </a>
    </div>

    <!-- Sección de Lotes del Cliente -->
    <div class="content-card slide-up" id="seccion-lotes">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <div>
                <h2 class="section-title mb-1">
                    <i class="bi bi-layers" style="color: #8b5cf6;"></i>
                    Gestión de Lotes (<?= count($lotes_cliente) ?>)
                </h2>
                <small class="text-muted">Consulta, búsqueda y edición de datos del lote. La cantidad física está protegida para trazabilidad.</small>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <div class="input-group input-group-sm" style="max-width: 280px;">
                    <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                    <input type="text" id="filtroLotesInput" class="form-control border-start-0" placeholder="Buscar lote, producto, doc...">
                </div>
                <?php if ($isAdmin): ?>
                <button type="button" class="btn btn-sm btn-primary rounded-pill px-3 shadow-sm d-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#modalNuevoLote">
                    <i class="bi bi-plus-lg"></i> Nuevo Lote
                </button>
                <?php endif; ?>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table modern-table align-middle" id="tablaLotesCliente">
                <thead>
                    <tr>
                        <th>Código Lote</th>
                        <th>Producto</th>
                        <th>Ubicación / Depósito</th>
                        <th class="text-end">Stock Físico</th>
                        <th class="text-end">Disponible</th>
                        <th>Fecha Ingreso</th>
                        <th>Vencimiento</th>
                        <th>Doc. Cliente / Ref</th>
                        <th class="text-center">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($lotes_cliente)): ?>
                        <tr>
                            <td colspan="9" class="text-center py-4 text-muted">
                                <i class="bi bi-layers fs-2 d-block mb-2 text-secondary"></i>
                                No hay lotes registrados para este cliente aún.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($lotes_cliente as $lote): 
                            $cantFisica = floatval($lote['cantidad']);
                            $cantDisp = floatval($lote['cantidad_disponible']);
                            $unidad = $lote['producto_unidad'] ?: 'u';
                            
                            // Badge de vencimiento
                            $vencTxt = '—';
                            if (!empty($lote['fecha_vencimiento'])) {
                                $diasVenc = (strtotime($lote['fecha_vencimiento']) - strtotime(date('Y-m-d'))) / 86400;
                                $vencFormateada = date('d/m/Y', strtotime($lote['fecha_vencimiento']));
                                if ($diasVenc < 0) {
                                    $vencTxt = "<span class='badge bg-danger'><i class='bi bi-exclamation-triangle me-1'></i>Vencido ($vencFormateada)</span>";
                                } elseif ($diasVenc <= 30) {
                                    $vencTxt = "<span class='badge bg-warning text-dark'><i class='bi bi-clock me-1'></i>$vencFormateada (" . intval($diasVenc) . " d.)</span>";
                                } else {
                                    $vencTxt = "<span class='badge bg-light text-dark border'>$vencFormateada</span>";
                                }
                            }
                            
                            $loteCod = $lote['lote'] ?: '(Sin Lote)';
                            $searchStr = strtolower($loteCod . ' ' . $lote['producto_codigo'] . ' ' . $lote['producto_descripcion'] . ' ' . ($lote['deposito_nombre'] ?? '') . ' ' . ($lote['lugar_codigo'] ?? '') . ' ' . ($lote['numero_documento_cliente'] ?? ''));
                        ?>
                            <tr class="fila-lote" data-texto="<?= htmlspecialchars($searchStr, ENT_QUOTES) ?>">
                                <td>
                                    <span class="badge border fw-bold px-2 py-1 fs-6" style="background:#f3e8ff; color:#6b21a8; border-color:#e9d5ff;">
                                        <i class="bi bi-layers me-1"></i><?= htmlspecialchars($loteCod) ?>
                                    </span>
                                    <small class="text-muted d-block mt-1">ID #<?= $lote['id'] ?></small>
                                </td>
                                <td>
                                    <div class="fw-semibold text-dark"><?= htmlspecialchars($lote['producto_descripcion']) ?></div>
                                    <small class="text-muted"><i class="bi bi-upc me-1"></i><?= htmlspecialchars($lote['producto_codigo']) ?></small>
                                </td>
                                <td>
                                    <span class="badge bg-light text-secondary border">
                                        <i class="bi bi-geo-alt me-1 text-primary"></i><?= htmlspecialchars($lote['deposito_nombre'] ?: 'Depósito') ?> &raquo; <strong><?= htmlspecialchars($lote['lugar_codigo'] ?: '—') ?></strong>
                                    </span>
                                </td>
                                <td class="text-end">
                                    <span class="badge <?= $cantFisica > 0 ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-light text-muted border' ?> fs-6 fw-bold px-2 py-1">
                                        <?= number_format($cantFisica, 2) ?> <small class="fw-normal"><?= htmlspecialchars($unidad) ?></small>
                                    </span>
                                </td>
                                <td class="text-end">
                                    <span class="badge <?= $cantDisp > 0 ? 'bg-primary-subtle text-primary border border-primary-subtle' : 'bg-light text-muted border' ?> fw-bold px-2 py-1">
                                        <?= number_format($cantDisp, 2) ?> <small class="fw-normal"><?= htmlspecialchars($unidad) ?></small>
                                    </span>
                                    <?php if (floatval($lote['salidas_pendientes']) > 0): ?>
                                        <small class="text-danger d-block mt-1" title="Pendiente de salida">
                                            <i class="bi bi-hourglass-split"></i> -<?= number_format($lote['salidas_pendientes'], 2) ?>
                                        </small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <small><?= !empty($lote['fecha_ingreso']) ? date('d/m/Y', strtotime($lote['fecha_ingreso'])) : '—' ?></small>
                                </td>
                                <td>
                                    <?= $vencTxt ?>
                                </td>
                                <td>
                                    <small class="text-dark fw-semibold"><?= htmlspecialchars($lote['numero_documento_cliente'] ?: '—') ?></small>
                                    <?php if (!empty($lote['fecha_proxima_llegada'])): ?>
                                        <small class="text-muted d-block"><i class="bi bi-truck me-1"></i>Llegada: <?= date('d/m/Y', strtotime($lote['fecha_proxima_llegada'])) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <div class="btn-group btn-group-sm">
                                        <?php if ($isAdmin): ?>
                                            <button type="button" 
                                                    class="btn btn-outline-primary btn-editar-lote"
                                                    title="Editar Lote (Metadatos)"
                                                    data-id="<?= $lote['id'] ?>"
                                                    data-lote="<?= htmlspecialchars($lote['lote'] ?? '', ENT_QUOTES) ?>"
                                                    data-producto_id="<?= $lote['producto_id'] ?>"
                                                    data-lugar_id="<?= $lote['lugar_id'] ?>"
                                                    data-fecha_ingreso="<?= $lote['fecha_ingreso'] ?? '' ?>"
                                                    data-fecha_vencimiento="<?= $lote['fecha_vencimiento'] ?? '' ?>"
                                                    data-fecha_fabricacion="<?= $lote['fecha_fabricacion'] ?? '' ?>"
                                                    data-fecha_proxima_llegada="<?= $lote['fecha_proxima_llegada'] ?? '' ?>"
                                                    data-doc_cliente="<?= htmlspecialchars($lote['numero_documento_cliente'] ?? '', ENT_QUOTES) ?>"
                                                    data-cantidad="<?= number_format($cantFisica, 2) ?>"
                                                    data-unidad="<?= htmlspecialchars($unidad, ENT_QUOTES) ?>">
                                                <i class="bi bi-pencil-square"></i>
                                            </button>
                                            <?php if ($cantFisica == 0): ?>
                                                <button type="button" 
                                                        class="btn btn-outline-danger btn-eliminar-lote"
                                                        title="Eliminar Lote (Saldo 0)"
                                                        data-id="<?= $lote['id'] ?>"
                                                        data-lote="<?= htmlspecialchars($lote['lote'] ?? '', ENT_QUOTES) ?>">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            <?php else: ?>
                                                <button type="button" 
                                                        class="btn btn-outline-secondary opacity-50"
                                                        disabled
                                                        title="No se puede eliminar: contiene stock físico (<?= number_format($cantFisica, 2) ?> <?= htmlspecialchars($unidad) ?>). Debe estar en 0.">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge bg-light text-muted border"><i class="bi bi-lock"></i> Lectura</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($canViewRemitos): ?>
    <!-- Remitos del cliente -->
    <div class="content-card slide-up" id="seccion-remitos">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <h2 class="section-title mb-0">
                <i class="bi bi-receipt" style="color: #667eea;"></i>
                Remitos del Cliente (<?= count($remitos_cliente) ?>)
            </h2>
            <a href="/remitos/list.php?cliente_id=<?= $cliente_id ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                <i class="bi bi-box-arrow-up-right me-1"></i> Ver en Gestión de Remitos
            </a>
        </div>
        
        <div class="table-responsive">
            <table class="table modern-table align-middle">
                <thead>
                    <tr>
                        <th>N° Remito</th>
                        <th>Fecha Emisión</th>
                        <th>Tipo</th>
                        <th>Transporte / Tercero</th>
                        <th>Doc. Cliente</th>
                        <th>Items / Cantidad</th>
                        <th>Estado</th>
                        <th class="text-center">Imprimir / Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($remitos_cliente)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-4 text-muted">
                                <i class="bi bi-receipt fs-2 d-block mb-2 text-secondary"></i>
                                No hay remitos registrados para este cliente aún.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($remitos_cliente as $rc): 
                            $badge_color = 'bg-secondary';
                            if ($rc['estado'] === 'emitido') $badge_color = 'bg-success';
                            elseif ($rc['estado'] === 'entregado') $badge_color = 'bg-info text-dark';
                            elseif ($rc['estado'] === 'borrador') $badge_color = 'bg-warning text-dark';
                            elseif ($rc['estado'] === 'anulado') $badge_color = 'bg-danger';
                            
                            $tercero_txt = trim(($rc['tercero_nombre'] ?? '') . ' ' . ($rc['tercero_apellido'] ?? ''));
                            if (empty($tercero_txt)) $tercero_txt = '—';
                            $grupo_rc = $rc['grupo_operacion'] ?? '';
                        ?>
                            <tr>
                                <td>
                                    <span class="badge bg-light text-dark border fw-bold px-2 py-1">
                                        <?= htmlspecialchars($rc['numero_remito'] ?: ('#' . $rc['id'])) ?>
                                    </span>
                                </td>
                                <td>
                                    <strong><?= date('d/m/Y', strtotime($rc['fecha_emision'])) ?></strong>
                                    <small class="text-muted d-block"><?= date('H:i', strtotime($rc['fecha_emision'])) ?></small>
                                </td>
                                <td>
                                    <span class="badge <?= ($rc['tipo_movimiento'] ?? '') === 'entrada' ? 'bg-success' : 'bg-warning text-dark' ?>">
                                        <i class="bi bi-<?= ($rc['tipo_movimiento'] ?? '') === 'entrada' ? 'plus' : 'dash' ?>-circle me-1"></i>
                                        <?= ucfirst($rc['tipo_movimiento'] ?? 'Movimiento') ?>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars($tercero_txt) ?></td>
                                <td><?= htmlspecialchars($rc['numero_documento_cliente'] ?: '—') ?></td>
                                <td>
                                    <strong><?= number_format($rc['total_items'] ?? 0, 0) ?></strong> ítems
                                    <small class="text-muted">(<?= number_format($rc['total_unidades'] ?? 0, 0) ?> u.)</small>
                                </td>
                                <td>
                                    <span class="badge <?= $badge_color ?> rounded-pill px-3 py-2">
                                        <?= ucfirst($rc['estado']) ?>
                                    </span>
                                </td>
                                <td class="text-center">
                                    <?php if (!empty($grupo_rc)): ?>
                                        <a href="/remitos/genera_remito.php?grupo_operacion=<?= urlencode($grupo_rc) ?>" 
                                           target="_blank" 
                                           class="btn btn-sm btn-primary rounded-pill px-3 shadow-sm"
                                           title="Imprimir Remito PDF">
                                            <i class="bi bi-printer me-1"></i> Imprimir PDF
                                        </a>
                                    <?php else: ?>
                                        <a href="/remitos/genera_remito.php?id=<?= $rc['id'] ?>" 
                                           target="_blank" 
                                           class="btn btn-sm btn-outline-primary rounded-pill px-3"
                                           title="Imprimir Remito PDF">
                                            <i class="bi bi-printer me-1"></i> Imprimir PDF
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- Stock actual -->
    <div class="content-card slide-up" id="seccion-stock">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <h2 class="section-title mb-0">
                <i class="bi bi-boxes" style="color: #667eea;"></i>
                Stock Actual
            </h2>
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="btn btn-outline-dark btn-sm rounded-pill px-3 shadow-sm" onclick="toggleStockFullscreen()" id="btnStockFullscreen" title="Alternar visualización en pantalla completa">
                    <i class="bi bi-arrows-fullscreen me-1"></i> <span id="btnStockFullscreenText">Pantalla Completa</span>
                </button>
            </div>
        </div>
        
        <?php
        $fecha_stock_consultada = $_GET['fecha'] ?? $_GET['fecha_corte'] ?? date('Y-m-d');
        ?>
        <div class="export-panel">
            <form class="export-form" method="get" action="cliente.php" id="formStockCliente">
                <input type="hidden" name="cliente_id" value="<?php echo $cliente_id; ?>">
                
                <div class="d-flex align-items-center gap-2 flex-wrap w-100 justify-content-between">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <label class="fw-semibold text-secondary mb-0">
                            <i class="bi bi-calendar3 me-1"></i> Stock a la fecha:
                        </label>
                        <input type="date" name="fecha" id="inputFechaStock" class="form-control" style="width: auto; display: inline-block; border-radius: 10px;" value="<?php echo htmlspecialchars($fecha_stock_consultada); ?>">
                        
                        <!-- Botón por defecto al presionar ENTER: actualiza la tabla en pantalla sin descargar -->
                        <button class="btn btn-primary shadow-sm d-flex align-items-center gap-1" type="submit" style="border-radius: 12px; padding: 8px 18px; font-weight: 600;" title="Consultar stock en pantalla a la fecha seleccionada (o presione ENTER)">
                            <i class="bi bi-search"></i> 
                            <span>Consultar Stock</span>
                        </button>

                        <?php if ($fecha_stock_consultada !== date('Y-m-d')): ?>
                            <a href="cliente.php?cliente_id=<?= $cliente_id ?>#seccion-stock" class="btn btn-outline-secondary d-flex align-items-center gap-1" style="border-radius: 12px; padding: 8px 14px; font-weight: 500;" title="Restablecer a la fecha de hoy">
                                <i class="bi bi-arrow-counterclockwise"></i> Hoy
                            </a>
                        <?php endif; ?>
                    </div>

                    <div>
                        <!-- Botón para descargar archivo Excel a la fecha seleccionada con RUT y SALDO -->
                        <button class="export-btn shadow-sm" type="submit" formaction="/reportes/exportar_stock.php" formtarget="_blank" title="Descargar reporte de stock a esta fecha en Excel">
                            <i class="bi bi-file-earmark-excel"></i> 
                            <span>Descargar Excel</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
        
        <div class="table-responsive" id="contenedorTablaStock">
            <?php
            $_GET['cliente_id'] = $cliente_id;
            $_GET['fecha_corte'] = $fecha_stock_consultada;
            $_GET['fecha'] = $fecha_stock_consultada;
            include __DIR__.'/../reportes/reportestock.php';
            ?>
        </div>
    </div>

    <!-- Movimientos recientes -->
    <div class="content-card slide-up">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="section-title mb-0">
                <i class="bi bi-arrow-left-right" style="color: #667eea;"></i>
                Movimientos Recientes
            </h2>
        </div>
        
        <div class="export-panel">
            <form class="export-form" method="get" action="/reportes/exportar_movimientos.php" target="_blank">
                <input type="hidden" name="cliente_id" value="<?php echo $cliente_id; ?>">
                <label>Desde:</label>
                <input type="date" name="desde" value="<?php echo $desde; ?>">
                <label>Hasta:</label>
                <input type="date" name="hasta" value="<?php echo $hasta; ?>">
                <button class="export-btn" type="submit">
                    <i class="bi bi-file-earmark-excel"></i> 
                    Descargar Movimientos
                </button>
            </form>
        </div>
        
        <div class="table-responsive">
            <?php
            $_GET['cliente_id'] = $cliente_id;
            include __DIR__.'/../reportes/reportemov.php';
            ?>
        </div>
    </div>
</div>

<?php if ($isAdmin): ?>
<!-- Modal Editar Lote -->
<div class="modal fade" id="modalEditarLote" tabindex="-1" aria-labelledby="modalEditarLoteLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content shadow-lg border-0 rounded-4">
            <div class="modal-header bg-light border-bottom">
                <h5 class="modal-title fw-bold text-dark d-flex align-items-center gap-2" id="modalEditarLoteLabel">
                    <i class="bi bi-pencil-square text-primary"></i>
                    Editar Información de Lote
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="post" action="cliente.php?cliente_id=<?= $cliente_id ?>">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                <input type="hidden" name="accion_lote" value="editar">
                <input type="hidden" name="stock_id" id="edit_stock_id">
                <div class="modal-body p-4">
                    <div class="alert alert-info d-flex align-items-center gap-2 py-2 mb-3">
                        <i class="bi bi-info-circle-fill fs-5 text-primary"></i>
                        <small>Como Administrador puedes editar los metadatos de este lote. Por seguridad operativa y auditoría de inventario, <strong>la cantidad física permanece bloqueada</strong> y solo se modifica mediante entradas, salidas o ajustes oficiales.</small>
                    </div>

                    <div class="row g-3">
                        <!-- Código de Lote -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold text-dark">Código de Lote <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="lote" id="edit_lote" required>
                        </div>

                        <!-- Cantidad Física (BLOQUEADA / READONLY) -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold text-muted d-flex align-items-center gap-1">
                                <i class="bi bi-shield-lock-fill text-warning"></i> Cantidad Física (Bloqueada)
                            </label>
                            <div class="input-group">
                                <input type="text" class="form-control bg-light text-muted fw-bold" id="edit_cantidad" readonly disabled>
                                <span class="input-group-text bg-light text-muted" id="edit_unidad">u</span>
                                <span class="input-group-text bg-light text-muted"><i class="bi bi-lock-fill text-secondary"></i></span>
                            </div>
                            <small class="text-muted" style="font-size: 0.78rem;">Inalterable directamente. Requiere remito/movimiento.</small>
                        </div>

                        <!-- Producto -->
                        <div class="col-md-7">
                            <label class="form-label fw-semibold text-dark">Producto <span class="text-danger">*</span></label>
                            <select class="form-select" name="producto_id" id="edit_producto_id" required>
                                <option value="">Seleccione un producto...</option>
                                <?php foreach ($productos_todos as $p): ?>
                                    <option value="<?= $p['id'] ?>">
                                        <?= htmlspecialchars($p['codigo']) ?> - <?= htmlspecialchars($p['descripcion']) ?> (<?= htmlspecialchars($p['unidad']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Ubicación / Depósito -->
                        <div class="col-md-5">
                            <label class="form-label fw-semibold text-dark">Ubicación / Depósito <span class="text-danger">*</span></label>
                            <select class="form-select" name="lugar_id" id="edit_lugar_id" required>
                                <option value="">Seleccione ubicación...</option>
                                <?php foreach ($lugares_todos as $l): ?>
                                    <option value="<?= $l['id'] ?>">
                                        <?= htmlspecialchars($l['deposito_nombre'] ?: 'Depósito') ?> &raquo; <?= htmlspecialchars($l['codigo']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Fecha de Ingreso -->
                        <div class="col-md-3">
                            <label class="form-label fw-semibold text-dark">Fecha de Ingreso <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="fecha_ingreso" id="edit_fecha_ingreso" required>
                        </div>

                        <!-- Fecha de Vencimiento -->
                        <div class="col-md-3">
                            <label class="form-label fw-semibold text-dark">Fecha Vencimiento</label>
                            <input type="date" class="form-control" name="fecha_vencimiento" id="edit_fecha_vencimiento">
                        </div>

                        <!-- Fecha de Fabricación -->
                        <div class="col-md-3">
                            <label class="form-label fw-semibold text-dark">Fecha Fabricación</label>
                            <input type="date" class="form-control" name="fecha_fabricacion" id="edit_fecha_fabricacion">
                        </div>

                        <!-- Próxima Llegada -->
                        <div class="col-md-3">
                            <label class="form-label fw-semibold text-dark">Próxima Llegada</label>
                            <input type="date" class="form-control" name="fecha_proxima_llegada" id="edit_fecha_proxima_llegada">
                        </div>

                        <!-- N° Documento Cliente / Referencia -->
                        <div class="col-md-12">
                            <label class="form-label fw-semibold text-dark">N° Documento Cliente / Remito Referencia</label>
                            <input type="text" class="form-control" name="numero_documento_cliente" id="edit_doc_cliente" placeholder="Ej: REM-12345 o Factura A-001">
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light border-top">
                    <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary rounded-pill px-4 shadow-sm">
                        <i class="bi bi-check-circle me-1"></i> Guardar Cambios
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Nuevo Lote -->
<div class="modal fade" id="modalNuevoLote" tabindex="-1" aria-labelledby="modalNuevoLoteLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content shadow-lg border-0 rounded-4">
            <div class="modal-header bg-light border-bottom">
                <h5 class="modal-title fw-bold text-dark d-flex align-items-center gap-2" id="modalNuevoLoteLabel">
                    <i class="bi bi-plus-circle text-primary"></i>
                    Registrar Nuevo Lote (Cliente: <?= htmlspecialchars($cliente['razon_social']) ?>)
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="post" action="cliente.php?cliente_id=<?= $cliente_id ?>">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                <input type="hidden" name="accion_lote" value="crear">
                <div class="modal-body p-4">
                    <div class="alert alert-secondary d-flex align-items-center gap-2 py-2 mb-3">
                        <i class="bi bi-info-circle text-primary fs-5"></i>
                        <small>El nuevo lote se registrará con <strong>saldo inicial 0</strong>. Posteriormente podrá ingresar existencias físicas mediante el botón <strong>Nueva Entrada</strong>.</small>
                    </div>

                    <div class="row g-3">
                        <!-- Código de Lote -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold text-dark">Código de Lote <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="lote" placeholder="Ej: LOT-2026-001" required>
                        </div>

                        <!-- Stock Inicial -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold text-muted">Stock Inicial</label>
                            <input type="text" class="form-control bg-light" value="0.00 (Se carga por Entrada)" readonly disabled>
                        </div>

                        <!-- Producto -->
                        <div class="col-md-7">
                            <label class="form-label fw-semibold text-dark">Producto <span class="text-danger">*</span></label>
                            <select class="form-select" name="producto_id" required>
                                <option value="">Seleccione un producto...</option>
                                <?php foreach ($productos_todos as $p): ?>
                                    <option value="<?= $p['id'] ?>">
                                        <?= htmlspecialchars($p['codigo']) ?> - <?= htmlspecialchars($p['descripcion']) ?> (<?= htmlspecialchars($p['unidad']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Ubicación / Depósito -->
                        <div class="col-md-5">
                            <label class="form-label fw-semibold text-dark">Ubicación / Depósito <span class="text-danger">*</span></label>
                            <select class="form-select" name="lugar_id" required>
                                <option value="">Seleccione ubicación...</option>
                                <?php foreach ($lugares_todos as $l): ?>
                                    <option value="<?= $l['id'] ?>">
                                        <?= htmlspecialchars($l['deposito_nombre'] ?: 'Depósito') ?> &raquo; <?= htmlspecialchars($l['codigo']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Fecha de Ingreso -->
                        <div class="col-md-3">
                            <label class="form-label fw-semibold text-dark">Fecha de Ingreso <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="fecha_ingreso" value="<?= date('Y-m-d') ?>" required>
                        </div>

                        <!-- Fecha de Vencimiento -->
                        <div class="col-md-3">
                            <label class="form-label fw-semibold text-dark">Fecha Vencimiento</label>
                            <input type="date" class="form-control" name="fecha_vencimiento">
                        </div>

                        <!-- Fecha de Fabricación -->
                        <div class="col-md-3">
                            <label class="form-label fw-semibold text-dark">Fecha Fabricación</label>
                            <input type="date" class="form-control" name="fecha_fabricacion">
                        </div>

                        <!-- Próxima Llegada -->
                        <div class="col-md-3">
                            <label class="form-label fw-semibold text-dark">Próxima Llegada</label>
                            <input type="date" class="form-control" name="fecha_proxima_llegada">
                        </div>

                        <!-- N° Documento Cliente / Referencia -->
                        <div class="col-md-12">
                            <label class="form-label fw-semibold text-dark">N° Documento Cliente / Remito Referencia</label>
                            <input type="text" class="form-control" name="numero_documento_cliente" placeholder="Ej: REM-12345 o Factura A-001">
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light border-top">
                    <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-success rounded-pill px-4 shadow-sm">
                        <i class="bi bi-plus-circle me-1"></i> Crear Lote
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Eliminar Lote -->
<div class="modal fade" id="modalEliminarLote" tabindex="-1" aria-labelledby="modalEliminarLoteLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow-lg border-0 rounded-4">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title fw-bold d-flex align-items-center gap-2" id="modalEliminarLoteLabel">
                    <i class="bi bi-exclamation-triangle-fill"></i> Confirmar Eliminación de Lote
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="post" action="cliente.php?cliente_id=<?= $cliente_id ?>">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                <input type="hidden" name="accion_lote" value="eliminar">
                <input type="hidden" name="stock_id" id="delete_stock_id">
                <div class="modal-body p-4">
                    <p class="mb-2">¿Estás seguro de que deseas eliminar permanentemente el lote <strong id="delete_lote_nombre" class="text-danger"></strong>?</p>
                    <div class="alert alert-warning py-2 mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-info-circle-fill fs-5 text-warning"></i>
                        <small>Esta acción solo es válida porque el lote se encuentra con <strong>saldo 0</strong>. La operación quedará registrada en auditoría.</small>
                    </div>
                </div>
                <div class="modal-footer bg-light border-top">
                    <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-danger rounded-pill px-4 shadow-sm">
                        <i class="bi bi-trash me-1"></i> Sí, Eliminar Lote
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // Efecto de aparición progresiva para los elementos
    const elements = document.querySelectorAll('.slide-up');
    elements.forEach((el, index) => {
        el.style.animationDelay = `${index * 0.08}s`;
    });
    
    // Hover suave en botones de acción
    const actionBtns = document.querySelectorAll('.action-btn');
    actionBtns.forEach(btn => {
        btn.addEventListener('mouseenter', function() {
            this.style.transform = 'translateY(-4px)';
        });
        btn.addEventListener('mouseleave', function() {
            this.style.transform = 'translateY(0)';
        });
    });

    // Filtro en vivo para la tabla de Lotes
    const filtroInput = document.getElementById('filtroLotesInput');
    if (filtroInput) {
        filtroInput.addEventListener('input', function() {
            const term = this.value.toLowerCase().trim();
            const filas = document.querySelectorAll('#tablaLotesCliente tbody tr.fila-lote');
            filas.forEach(fila => {
                const texto = (fila.getAttribute('data-texto') || '').toLowerCase();
                if (!term || texto.includes(term)) {
                    fila.style.display = '';
                } else {
                    fila.style.display = 'none';
                }
            });
        });
    }

    // Modal Editar Lote: Cargar datos al hacer clic en Editar
    document.querySelectorAll('.btn-editar-lote').forEach(btn => {
        btn.addEventListener('click', function() {
            document.getElementById('edit_stock_id').value = this.dataset.id || '';
            document.getElementById('edit_lote').value = this.dataset.lote || '';
            document.getElementById('edit_producto_id').value = this.dataset.producto_id || '';
            document.getElementById('edit_lugar_id').value = this.dataset.lugar_id || '';
            document.getElementById('edit_fecha_ingreso').value = this.dataset.fecha_ingreso || '';
            document.getElementById('edit_fecha_vencimiento').value = this.dataset.fecha_vencimiento || '';
            document.getElementById('edit_fecha_fabricacion').value = this.dataset.fecha_fabricacion || '';
            document.getElementById('edit_fecha_proxima_llegada').value = this.dataset.fecha_proxima_llegada || '';
            document.getElementById('edit_doc_cliente').value = this.dataset.doc_cliente || '';
            document.getElementById('edit_cantidad').value = this.dataset.cantidad || '0.00';
            document.getElementById('edit_unidad').textContent = this.dataset.unidad || 'u';

            const modal = new bootstrap.Modal(document.getElementById('modalEditarLote'));
            modal.show();
        });
    });

    // Modal Eliminar Lote: Cargar ID y nombre al confirmar
    document.querySelectorAll('.btn-eliminar-lote').forEach(btn => {
        btn.addEventListener('click', function() {
            document.getElementById('delete_stock_id').value = this.dataset.id || '';
            document.getElementById('delete_lote_nombre').textContent = '"' + (this.dataset.lote || 'Sin Lote') + '"';

            const modal = new bootstrap.Modal(document.getElementById('modalEliminarLote'));
            modal.show();
        });
        });
    // Pantalla completa para la sección de stock
    window.toggleStockFullscreen = function() {
        const card = document.getElementById('seccion-stock');
        const btnText = document.getElementById('btnStockFullscreenText');
        if (!document.fullscreenElement && !document.webkitFullscreenElement) {
            if (card.requestFullscreen) {
                card.requestFullscreen();
            } else if (card.webkitRequestFullscreen) {
                card.webkitRequestFullscreen();
            }
            card.classList.add('p-4', 'bg-white', 'overflow-auto');
            if (btnText) btnText.textContent = 'Salir Pantalla Completa';
        } else {
            if (document.exitFullscreen) {
                document.exitFullscreen();
            } else if (document.webkitExitFullscreen) {
                document.webkitExitFullscreen();
            }
            if (btnText) btnText.textContent = 'Pantalla Completa';
        }
    };

    document.addEventListener('fullscreenchange', function() {
        const btnText = document.getElementById('btnStockFullscreenText');
        if (!document.fullscreenElement) {
            if (btnText) btnText.textContent = 'Pantalla Completa';
        }
    });
});
</script>
</body>
</html>
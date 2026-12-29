<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_permission('stock.backorders.ver', $pdo);

$error = "";
$success = "";

// Procesar asignación de stock
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['asignar_stock'])) {
    $producto_id = intval($_POST['producto_id']);
    $cliente_id = intval($_POST['cliente_id']);
    $csrf_token = $_POST['csrf_token'] ?? '';
    $cantidad_a_asignar = floatval($_POST['cantidad_a_asignar']);
    $usuario_id = $_SESSION['user_id'];

    if ($producto_id <= 0 || $cliente_id <= 0 || $cantidad_a_asignar <= 0) {
        $error = "Datos inválidos para la asignación.";
    } else {
        $pdo->beginTransaction();
        try {
            if (!validate_csrf_token($csrf_token)) {
                throw new Exception("Error de validación CSRF.");
            }
            // Regenerar token para el siguiente request
            generate_csrf_token();

            // 1. Obtener los backorders más antiguos para este producto/cliente
            $stmt_backorders = $pdo->prepare("
                SELECT * FROM movimientos_stock
                WHERE producto_id = ? AND cliente_id = ? AND estado = 'backorder'
                ORDER BY fecha_creacion ASC
            ");
            $stmt_backorders->execute([$producto_id, $cliente_id]);
            $backorders = $stmt_backorders->fetchAll(PDO::FETCH_ASSOC);

            if (empty($backorders)) {
                throw new Exception("No hay backorders activos para este producto/cliente.");
            }

            // 2. Stock disponible (físico - reservas con signo real), SOLO en los lugares
            //    de los backorders, ordenado FEFO y con lock pesimista para evitar
            //    asignaciones concurrentes sobre el mismo lote.
            $signo_rsv_bo = movimientos_signo_sql('m');
            $stmt_stock = $pdo->prepare("
                SELECT s.id, s.lote, s.lugar_id, s.fecha_ingreso,
                       s.cantidad - COALESCE((
                           SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
                           FROM movimientos_stock m
                           WHERE m.stock_id = s.id AND m.estado IN ('pendiente', 'revisado_operario')
                             AND {$signo_rsv_bo} = -1
                       ), 0) AS cantidad_disponible
                FROM stock s
                WHERE s.producto_id = ? AND s.cliente_id = ?
                  AND s.lugar_id IN (SELECT DISTINCT lugar_id FROM movimientos_stock
                                     WHERE producto_id = ? AND cliente_id = ? AND estado = 'backorder'
                                       AND lugar_id IS NOT NULL)
                  AND s.cantidad > 0
                HAVING cantidad_disponible > 0
                ORDER BY CASE WHEN s.fecha_vencimiento IS NULL THEN 1 ELSE 0 END, s.fecha_vencimiento ASC, s.fecha_ingreso ASC
                FOR UPDATE
            ");
            $stmt_stock->execute([$producto_id, $cliente_id, $producto_id, $cliente_id]);
            $lotes_disponibles = $stmt_stock->fetchAll(PDO::FETCH_ASSOC);

            // Entregas parciales por stock_id y fecha para respetar la disponibilidad cronológica
            $entradas_bo_por_stock = [];
            $sids_bo = array_values(array_unique(array_map('intval', array_column($lotes_disponibles, 'id'))));
            if ($sids_bo) {
                $marks_bo = implode(',', array_fill(0, count($sids_bo), '?'));
                $stmt_ent_bo = $pdo->prepare("
                    SELECT stock_id,
                           COALESCE(fecha_ingreso, DATE(fecha)) AS f_ing,
                           SUM(COALESCE(cantidad_revisada, cantidad)) AS cant
                    FROM movimientos_stock
                    WHERE stock_id IN ({$marks_bo})
                      AND estado = 'aprobado'
                      AND tipo = 'entrada'
                    GROUP BY stock_id, f_ing
                ");
                $stmt_ent_bo->execute($sids_bo);
                foreach ($stmt_ent_bo->fetchAll(PDO::FETCH_ASSOC) as $er) {
                    $entradas_bo_por_stock[(int) $er['stock_id']][] = [
                        'f_ing' => (string) $er['f_ing'],
                        'cant'  => (float) $er['cant'],
                    ];
                }
            }

            $stock_total_disponible = array_sum(array_column($lotes_disponibles, 'cantidad_disponible'));

            if ($cantidad_a_asignar > $stock_total_disponible) {
                throw new Exception("La cantidad a asignar ({$cantidad_a_asignar}) excede el stock disponible ({$stock_total_disponible}).");
            }

            $cantidad_procesada = 0;

            foreach ($backorders as $bo) {
                if ($cantidad_procesada >= $cantidad_a_asignar) break;

                $cantidad_necesaria_bo = floatval($bo['cantidad']);
                $cantidad_a_procesar_bo = min($cantidad_necesaria_bo, $cantidad_a_asignar - $cantidad_procesada);
                $cantidad_restante_para_bo = $cantidad_a_procesar_bo;

                // Fecha original del backorder: la salida no puede ser anterior al ingreso del lote
                $fecha_bo = !empty($bo['fecha']) ? date('Y-m-d', strtotime($bo['fecha'])) : date('Y-m-d');
                $fecha_mov_bo = fecha_movimiento_sql($fecha_bo);

                // Lotes del MISMO lugar que el backorder (picking físicamente posible)
                // e ingresados hasta la fecha del backorder.
                $lotes_del_lugar = array_values(array_filter($lotes_disponibles, function ($l) use ($bo, $fecha_bo) {
                    return $l['lugar_id'] == $bo['lugar_id']
                        && floatval($l['cantidad_disponible']) > 0
                        && !empty($l['fecha_ingreso'])
                        && $l['fecha_ingreso'] <= $fecha_bo;
                }));

                foreach ($lotes_del_lugar as $lote_actual) {
                    if ($cantidad_restante_para_bo <= 0) break;

                    $disp_lote_bo = floatval($lote_actual['cantidad_disponible']);
                    if (!empty($entradas_bo_por_stock[(int) $lote_actual['id']])) {
                        $post_bo = 0.0;
                        foreach ($entradas_bo_por_stock[(int) $lote_actual['id']] as $ent_item) {
                            if ($ent_item['f_ing'] > $fecha_bo) {
                                $post_bo += $ent_item['cant'];
                            }
                        }
                        $disp_lote_bo = max(0.0, $disp_lote_bo - $post_bo);
                    }
                    $cantidad_tomada_de_lote = min($cantidad_restante_para_bo, $disp_lote_bo);
                    if ($cantidad_tomada_de_lote <= 0) continue;

                    // Crear nuevo movimiento de salida 'pendiente'
                    $stmt_nuevo_mov = $pdo->prepare("
                        INSERT INTO movimientos_stock
                        (producto_id, cliente_id, lugar_id, stock_id, tipo, cantidad, usuario_id, tercero_id, observaciones, estado, fecha, fecha_creacion, grupo_operacion)
                        VALUES (?, ?, ?, ?, 'salida', ?, ?, ?, ?, 'pendiente', ?, NOW(), ?)
                    ");
                    $stmt_nuevo_mov->execute([
                        $bo['producto_id'], $bo['cliente_id'], $bo['lugar_id'], $lote_actual['id'],
                        $cantidad_tomada_de_lote, $usuario_id, $bo['tercero_id'],
                        "Asignado desde Backorder ID: {$bo['id']}. " . $bo['observaciones'],
                        $fecha_mov_bo, $bo['grupo_operacion']
                    ]);

                    // Descontar del pool local
                    foreach ($lotes_disponibles as &$ld) {
                        if ($ld['id'] == $lote_actual['id']) { $ld['cantidad_disponible'] -= $cantidad_tomada_de_lote; break; }
                    }
                    unset($ld);

                    $cantidad_restante_para_bo -= $cantidad_tomada_de_lote;
                }

                if ($cantidad_restante_para_bo > 0) {
                    throw new Exception("No hay stock suficiente en el lugar del Backorder ID {$bo['id']} para cubrir la asignación.");
                }

                // Actualizar el backorder original (NUNCA se elimina: trazabilidad)
                if ($cantidad_a_procesar_bo >= $cantidad_necesaria_bo) {
                    // Cumplido por completo -> anulado (queda registro, no afecta cálculos)
                    $stmt_upd_bo = $pdo->prepare("
                        UPDATE movimientos_stock
                        SET estado = 'anulado',
                            observaciones = CONCAT(observaciones, ' | Cumplido por asignación de stock el " . date('Y-m-d H:i') . "'),
                            comentario_supervisor = COALESCE(comentario_supervisor, '')
                        WHERE id = ?
                    ");
                    $stmt_upd_bo->execute([$bo['id']]);
                } else {
                    // Cumplido parcialmente, se actualiza la cantidad restante
                    $stmt_upd_bo = $pdo->prepare("UPDATE movimientos_stock SET cantidad = cantidad - ? WHERE id = ?");
                    $stmt_upd_bo->execute([$cantidad_a_procesar_bo, $bo['id']]);
                }

                $cantidad_procesada += $cantidad_a_procesar_bo;
            }

            $pdo->commit();
            $success = "Se asignaron {$cantidad_procesada} unidades. Los nuevos movimientos están pendientes de revisión.";

        } catch (Exception $e) {
            $pdo->rollBack();
            $error = "Error al asignar stock: " . $e->getMessage();
        }
    }
}

// Obtener resumen de backorders agrupados por producto y cliente
$signo_rsv_resumen = movimientos_signo_sql('ms');
$stmt = $pdo->query("
    SELECT
        m.producto_id,
        m.cliente_id,
        p.descripcion AS producto_descripcion,
        c.razon_social AS cliente_razon_social,
        SUM(m.cantidad) AS total_backorder,
        COUNT(m.id) AS num_pedidos,
        (
            SELECT COALESCE(SUM(GREATEST(0, s.cantidad - COALESCE((
                SELECT SUM(COALESCE(ms.cantidad_revisada, ms.cantidad))
                FROM movimientos_stock ms
                WHERE ms.stock_id = s.id AND ms.estado IN ('pendiente', 'revisado_operario')
                  AND {$signo_rsv_resumen} = -1
            ), 0))), 0)
            FROM stock s
            WHERE s.producto_id = m.producto_id AND s.cliente_id = m.cliente_id AND s.cantidad > 0
        ) AS stock_disponible
    FROM movimientos_stock m
    JOIN productos p ON m.producto_id = p.id
    JOIN clientes c ON m.cliente_id = c.id
    WHERE m.estado = 'backorder'
    GROUP BY m.producto_id, m.cliente_id, p.descripcion, c.razon_social
    ORDER BY p.descripcion, c.razon_social
");
$backorders_agrupados = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Backorders</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'operaciones'); ?>

    <div class="container">
        <div class="main-card">
            <div class="header-section">
                <h1 class="header-title"><i class="bi bi-hourglass-bottom me-3"></i>Gestión de Backorders</h1>
                <p class="header-subtitle">Asigna stock disponible a los pedidos pendientes.</p>
            </div>

            <div class="content-section">
                <?php if($error): ?>
                    <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>
                <?php if($success): ?>
                    <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
                <?php endif; ?>

                <?php if (empty($backorders_agrupados)): ?>
                    <div class="alert alert-info text-center">
                        <i class="bi bi-check-circle-fill fs-3 d-block mb-2"></i>
                        ¡Excelente! No hay backorders pendientes.
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead>
                                <tr>
                                    <th>Producto</th>
                                    <th>Cliente</th>
                                    <th class="text-center">Total en Backorder</th>
                                    <th class="text-center">Stock Disponible</th>
                                    <th style="width: 30%;">Asignar Stock</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($backorders_agrupados as $bo): ?>
                                    <tr>
                                        <td>
                                            <strong><?= htmlspecialchars($bo['producto_descripcion']) ?></strong>
                                        </td>
                                        <td><?= htmlspecialchars($bo['cliente_razon_social']) ?></td>
                                        <td class="text-center">
                                            <span class="badge bg-danger fs-6">
                                                <?= number_format($bo['total_backorder'], 3) ?>
                                            </span>
                                            <small class="d-block text-muted">(<?= $bo['num_pedidos'] ?> pedidos)</small>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge <?= $bo['stock_disponible'] > 0 ? 'bg-success' : 'bg-secondary' ?> fs-6">
                                                <?= number_format($bo['stock_disponible'], 3) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($bo['stock_disponible'] > 0): ?>
                                                <form method="post" class="d-flex gap-2 align-items-center">
                                                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                                                    <input type="hidden" name="producto_id" value="<?= $bo['producto_id'] ?>">
                                                    <input type="hidden" name="cliente_id" value="<?= $bo['cliente_id'] ?>">
                                                    <input type="number" name="cantidad_a_asignar" class="form-control form-control-sm"
                                                           step="0.001" min="0.001" max="<?= $bo['stock_disponible'] ?>"
                                                           placeholder="Cantidad" required>
                                                    <button type="submit" name="asignar_stock" class="btn btn-primary btn-sm">
                                                        <i class="bi bi-check-lg"></i> Asignar
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <small class="text-muted">Sin stock para asignar.</small>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

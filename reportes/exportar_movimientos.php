<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/xlsx_helper.php';
require_permission('reportes.exportar', $pdo);

$cliente_id  = intval($_GET['cliente_id'] ?? 0);
$fecha_desde = trim($_GET['desde'] ?? date('Y-m-d', strtotime('-30 days')));
$fecha_hasta = trim($_GET['hasta'] ?? date('Y-m-d'));

if ($cliente_id <= 0) {
    die("Error: Se requiere seleccionar un cliente específico para exportar movimientos.");
}

try {
    // Obtener datos del cliente para el membrete
    $stmt_cli = $pdo->prepare("SELECT razon_social, ruc, direccion FROM clientes WHERE id = ?");
    $stmt_cli->execute([$cliente_id]);
    $cliente_info = $stmt_cli->fetch(PDO::FETCH_ASSOC);

    if (!$cliente_info) {
        die("Error: Cliente no encontrado.");
    }

    $stmt = $pdo->prepare("
        SELECT
            m.fecha,
            m.tipo,
            p.descripcion                                       AS producto,
            p.codigo                                            AS codigo,
            p.unidad                                            AS unidad,
            c.razon_social                                      AS cliente,
            d.nombre                                            AS deposito,
            l.codigo                                            AS lugar,
            COALESCE(s.lote, m.lote)                            AS lote,
            COALESCE(s.fecha_vencimiento, m.fecha_vencimiento)  AS vencimiento,
            COALESCE(m.cantidad_revisada, m.cantidad)           AS cantidad,
            p.volumen                                           AS volumen_unitario,
            p.precio                                            AS costo_unitario,
            (COALESCE(m.cantidad_revisada, m.cantidad) * p.precio) AS costo_total,
            u.username                                          AS usuario,
            m.observaciones
        FROM movimientos_stock m
        LEFT JOIN productos  p  ON m.producto_id = p.id
        LEFT JOIN clientes   c  ON m.cliente_id  = c.id
        LEFT JOIN stock      s  ON m.stock_id    = s.id
        LEFT JOIN lugares    l  ON COALESCE(m.lugar_id, s.lugar_id) = l.id
        LEFT JOIN depositos  d  ON l.deposito_id = d.id
        LEFT JOIN usuarios   u  ON m.usuario_id  = u.id
        WHERE m.cliente_id = ?
          AND m.fecha BETWEEN ? AND ?
          AND m.estado NOT IN ('pendiente', 'revisado_operario', 'rechazado')
        ORDER BY m.fecha DESC
    ");
    $stmt->execute([$cliente_id, $fecha_desde . ' 00:00:00', $fecha_hasta . ' 23:59:59']);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $fecha_emision = date('d/m/Y H:i:s');
    $slug_cliente = preg_replace('/[^a-zA-Z0-9_-]/', '_', $cliente_info['razon_social'] ?? 'cliente');
    $filename = 'movimientos_' . $slug_cliente . '_' . str_replace('-', '', $fecha_desde) . '_' . str_replace('-', '', $fecha_hasta) . '.xlsx';

    $xlsx = new SimpleXlsxBuilder('Movimientos');
    $xlsx->setColWidths([18, 14, 36, 14, 12, 16, 14, 16, 14, 16, 16, 16, 18, 16, 30]);

    // Fila 1: Título
    $xlsx->addRow([
        ['val' => 'MULTISTOCK WMS - HISTORIAL DE MOVIMIENTOS', 'style' => 1, 'type' => 's']
    ]);

    // Fila 2: Vacía
    $xlsx->addRow([]);

    // Fila 3: Membrete 1
    $xlsx->addRow([
        ['val' => 'CLIENTE:', 'style' => 2, 'type' => 's'],
        ['val' => $cliente_info['razon_social'], 'style' => 3, 'type' => 's'],
        ['val' => '', 'style' => 0, 'type' => 's'],
        ['val' => '', 'style' => 0, 'type' => 's'],
        ['val' => '', 'style' => 0, 'type' => 's'],
        ['val' => 'PERÍODO:', 'style' => 2, 'type' => 's'],
        ['val' => date('d/m/Y', strtotime($fecha_desde)) . ' al ' . date('d/m/Y', strtotime($fecha_hasta)), 'style' => 3, 'type' => 's']
    ]);

    // Fila 4: Membrete 2
    $xlsx->addRow([
        ['val' => 'RUT:', 'style' => 2, 'type' => 's'],
        ['val' => $cliente_info['ruc'] ?: '—', 'style' => 3, 'type' => 's'],
        ['val' => '', 'style' => 0, 'type' => 's'],
        ['val' => '', 'style' => 0, 'type' => 's'],
        ['val' => '', 'style' => 0, 'type' => 's'],
        ['val' => 'EMITIDO EL:', 'style' => 2, 'type' => 's'],
        ['val' => $fecha_emision, 'style' => 3, 'type' => 's']
    ]);

    // Fila 5: Vacía
    $xlsx->addRow([]);

    // Fila 6: Encabezados de tabla
    $xlsx->addRow([
        ['val' => 'Fecha y Hora', 'style' => 4, 'type' => 's'],
        ['val' => 'Tipo', 'style' => 4, 'type' => 's'],
        ['val' => 'Descripción del Producto', 'style' => 5, 'type' => 's'],
        ['val' => 'Cód. Producto', 'style' => 4, 'type' => 's'],
        ['val' => 'Unidad', 'style' => 4, 'type' => 's'],
        ['val' => 'Depósito', 'style' => 4, 'type' => 's'],
        ['val' => 'Ubicación', 'style' => 4, 'type' => 's'],
        ['val' => 'Lote', 'style' => 4, 'type' => 's'],
        ['val' => 'F. Vencimiento', 'style' => 4, 'type' => 's'],
        ['val' => 'Cantidad', 'style' => 4, 'type' => 's'],
        ['val' => 'Volumen (m³)', 'style' => 4, 'type' => 's'],
        ['val' => 'Costo Unit. ($)', 'style' => 4, 'type' => 's'],
        ['val' => 'Costo Total ($)', 'style' => 4, 'type' => 's'],
        ['val' => 'Usuario', 'style' => 4, 'type' => 's'],
        ['val' => 'Observaciones', 'style' => 5, 'type' => 's']
    ]);

    $total_cantidad = 0;
    $total_volumen  = 0;
    $total_costo    = 0;

    if (count($rows) > 0) {
        foreach ($rows as $r) {
            $cantidad     = (float)$r['cantidad'];
            $vol_unit     = (float)($r['volumen_unitario'] ?? 0);
            $vol_total    = $cantidad * $vol_unit;
            $costo_unit   = (float)($r['costo_unitario'] ?? 0);
            $costo_total  = (float)($r['costo_total'] ?? ($cantidad * $costo_unit));

            $total_cantidad += $cantidad;
            $total_volumen  += $vol_total;
            $total_costo    += $costo_total;

            $f_fecha = !empty($r['fecha']) ? date('d/m/Y H:i', strtotime($r['fecha'])) : '—';
            $f_venc  = !empty($r['vencimiento']) ? date('d/m/Y', strtotime($r['vencimiento'])) : '—';

            $xlsx->addRow([
                ['val' => $f_fecha, 'style' => 6, 'type' => 's'],
                ['val' => ucfirst($r['tipo'] ?? ''), 'style' => 6, 'type' => 's'],
                ['val' => $r['producto'] ?? '', 'style' => 7, 'type' => 's'],
                ['val' => $r['codigo'] ?? '—', 'style' => 6, 'type' => 's'],
                ['val' => $r['unidad'] ?? 'unidades', 'style' => 6, 'type' => 's'],
                ['val' => $r['deposito'] ?? '', 'style' => 6, 'type' => 's'],
                ['val' => $r['lugar'] ?? '', 'style' => 6, 'type' => 's'],
                ['val' => $r['lote'] ?: '—', 'style' => 6, 'type' => 's'],
                ['val' => $f_venc, 'style' => 6, 'type' => 's'],
                ['val' => $cantidad, 'style' => 8, 'type' => 'n'],
                ['val' => $vol_total, 'style' => 9, 'type' => 'n'],
                ['val' => $costo_unit, 'style' => 10, 'type' => 'n'],
                ['val' => $costo_total, 'style' => 10, 'type' => 'n'],
                ['val' => $r['usuario'] ?? '', 'style' => 6, 'type' => 's'],
                ['val' => $r['observaciones'] ?? '', 'style' => 7, 'type' => 's']
            ]);
        }

        // Fila de Totales
        $xlsx->addRow([
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => 'TOTALES:', 'style' => 11, 'type' => 's'],
            ['val' => $total_cantidad, 'style' => 12, 'type' => 'n'],
            ['val' => $total_volumen, 'style' => 13, 'type' => 'n'],
            ['val' => '—', 'style' => 15, 'type' => 's'],
            ['val' => $total_costo, 'style' => 14, 'type' => 'n'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's']
        ]);
    } else {
        $xlsx->addRow([
            ['val' => 'No se registraron movimientos para este cliente en el período seleccionado.', 'style' => 7, 'type' => 's']
        ]);
    }

    $xlsx->download($filename);

} catch (Exception $e) {
    http_response_code(500);
    die("Error al generar el archivo de movimientos: " . htmlspecialchars($e->getMessage()));
}

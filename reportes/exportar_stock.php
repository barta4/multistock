<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/xlsx_helper.php';
require_permission('reportes.exportar', $pdo);

$cliente_id = intval($_GET['cliente_id'] ?? 0);
$fecha       = trim($_GET['fecha'] ?? $_GET['fecha_corte'] ?? date('Y-m-d'));

try {
    if ($cliente_id > 0) {
        // Obtener datos del cliente para el membrete
        $stmt_cli = $pdo->prepare("SELECT razon_social, ruc, direccion, telefono, email FROM clientes WHERE id = ?");
        $stmt_cli->execute([$cliente_id]);
        $cliente_info = $stmt_cli->fetch(PDO::FETCH_ASSOC);

        if (!$cliente_info) {
            die("Error: Cliente no encontrado.");
        }
        $slug_cliente = preg_replace('/[^a-zA-Z0-9_-]/', '_', $cliente_info['razon_social'] ?? 'cliente');
    } else {
        $cliente_info = [
            'razon_social' => 'CONSOLIDADO - TODOS LOS CLIENTES',
            'ruc' => 'TODOS',
            'direccion' => '—'
        ];
        $slug_cliente = 'todos_los_clientes';
    }

    $where_cli = ($cliente_id > 0) ? "s.cliente_id = ?" : "1=1";
    $params_cli = ($cliente_id > 0) ? [$cliente_id, $fecha . ' 23:59:59'] : [$fecha . ' 23:59:59'];

    // Consulta de stock real a la fecha usando movimientos aprobados
    $sql = "
    SELECT
        p.descripcion                       AS producto,
        p.unidad                            AS unidad,
        p.codigo                            AS codigo,
        c.razon_social                      AS cliente,
        p.volumen                           AS volumen_unitario,
        p.precio                            AS precio_unitario,
        d.nombre                            AS deposito,
        l.codigo                            AS lugar,
        s.lote,
        MAX(s.fecha_ingreso)                AS fecha_ingreso,
        s.fecha_vencimiento,
        SUM(
            CASE
                WHEN m.estado IN ('pendiente', 'revisado_operario', 'rechazado') THEN 0
                WHEN m.tipo='entrada' THEN COALESCE(m.cantidad_revisada, m.cantidad)
                WHEN m.tipo='salida' THEN -COALESCE(m.cantidad_revisada, m.cantidad)
                WHEN m.tipo='ajuste' AND m.observaciones LIKE '%(Ajuste -)%' THEN -COALESCE(m.cantidad_revisada, m.cantidad)
                WHEN m.tipo='ajuste' AND m.observaciones LIKE '%Conteo de inventario%' AND m.cantidad < 0 THEN -ABS(COALESCE(m.cantidad_revisada, m.cantidad))
                WHEN m.tipo='ajuste' THEN COALESCE(m.cantidad_revisada, m.cantidad)
                WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Salida de origen%' OR m.observaciones LIKE '%Traslado Origen%') THEN -COALESCE(m.cantidad_revisada, m.cantidad)
                WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Entrada en destino%' OR m.observaciones LIKE '%Traslado Destino%') THEN COALESCE(m.cantidad_revisada, m.cantidad)
                ELSE 0 END
        )                                   AS cantidad
    FROM movimientos_stock m
    LEFT JOIN stock     s  ON m.stock_id     = s.id
    LEFT JOIN clientes  c  ON s.cliente_id   = c.id
    LEFT JOIN productos p  ON s.producto_id  = p.id
    LEFT JOIN lugares   l  ON s.lugar_id     = l.id
    LEFT JOIN depositos d  ON l.deposito_id  = d.id
    WHERE {$where_cli}
      AND m.fecha <= ?
    GROUP BY s.producto_id, s.cliente_id, s.lote, s.fecha_vencimiento, p.descripcion, p.unidad, p.codigo, c.razon_social, p.volumen, p.precio, d.nombre, l.codigo
    HAVING cantidad > 0
    ORDER BY c.razon_social, p.descripcion, d.nombre, l.codigo
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params_cli);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $fecha_corte_formateada = date('d/m/Y', strtotime($fecha));
    $fecha_emision = date('d/m/Y H:i:s');
    $filename = 'stock_' . $slug_cliente . '_' . str_replace('-', '', $fecha) . '.xlsx';

    $xlsx = new SimpleXlsxBuilder('Stock');
    $xlsx->setColWidths([14, 38, 12, 16, 14, 16, 14, 14, 16, 16, 18, 16, 18]);

    // Fila 1: Título
    $xlsx->addRow([
        ['val' => 'MULTISTOCK WMS - REPORTE DE STOCK A LA FECHA', 'style' => 1, 'type' => 's']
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
        ['val' => 'FECHA DE CORTE:', 'style' => 2, 'type' => 's'],
        ['val' => $fecha_corte_formateada, 'style' => 3, 'type' => 's']
    ]);

    // Fila 4: Membrete 2 (únicamente RUT como identificación)
    $xlsx->addRow([
        ['val' => 'RUT:', 'style' => 2, 'type' => 's'],
        ['val' => $cliente_info['ruc'] ?: '—', 'style' => 3, 'type' => 's'],
        ['val' => '', 'style' => 0, 'type' => 's'],
        ['val' => '', 'style' => 0, 'type' => 's'],
        ['val' => '', 'style' => 0, 'type' => 's'],
        ['val' => 'EMITIDO EL:', 'style' => 2, 'type' => 's'],
        ['val' => $fecha_emision, 'style' => 3, 'type' => 's']
    ]);

    // Fila 5: Membrete 3
    $xlsx->addRow([
        ['val' => 'DIRECCIÓN:', 'style' => 2, 'type' => 's'],
        ['val' => $cliente_info['direccion'] ?: '—', 'style' => 3, 'type' => 's']
    ]);

    // Fila 6: Vacía
    $xlsx->addRow([]);

    // Fila 7: Encabezados de tabla (utilizar el concepto SALDO)
    $xlsx->addRow([
        ['val' => 'Cód. Producto', 'style' => 4, 'type' => 's'],
        ['val' => 'Descripción del Producto', 'style' => 5, 'type' => 's'],
        ['val' => 'Unidad', 'style' => 4, 'type' => 's'],
        ['val' => 'Depósito', 'style' => 4, 'type' => 's'],
        ['val' => 'Ubicación', 'style' => 4, 'type' => 's'],
        ['val' => 'Lote', 'style' => 4, 'type' => 's'],
        ['val' => 'F. Ingreso', 'style' => 4, 'type' => 's'],
        ['val' => 'F. Vencimiento', 'style' => 4, 'type' => 's'],
        ['val' => 'SALDO', 'style' => 4, 'type' => 's'],
        ['val' => 'Vol. Unit. (m³)', 'style' => 4, 'type' => 's'],
        ['val' => 'Vol. Total (m³)', 'style' => 4, 'type' => 's'],
        ['val' => 'Precio Unit. ($)', 'style' => 4, 'type' => 's'],
        ['val' => 'Valor Total ($)', 'style' => 4, 'type' => 's']
    ]);

    $total_cantidad = 0;
    $total_volumen  = 0;
    $total_valor    = 0;

    if (count($rows) > 0) {
        foreach ($rows as $r) {
            $cantidad     = (float)$r['cantidad'];
            $vol_unit     = (float)($r['volumen_unitario'] ?? 0);
            $vol_total    = $cantidad * $vol_unit;
            $precio       = (float)($r['precio_unitario'] ?? 0);
            $valor_total  = $cantidad * $precio;

            $total_cantidad += $cantidad;
            $total_volumen  += $vol_total;
            $total_valor    += $valor_total;

            $f_ingreso = !empty($r['fecha_ingreso']) ? date('d/m/Y', strtotime($r['fecha_ingreso'])) : '—';
            $f_venc    = !empty($r['fecha_vencimiento']) ? date('d/m/Y', strtotime($r['fecha_vencimiento'])) : '—';

            $xlsx->addRow([
                ['val' => $r['codigo'] ?? '—', 'style' => 6, 'type' => 's'],
                ['val' => $r['producto'] ?? '', 'style' => 7, 'type' => 's'],
                ['val' => $r['unidad'] ?? 'unidades', 'style' => 6, 'type' => 's'],
                ['val' => $r['deposito'] ?? '', 'style' => 6, 'type' => 's'],
                ['val' => $r['lugar'] ?? '', 'style' => 6, 'type' => 's'],
                ['val' => $r['lote'] ?: '—', 'style' => 6, 'type' => 's'],
                ['val' => $f_ingreso, 'style' => 6, 'type' => 's'],
                ['val' => $f_venc, 'style' => 6, 'type' => 's'],
                ['val' => $cantidad, 'style' => 8, 'type' => 'n'],
                ['val' => $vol_unit, 'style' => 9, 'type' => 'n'],
                ['val' => $vol_total, 'style' => 9, 'type' => 'n'],
                ['val' => $precio, 'style' => 10, 'type' => 'n'],
                ['val' => $valor_total, 'style' => 10, 'type' => 'n']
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
            ['val' => 'TOTALES GENERALES:', 'style' => 11, 'type' => 's'],
            ['val' => $total_cantidad, 'style' => 12, 'type' => 'n'],
            ['val' => '—', 'style' => 15, 'type' => 's'],
            ['val' => $total_volumen, 'style' => 13, 'type' => 'n'],
            ['val' => '—', 'style' => 15, 'type' => 's'],
            ['val' => $total_valor, 'style' => 14, 'type' => 'n']
        ]);
    } else {
        $xlsx->addRow([
            ['val' => 'No se registraron existencias de stock para este cliente a la fecha ' . $fecha_corte_formateada . '.', 'style' => 7, 'type' => 's']
        ]);
    }

    $xlsx->download($filename);

} catch (Exception $e) {
    http_response_code(500);
    die("Error al generar el archivo Excel: " . htmlspecialchars($e->getMessage()));
}

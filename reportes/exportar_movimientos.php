<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_permission('reportes.exportar', $pdo);

$cliente_id  = intval($_GET['cliente_id'] ?? 0);
$fecha_desde = $_GET['desde'] ?? date('Y-m-d', strtotime('-30 days'));
$fecha_hasta = $_GET['hasta'] ?? date('Y-m-d');

// Encabezados de descarga CSV
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename=movimientos_cliente_'.$cliente_id.'_'.date('Ymd_His').'.csv');

// Abrir salida
$output = fopen('php://output', 'w');

// BOM para que Excel reconozca UTF-8 correctamente (acentos, eñes, etc.)
fputs($output, "\xEF\xBB\xBF");

// Encabezados de columnas
fputcsv($output, [
    'Fecha', 'Tipo', 'Producto', 'Código', 'Cliente', 'Depósito', 'Lugar', 'Lote',
    'Vencimiento', 'Cantidad', 'Costo Unitario', 'Costo Total', 'Usuario', 'Observaciones'
]);

// IMPORTANTE: se usa m.producto_id directamente para no depender de que m.stock_id exista.
// El JOIN anterior a través de stock dejaba productos NULL en movimientos sin stock_id.
$stmt = $pdo->prepare("
    SELECT
        m.fecha,
        m.tipo,
        p.descripcion                                       AS producto,
        p.codigo                                            AS codigo,
        c.razon_social                                      AS cliente,
        d.nombre                                            AS deposito,
        l.codigo                                            AS lugar,
        COALESCE(s.lote, m.lote)                            AS lote,
        COALESCE(s.fecha_vencimiento, m.fecha_vencimiento)  AS vencimiento,
        COALESCE(m.cantidad_revisada, m.cantidad)           AS cantidad,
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

$total_cantidad = 0;
$total_costo    = 0;

while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $total_cantidad += (float)$row['cantidad'];
    $total_costo    += (float)$row['costo_total'];

    // Formatear valores numéricos antes de escribir
    $row['costo_unitario'] = number_format((float)$row['costo_unitario'], 2, '.', '');
    $row['costo_total']    = number_format((float)$row['costo_total'],    2, '.', '');

    fputcsv($output, array_values($row));
}

// Fila vacía separadora
fputcsv($output, []);

// Fila de totales: TOTAL en columna "Vencimiento", cantidad y costo_total
fputcsv($output, [
    '', '', '', '', '', '', '', '', 'TOTAL',
    number_format($total_cantidad, 2, '.', ''),
    '',
    number_format($total_costo, 2, '.', ''),
    '', ''
]);

fclose($output);
exit;

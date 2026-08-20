<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_permission('reportes.exportar', $pdo);

$cliente_id = intval($_GET['cliente_id'] ?? 0);
$fecha       = $_GET['fecha'] ?? date('Y-m-d');

// Encabezados de descarga CSV
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename=stock_cliente_'.$cliente_id.'_'.date('Ymd').'.csv');

$output = fopen('php://output', 'w');

// BOM para que Excel muestre acentos y eñes correctamente
fputs($output, "\xEF\xBB\xBF");

// Encabezado de columnas
fputcsv($output, [
    'Producto', 'Código', 'Depósito', 'Lugar', 'Lote',
    'Cantidad', 'Precio Unitario', 'Valor Total', 'Fecha Ingreso', 'Vencimiento'
]);

// Calcula el stock real a la fecha usando movimientos aprobados.
// JOIN a productos directamente desde stock (s.producto_id), que es correcto aquí
// porque estamos calculando saldos de filas de stock específicas.
$sql = "
SELECT
    p.descripcion                       AS producto,
    p.codigo                            AS codigo,
    d.nombre                            AS deposito,
    l.codigo                            AS lugar,
    s.lote,
    SUM(
        CASE
            WHEN m.estado IN ('pendiente', 'revisado_operario', 'rechazado') THEN 0
            WHEN m.tipo = 'entrada'       THEN  COALESCE(m.cantidad_revisada, m.cantidad)
            WHEN m.tipo = 'salida'        THEN -COALESCE(m.cantidad_revisada, m.cantidad)
            WHEN m.tipo = 'ajuste' AND m.observaciones LIKE '%(Ajuste -)%' THEN -COALESCE(m.cantidad_revisada, m.cantidad)
            WHEN m.tipo = 'ajuste'        THEN  COALESCE(m.cantidad_revisada, m.cantidad)
            WHEN m.tipo = 'transferencia' AND m.observaciones LIKE '%Traslado Origen%' THEN -COALESCE(m.cantidad_revisada, m.cantidad)
            WHEN m.tipo = 'transferencia' AND m.observaciones LIKE '%Traslado Destino%' THEN COALESCE(m.cantidad_revisada, m.cantidad)
            ELSE 0
        END
    )                                   AS cantidad,
    p.precio                            AS precio_unitario,
    MAX(s.fecha_ingreso)                AS fecha_ingreso,
    s.fecha_vencimiento
FROM movimientos_stock m
LEFT JOIN stock     s  ON m.stock_id     = s.id
LEFT JOIN productos p  ON s.producto_id  = p.id
LEFT JOIN lugares   l  ON s.lugar_id     = l.id
LEFT JOIN depositos d  ON l.deposito_id  = d.id
WHERE s.cliente_id = ?
  AND m.fecha <= ?
GROUP BY s.producto_id, s.lote, s.fecha_vencimiento, p.descripcion, p.codigo, p.precio, d.nombre, l.codigo
HAVING cantidad > 0
ORDER BY p.descripcion, d.nombre, l.codigo
";

$stmt = $pdo->prepare($sql);
$stmt->execute([$cliente_id, $fecha . ' 23:59:59']);

$total_cantidad = 0;
$total_valor    = 0;

while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $cantidad       = (float)$row['cantidad'];
    $precio         = (float)$row['precio_unitario'];
    $valor_total    = $cantidad * $precio;

    $total_cantidad += $cantidad;
    $total_valor    += $valor_total;

    fputcsv($output, [
        $row['producto'],
        $row['codigo'],
        $row['deposito'],
        $row['lugar'],
        $row['lote'],
        number_format($cantidad,    2, '.', ''),
        number_format($precio,      2, '.', ''),
        number_format($valor_total, 2, '.', ''),
        $row['fecha_ingreso'],
        $row['fecha_vencimiento'],
    ]);
}

// Fila vacía separadora
fputcsv($output, []);

// Fila de totales
fputcsv($output, [
    'TOTAL', '', '', '', '',
    number_format($total_cantidad, 2, '.', ''),
    '',
    number_format($total_valor,    2, '.', ''),
    '', ''
]);

fclose($output);
exit;

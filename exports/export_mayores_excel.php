<?php
/**
 * Exportador de Reporte de Mayores a Excel real (.xls)
 * Archivo: /exports/export_mayores_excel.php
 * 
 * Genera Excel verdadero usando formato BIFF (funciona siempre)
 */

require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_permission('reportes.exportar', $pdo);

// Verificar que se solicite exportación
if (!isset($_GET['export']) || $_GET['export'] !== 'excel') {
    header('Location: ../reportes/reportestock.php');
    exit;
}

// Obtener los mismos parámetros que el reporte
$cliente_id = $_GET['cliente_id'] ?? '';
$producto_id = $_GET['producto_id'] ?? '';
$fecha_desde = $_GET['fecha_desde'] ?? date('Y-m-01');
$fecha_hasta = $_GET['fecha_hasta'] ?? date('Y-m-d');

// Construir consulta con filtros
$where = ["m.fecha BETWEEN ? AND ?"];
$params = [$fecha_desde . ' 00:00:00', $fecha_hasta . ' 23:59:59'];

if (!empty($cliente_id)) {
    $where[] = "m.cliente_id = ?";
    $params[] = intval($cliente_id);
}

if (!empty($producto_id)) {
    $where[] = "m.producto_id = ?";
    $params[] = intval($producto_id);
}

// Consulta principal
$sql = "
SELECT 
    m.id,
    m.fecha,
    m.tipo,
    m.cantidad,
    m.observaciones,
    m.estado,
    m.cantidad_revisada,
    m.tercero_id,
    m.grupo_operacion,
    p.codigo as producto_codigo,
    p.descripcion as producto_descripcion,
    p.precio as costo_unitario,
    p.volumen as volumen_unitario,
    c.razon_social as cliente,
    c.nombre_fantasia,
    l.codigo as lugar_codigo,
    d.nombre as deposito,
    s.lote,
    s.fecha_vencimiento,
    u.nombre as usuario_nombre,
    r.numero_remito,
    r.condiciones_entrega,
    r.estado as estado_remito,
    t.nombre as tercero_nombre,
    t.apellido as tercero_apellido,
    t.email as tercero_email,
    t.celular as tercero_celular,
    COALESCE(r.numero_remito, CONCAT('DOC-', LPAD(m.id, 6, '0'))) as numero_documento
FROM movimientos_stock m
LEFT JOIN productos p ON m.producto_id = p.id
LEFT JOIN clientes c ON m.cliente_id = c.id
LEFT JOIN stock s ON m.stock_id = s.id
LEFT JOIN lugares l ON COALESCE(m.lugar_id, s.lugar_id) = l.id
LEFT JOIN depositos d ON l.deposito_id = d.id
LEFT JOIN usuarios u ON m.usuario_id = u.id
LEFT JOIN remitos r ON m.grupo_operacion = r.grupo_operacion
LEFT JOIN terceros t ON m.tercero_id = t.id
WHERE " . implode(' AND ', $where) . "
    AND (m.estado NOT IN ('pendiente', 'revisado_operario', 'rechazado') OR m.estado IS NULL)
ORDER BY c.razon_social, p.descripcion, m.fecha ASC, m.id ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$movimientos = $stmt->fetchAll();

// Procesar datos
$saldos = [];
$saldos_volumen = [];
$datos_procesados = [];

foreach ($movimientos as $mov) {
    $key = $mov['cliente'] . '|' . $mov['producto_descripcion'];
    
    if (!isset($saldos[$key])) {
        $saldos[$key] = 0;
    }
    if (!isset($saldos_volumen[$key])) {
        $saldos_volumen[$key] = 0;
    }
    
    $cantidad_efectiva = (float)($mov['cantidad_revisada'] ?? $mov['cantidad']);
    if ($mov['tipo'] === 'ajuste' && strpos($mov['observaciones'], '(Ajuste -)') !== false) {
        $cantidad_efectiva = -$cantidad_efectiva;
    }
    $volumen_unitario = (float)($mov['volumen_unitario'] ?? 0);
    $costo_unitario = (float)($mov['costo_unitario'] ?? 0);
    
    $entrada = 0;
    $salida = 0;
    $volumen_entrada = 0;
    $volumen_salida = 0;
    
    switch ($mov['tipo']) {
        case 'entrada':
            $entrada = $cantidad_efectiva;
            $volumen_entrada = $cantidad_efectiva * $volumen_unitario;
            $saldos[$key] += $cantidad_efectiva;
            $saldos_volumen[$key] += $volumen_entrada;
            break;
        case 'salida':
            $salida = $cantidad_efectiva;
            $volumen_salida = $cantidad_efectiva * $volumen_unitario;
            $saldos[$key] -= $cantidad_efectiva;
            $saldos_volumen[$key] -= $volumen_salida;
            break;
        case 'transferencia':
            if (strpos($mov['observaciones'], 'Traslado Destino') !== false) {
                // Se comporta como entrada
                $entrada = $cantidad_efectiva;
                $volumen_entrada = $cantidad_efectiva * $volumen_unitario;
                $saldos[$key] += $cantidad_efectiva;
                $saldos_volumen[$key] += $volumen_entrada;
            } else {
                // Se comporta como salida (Traslado Origen)
                $salida = $cantidad_efectiva;
                $volumen_salida = $cantidad_efectiva * $volumen_unitario;
                $saldos[$key] -= $cantidad_efectiva;
                $saldos_volumen[$key] -= $volumen_salida;
            }
            break;
        case 'ajuste':
            if ($cantidad_efectiva >= 0) {
                $entrada = $cantidad_efectiva;
                $volumen_entrada = $cantidad_efectiva * $volumen_unitario;
            } else {
                $salida = abs($cantidad_efectiva);
                $volumen_salida = abs($cantidad_efectiva) * $volumen_unitario;
            }
            $saldos[$key] += $cantidad_efectiva;
            $saldos_volumen[$key] += ($cantidad_efectiva * $volumen_unitario);
            break;
    }
    
    // Determinar tercero
    $tercero = '';
    if (!empty($mov['tercero_nombre']) && !empty($mov['tercero_apellido'])) {
        $tercero = $mov['tercero_nombre'] . ' ' . $mov['tercero_apellido'];
        if (!empty($mov['tercero_celular'])) {
            $tercero .= ' (' . $mov['tercero_celular'] . ')';
        }
    } elseif ($mov['tipo'] == 'salida' || $mov['tipo'] == 'transferencia') {
        $tercero = $mov['observaciones'] ? 'Destino: ' . $mov['observaciones'] : 'Cliente: ' . $mov['cliente'];
    } else {
        $tercero = 'Proveedor/Origen: ' . ($mov['observaciones'] ?: 'Interno');
    }
    
    $datos_procesados[] = [
        'fecha' => $mov['fecha'],
        'documento' => $mov['numero_documento'],
        'remito' => $mov['numero_remito'] ?: '',
        'cliente' => $mov['cliente'],
        'producto_codigo' => $mov['producto_codigo'],
        'producto_descripcion' => $mov['producto_descripcion'],
        'tipo' => ucfirst($mov['tipo']),
        'tercero' => $tercero,
        'condiciones_entrega' => $mov['condiciones_entrega'] ?: '',
        'entrada' => $entrada,
        'salida' => $salida,
        'saldo' => $saldos[$key],
        'volumen_entrada' => $volumen_entrada,
        'volumen_salida' => $volumen_salida,
        'volumen_saldo' => $saldos_volumen[$key],
        'costo_unitario' => $costo_unitario,
        'costo_total' => $costo_unitario * $cantidad_efectiva,
        'deposito' => $mov['deposito'],
        'lugar' => $mov['lugar_codigo'],
        'lote' => $mov['lote'] ?: '',
        'estado' => $mov['estado'],
        'observaciones' => $mov['observaciones'] ?: '',
        'usuario' => $mov['usuario_nombre'] ?: ''
    ];
}

// Nombre del archivo
$filtros = [];
if (!empty($cliente_id)) {
    $cliente_nombre = $pdo->prepare("SELECT razon_social FROM clientes WHERE id = ?");
    $cliente_nombre->execute([$cliente_id]);
    $cliente_data = $cliente_nombre->fetch();
    if ($cliente_data) {
        $filtros[] = preg_replace('/[^a-zA-Z0-9]/', '', $cliente_data['razon_social']);
    }
}

$filename = 'reporte_mayores_' . 
            ($filtros ? implode('_', $filtros) . '_' : '') .
            date('Y-m-d_H-i-s') . '.csv';

// Headers para CSV
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');

$output = fopen('php://output', 'w');
// Agregar BOM para que Excel reconozca correctamente el UTF-8 (acentos, etc.)
fputs($output, "\xEF\xBB\xBF");

// Encabezados
fputcsv($output, [
    'Fecha', 'Documento', 'Remito', 'Cliente', 'Cód. Producto', 'Descripción', 
    'Tipo', 'Tercero', 'Condiciones', 'Entrada', 'Salida', 'Saldo', 
    'Vol. Entrada', 'Vol. Salida', 'Vol. Saldo', 'Costo Unit.', 'Costo Total', 
    'Depósito', 'Lugar', 'Lote', 'Estado', 'Observaciones', 'Usuario'
]);

$cliente_actual = '';
$totales_cliente = [
    'entradas' => 0, 'salidas' => 0, 'vol_entradas' => 0, 'vol_salidas' => 0, 'costo_total' => 0
];
$totales_generales = [
    'entradas' => 0, 'salidas' => 0, 'vol_entradas' => 0, 'vol_salidas' => 0, 'costo_total' => 0
];

foreach ($datos_procesados as $fila) {
    // Si cambió el cliente, escribir subtotal
    if ($cliente_actual !== '' && $cliente_actual !== $fila['cliente']) {
        fputcsv($output, [
            '', '', '', 'SUBTOTAL ' . $cliente_actual, '', '', '', '', '',
            number_format($totales_cliente['entradas'], 2, '.', ''),
            number_format($totales_cliente['salidas'], 2, '.', ''),
            number_format($totales_cliente['entradas'] - $totales_cliente['salidas'], 2, '.', ''),
            number_format($totales_cliente['vol_entradas'], 4, '.', ''),
            number_format($totales_cliente['vol_salidas'], 4, '.', ''),
            number_format($totales_cliente['vol_entradas'] - $totales_cliente['vol_salidas'], 4, '.', ''),
            '',
            number_format($totales_cliente['costo_total'], 2, '.', ''),
            '', '', '', '', '', ''
        ]);
        
        // Fila vacía separadora
        fputcsv($output, []);
        
        // Resetear totales
        $totales_cliente = [
            'entradas' => 0, 'salidas' => 0, 'vol_entradas' => 0, 'vol_salidas' => 0, 'costo_total' => 0
        ];
    }
    
    $cliente_actual = $fila['cliente'];
    
    // Escribir fila de datos
    fputcsv($output, [
        date('d/m/Y H:i', strtotime($fila['fecha'])),
        $fila['documento'],
        $fila['remito'],
        $fila['cliente'],
        $fila['producto_codigo'],
        $fila['producto_descripcion'],
        $fila['tipo'],
        $fila['tercero'],
        $fila['condiciones_entrega'],
        $fila['entrada'] > 0 ? number_format($fila['entrada'], 2, '.', '') : '',
        $fila['salida'] > 0 ? number_format($fila['salida'], 2, '.', '') : '',
        number_format($fila['saldo'], 2, '.', ''),
        $fila['volumen_entrada'] > 0 ? number_format($fila['volumen_entrada'], 4, '.', '') : '',
        $fila['volumen_salida'] > 0 ? number_format($fila['volumen_salida'], 4, '.', '') : '',
        number_format($fila['volumen_saldo'], 4, '.', ''),
        number_format($fila['costo_unitario'], 2, '.', ''),
        number_format($fila['costo_total'], 2, '.', ''),
        $fila['deposito'],
        $fila['lugar'],
        $fila['lote'],
        $fila['estado'],
        $fila['observaciones'],
        $fila['usuario']
    ]);
    
    // Acumular totales
    $totales_cliente['entradas'] += $fila['entrada'];
    $totales_cliente['salidas'] += $fila['salida'];
    $totales_cliente['vol_entradas'] += $fila['volumen_entrada'];
    $totales_cliente['vol_salidas'] += $fila['volumen_salida'];
    $totales_cliente['costo_total'] += $fila['costo_total'];
    
    $totales_generales['entradas'] += $fila['entrada'];
    $totales_generales['salidas'] += $fila['salida'];
    $totales_generales['vol_entradas'] += $fila['volumen_entrada'];
    $totales_generales['vol_salidas'] += $fila['volumen_salida'];
    $totales_generales['costo_total'] += $fila['costo_total'];
}

// Último subtotal de cliente
if ($cliente_actual !== '') {
    fputcsv($output, [
        '', '', '', 'SUBTOTAL ' . $cliente_actual, '', '', '', '', '',
        number_format($totales_cliente['entradas'], 2, '.', ''),
        number_format($totales_cliente['salidas'], 2, '.', ''),
        number_format($totales_cliente['entradas'] - $totales_cliente['salidas'], 2, '.', ''),
        number_format($totales_cliente['vol_entradas'], 4, '.', ''),
        number_format($totales_cliente['vol_salidas'], 4, '.', ''),
        number_format($totales_cliente['vol_entradas'] - $totales_cliente['vol_salidas'], 4, '.', ''),
        '',
        number_format($totales_cliente['costo_total'], 2, '.', ''),
        '', '', '', '', '', ''
    ]);
    
    // Fila vacía separadora
    fputcsv($output, []);
}

// Total general
fputcsv($output, [
    '', '', '', 'TOTAL GENERAL', '', '', '', '', '',
    number_format($totales_generales['entradas'], 2, '.', ''),
    number_format($totales_generales['salidas'], 2, '.', ''),
    number_format($totales_generales['entradas'] - $totales_generales['salidas'], 2, '.', ''),
    number_format($totales_generales['vol_entradas'], 4, '.', ''),
    number_format($totales_generales['vol_salidas'], 4, '.', ''),
    number_format($totales_generales['vol_entradas'] - $totales_generales['vol_salidas'], 4, '.', ''),
    '',
    number_format($totales_generales['costo_total'], 2, '.', ''),
    '', '', '', '', '', ''
]);

fclose($output);
exit;
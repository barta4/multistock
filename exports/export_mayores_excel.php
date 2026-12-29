<?php
/**
 * Exportador de Reporte de Mayores a Excel real (.xlsx)
 * Archivo: /exports/export_mayores_excel.php
 */

require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/xlsx_helper.php';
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
    AND (m.estado IS NULL OR m.estado NOT IN ('pendiente', 'revisado_operario', 'rechazado'))
ORDER BY c.razon_social, p.descripcion, m.fecha ASC, m.id ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Saldo inicial: impacto canónico de movimientos aprobados anteriores a fecha_desde
$where_inicial = ["m.fecha < ?", "(m.estado IS NULL OR m.estado NOT IN ('pendiente', 'revisado_operario', 'rechazado'))"];
$params_inicial = [$fecha_desde . ' 00:00:00'];

if (!empty($cliente_id)) {
    $where_inicial[] = "m.cliente_id = ?";
    $params_inicial[] = intval($cliente_id);
}
if (!empty($producto_id)) {
    $where_inicial[] = "m.producto_id = ?";
    $params_inicial[] = intval($producto_id);
}

$sql_saldo_inicial = "
SELECT COALESCE(SUM(
    CASE
        WHEN m.tipo='entrada' THEN COALESCE(m.cantidad_revisada, m.cantidad)
        WHEN m.tipo='salida' THEN -COALESCE(m.cantidad_revisada, m.cantidad)
        WHEN m.tipo='ajuste' AND m.observaciones LIKE '%(Ajuste -)%' THEN -COALESCE(m.cantidad_revisada, m.cantidad)
        WHEN m.tipo='ajuste' AND m.observaciones LIKE '%Conteo de inventario%' AND m.cantidad < 0 THEN -ABS(COALESCE(m.cantidad_revisada, m.cantidad))
        WHEN m.tipo='ajuste' THEN COALESCE(m.cantidad_revisada, m.cantidad)
        WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Salida de origen%' OR m.observaciones LIKE '%Traslado Origen%') THEN -COALESCE(m.cantidad_revisada, m.cantidad)
        WHEN m.tipo='transferencia' AND (m.observaciones LIKE '%Entrada en destino%' OR m.observaciones LIKE '%Traslado Destino%') THEN COALESCE(m.cantidad_revisada, m.cantidad)
        ELSE 0 END
), 0) AS saldo_inicial
FROM movimientos_stock m
WHERE " . implode(' AND ', $where_inicial);

$stmt_inicial = $pdo->prepare($sql_saldo_inicial);
$stmt_inicial->execute($params_inicial);
$saldo_inicial = (float)($stmt_inicial->fetchColumn() ?: 0);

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
    if ($mov['tipo'] === 'ajuste') {
        $observaciones_ajuste = (string)($mov['observaciones'] ?? '');
        if (strpos($observaciones_ajuste, '(Ajuste -)') !== false) {
            $cantidad_efectiva = -$cantidad_efectiva;
        } elseif (strpos($observaciones_ajuste, 'Conteo de inventario') !== false && (float)$mov['cantidad'] < 0) {
            $cantidad_efectiva = -abs($cantidad_efectiva);
        }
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
            $observaciones_transf = (string)($mov['observaciones'] ?? '');
            if (strpos($observaciones_transf, 'Salida de origen') !== false || strpos($observaciones_transf, 'Traslado Origen') !== false) {
                $salida = $cantidad_efectiva;
                $volumen_salida = $cantidad_efectiva * $volumen_unitario;
                $saldos[$key] -= $cantidad_efectiva;
                $saldos_volumen[$key] -= $volumen_salida;
            } elseif (strpos($observaciones_transf, 'Entrada en destino') !== false || strpos($observaciones_transf, 'Traslado Destino') !== false) {
                $entrada = $cantidad_efectiva;
                $volumen_entrada = $cantidad_efectiva * $volumen_unitario;
                $saldos[$key] += $cantidad_efectiva;
                $saldos_volumen[$key] += $volumen_entrada;
            }
            break;
        case 'ajuste':
            if ($cantidad_efectiva > 0) {
                $entrada = $cantidad_efectiva;
                $volumen_entrada = $cantidad_efectiva * $volumen_unitario;
            } else if ($cantidad_efectiva < 0) {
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
        'costo_total' => ($entrada - $salida) * $costo_unitario,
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
            date('Ymd_His') . '.xlsx';

$xlsx = new SimpleXlsxBuilder('Mayores');
$xlsx->setColWidths([16, 14, 12, 25, 14, 30, 12, 22, 20, 12, 12, 12, 14, 14, 14, 14, 14, 14, 12, 14, 12, 25, 14]);

// Encabezados
$xlsx->addRow([
    ['val' => 'Fecha', 'style' => 4, 'type' => 's'],
    ['val' => 'Documento', 'style' => 4, 'type' => 's'],
    ['val' => 'Remito', 'style' => 4, 'type' => 's'],
    ['val' => 'Cliente', 'style' => 5, 'type' => 's'],
    ['val' => 'Cód. Producto', 'style' => 4, 'type' => 's'],
    ['val' => 'Descripción', 'style' => 5, 'type' => 's'],
    ['val' => 'Tipo', 'style' => 4, 'type' => 's'],
    ['val' => 'Tercero / Origen', 'style' => 5, 'type' => 's'],
    ['val' => 'Condiciones', 'style' => 5, 'type' => 's'],
    ['val' => 'Entrada', 'style' => 4, 'type' => 's'],
    ['val' => 'Salida', 'style' => 4, 'type' => 's'],
    ['val' => 'Saldo', 'style' => 4, 'type' => 's'],
    ['val' => 'Vol. Entrada', 'style' => 4, 'type' => 's'],
    ['val' => 'Vol. Salida', 'style' => 4, 'type' => 's'],
    ['val' => 'Vol. Saldo', 'style' => 4, 'type' => 's'],
    ['val' => 'Costo Unit.', 'style' => 4, 'type' => 's'],
    ['val' => 'Costo Total', 'style' => 4, 'type' => 's'],
    ['val' => 'Depósito', 'style' => 4, 'type' => 's'],
    ['val' => 'Lugar', 'style' => 4, 'type' => 's'],
    ['val' => 'Lote', 'style' => 4, 'type' => 's'],
    ['val' => 'Estado', 'style' => 4, 'type' => 's'],
    ['val' => 'Observaciones', 'style' => 5, 'type' => 's'],
    ['val' => 'Usuario', 'style' => 4, 'type' => 's']
]);

// Primera fila: saldo inicial
$xlsx->addRow([
    ['val' => '', 'style' => 0, 'type' => 's'],
    ['val' => '', 'style' => 0, 'type' => 's'],
    ['val' => '', 'style' => 0, 'type' => 's'],
    ['val' => 'SALDO INICIAL', 'style' => 3, 'type' => 's'],
    ['val' => '', 'style' => 0, 'type' => 's'],
    ['val' => '', 'style' => 0, 'type' => 's'],
    ['val' => '', 'style' => 0, 'type' => 's'],
    ['val' => '', 'style' => 0, 'type' => 's'],
    ['val' => '', 'style' => 0, 'type' => 's'],
    ['val' => '', 'style' => 0, 'type' => 's'],
    ['val' => '', 'style' => 0, 'type' => 's'],
    ['val' => $saldo_inicial, 'style' => 8, 'type' => 'n']
]);

$cliente_actual = '';
$totales_cliente = ['entradas' => 0, 'salidas' => 0, 'vol_entradas' => 0, 'vol_salidas' => 0, 'costo_total' => 0];
$totales_generales = ['entradas' => 0, 'salidas' => 0, 'vol_entradas' => 0, 'vol_salidas' => 0, 'costo_total' => 0];

foreach ($datos_procesados as $fila) {
    if ($cliente_actual !== '' && $cliente_actual !== $fila['cliente']) {
        $xlsx->addRow([
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => 'SUBTOTAL ' . $cliente_actual, 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => $totales_cliente['entradas'], 'style' => 12, 'type' => 'n'],
            ['val' => $totales_cliente['salidas'], 'style' => 12, 'type' => 'n'],
            ['val' => $totales_cliente['entradas'] - $totales_cliente['salidas'], 'style' => 12, 'type' => 'n'],
            ['val' => $totales_cliente['vol_entradas'], 'style' => 13, 'type' => 'n'],
            ['val' => $totales_cliente['vol_salidas'], 'style' => 13, 'type' => 'n'],
            ['val' => $totales_cliente['vol_entradas'] - $totales_cliente['vol_salidas'], 'style' => 13, 'type' => 'n'],
            ['val' => '', 'style' => 11, 'type' => 's'],
            ['val' => $totales_cliente['costo_total'], 'style' => 14, 'type' => 'n']
        ]);
        $xlsx->addRow([]);
        $totales_cliente = ['entradas' => 0, 'salidas' => 0, 'vol_entradas' => 0, 'vol_salidas' => 0, 'costo_total' => 0];
    }
    
    $cliente_actual = $fila['cliente'];

    $xlsx->addRow([
        ['val' => date('d/m/Y H:i', strtotime($fila['fecha'])), 'style' => 6, 'type' => 's'],
        ['val' => $fila['documento'], 'style' => 6, 'type' => 's'],
        ['val' => $fila['remito'], 'style' => 6, 'type' => 's'],
        ['val' => $fila['cliente'], 'style' => 7, 'type' => 's'],
        ['val' => $fila['producto_codigo'], 'style' => 6, 'type' => 's'],
        ['val' => $fila['producto_descripcion'], 'style' => 7, 'type' => 's'],
        ['val' => $fila['tipo'], 'style' => 6, 'type' => 's'],
        ['val' => $fila['tercero'], 'style' => 7, 'type' => 's'],
        ['val' => $fila['condiciones_entrega'], 'style' => 7, 'type' => 's'],
        ['val' => $fila['entrada'] > 0 ? $fila['entrada'] : '', 'style' => 8, 'type' => $fila['entrada'] > 0 ? 'n' : 's'],
        ['val' => $fila['salida'] > 0 ? $fila['salida'] : '', 'style' => 8, 'type' => $fila['salida'] > 0 ? 'n' : 's'],
        ['val' => $fila['saldo'], 'style' => 8, 'type' => 'n'],
        ['val' => $fila['volumen_entrada'] > 0 ? $fila['volumen_entrada'] : '', 'style' => 9, 'type' => $fila['volumen_entrada'] > 0 ? 'n' : 's'],
        ['val' => $fila['volumen_salida'] > 0 ? $fila['volumen_salida'] : '', 'style' => 9, 'type' => $fila['volumen_salida'] > 0 ? 'n' : 's'],
        ['val' => $fila['volumen_saldo'], 'style' => 9, 'type' => 'n'],
        ['val' => $fila['costo_unitario'], 'style' => 10, 'type' => 'n'],
        ['val' => $fila['costo_total'], 'style' => 10, 'type' => 'n'],
        ['val' => $fila['deposito'], 'style' => 6, 'type' => 's'],
        ['val' => $fila['lugar'], 'style' => 6, 'type' => 's'],
        ['val' => $fila['lote'], 'style' => 6, 'type' => 's'],
        ['val' => $fila['estado'], 'style' => 6, 'type' => 's'],
        ['val' => $fila['observaciones'], 'style' => 7, 'type' => 's'],
        ['val' => $fila['usuario'], 'style' => 6, 'type' => 's']
    ]);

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

if ($cliente_actual !== '') {
    $xlsx->addRow([
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => 'SUBTOTAL ' . $cliente_actual, 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => $totales_cliente['entradas'], 'style' => 12, 'type' => 'n'],
        ['val' => $totales_cliente['salidas'], 'style' => 12, 'type' => 'n'],
        ['val' => $totales_cliente['entradas'] - $totales_cliente['salidas'], 'style' => 12, 'type' => 'n'],
        ['val' => $totales_cliente['vol_entradas'], 'style' => 13, 'type' => 'n'],
        ['val' => $totales_cliente['vol_salidas'], 'style' => 13, 'type' => 'n'],
        ['val' => $totales_cliente['vol_entradas'] - $totales_cliente['vol_salidas'], 'style' => 13, 'type' => 'n'],
        ['val' => '', 'style' => 11, 'type' => 's'],
        ['val' => $totales_cliente['costo_total'], 'style' => 14, 'type' => 'n']
    ]);
    $xlsx->addRow([]);
}

// Total General
$xlsx->addRow([
    ['val' => '', 'style' => 11, 'type' => 's'],
    ['val' => '', 'style' => 11, 'type' => 's'],
    ['val' => '', 'style' => 11, 'type' => 's'],
    ['val' => 'TOTAL GENERAL', 'style' => 11, 'type' => 's'],
    ['val' => '', 'style' => 11, 'type' => 's'],
    ['val' => '', 'style' => 11, 'type' => 's'],
    ['val' => '', 'style' => 11, 'type' => 's'],
    ['val' => '', 'style' => 11, 'type' => 's'],
    ['val' => '', 'style' => 11, 'type' => 's'],
    ['val' => $totales_generales['entradas'], 'style' => 12, 'type' => 'n'],
    ['val' => $totales_generales['salidas'], 'style' => 12, 'type' => 'n'],
    ['val' => $totales_generales['entradas'] - $totales_generales['salidas'], 'style' => 12, 'type' => 'n'],
    ['val' => $totales_generales['vol_entradas'], 'style' => 13, 'type' => 'n'],
    ['val' => $totales_generales['vol_salidas'], 'style' => 13, 'type' => 'n'],
    ['val' => $totales_generales['vol_entradas'] - $totales_generales['vol_salidas'], 'style' => 13, 'type' => 'n'],
    ['val' => '', 'style' => 11, 'type' => 's'],
    ['val' => $totales_generales['costo_total'], 'style' => 14, 'type' => 'n']
]);

$xlsx->download($filename);
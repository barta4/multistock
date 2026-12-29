<?php
/**
 * Núcleo de importación de pedidos (Fuxion y otros clientes).
 *
 * - Lee XLSX con SimpleXlsxReader (sin Composer).
 * - Normaliza fechas, teléfonos y direcciones.
 * - Valida códigos contra el catálogo del cliente.
 * - Asigna lotes respetando FEFO y, a igual vencimiento, FIFO.
 * - Crea salidas pendientes (1 grupo por pedido) + remito borrador.
 * - Es idempotente por `orderid` y por hash de archivo.
 */

require_once __DIR__ . '/xlsx_reader.php';
require_once __DIR__ . '/movimientos_helpers.php';
require_once __DIR__ . '/lotes_helpers.php';
require_once __DIR__ . '/remito_helpers.php';

function pedidos_asegurar_tablas(PDO $pdo): void
{
    asegurar_esquema_lotes($pdo);
    static $hecho = false;
    if ($hecho) {
        return;
    }
    if ($pdo->inTransaction()) {
        return;
    }
    $hecho = true;

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `importaciones` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `archivo` varchar(255) NOT NULL,
            `hash` char(64) DEFAULT NULL,
            `usuario_id` int(11) DEFAULT NULL,
            `filas` int(11) NOT NULL DEFAULT 0,
            `pedidos_ok` int(11) NOT NULL DEFAULT 0,
            `pedidos_omitidos` int(11) NOT NULL DEFAULT 0,
            `lineas_ok` int(11) NOT NULL DEFAULT 0,
            `unidades` int(11) NOT NULL DEFAULT 0,
            `faltantes` int(11) NOT NULL DEFAULT 0,
            `errores` longtext DEFAULT NULL,
            `creado_en` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_import_hash` (`hash`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `pedidos` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `orderid` varchar(40) NOT NULL,
            `cliente_id` int(11) NOT NULL,
            `lugar_id` int(11) DEFAULT NULL,
            `fecha` date NOT NULL,
            `destinatario` varchar(150) DEFAULT NULL,
            `telefono` varchar(40) DEFAULT NULL,
            `email` varchar(150) DEFAULT NULL,
            `direccion` varchar(255) DEFAULT NULL,
            `instrucciones` varchar(255) DEFAULT NULL,
            `departamento` varchar(60) DEFAULT NULL,
            `estado` enum('procesado','anulado') NOT NULL DEFAULT 'procesado',
            `grupo_operacion` varchar(80) DEFAULT NULL,
            `importacion_id` int(11) DEFAULT NULL,
            `creado_en` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_pedido_orderid` (`orderid`),
            KEY `idx_pedido_cliente` (`cliente_id`),
            KEY `idx_pedido_grupo` (`grupo_operacion`),
            KEY `idx_pedido_importacion` (`importacion_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `pedido_lineas` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `pedido_id` int(11) NOT NULL,
            `producto_id` int(11) NOT NULL,
            `codigo` varchar(50) DEFAULT NULL,
            `descripcion` varchar(255) DEFAULT NULL,
            `cantidad` int(11) NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_linea_pedido` (`pedido_id`),
            CONSTRAINT `fk_linea_pedido` FOREIGN KEY (`pedido_id`) REFERENCES `pedidos` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function pedidos_grupo_operacion(int $usuarioId): string
{
    return date('Ymd_His') . '_' . $usuarioId . '_' . uniqid();
}

function pedidos_norm_texto(string $s): string
{
    $s = mb_strtolower(trim($s), 'UTF-8');
    return strtr($s, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        'ä' => 'a', 'ë' => 'e', 'ï' => 'i', 'ö' => 'o', 'ü' => 'u',
        'ñ' => 'n', 'ç' => 'c',
    ]);
}

function pedidos_departamentos(): array
{
    $deps = [
        'Artigas', 'Canelones', 'Cerro Largo', 'Colonia', 'Durazno', 'Flores', 'Florida',
        'Lavalleja', 'Maldonado', 'Montevideo', 'Paysandú', 'Río Negro', 'Rivera', 'Rocha',
        'Salto', 'San José', 'Soriano', 'Tacuarembó', 'Treinta y Tres',
    ];
    $map = [];
    foreach ($deps as $d) {
        $map[pedidos_norm_texto($d)] = $d;
    }
    return $map;
}

function pedidos_departamento_canonico(string $texto): string
{
    $key = preg_replace('/[^a-z ]/', '', pedidos_norm_texto($texto));
    $key = preg_replace('/\s+/', ' ', trim($key));
    $map = pedidos_departamentos();
    return $map[$key] ?? '';
}

function pedidos_parsear_fecha($raw): ?string
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $raw, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }
    if (preg_match('#^(\d{1,2})-(\d{1,2})-(\d{4})$#', $raw, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }
    if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $raw, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    }
    if (is_numeric($raw) && (float) $raw > 20000) {
        // Fecha serial de Excel (días desde 1899-12-30)
        $ts = ((float) $raw - 25569) * 86400;
        return gmdate('Y-m-d', (int) $ts);
    }
    return null;
}

function pedidos_normalizar_telefono(string $raw): array
{
    $original = trim($raw);
    $digits = preg_replace('/\D+/', '', $original);
    if ($digits === '') {
        return ['', $original];
    }
    if (strlen($digits) >= 11 && substr($digits, 0, 3) === '598') {
        $digits = substr($digits, 3);
    }
    if (strlen($digits) === 8 && $digits[0] !== '0') {
        $digits = '0' . $digits;
    }
    return [$digits, $original];
}

function pedidos_parsear_direccion(string $raw): array
{
    $raw = trim(preg_replace('/\s+/', ' ', $raw));
    $direccion = $raw;
    $instrucciones = '';
    $departamento = '';

    $partes = explode('|', $raw, 2);
    if (count($partes) === 2) {
        $direccion = trim($partes[0]);
        $resto = trim($partes[1]);

        $pos = strrpos($resto, '/');
        if ($pos !== false) {
            $cand = trim(substr($resto, $pos + 1));
            $dep = pedidos_departamento_canonico($cand);
            if ($dep !== '') {
                $departamento = $dep;
                $resto = trim(substr($resto, 0, $pos));
            }
        }
        $instrucciones = $resto;
    } else {
        $pos = strrpos($direccion, '/');
        if ($pos !== false) {
            $cand = trim(substr($direccion, $pos + 1));
            $dep = pedidos_departamento_canonico($cand);
            if ($dep !== '') {
                $departamento = $dep;
                $direccion = trim(substr($direccion, 0, $pos));
            }
        }
    }

    $limpiar = static function (string $s): string {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[\s,;.\-]+$/u', '', $s)));
    };

    return [
        'direccion' => $limpiar($direccion),
        'instrucciones' => $limpiar($instrucciones),
        'departamento' => $departamento,
    ];
}

/** Normaliza los encabezados y devuelve filas canónicas. */
function pedidos_canonizar_filas(array $rows): array
{
    if (!$rows) {
        return ['filas' => [], 'errores' => [['mensaje' => 'El archivo no contiene datos.']]];
    }

    $aliases = [
        'orderid' => ['orderid', 'order', 'pedido', 'idpedido', 'nropedido', 'numeropedido'],
        'fecha' => ['fechaorden', 'fecha', 'fechaorder', 'fechapedido'],
        'codigo' => ['codigoproducto', 'codigo', 'sku', 'cod', 'codproducto'],
        'producto' => ['producto', 'descripcion', 'detalle'],
        'cantidad' => ['cantidad', 'qty', 'unidades'],
        'direccion' => ['direccion', 'address', 'domicilio'],
        'nombre' => ['nombre', 'destinatario', 'cliente', 'nombrecliente'],
        'telefono' => ['mobilephonecustomer', 'telefono', 'phone', 'celular', 'movil'],
        'email' => ['emailcustomer', 'email', 'correo', 'mail'],
    ];

    $headerMap = [];
    foreach (array_keys($rows[0]) as $header) {
        $norm = preg_replace('/[^a-z0-9]/', '', pedidos_norm_texto((string) $header));
        foreach ($aliases as $canon => $opts) {
            if (in_array($norm, $opts, true)) {
                $headerMap[$header] = $canon;
                break;
            }
        }
    }

    $requeridos = ['orderid', 'codigo', 'cantidad', 'nombre', 'direccion'];
    $faltan = array_values(array_diff($requeridos, array_values($headerMap)));
    if ($faltan) {
        return ['filas' => [], 'errores' => [[
            'mensaje' => 'Faltan columnas obligatorias: ' . implode(', ', $faltan),
        ]]];
    }

    $filas = [];
    foreach ($rows as $i => $row) {
        $canon = ['_fila' => $i + 2];
        foreach ($headerMap as $header => $campo) {
            $canon[$campo] = trim((string) ($row[$header] ?? ''));
        }
        if (($canon['orderid'] ?? '') === '' && ($canon['codigo'] ?? '') === '') {
            continue;
        }
        $filas[] = $canon;
    }
    return ['filas' => $filas, 'errores' => []];
}

/**
 * Agrupa filas por orderid y normaliza destinatario, fecha, dirección y teléfono.
 * Devuelve ['pedidos' => [...], 'errores' => [...]].
 */
function pedidos_normalizar(array $filas): array
{
    $pedidos = [];
    $errores = [];
    $avisos = [];

    foreach ($filas as $f) {
        $fila = $f['_fila'] ?? 0;
        $orderid = trim((string) ($f['orderid'] ?? ''));
        if ($orderid === '') {
            $errores[] = ['fila' => $fila, 'mensaje' => 'orderid vacío'];
            continue;
        }
        $codigo = trim((string) ($f['codigo'] ?? ''));
        $cantRaw = trim((string) ($f['cantidad'] ?? ''));
        if ($codigo === '') {
            $errores[] = ['fila' => $fila, 'orderid' => $orderid, 'mensaje' => 'código de producto vacío'];
            continue;
        }
        if (!ctype_digit($cantRaw) || (int) $cantRaw <= 0) {
            $errores[] = ['fila' => $fila, 'orderid' => $orderid, 'mensaje' => "cantidad inválida '{$cantRaw}'"];
            continue;
        }

        if (!isset($pedidos[$orderid])) {
            $pedidos[$orderid] = [
                'orderid' => $orderid,
                'fecha_raw' => (string) ($f['fecha'] ?? ''),
                'destinatario' => trim((string) ($f['nombre'] ?? '')),
                'telefono_raw' => (string) ($f['telefono'] ?? ''),
                'email' => trim((string) ($f['email'] ?? '')),
                'direccion_raw' => (string) ($f['direccion'] ?? ''),
                'lineas' => [],
            ];
        } else {
            $p = &$pedidos[$orderid];
            foreach (['destinatario' => 'nombre', 'telefono_raw' => 'telefono', 'email' => 'email', 'direccion_raw' => 'direccion', 'fecha_raw' => 'fecha'] as $campo => $origen) {
                $nuevo = trim((string) ($f[$origen] ?? ''));
                if ($nuevo !== '' && $p[$campo] !== '' && pedidos_norm_texto($nuevo) !== pedidos_norm_texto($p[$campo])) {
                    $errores[] = [
                        'fila' => $fila, 'orderid' => $orderid,
                        'mensaje' => "datos inconsistentes para el pedido ({$campo})",
                    ];
                }
            }
            unset($p);
        }

        $pedidos[$orderid]['lineas'][$codigo] = ($pedidos[$orderid]['lineas'][$codigo] ?? 0) + (int) $cantRaw;
    }

    $out = [];
    foreach ($pedidos as $orderid => $p) {
        $fecha = pedidos_parsear_fecha($p['fecha_raw']);
        if ($fecha === null) {
            $errores[] = ['orderid' => $orderid, 'mensaje' => 'fecha de orden inválida o vacía'];
        }
        if ($p['destinatario'] === '') {
            $errores[] = ['orderid' => $orderid, 'mensaje' => 'destinatario vacío'];
        }
        $dir = pedidos_parsear_direccion($p['direccion_raw']);
        if ($dir['direccion'] === '') {
            $errores[] = ['orderid' => $orderid, 'mensaje' => 'dirección vacía'];
        }
        [$telefono, $telefonoOriginal] = pedidos_normalizar_telefono($p['telefono_raw']);
        if ($telefonoOriginal !== '' && !preg_match('/^0\d{8}$/', $telefono)) {
            $avisos[] = ['orderid' => $orderid, 'mensaje' => "teléfono no reconocido: {$telefonoOriginal}"];
        }
        if ($dir['departamento'] === '') {
            $avisos[] = ['orderid' => $orderid, 'mensaje' => 'no se pudo determinar el departamento'];
        }

        $lineas = [];
        foreach ($p['lineas'] as $codigo => $cantidad) {
            $lineas[] = ['codigo' => (string) $codigo, 'cantidad' => (int) $cantidad];
        }

        $out[] = [
            'orderid' => (string) $orderid,
            'fecha' => $fecha,
            'destinatario' => $p['destinatario'],
            'telefono' => $telefono,
            'telefono_original' => $telefonoOriginal,
            'email' => $p['email'],
            'direccion' => $dir['direccion'],
            'instrucciones' => $dir['instrucciones'],
            'departamento' => $dir['departamento'],
            'lineas' => $lineas,
        ];
    }

    return ['pedidos' => $out, 'errores' => $errores, 'avisos' => $avisos];
}

function pedidos_cliente_fuxion(PDO $pdo): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM clientes WHERE ruc = ? ORDER BY id LIMIT 1");
    $stmt->execute(['219175550011']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function pedidos_lugar_sugerido(PDO $pdo, int $clienteId): ?array
{
    $stmt = $pdo->prepare("
        SELECT s.lugar_id, l.codigo, d.nombre AS deposito, SUM(s.cantidad) AS total
        FROM stock s
        JOIN lugares l ON l.id = s.lugar_id
        LEFT JOIN depositos d ON d.id = l.deposito_id
        WHERE s.cliente_id = ? AND s.cantidad > 0
        GROUP BY s.lugar_id, l.codigo, d.nombre
        ORDER BY total DESC
        LIMIT 1
    ");
    $stmt->execute([$clienteId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return $row;
    }
    $row = $pdo->query("SELECT id AS lugar_id, codigo FROM lugares ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Asigna lotes FEFO/FIFO a los pedidos.
 * FEFO: primero el vencimiento más próximo (sin vencimiento al final).
 * FIFO: a igual vencimiento, primero el ingreso más antiguo.
 *
 * @param array $pedidos pedidos normalizados (con lineas y producto_id)
 * @return array pedidos con 'asignaciones' y 'faltantes'
 */
function pedidos_asignar_lotes(PDO $pdo, int $clienteId, int $lugarId, array $pedidos, bool $forUpdate = false): array
{
    $productos = [];
    foreach ($pedidos as $p) {
        if (!empty($p['omitido'])) {
            continue;
        }
        foreach ($p['lineas'] as $l) {
            $productos[(int) $l['producto_id']] = true;
        }
    }
    $productos = array_keys($productos);
    if (!$productos) {
        return $pedidos;
    }

    $marks = implode(',', array_fill(0, count($productos), '?'));
    $signo = movimientos_signo_sql('rm');
    $sql = "
        SELECT s.id AS stock_id, s.producto_id, s.lote, s.fecha_vencimiento, s.fecha_ingreso,
               s.cantidad - COALESCE((
                   SELECT SUM(COALESCE(rm.cantidad_revisada, rm.cantidad))
                   FROM movimientos_stock rm
                   WHERE rm.stock_id = s.id
                     AND rm.estado IN ('pendiente', 'revisado_operario')
                     AND {$signo} = -1
               ), 0) AS disponible
        FROM stock s
        WHERE s.cliente_id = ? AND s.lugar_id = ? AND s.cantidad > 0
          AND s.producto_id IN ({$marks})
        ORDER BY s.producto_id,
                 CASE WHEN s.fecha_vencimiento IS NULL THEN 1 ELSE 0 END,
                 s.fecha_vencimiento ASC,
                 s.fecha_ingreso ASC,
                 s.id ASC
    " . ($forUpdate ? ' FOR UPDATE' : '');

    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([$clienteId, $lugarId], $productos));
    $lotes = [];
    $stock_ids_pool = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['disponible'] = (float) $row['disponible'];
        if ($row['disponible'] > 0) {
            $lotes[(int) $row['producto_id']][] = $row;
            $stock_ids_pool[] = (int) $row['stock_id'];
        }
    }

    // Cargar entregas aprobadas por stock_id y fecha para respetar entregas parciales
    // del mismo lote en días distintos (una entrega posterior al pedido no puede usarse)
    $entradas_por_stock = [];
    if ($stock_ids_pool) {
        $stock_ids_pool = array_values(array_unique($stock_ids_pool));
        $marks_stk = implode(',', array_fill(0, count($stock_ids_pool), '?'));
        $stmt_ent = $pdo->prepare("
            SELECT stock_id,
                   COALESCE(fecha_ingreso, DATE(fecha)) AS f_ing,
                   SUM(COALESCE(cantidad_revisada, cantidad)) AS cant
            FROM movimientos_stock
            WHERE stock_id IN ({$marks_stk})
              AND estado = 'aprobado'
              AND tipo = 'entrada'
            GROUP BY stock_id, f_ing
        ");
        $stmt_ent->execute($stock_ids_pool);
        foreach ($stmt_ent->fetchAll(PDO::FETCH_ASSOC) as $er) {
            $entradas_por_stock[(int) $er['stock_id']][] = [
                'f_ing' => (string) $er['f_ing'],
                'cant'  => (float) $er['cant'],
            ];
        }
    }

    // Procesar en orden cronológico: un lote ingresado después de la fecha de
    // un pedido no puede usarse para ese pedido (no se puede vender antes de
    // que la mercadería exista). Se conserva el orden original del archivo al
    // devolver el array.
    $orden = array_keys($pedidos);
    usort($orden, static function ($a, $b) use ($pedidos) {
        return strcmp((string) ($pedidos[$a]['fecha'] ?? ''), (string) ($pedidos[$b]['fecha'] ?? ''));
    });

    foreach ($orden as $idx) {
        if (!empty($pedidos[$idx]['omitido'])) {
            continue;
        }
        $fecha_pedido = (string) ($pedidos[$idx]['fecha'] ?? '');
        $pedidos[$idx]['asignaciones'] = [];
        $pedidos[$idx]['faltantes'] = [];
        foreach ($pedidos[$idx]['lineas'] as $linea) {
            $pid = (int) $linea['producto_id'];
            $restante = (int) $linea['cantidad'];
            $asignados = [];
            foreach (($lotes[$pid] ?? []) as $lote_idx => $lote) {
                if ($restante <= 0) {
                    break;
                }
                if ($lote['disponible'] <= 0) {
                    continue;
                }
                // No asignar lotes ingresados después de la fecha del pedido
                if ($fecha_pedido !== '' && !empty($lote['fecha_ingreso']) && $lote['fecha_ingreso'] > $fecha_pedido) {
                    continue;
                }
                // Descontar entregas parciales posteriores a la fecha del pedido
                $disp_fecha = $lote['disponible'];
                if ($fecha_pedido !== '' && !empty($entradas_por_stock[(int) $lote['stock_id']])) {
                    $post = 0.0;
                    foreach ($entradas_por_stock[(int) $lote['stock_id']] as $ent_item) {
                        if ($ent_item['f_ing'] > $fecha_pedido) {
                            $post += $ent_item['cant'];
                        }
                    }
                    $disp_fecha = max(0.0, $lote['disponible'] - $post);
                }
                if ($disp_fecha <= 0) {
                    continue;
                }
                $tomar = min($restante, $disp_fecha);
                $asignados[] = [
                    'stock_id' => (int) $lote['stock_id'],
                    'lote' => $lote['lote'],
                    'cantidad' => $tomar,
                    'fecha_vencimiento' => $lote['fecha_vencimiento'],
                ];
                $lotes[$pid][$lote_idx]['disponible'] -= $tomar;
                $restante -= $tomar;
            }
            if ($asignados) {
                $pedidos[$idx]['asignaciones'][$pid] = $asignados;
            }
            if ($restante > 0) {
                $pedidos[$idx]['faltantes'][$pid] = $restante;
            }
        }
    }

    return $pedidos;
}

/**
 * Valida y arma el plan de importación (sin escribir en la base).
 */
function pedidos_previsualizar(PDO $pdo, array $pedidos, int $clienteId, int $lugarId): array
{
    pedidos_asegurar_tablas($pdo);
    $errores = [];
    $avisos = [];

    $stmt = $pdo->prepare("SELECT id, codigo, descripcion FROM productos WHERE cliente_id = ?");
    $stmt->execute([$clienteId]);
    $catalogo = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $catalogo[(string) $row['codigo']] = $row;
    }

    $orderids = array_map(static fn($p) => (string) $p['orderid'], $pedidos);
    $existentes = [];
    if ($orderids) {
        $marks = implode(',', array_fill(0, count($orderids), '?'));
        $stmt = $pdo->prepare("SELECT orderid FROM pedidos WHERE orderid IN ({$marks}) AND estado = 'procesado'");
        $stmt->execute($orderids);
        $existentes = array_map('strval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'orderid'));
    }

    foreach ($pedidos as &$pedido) {
        $pedido['omitido'] = false;
        $pedido['motivo_omitido'] = '';
        if (in_array((string) $pedido['orderid'], $existentes, true)) {
            $pedido['omitido'] = true;
            $pedido['motivo_omitido'] = 'Pedido ya importado';
            continue;
        }
        foreach ($pedido['lineas'] as &$linea) {
            $codigo = (string) $linea['codigo'];
            if (!isset($catalogo[$codigo])) {
                $errores[] = ['orderid' => $pedido['orderid'], 'mensaje' => "código {$codigo} inexistente para el cliente"];
                $linea['producto_id'] = null;
                continue;
            }
            $linea['producto_id'] = (int) $catalogo[$codigo]['id'];
            $linea['descripcion'] = $catalogo[$codigo]['descripcion'];
            if (empty($linea['cantidad']) || (int) $linea['cantidad'] <= 0) {
                $errores[] = ['orderid' => $pedido['orderid'], 'mensaje' => "cantidad inválida para {$codigo}"];
            }
        }
        unset($linea);
    }
    unset($pedido);

    if (!$errores) {
        $pedidos = pedidos_asignar_lotes($pdo, $clienteId, $lugarId, $pedidos);
        foreach ($pedidos as &$pedido) {
            if ($pedido['omitido']) {
                continue;
            }
            foreach ($pedido['faltantes'] as $pid => $faltante) {
                $avisos[] = ['orderid' => $pedido['orderid'], 'mensaje' => "sin stock suficiente para producto #{$pid}: faltan {$faltante}"];
            }
        }
        unset($pedido);
    }

    $unidades = 0;
    $faltantes = 0;
    $lineasTotal = 0;
    foreach ($pedidos as $pedido) {
        if ($pedido['omitido']) {
            continue;
        }
        $lineasTotal += count($pedido['lineas']);
        $unidades += array_sum(array_column($pedido['lineas'], 'cantidad'));
        $faltantes += array_sum($pedido['faltantes'] ?? []);
    }

    return [
        'pedidos' => $pedidos,
        'errores' => $errores,
        'avisos' => $avisos,
        'resumen' => [
            'pedidos' => count($pedidos),
            'pedidos_ok' => count(array_filter($pedidos, static fn($p) => empty($p['omitido']))),
            'omitidos' => count(array_filter($pedidos, static fn($p) => !empty($p['omitido']))),
            'lineas' => $lineasTotal,
            'unidades' => $unidades,
            'faltantes' => $faltantes,
        ],
    ];
}

/**
 * Importa los pedidos en una transacción.
 * $pedidos debe venir normalizado (con lineas y orderid).
 */
function pedidos_importar(PDO $pdo, array $pedidos, int $clienteId, int $lugarId, int $usuarioId,
                          string $archivo = '', string $hash = '', int $filas = 0): array
{
    pedidos_asegurar_tablas($pdo);

    if ($hash !== '') {
        $stmt = $pdo->prepare("
            SELECT imp.id
            FROM importaciones imp
            WHERE imp.hash = ?
              AND (
                  NOT EXISTS (SELECT 1 FROM pedidos p0 WHERE p0.importacion_id = imp.id)
                  OR EXISTS (SELECT 1 FROM pedidos p1 WHERE p1.importacion_id = imp.id AND p1.estado = 'procesado')
              )
            LIMIT 1
        ");
        $stmt->execute([$hash]);
        if ($stmt->fetch()) {
            return ['ok' => false, 'error' => 'Este archivo ya fue importado anteriormente.', 'ya_importado' => true];
        }
    }

    $pdo->beginTransaction();
    try {
        if ($hash !== '') {
            // Si una importación previa con este hash tuvo todos sus pedidos anulados, liberar el hash único
            $pdo->prepare("UPDATE importaciones SET hash = NULL WHERE hash = ?")->execute([$hash]);
        }
        $plan = pedidos_previsualizar($pdo, $pedidos, $clienteId, $lugarId);
        if ($plan['errores']) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Hay errores de validación', 'plan' => $plan];
        }
        // Re-asignar con bloqueo pesimista dentro de la transacción
        $pedidosLock = pedidos_asignar_lotes($pdo, $clienteId, $lugarId, $plan['pedidos'], true);
        $plan['pedidos'] = $pedidosLock;

        $stmtImp = $pdo->prepare("
            INSERT INTO importaciones (archivo, hash, usuario_id, filas, errores)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmtImp->execute([$archivo, $hash ?: null, $usuarioId, $filas, json_encode($plan['avisos'], JSON_UNESCAPED_UNICODE)]);
        $importacionId = (int) $pdo->lastInsertId();

        $pedidosOk = 0;
        $lineasOk = 0;
        $unidades = 0;
        $faltantesTotal = 0;
        $detalle = [];

        foreach ($plan['pedidos'] as $pedido) {
            if ($pedido['omitido']) {
                continue;
            }
            $grupo = pedidos_grupo_operacion($usuarioId);

            // Si este orderid había sido anulado previamente, reemplazar el registro anulado
            // (los movimientos y el remito anulado previos se conservan bajo su antiguo grupo_operacion)
            $pdo->prepare("DELETE FROM pedidos WHERE orderid = ? AND estado = 'anulado'")
                ->execute([$pedido['orderid']]);

            $stmtP = $pdo->prepare("
                INSERT INTO pedidos
                    (orderid, cliente_id, lugar_id, fecha, destinatario, telefono, email,
                     direccion, instrucciones, departamento, estado, grupo_operacion, importacion_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'procesado', ?, ?)
            ");
            try {
                $stmtP->execute([
                    $pedido['orderid'], $clienteId, $lugarId, $pedido['fecha'],
                    $pedido['destinatario'], $pedido['telefono'], $pedido['email'],
                    $pedido['direccion'], $pedido['instrucciones'], $pedido['departamento'],
                    $grupo, $importacionId,
                ]);
            } catch (PDOException $e) {
                if ((int) $e->getCode() === 23000 || strpos($e->getMessage(), 'Duplicate') !== false) {
                    continue; // ya importado en paralelo
                }
                throw $e;
            }
            $pedidoId = (int) $pdo->lastInsertId();

            $stmtL = $pdo->prepare("INSERT INTO pedido_lineas (pedido_id, producto_id, codigo, descripcion, cantidad) VALUES (?, ?, ?, ?, ?)");
            foreach ($pedido['lineas'] as $linea) {
                $stmtL->execute([
                    $pedidoId, (int) $linea['producto_id'], $linea['codigo'],
                    $linea['descripcion'] ?? '', (int) $linea['cantidad'],
                ]);
                $lineasOk++;
                $unidades += (int) $linea['cantidad'];
            }

            $obsBase = "PEDIDO {$pedido['orderid']}";

            $stmtMov = $pdo->prepare("
                INSERT INTO movimientos_stock
                    (producto_id, cliente_id, lugar_id, stock_id, tipo, cantidad, usuario_id,
                     numero_documento_cliente, observaciones, estado, fecha, fecha_creacion, grupo_operacion)
                VALUES (?, ?, ?, ?, 'salida', ?, ?, ?, ?, 'pendiente', ?, NOW(), ?)
            ");
            foreach ($pedido['lineas'] as $linea) {
                $pid = (int) $linea['producto_id'];
                foreach ($pedido['asignaciones'][$pid] ?? [] as $asig) {
                    $stmtMov->execute([
                        $pid, $clienteId, $lugarId, $asig['stock_id'], $asig['cantidad'],
                        $usuarioId, (string) $pedido['orderid'], $obsBase . " | Lote {$asig['lote']}",
                        $pedido['fecha'] . ' 12:00:00', $grupo,
                    ]);
                }
                if (!empty($pedido['faltantes'][$pid])) {
                    $faltante = (int) $pedido['faltantes'][$pid];
                    $faltantesTotal += $faltante;
                    $stmtBo = $pdo->prepare("
                        INSERT INTO movimientos_stock
                            (producto_id, cliente_id, lugar_id, stock_id, tipo, cantidad, usuario_id,
                             numero_documento_cliente, observaciones, estado, fecha, fecha_creacion, grupo_operacion)
                        VALUES (?, ?, ?, NULL, 'salida', ?, ?, ?, ?, 'backorder', ?, NOW(), ?)
                    ");
                    $stmtBo->execute([
                        $pid, $clienteId, $lugarId, $faltante,
                        $usuarioId, (string) $pedido['orderid'], "BACKORDER | " . $obsBase,
                        $pedido['fecha'] . ' 12:00:00', $grupo,
                    ]);
                }
            }

            $numeroRemito = generarNumeroRemito($pdo);
            $condiciones = trim((string) ($pedido['instrucciones'] ?? ''));
            $stmtR = $pdo->prepare("
                INSERT INTO remitos
                    (numero_remito, grupo_operacion, fecha_emision, condiciones_entrega, estado,
                     receptor_nombre, celular, direccion_entrega, localidad_entrega)
                VALUES (?, ?, ?, ?, 'borrador', ?, ?, ?, ?)
            ");
            $stmtR->execute([
                $numeroRemito, $grupo, fecha_movimiento_sql($pedido['fecha']),
                $condiciones, $pedido['destinatario'], $pedido['telefono'],
                $pedido['direccion'] ?: null, $pedido['departamento'] ?: null,
            ]);

            $pedidosOk++;
            $detalle[] = [
                'orderid' => $pedido['orderid'],
                'pedido_id' => $pedidoId,
                'grupo_operacion' => $grupo,
                'remito' => $numeroRemito,
                'unidades' => array_sum(array_column($pedido['lineas'], 'cantidad')),
                'faltantes' => array_sum($pedido['faltantes'] ?? []),
            ];
        }

        $pdo->prepare("
            UPDATE importaciones
            SET pedidos_ok = ?, pedidos_omitidos = ?, lineas_ok = ?, unidades = ?, faltantes = ?
            WHERE id = ?
        ")->execute([$pedidosOk, $plan['resumen']['omitidos'], $lineasOk, $unidades, $faltantesTotal, $importacionId]);

        $pdo->commit();

        return [
            'ok' => true,
            'importacion_id' => $importacionId,
            'resumen' => [
                'pedidos_ok' => $pedidosOk,
                'pedidos_omitidos' => $plan['resumen']['omitidos'],
                'lineas_ok' => $lineasOk,
                'unidades' => $unidades,
                'faltantes' => $faltantesTotal,
            ],
            'pedidos' => $detalle,
            'avisos' => $plan['avisos'],
            'errores' => $plan['errores'],
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/** Lee un XLSX y devuelve pedidos normalizados + errores. */
function pedidos_leer_archivo(string $path): array
{
    $rows = SimpleXlsxReader::read($path);
    $canon = pedidos_canonizar_filas($rows);
    if ($canon['errores']) {
        return ['pedidos' => [], 'errores' => $canon['errores'], 'avisos' => []];
    }
    return pedidos_normalizar($canon['filas']);
}

function pedidos_importaciones_recientes(PDO $pdo, int $limite = 10): array
{
    pedidos_asegurar_tablas($pdo);
    $limite = max(1, min(100, $limite));
    return $pdo->query("SELECT * FROM importaciones ORDER BY id DESC LIMIT {$limite}")->fetchAll(PDO::FETCH_ASSOC);
}

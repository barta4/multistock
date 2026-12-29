<?php
/**
 * API MCP para MultiStock Manager - Versión Completa Actualizada
 * Incluye: Terceros, Remitos, Movimientos avanzados, Autenticación múltiple
 * Archivo: /api/mcp.php
 */

// Headers CORS mejorados
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key');
header('Content-Type: application/json; charset=utf-8');

// Manejar preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
asegurar_esquema_lotes($pdo);

// --- Cargar tokens desde la base de datos ---
$stmt_tokens = $pdo->query("SELECT clave, valor FROM configuracion WHERE clave IN ('api_token_1', 'api_token_2')");
$tokens_db = $stmt_tokens->fetchAll(PDO::FETCH_KEY_PAIR);
$VALID_TOKENS = [
    $tokens_db['api_token_1'] ?? null,
    $tokens_db['api_token_2'] ?? null
];

// Filtrar tokens vacíos
$VALID_TOKENS = array_filter($VALID_TOKENS);

function check_auth() {
    global $VALID_TOKENS;
    $headers = getallheaders();
    $token = '';

    // Opción 1: Header Authorization (Bearer)
    if (!empty($headers['Authorization'])) {
        if (preg_match('/Bearer\s+(.+)/', $headers['Authorization'], $m)) {
            $token = trim($m[1]);
        }
    }

    // Opción 2: Header X-API-Key
    if (empty($token) && !empty($headers['X-API-Key'])) {
        $token = trim($headers['X-API-Key']);
    }

    // Opción 3: En el body JSON como api_key
    if (empty($token)) {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!empty($input['api_key'])) {
            $token = trim($input['api_key']);
        }
    }
    
    $token_valido = false;
    if ($token !== '') {
        foreach ($VALID_TOKENS as $vt) {
            if (is_string($vt) && $vt !== '' && hash_equals($vt, $token)) {
                $token_valido = true;
                break;
            }
        }
    }

    if (!$token_valido) {
        http_response_code(401);
        echo json_encode([
            'ok' => false,
            'error' => 'Token inválido o no proporcionado.'
        ]);
        exit;
    }
}

check_auth();

$input = json_decode(file_get_contents('php://input'), true);
if (!$input || empty($input['tool'])) {
    echo json_encode([
        'ok' => false,
        'error' => 'Debes indicar el parámetro "tool".',
        'herramientas_disponibles' => [
            'listar_stock', 'retirar_stock', 'entrada_stock', 'listar_clientes', 'listar_productos',
            'ajustar_stock', 'transferir_stock', 'obtener_estado_movimiento', 'listar_terceros', 'crear_tercero', 'listar_remitos', 'crear_remito', 'listar_movimientos',
            'aprobar_movimiento', 'rechazar_movimiento', 'reporte_mayores'
        ],
        'info' => [
            'version' => '2.0',
            'servidor' => $_SERVER['SERVER_NAME'] ?? 'unknown',
            'timestamp' => date('Y-m-d H:i:s')
        ]
    ]);
    exit;
}

$tool = $input['tool'];

function find_id($pdo, $table, $campo, $valor) {
    // --- REFACTORIZACIÓN DE SEGURIDAD ---
    // Usar switch en lugar de concatenación para evitar cualquier riesgo de inyección.
    $campo_seguro = '';
    switch ($campo) {
        case 'id':
        case 'descripcion':
        case 'razon_social':
        case 'codigo':
        case 'nombre':
        case 'nombre_fantasia':
        case 'email':
        case 'username':
            $campo_seguro = $campo;
            break;
        default:
            throw new Exception("Campo no permitido: $campo");
    }

    $tabla_segura = '';
    switch ($table) {
        case 'productos':
        case 'clientes':
        case 'lugares':
        case 'depositos':
        case 'terceros':
            $tabla_segura = $table;
            break;
        default:
            throw new Exception("Tabla no permitida: $table");
    }

    $stmt = $pdo->prepare("SELECT id FROM `$tabla_segura` WHERE `$campo_seguro` = ? LIMIT 1");
    $stmt->execute([$valor]);
    $row = $stmt->fetch();
    return $row ? $row['id'] : null;
}

function get_api_user_id($pdo) {
    // Si se pasa un usuario_id, se usa. Si no, se busca el usuario por defecto de la API.
    global $input;
    if (!empty($input['usuario_id']) && is_numeric($input['usuario_id'])) {
        return intval($input['usuario_id']);
    }
    // Buscar un usuario por defecto para la API, si no, usar 1 como fallback.
    $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE username = 'api_user' LIMIT 1");
    $stmt->execute();
    return $stmt->fetchColumn() ?: 1;
}

function generate_grupo_operacion($usuario_id) {
    return date('Ymd_His') . '_' . $usuario_id . '_' . bin2hex(random_bytes(8));
}

function generate_numero_remito($pdo) {
    // Delegar en el helper centralizado (con lock de concurrencia)
    require_once __DIR__.'/../includes/remito_helpers.php';
    return generarNumeroRemito($pdo);
}

function get_from_cache($key, $duration_minutes = 60) {
    $cache_dir = __DIR__ . '/cache';
    if (!is_dir($cache_dir)) {
        // Intenta crear el directorio si no existe
        if (!mkdir($cache_dir, 0755, true) && !is_dir($cache_dir)) {
            return null; // No se pudo crear el directorio
        }
    }
    $cache_file = $cache_dir . '/' . md5($key) . '.json';

    if (file_exists($cache_file) && (time() - filemtime($cache_file)) < ($duration_minutes * 60)) {
        return json_decode(file_get_contents($cache_file), true);
    }
    return null;
}

function save_to_cache($key, $data) {
    $cache_dir = __DIR__ . '/cache';
    if (!is_dir($cache_dir) && !mkdir($cache_dir, 0755, true) && !is_dir($cache_dir)) {
        return; // Falla silenciosamente si no se puede escribir
    }
    $cache_file = $cache_dir . '/' . md5($key) . '.json';
    file_put_contents($cache_file, json_encode($data));
}

// --- TOOLS ACTUALIZADOS ---
switch ($tool) {

case 'listar_stock':
    $params = [];
    $where = [];
    
    if (!empty($input['producto'])) {
        // Buscar producto por descripción o código
        $stmt_prod = $pdo->prepare("SELECT id FROM productos WHERE descripcion = ? OR codigo = ?");
        $stmt_prod->execute([$input['producto'], $input['producto']]);
        $pid = $stmt_prod->fetchColumn();
        if (!$pid) { echo json_encode(['ok' => false, 'error' => 'Producto no encontrado: ' . $input['producto']]); exit; }
        $where[] = "s.producto_id=?";
        $params[] = $pid;
    }
    if (!empty($input['cliente'])) {
        // Buscar cliente por razón social o nombre de fantasía
        $stmt_cli = $pdo->prepare("SELECT id FROM clientes WHERE razon_social = ? OR nombre_fantasia = ?");
        $stmt_cli->execute([$input['cliente'], $input['cliente']]);
        $cid = $stmt_cli->fetchColumn();
        if (!$cid) { echo json_encode(['ok' => false, 'error' => 'Cliente no encontrado: ' . $input['cliente']]); exit; }
        $where[] = "s.cliente_id = ?";
        $params[] = $cid;
    }
    if (!empty($input['lugar'])) {
        $lugar_id = find_id($pdo, 'lugares', 'codigo', $input['lugar']);
        if (!$lugar_id) { echo json_encode(['ok' => false, 'error'=>'Lugar no encontrado: ' . $input['lugar']]); exit; }
        $where[] = "s.lugar_id=?";
        $params[] = $lugar_id;
    }
    if (!empty($input['deposito'])) {
        $deposito_id = find_id($pdo, 'depositos', 'nombre', $input['deposito']);
        if (!$deposito_id) { echo json_encode(['ok' => false, 'error'=>'Depósito no encontrado: ' . $input['deposito']]); exit; }
        $where[] = "l.deposito_id=?";
        $params[] = $deposito_id;
    }
    if (!empty($input['proximos_a_vencer'])) {
        $dias = intval($input['proximos_a_vencer']);
        $where[] = "s.fecha_vencimiento IS NOT NULL AND s.fecha_vencimiento <= DATE_ADD(CURDATE(), INTERVAL ? DAY)";
        $params[] = $dias;
    }

    // --- CONSULTA OPTIMIZADA ---
    // Se usa una CTE (WITH) para calcular las salidas pendientes una sola vez,
    // en lugar de una subconsulta correlacionada por cada fila.
    $sql = "
        WITH salidas_pendientes AS (
            SELECT 
                stock_id, 
                SUM(COALESCE(cantidad_revisada, cantidad)) as cantidad_pendiente
            FROM movimientos_stock
            WHERE tipo = 'salida' AND estado IN ('pendiente', 'revisado_operario')
            GROUP BY stock_id
        )
        SELECT
            s.id,
            p.codigo as producto_codigo,
            p.descripcion AS producto,
            p.precio as precio_unitario,
            p.volumen as volumen_unitario,
            c.razon_social AS cliente,
            c.nombre_fantasia,
            l.codigo AS lugar,
            d.nombre AS deposito,
            s.lote,
            s.lote_id,
            s.fecha_vencimiento,
            s.fecha_fabricacion,
            s.fecha_ingreso,
            s.cantidad,
            IFNULL(s.cantidad,0) * IFNULL(p.volumen,0) as volumen_total,
            IFNULL(s.cantidad,0) * IFNULL(p.precio,0) as precio_total,
            (s.cantidad - COALESCE(sp.cantidad_pendiente, 0)) as stock_disponible
        FROM stock s
        LEFT JOIN productos p ON s.producto_id = p.id
        LEFT JOIN clientes c ON s.cliente_id = c.id
        LEFT JOIN lugares l ON s.lugar_id = l.id
        LEFT JOIN depositos d ON l.deposito_id = d.id
        LEFT JOIN salidas_pendientes sp ON s.id = sp.stock_id
        " . ($where ? "WHERE " . implode(' AND ', $where) : "") . "
        ORDER BY s.fecha_vencimiento, s.producto_id
        LIMIT 100
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Totales globales
    $total_volumen = 0; $total_precio = 0; $total_items = 0;
    foreach ($rows as $r) {
        $total_volumen += floatval($r['volumen_total']);
        $total_precio  += floatval($r['precio_total']);
        if (floatval($r['stock_disponible']) > 0) $total_items++;
    }

    echo json_encode([
        'ok'=>true,
        'stock'=>$rows,
        'totales' => [
            'total_volumen'=>$total_volumen,
            'total_precio'=>$total_precio,
            'total_items'=>$total_items,
            'registros_encontrados'=>count($rows)
        ]
    ]);
    exit;

case 'retirar_stock':
    if (empty($input['producto']) || empty($input['cliente']) || empty($input['cantidad'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error'=>'Faltan datos obligatorios: producto, cliente y cantidad.']);
        exit;
    }
    
    if (!is_numeric($input['cantidad']) || floatval($input['cantidad']) <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error'=>'La cantidad a retirar debe ser un número positivo.']);
        exit;
    }

    // Fecha de salida (opcional, por defecto hoy). No puede ser futura.
    $fecha_error = null;
    $fecha_salida = normalizar_fecha_salida($input['fecha'] ?? date('Y-m-d'), $fecha_error);
    if ($fecha_salida === null) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $fecha_error]);
        exit;
    }
    $fecha_movimiento = fecha_movimiento_sql($fecha_salida);

    $pid = find_id($pdo, 'productos', 'descripcion', $input['producto']);
    $cid = find_id($pdo, 'clientes', 'razon_social', $input['cliente']);
    $lugar_id = !empty($input['lugar']) ? find_id($pdo, 'lugares', 'codigo', $input['lugar']) : null;
    $tercero_id = !empty($input['tercero_id']) ? $input['tercero_id'] : null;

    if (!$pid) { http_response_code(400); echo json_encode(['ok' => false, 'error'=>'Producto no válido']); exit; }
    if (!$cid) { http_response_code(400); echo json_encode(['ok' => false, 'error'=>'Cliente no válido']); exit; }

    $usuario_id = get_api_user_id($pdo);

    $ep_sql_mcp = movimientos_entradas_posteriores_sql('s.id', 'ep');
    $rsv_sql_mcp = movimientos_reservas_sql('s.id', 'pm');
    $query = "SELECT s.*,
                     GREATEST(0, s.cantidad - COALESCE(({$ep_sql_mcp}), 0)) - COALESCE(({$rsv_sql_mcp}), 0) AS cantidad_disponible_fecha
              FROM stock s
              WHERE s.producto_id=? AND s.cliente_id=?";
    $qparams = [$fecha_salida, $pid, $cid];
    if ($lugar_id) {
        $query .= " AND s.lugar_id=?";
        $qparams[] = $lugar_id;
    }
    $query .= " AND s.cantidad > 0 AND s.fecha_ingreso <= ?
        HAVING cantidad_disponible_fecha > 0
        ORDER BY
        CASE WHEN s.fecha_vencimiento IS NULL THEN 1 ELSE 0 END,
        s.fecha_vencimiento ASC,
        s.fecha_ingreso ASC";
    $qparams[] = $fecha_salida;

    $lotes_stmt = $pdo->prepare($query);
    $lotes_stmt->execute($qparams);
    $lotes = $lotes_stmt->fetchAll();

    $restante = floatval($input['cantidad']);
    $detalle_retiro = [];
    $grupo_operacion = generate_grupo_operacion($usuario_id);

    $pdo->beginTransaction();
    try {
        if (empty($lotes) && $restante > 0) {
            throw new Exception('No hay stock disponible para este producto y cliente.');
        }

        $movimiento_id = null;
        foreach ($lotes as $lote) {
            if ($restante <= 0) break;

            $cantidad_a_retirar_de_lote = min(floatval($lote['cantidad_disponible_fecha']), $restante);

            $stmt_insert_movimiento = $pdo->prepare("INSERT INTO movimientos_stock (
                stock_id, producto_id, cliente_id, lugar_id, lote, lote_id,
                fecha_vencimiento, fecha_fabricacion,
                tipo, cantidad, usuario_id, tercero_id, fecha, observaciones, 
                estado, cantidad_revisada, grupo_operacion, fecha_creacion
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'salida', ?, ?, ?, ?, ?, 'pendiente', ?, ?, NOW())");
            
            $stmt_insert_movimiento->execute([
                $lote['id'],
                $lote['producto_id'],
                $lote['cliente_id'],
                $lote['lugar_id'],
                $lote['lote'] ?? '',
                $lote['lote_id'] ?? null,
                $lote['fecha_vencimiento'] ?? null,
                $lote['fecha_fabricacion'] ?? null,
                $cantidad_a_retirar_de_lote,
                $usuario_id,
                $tercero_id,
                $fecha_movimiento,
                $input['motivo'] ?? 'Salida vía API MCP',
                $cantidad_a_retirar_de_lote,
                $grupo_operacion
            ]);

            if (!$movimiento_id) {
                $movimiento_id = $pdo->lastInsertId();
            }

            $detalle_retiro[] = [
                'lote_id' => $lote['id'],
                'lote_original' => $lote['lote'],
                'fecha_vencimiento_lote' => $lote['fecha_vencimiento'],
                'cantidad_retirada_de_lote' => $cantidad_a_retirar_de_lote
            ];
            $restante -= $cantidad_a_retirar_de_lote;
        }

        if ($restante > 0) {
            throw new Exception('No hay suficiente stock disponible. Faltan: ' . $restante);
        }

        // Crear remito si se solicita
        $numero_remito = null;
        if (!empty($input['crear_remito']) && $input['crear_remito'] === true) {
            $numero_remito = generate_numero_remito($pdo);
            $stmt_remito = $pdo->prepare("INSERT INTO remitos (
                numero_remito, grupo_operacion, tercero_id, fecha_emision, 
                condiciones_entrega, estado
            ) VALUES (?, ?, ?, ?, ?, 'borrador')");
            
            $stmt_remito->execute([
                $numero_remito,
                $grupo_operacion,
                $tercero_id,
                $fecha_movimiento,
                $input['condiciones_entrega'] ?? ''
            ]);
        }

        $pdo->commit();
        
        $response = [
            'ok'=>true, 
            'grupo_operacion'=>$grupo_operacion,
            'fecha_salida'=>$fecha_salida,
            'detalle_retiro'=>$detalle_retiro,
            'estado' => 'pendiente',
            'mensaje' => 'Salida registrada. Requiere aprobación.'
        ];
        
        if ($numero_remito) {
            $response['remito'] = $numero_remito;
        }
        
        echo json_encode($response);

    } catch(Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['ok' => false, 'error'=>'No fue posible retirar: '.$e->getMessage()]);
    }
    exit;

case 'entrada_stock':
    foreach (['producto','cliente','cantidad'] as $campo) {
        if (empty($input[$campo])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error'=>"Falta dato obligatorio: $campo"]);
            exit;
        }
    }

    if (!is_numeric($input['cantidad']) || floatval($input['cantidad']) <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error'=>'La cantidad debe ser un número positivo.']);
        exit;
    }

    $pid = find_id($pdo, 'productos', 'descripcion', $input['producto']);
    $cid = find_id($pdo, 'clientes', 'razon_social', $input['cliente']);
    if (!$pid) { http_response_code(400); echo json_encode(['ok' => false, 'error'=>'Producto no encontrado']); exit; }
    if (!$cid) { http_response_code(400); echo json_encode(['ok' => false, 'error'=>'Cliente no encontrado']); exit; }

    $usuario_id = !empty($input['usuario_id']) ? intval($input['usuario_id']) : 1;
    $lugar_id = !empty($input['lugar']) ? find_id($pdo, 'lugares', 'codigo', $input['lugar']) : null;
    $tercero_id = !empty($input['tercero_id']) ? $input['tercero_id'] : null;
    // Fecha real de ingreso: la indicada o la fecha actual
    $fecha_ingreso = !empty($input['fecha_ingreso']) ? trim($input['fecha_ingreso']) : date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_ingreso)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'fecha_ingreso debe tener formato YYYY-MM-DD.']);
        exit;
    }

    $lote_norm = lote_normalizar_codigo($input['lote'] ?? '');
    try {
        [$fecha_venc_norm, $fecha_fab_norm] = lote_validar_fechas(
            $input['fecha_vencimiento'] ?? null,
            $input['fecha_fabricacion'] ?? null
        );
        $ref_lote = lote_validar_consistencia($pdo, (int)$pid, $lote_norm, $fecha_venc_norm, $fecha_fab_norm);
    } catch (Exception $e_lote) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $e_lote->getMessage()]);
        exit;
    }
    $lote_id_ref = $ref_lote['lote_id'] ?? null;

    $pdo->beginTransaction();
    try {
        // El stock NUNCA se escribe directo aquí: se crea un movimiento pendiente
        // y el stock se materializa cuando un supervisor lo aprueba (igual que la web).
        $grupo_operacion = generate_grupo_operacion($usuario_id);
        $stmt2 = $pdo->prepare("INSERT INTO movimientos_stock (
            producto_id, cliente_id, lugar_id, lote, lote_id, fecha_vencimiento, fecha_fabricacion, fecha_ingreso,
            tipo, cantidad, usuario_id, tercero_id, fecha, observaciones,
            estado, grupo_operacion, fecha_creacion
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'entrada', ?, ?, ?, ?, ?, 'pendiente', ?, NOW())");

        $stmt2->execute([
            $pid,
            $cid,
            $lugar_id,
            $lote_norm !== '' ? $lote_norm : null,
            $lote_id_ref,
            $fecha_venc_norm,
            $fecha_fab_norm,
            $fecha_ingreso,
            floatval($input['cantidad']),
            $usuario_id,
            $tercero_id,
            fecha_movimiento_sql($fecha_ingreso),
            $input['observaciones'] ?? 'Entrada vía API MCP',
            $grupo_operacion
        ]);

        // Crear remito si se solicita (dentro de la misma transacción)
        $numero_remito = null;
        if (!empty($input['crear_remito']) && $input['crear_remito'] === true) {
            $numero_remito = generate_numero_remito($pdo);
            $stmt_remito = $pdo->prepare("INSERT INTO remitos (
                numero_remito, grupo_operacion, tercero_id, fecha_emision, 
                condiciones_entrega, estado
            ) VALUES (?, ?, ?, ?, ?, 'borrador')");
            
            $stmt_remito->execute([
                $numero_remito,
                $grupo_operacion,
                $tercero_id,
                fecha_movimiento_sql($fecha_ingreso),
                $input['condiciones_entrega'] ?? ''
            ]);
        }

        $pdo->commit();
        $response = [
            'ok'=>true,
            'grupo_operacion'=>$grupo_operacion,
            'estado' => 'pendiente',
            'mensaje' => 'Entrada registrada como pendiente. El stock se aplicará al aprobarse.'
        ];
        if ($numero_remito) {
            $response['remito'] = $numero_remito;
        }

        echo json_encode($response);

    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['ok' => false, 'error'=>'Error al registrar entrada: ' . $e->getMessage()]);
    }
    exit;

case 'ajustar_stock':
    // Validar campos obligatorios
    $required_fields = ['producto', 'cliente', 'lugar', 'cantidad'];
    foreach ($required_fields as $field) {
        if (!isset($input[$field])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => "Falta dato obligatorio: $field."]);
            exit;
        }
    }

    $cantidad = floatval($input['cantidad']);
    if ($cantidad == 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'La cantidad del ajuste no puede ser cero.']);
        exit;
    }

    // Obtener IDs
    $producto_id = find_id($pdo, 'productos', 'descripcion', $input['producto']);
    $cliente_id = find_id($pdo, 'clientes', 'razon_social', $input['cliente']);
    $lugar_id = find_id($pdo, 'lugares', 'codigo', $input['lugar']);

    if (!$producto_id) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'Producto no encontrado.']); exit; }
    if (!$cliente_id) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'Cliente no encontrado.']); exit; }
    if (!$lugar_id) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'Lugar no encontrado.']); exit; }

    $usuario_id = get_api_user_id($pdo);
    $grupo_operacion = generate_grupo_operacion($usuario_id);
    $observaciones = $input['motivo'] ?? 'Ajuste vía API MCP';

    $pdo->beginTransaction();
    try {
        if ($cantidad < 0) { // --- AJUSTE NEGATIVO ---
            $cantidad_a_ajustar = abs($cantidad);

            // Obtener lotes disponibles con stock real (físico - pendiente)
            $stmt_lotes = $pdo->prepare("
                SELECT s.id, s.lote,
                       s.cantidad - COALESCE((
                           SELECT SUM(COALESCE(ms.cantidad_revisada, ms.cantidad))
                           FROM movimientos_stock ms
                           WHERE ms.stock_id = s.id AND ms.estado IN ('pendiente', 'revisado_operario')
                             AND " . movimientos_signo_sql('ms') . " = -1
                       ), 0) AS cantidad_disponible
                FROM stock s 
                WHERE s.producto_id = ? AND s.cliente_id = ? AND s.lugar_id = ? AND s.cantidad > 0
                HAVING cantidad_disponible > 0
                ORDER BY CASE WHEN s.fecha_vencimiento IS NULL THEN 1 ELSE 0 END, s.fecha_vencimiento ASC, s.fecha_ingreso ASC
            ");
            $stmt_lotes->execute([$producto_id, $cliente_id, $lugar_id]);
            $lotes_disponibles = $stmt_lotes->fetchAll(PDO::FETCH_ASSOC);

            $stock_total_disponible = array_sum(array_column($lotes_disponibles, 'cantidad_disponible'));

            if ($stock_total_disponible < $cantidad_a_ajustar) {
                throw new Exception("Stock insuficiente para el ajuste negativo. Disponible: {$stock_total_disponible}, Solicitado: {$cantidad_a_ajustar}");
            }

            // Distribuir ajuste negativo entre los lotes (FEFO)
            $cantidad_restante = $cantidad_a_ajustar;
            foreach ($lotes_disponibles as $lote) {
                if ($cantidad_restante <= 0) break;

                $cantidad_del_lote = min($cantidad_restante, $lote['cantidad_disponible']);

                $stmt_mov = $pdo->prepare("
                    INSERT INTO movimientos_stock (producto_id, cliente_id, lugar_id, stock_id, tipo, cantidad, usuario_id, observaciones, estado, fecha_creacion, grupo_operacion)
                    VALUES (?, ?, ?, ?, 'ajuste', ?, ?, ?, 'pendiente', NOW(), ?)
                ");
                // Guardamos la cantidad como negativa para el ajuste
                $stmt_mov->execute([$producto_id, $cliente_id, $lugar_id, $lote['id'], -$cantidad_del_lote, $usuario_id, $observaciones, $grupo_operacion]);
                
                $cantidad_restante -= $cantidad_del_lote;
            }

        } else { // --- AJUSTE POSITIVO ---
            // Para ajustes positivos, no se asocia a un stock_id existente.
            // El supervisor creará el nuevo lote al aprobar.
            $stmt_mov = $pdo->prepare("
                INSERT INTO movimientos_stock (producto_id, cliente_id, lugar_id, stock_id, tipo, cantidad, usuario_id, observaciones, estado, fecha_creacion, grupo_operacion)
                VALUES (?, ?, ?, NULL, 'ajuste', ?, ?, ?, 'pendiente', NOW(), ?)
            ");
            $stmt_mov->execute([$producto_id, $cliente_id, $lugar_id, $cantidad, $usuario_id, $observaciones, $grupo_operacion]);
        }

        $pdo->commit();
        echo json_encode([
            'ok' => true,
            'mensaje' => 'Ajuste de stock registrado. Requiere aprobación.',
            'grupo_operacion' => $grupo_operacion,
            'cantidad_ajustada' => $cantidad
        ]);

    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'No fue posible registrar el ajuste: ' . $e->getMessage()]);
    }
    exit;

case 'transferir_stock':
    // Validar campos obligatorios
    $required_fields = ['producto', 'cliente', 'cantidad', 'lugar_origen', 'lugar_destino'];
    foreach ($required_fields as $field) {
        if (empty($input[$field])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => "Falta dato obligatorio: $field."]);
            exit;
        }
    }

    // Validar cantidad
    $cantidad_a_transferir = floatval($input['cantidad']);
    if ($cantidad_a_transferir <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'La cantidad a transferir debe ser un número positivo.']);
        exit;
    }

    // Obtener IDs
    $producto_id = find_id($pdo, 'productos', 'descripcion', $input['producto']);
    $cliente_id = find_id($pdo, 'clientes', 'razon_social', $input['cliente']);
    $lugar_origen_id = find_id($pdo, 'lugares', 'codigo', $input['lugar_origen']);
    $lugar_destino_id = find_id($pdo, 'lugares', 'codigo', $input['lugar_destino']);

    // Validar IDs
    if (!$producto_id) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'Producto no encontrado.']); exit; }
    if (!$cliente_id) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'Cliente no encontrado.']); exit; }
    if (!$lugar_origen_id) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'Lugar de origen no encontrado.']); exit; }
    if (!$lugar_destino_id) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'Lugar de destino no encontrado.']); exit; }

    if ($lugar_origen_id === $lugar_destino_id) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'El lugar de origen y destino no pueden ser el mismo.']);
        exit;
    }

    $usuario_id = get_api_user_id($pdo);
    $grupo_operacion = generate_grupo_operacion($usuario_id);
    $observaciones = $input['observaciones'] ?? 'Transferencia vía API MCP';

    $pdo->beginTransaction();
    try {
        // 1. Verificar stock disponible en origen (FEFO)
        $stmt_lotes = $pdo->prepare("
            SELECT s.id, s.lote, s.lote_id, s.fecha_vencimiento, s.fecha_fabricacion, s.fecha_ingreso,
                   s.cantidad - COALESCE((
                       SELECT SUM(COALESCE(ms.cantidad_revisada, ms.cantidad))
                       FROM movimientos_stock ms
                       WHERE ms.stock_id = s.id AND ms.estado IN ('pendiente', 'revisado_operario')
                         AND " . movimientos_signo_sql('ms') . " = -1
                   ), 0) AS cantidad_disponible
            FROM stock s 
            WHERE s.producto_id = ? AND s.cliente_id = ? AND s.lugar_id = ? AND s.cantidad > 0
            HAVING cantidad_disponible > 0
            ORDER BY CASE WHEN s.fecha_vencimiento IS NULL THEN 1 ELSE 0 END, s.fecha_vencimiento ASC, s.fecha_ingreso ASC
        ");
        $stmt_lotes->execute([$producto_id, $cliente_id, $lugar_origen_id]);
        $lotes_disponibles = $stmt_lotes->fetchAll(PDO::FETCH_ASSOC);

        $stock_total_disponible = array_sum(array_column($lotes_disponibles, 'cantidad_disponible'));

        if ($stock_total_disponible < $cantidad_a_transferir) {
            throw new Exception("Stock insuficiente en origen. Disponible: {$stock_total_disponible}, Solicitado: {$cantidad_a_transferir}");
        }

        // 2. Crear movimientos de transferencia pendientes
        $cantidad_restante = $cantidad_a_transferir;
        foreach ($lotes_disponibles as $lote) {
            if ($cantidad_restante <= 0) break;

            $cantidad_del_lote = min($cantidad_restante, $lote['cantidad_disponible']);

            // Movimiento de SALIDA del origen
            $stmt_salida = $pdo->prepare("
                INSERT INTO movimientos_stock (producto_id, cliente_id, lugar_id, stock_id, lote, lote_id, tipo, cantidad, usuario_id, observaciones, estado, fecha_creacion, grupo_operacion)
                VALUES (?, ?, ?, ?, ?, ?, 'transferencia', ?, ?, ?, 'pendiente', NOW(), ?)
            ");
            $stmt_salida->execute([$producto_id, $cliente_id, $lugar_origen_id, $lote['id'], $lote['lote'], $lote['lote_id'] ?? null, -$cantidad_del_lote, $usuario_id, $observaciones . " (Salida de {$input['lugar_origen']})", $grupo_operacion]);

            // Movimiento de ENTRADA al destino (conserva lote, vencimiento, fabricación y fecha de ingreso original)
            $stmt_entrada = $pdo->prepare("
                INSERT INTO movimientos_stock (producto_id, cliente_id, lugar_id, lote, lote_id, fecha_vencimiento, fecha_fabricacion, fecha_ingreso, tipo, cantidad, usuario_id, observaciones, estado, fecha_creacion, grupo_operacion)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'transferencia', ?, ?, ?, 'pendiente', NOW(), ?)
            ");
            $stmt_entrada->execute([
                $producto_id, $cliente_id, $lugar_destino_id,
                $lote['lote'], $lote['lote_id'] ?? null,
                $lote['fecha_vencimiento'], $lote['fecha_fabricacion'] ?? null, $lote['fecha_ingreso'] ?? null,
                $cantidad_del_lote, $usuario_id, $observaciones . " (Entrada a {$input['lugar_destino']})", $grupo_operacion
            ]);

            $cantidad_restante -= $cantidad_del_lote;
        }

        $pdo->commit();
        echo json_encode(['ok' => true, 'mensaje' => 'Transferencia registrada. Requiere aprobación.', 'grupo_operacion' => $grupo_operacion]);

    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'No fue posible registrar la transferencia: ' . $e->getMessage()]);
    }
    exit;

case 'obtener_estado_movimiento':
    if (empty($input['grupo_operacion'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Se requiere el parámetro "grupo_operacion".']);
        exit;
    }

    $grupo_operacion = $input['grupo_operacion'];

    try {
        $stmt = $pdo->prepare("
            SELECT 
                m.id,
                m.tipo,
                m.cantidad,
                m.cantidad_revisada,
                m.estado,
                m.fecha_creacion,
                m.fecha_revision_operario,
                m.fecha_aprobacion,
                m.comentario_supervisor,
                p.descripcion as producto
            FROM movimientos_stock m
            LEFT JOIN productos p ON m.producto_id = p.id
            WHERE m.grupo_operacion = ?
            ORDER BY m.id ASC
        ");
        $stmt->execute([$grupo_operacion]);
        $movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($movimientos)) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'No se encontraron movimientos para el grupo de operación especificado.']);
            exit;
        }

        $estados = array_unique(array_column($movimientos, 'estado'));
        $estado_general = (count($estados) === 1) ? $estados[0] : 'multiple';

        echo json_encode([
            'ok' => true,
            'grupo_operacion' => $grupo_operacion,
            'estado_general' => $estado_general,
            'movimientos' => $movimientos
        ]);

    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Error en la base de datos: ' . $e->getMessage()]);
    }
    exit;

case 'listar_terceros':
    $where = [];
    $params = [];
    
    if (!empty($input['cliente'])) {
        $cid = find_id($pdo, 'clientes', 'razon_social', $input['cliente']);
        if ($cid) {
            $where[] = "t.cliente_id = ?";
            $params[] = $cid;
        }
    }
    
    $sql = "SELECT t.*, c.razon_social as cliente 
            FROM terceros t 
            LEFT JOIN clientes c ON t.cliente_id = c.id " .
            ($where ? "WHERE " . implode(' AND ', $where) : "") .
            " ORDER BY t.nombre, t.apellido";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['ok'=>true, 'terceros'=>$rows]);
    exit;

case 'crear_tercero':
    $required = ['id', 'nombre', 'apellido', 'cliente'];
    foreach ($required as $field) {
        if (empty($input[$field])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error'=>"Campo obligatorio faltante: $field"]);
            exit;
        }
    }
    
    $cid = find_id($pdo, 'clientes', 'razon_social', $input['cliente']);
    if (!$cid) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error'=>'Cliente no encontrado']);
        exit;
    }
    
    try {
        $stmt = $pdo->prepare("INSERT INTO terceros (id, nombre, apellido, email, celular, cliente_id) 
                              VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $input['id'],
            $input['nombre'],
            $input['apellido'],
            $input['email'] ?? '',
            $input['celular'] ?? '',
            $cid
        ]);
        
        echo json_encode(['ok'=>true, 'mensaje'=>'Tercero creado exitosamente']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error'=>'Error al crear tercero: ' . $e->getMessage()]);
    }
    exit;

case 'listar_remitos':
    $where = [];
    $params = [];
    
    if (!empty($input['estado'])) {
        $where[] = "r.estado = ?";
        $params[] = $input['estado'];
    }
    if (!empty($input['tercero_id'])) {
        $where[] = "r.tercero_id = ?";
        $params[] = $input['tercero_id'];
    }
    
    $sql = "SELECT r.*, 
                   t.nombre as tercero_nombre, 
                   t.apellido as tercero_apellido,
                   (SELECT m.tipo FROM movimientos_stock m WHERE m.grupo_operacion = r.grupo_operacion LIMIT 1) as tipo_movimiento,
                   (SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad)) FROM movimientos_stock m WHERE m.grupo_operacion = r.grupo_operacion) as cantidad_total
            FROM remitos r
            LEFT JOIN terceros t ON r.tercero_id = t.id " .
            ($where ? "WHERE " . implode(' AND ', $where) : "") .
            " ORDER BY r.fecha_emision DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['ok'=>true, 'remitos'=>$rows]);
    exit;

case 'crear_remito':
    $grupo_operacion = $input['grupo_operacion'] ?? null;
    if (!$grupo_operacion && !empty($input['movimiento_id'])) {
        $stmt_mov = $pdo->prepare("SELECT grupo_operacion FROM movimientos_stock WHERE id = ?");
        $stmt_mov->execute([$input['movimiento_id']]);
        $grupo_operacion = $stmt_mov->fetchColumn();
    }
    
    if (empty($grupo_operacion)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error'=>"Campo obligatorio: grupo_operacion o movimiento_id válido"]);
        exit;
    }
    
    try {
        $numero_remito = generate_numero_remito($pdo);
        
        $stmt = $pdo->prepare("INSERT INTO remitos (
            numero_remito, grupo_operacion, tercero_id, fecha_emision, 
            condiciones_entrega, estado
        ) VALUES (?, ?, ?, NOW(), ?, 'borrador')");
        
        $stmt->execute([
            $numero_remito,
            $grupo_operacion,
            $input['tercero_id'] ?? null,
            $input['condiciones_entrega'] ?? ''
        ]);
        
        echo json_encode([
            'ok'=>true, 
            'numero_remito'=>$numero_remito,
            'grupo_operacion'=>$grupo_operacion,
            'mensaje'=>'Remito creado exitosamente'
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error'=>'Error al crear remito: ' . $e->getMessage()]);
    }
    exit;

case 'listar_movimientos':
    $where = [];
    $params = [];
    
    if (!empty($input['estado'])) {
        $where[] = "m.estado = ?";
        $params[] = $input['estado'];
    }
    if (!empty($input['tipo'])) {
        $where[] = "m.tipo = ?";
        $params[] = $input['tipo'];
    }
    if (!empty($input['cliente'])) {
        $cid = find_id($pdo, 'clientes', 'razon_social', $input['cliente']);
        if ($cid) {
            $where[] = "s.cliente_id = ?";
            $params[] = $cid;
        }
    }
    
    $sql = "SELECT m.*, 
                   p.descripcion as producto,
                   c.razon_social as cliente,
                   t.nombre as tercero_nombre,
                   t.apellido as tercero_apellido,
                   u.nombre as usuario_nombre,
                   r.numero_remito
            FROM movimientos_stock m
            LEFT JOIN stock s ON m.stock_id = s.id
            LEFT JOIN productos p ON s.producto_id = p.id
            LEFT JOIN clientes c ON s.cliente_id = c.id
            LEFT JOIN terceros t ON m.tercero_id = t.id
            LEFT JOIN usuarios u ON m.usuario_id = u.id
            LEFT JOIN remitos r ON m.grupo_operacion = r.grupo_operacion " .
            ($where ? "WHERE " . implode(' AND ', $where) : "") .
            " ORDER BY m.fecha DESC LIMIT 50";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['ok'=>true, 'movimientos'=>$rows]);
    exit;

case 'aprobar_movimiento':
    if (empty($input['movimiento_id'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error'=>'Se requiere movimiento_id']);
        exit;
    }
    
    $pdo->beginTransaction();
    try {
        $mov_stmt = $pdo->prepare("SELECT * FROM movimientos_stock WHERE id = ? FOR UPDATE");
        $mov_stmt->execute([$input['movimiento_id']]);
        $movimiento = $mov_stmt->fetch();

        $stmt = $pdo->prepare("UPDATE movimientos_stock
                              SET estado = 'aprobado',
                                  fecha_aprobacion = NOW(),
                                  comentario_supervisor = ?
                              WHERE id = ? AND estado IN ('pendiente', 'revisado_operario')");
        $stmt->execute([
            $input['comentario'] ?? 'Aprobado vía API',
            $input['movimiento_id']
        ]);

        if ($stmt->rowCount() === 0) {
            throw new Exception('Movimiento no encontrado o ya procesado');
        }

        if ($movimiento) {
            // Magnitud siempre positiva (compatibilidad con ajustes legacy con signo)
            $cantidad = abs(floatval($movimiento['cantidad_revisada'] ?? $movimiento['cantidad']));
            $direccion = movimiento_direccion($movimiento);

            if ($direccion === -1) {
                // RESTA: validar disponible y descontar del lote asignado
                if (!$movimiento['stock_id']) {
                    throw new Exception('El movimiento no tiene lote asignado; apruébelo desde el panel de supervisión.');
                }
                $signo_chk = movimientos_signo_sql('rm');
                $chk = $pdo->prepare("
                    SELECT s.cantidad - COALESCE((
                        SELECT SUM(COALESCE(rm.cantidad_revisada, rm.cantidad))
                        FROM movimientos_stock rm
                        WHERE rm.stock_id = s.id AND rm.estado IN ('pendiente','revisado_operario')
                          AND rm.id != ?
                          AND {$signo_chk} = -1
                    ), 0)
                    FROM stock s WHERE s.id = ?
                    FOR UPDATE
                ");
                $chk->execute([$input['movimiento_id'], $movimiento['stock_id']]);
                $disponible = floatval($chk->fetchColumn() ?: 0);
                if ($cantidad > $disponible) {
                    throw new Exception("Stock insuficiente. Disponible: {$disponible}, Solicitado: {$cantidad}");
                }
                $pdo->prepare("UPDATE stock SET cantidad = cantidad - ? WHERE id = ?")
                    ->execute([$cantidad, $movimiento['stock_id']]);
                $pdo->prepare("UPDATE movimientos_stock SET cantidad_revisada = ? WHERE id = ?")
                    ->execute([$cantidad, $input['movimiento_id']]);
            } else {
                // Completar metadatos desde stock si el movimiento legacy solo tenía stock_id
                if (!empty($movimiento['stock_id']) && (empty($movimiento['producto_id']) || empty($movimiento['cliente_id']) || empty($movimiento['lugar_id']))) {
                    $st_ref = $pdo->prepare("SELECT producto_id, cliente_id, lugar_id, lote, lote_id, fecha_vencimiento, fecha_fabricacion FROM stock WHERE id = ?");
                    $st_ref->execute([$movimiento['stock_id']]);
                    $sr = $st_ref->fetch(PDO::FETCH_ASSOC);
                    if ($sr) {
                        $movimiento['producto_id']       = $movimiento['producto_id'] ?: $sr['producto_id'];
                        $movimiento['cliente_id']        = $movimiento['cliente_id'] ?: $sr['cliente_id'];
                        $movimiento['lugar_id']          = $movimiento['lugar_id'] ?: $sr['lugar_id'];
                        $movimiento['lote']              = ($movimiento['lote'] !== null && $movimiento['lote'] !== '') ? $movimiento['lote'] : $sr['lote'];
                        $movimiento['fecha_vencimiento'] = $movimiento['fecha_vencimiento'] ?: $sr['fecha_vencimiento'];
                        $movimiento['fecha_fabricacion'] = $movimiento['fecha_fabricacion'] ?: $sr['fecha_fabricacion'];
                    }
                }
                // SUMA: validar contra maestro `lotes` (inmutable) y fusionar/crear stock destino
                $lote_buscar = lote_normalizar_codigo($movimiento['lote'] ?? '');
                [$fecha_venc_final, $fecha_fab_final] = lote_validar_fechas(
                    $movimiento['fecha_vencimiento'] ?? null,
                    $movimiento['fecha_fabricacion'] ?? null
                );

                $lote_maestro = lote_obtener_o_crear(
                    $pdo,
                    (int)$movimiento['producto_id'],
                    (int)$movimiento['cliente_id'],
                    $lote_buscar,
                    $fecha_venc_final,
                    $fecha_fab_final
                );
                $lote_id_final = $lote_maestro ? (int)$lote_maestro['id'] : null;

                $sel = $pdo->prepare("SELECT id, cantidad FROM stock
                                      WHERE producto_id=? AND cliente_id=? AND lugar_id=? AND lote=?
                                      FOR UPDATE");
                $sel->execute([$movimiento['producto_id'], $movimiento['cliente_id'], $movimiento['lugar_id'], $lote_buscar]);
                $existente = $sel->fetch();

                $fecha_ing_mov = !empty($movimiento['fecha_ingreso']) ? $movimiento['fecha_ingreso'] : date('Y-m-d');

                if ($existente) {
                    // Preserva fecha_ingreso, fecha_vencimiento y fecha_fabricacion originales
                    $pdo->prepare("UPDATE stock SET cantidad = cantidad + ?, lote_id = COALESCE(lote_id, ?) WHERE id = ?")
                        ->execute([$cantidad, $lote_id_final, $existente['id']]);
                    $stock_final = $existente['id'];
                } else {
                    $ins = $pdo->prepare("INSERT INTO stock
                        (producto_id, cliente_id, lugar_id, lote, lote_id, fecha_vencimiento, fecha_fabricacion, fecha_ingreso, cantidad)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $ins->execute([
                        $movimiento['producto_id'], $movimiento['cliente_id'], $movimiento['lugar_id'],
                        $lote_buscar, $lote_id_final, $fecha_venc_final, $fecha_fab_final,
                        $fecha_ing_mov,
                        $cantidad
                    ]);
                    $stock_final = $pdo->lastInsertId();
                }

                $fecha_mov_sql = ($movimiento['tipo'] === 'entrada')
                    ? fecha_movimiento_sql($fecha_ing_mov)
                    : $movimiento['fecha'];

                $pdo->prepare("UPDATE movimientos_stock SET stock_id = ?, lote_id = COALESCE(?, lote_id), cantidad_revisada = ?, fecha = ? WHERE id = ?")
                    ->execute([$stock_final, $lote_id_final, $cantidad, $fecha_mov_sql, $input['movimiento_id']]);
            }

            // Si pertenece a un grupo y ya no quedan movimientos pendientes/revisados, pasar remito a 'emitido'
            if (!empty($movimiento['grupo_operacion'])) {
                sincronizar_estado_grupo_operacion($pdo, (string)$movimiento['grupo_operacion']);
            }
        }

        $pdo->commit();
        echo json_encode(['ok'=>true, 'mensaje'=>'Movimiento aprobado']);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error en aprobar_movimiento (MCP API): " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;

case 'rechazar_movimiento':
    $mov_id_rej = !empty($input['movimiento_id']) ? (int)$input['movimiento_id'] : 0;
    $grp_rej    = !empty($input['grupo_operacion']) ? trim((string)$input['grupo_operacion']) : '';
    if ($mov_id_rej <= 0 && $grp_rej === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Se requiere movimiento_id o grupo_operacion']);
        exit;
    }

    try {
        asegurar_permisos_movimientos($pdo);
        $pdo->beginTransaction();

        if ($grp_rej !== '') {
            $stmt_chk = $pdo->prepare("SELECT id, estado, grupo_operacion FROM movimientos_stock WHERE grupo_operacion = ? FOR UPDATE");
            $stmt_chk->execute([$grp_rej]);
        } else {
            $stmt_chk = $pdo->prepare("SELECT id, estado, grupo_operacion FROM movimientos_stock WHERE id = ? FOR UPDATE");
            $stmt_chk->execute([$mov_id_rej]);
        }
        $filas_rej = $stmt_chk->fetchAll(PDO::FETCH_ASSOC);

        $activos_rej = array_values(array_filter(
            $filas_rej,
            static fn($r) => in_array($r['estado'], ['pendiente', 'revisado_operario', 'backorder'], true)
        ));
        $tiene_aprobados = array_filter($filas_rej, static fn($r) => $r['estado'] === 'aprobado');

        if (empty($filas_rej) || empty($activos_rej) || ($grp_rej !== '' && !empty($tiene_aprobados))) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Movimiento no encontrado o ya procesado']);
            exit;
        }

        $usuario_api_id = !empty($input['usuario_id'])
            ? (int)$input['usuario_id']
            : (int)($pdo->query("SELECT id FROM usuarios ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);
        $motivo_rej = trim((string)($input['motivo'] ?? '')) ?: 'Rechazado vía API';
        $ids_a_rechazar = array_map(static fn($r) => (int)$r['id'], $activos_rej);

        cancelar_operacion_stock(
            $pdo,
            $grp_rej !== '' ? $grp_rej : null,
            $usuario_api_id,
            $motivo_rej,
            $grp_rej === '' ? $mov_id_rej : null,
            $grp_rej !== '' ? $ids_a_rechazar : null
        );

        $pdo->commit();
        echo json_encode(['ok' => true, 'mensaje' => 'Movimiento rechazado']);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Error al rechazar: ' . $e->getMessage()]);
    }
    exit;

case 'reporte_mayores':
    $fecha_desde = $input['fecha_desde'] ?? date('Y-m-01');
    $fecha_hasta = $input['fecha_hasta'] ?? date('Y-m-d');
    
    $where = ["m.fecha BETWEEN ? AND ?"];
    $params = [$fecha_desde . ' 00:00:00', $fecha_hasta . ' 23:59:59'];
    
    if (!empty($input['cliente'])) {
        $cid = find_id($pdo, 'clientes', 'razon_social', $input['cliente']);
        if ($cid) {
            $where[] = "s.cliente_id = ?";
            $params[] = $cid;
        }
    }
    
    $sql = "SELECT m.*, 
                   p.descripcion as producto,
                   c.razon_social as cliente,
                   t.nombre as tercero_nombre,
                   t.apellido as tercero_apellido,
                   r.numero_remito
            FROM movimientos_stock m
            LEFT JOIN stock s ON m.stock_id = s.id
            LEFT JOIN productos p ON s.producto_id = p.id
            LEFT JOIN clientes c ON s.cliente_id = c.id
            LEFT JOIN terceros t ON m.tercero_id = t.id
            LEFT JOIN remitos r ON m.grupo_operacion = r.grupo_operacion
            WHERE " . implode(' AND ', $where) . "
                AND m.estado = 'aprobado'
            ORDER BY c.razon_social, p.descripcion, m.fecha ASC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode([
        'ok'=>true,
        'periodo' => ['desde' => $fecha_desde, 'hasta' => $fecha_hasta],
        'movimientos'=>$movimientos,
        'total_movimientos'=>count($movimientos)
    ]);
    exit;

case 'listar_clientes':
    try {
        $rows = $pdo->query("SELECT id, razon_social, nombre_fantasia, contacto_nombre, contacto_telefono, email FROM clientes ORDER BY razon_social")->fetchAll(PDO::FETCH_ASSOC);
        $response = ['ok'=>true, 'clientes'=>$rows];
        echo json_encode($response);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error'=>'Error al consultar clientes: ' . $e->getMessage()]);
    }
    exit;

case 'listar_productos':
    try {
        $rows = $pdo->query("SELECT id, descripcion, codigo, precio, volumen FROM productos ORDER BY descripcion")->fetchAll(PDO::FETCH_ASSOC);
        $response = ['ok'=>true, 'productos'=>$rows];
        echo json_encode($response);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error'=>'Error al consultar productos: ' . $e->getMessage()]);
    }
    exit;

default:
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'error'=>'Herramienta no soportada',
        'herramienta_solicitada'=>$tool,
        'herramientas_disponibles' => [
            'listar_stock', 'retirar_stock', 'entrada_stock', 'listar_clientes', 'listar_productos',
            'ajustar_stock', 'transferir_stock', 'obtener_estado_movimiento', 'listar_terceros', 'crear_tercero', 'listar_remitos', 'crear_remito', 'listar_movimientos',
            'aprobar_movimiento', 'rechazar_movimiento', 'reporte_mayores'
        ],
        'metodos_autenticacion' => [
            'Authorization: Bearer TOKEN',
            'X-API-Key: TOKEN', 
            'Body JSON: {"api_key": "TOKEN"}',
            'Query param: ?api_key=TOKEN'
        ]
    ]);
    exit;
}
?>
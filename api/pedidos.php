<?php
/**
 * API de pedidos: permite crear salidas pendientes desde JSON o subiendo un XLSX.
 *
 * POST /api/pedidos.php
 *   Headers: Authorization: Bearer <token> | X-API-Key: <token>
 *
 *   JSON:
 *   {
 *     "cliente": "FUXION URUGUAY S.A.S.",   // o "cliente_id": 5
 *     "lugar": "23445",                       // opcional (código)
 *     "dry_run": false,
 *     "pedidos": [
 *       {
 *         "orderid": "19554187",
 *         "fecha": "17/11/2026",
 *         "destinatario": "Maria ...",
 *         "telefono": "099834182",
 *         "email": "...",
 *         "direccion": "Blas Coronel 1597",
 *         "instrucciones": "Casa verde",
 *         "departamento": "Cerro Largo",
 *         "lineas": [{"codigo": "149289", "cantidad": 1}]
 *       }
 *     ]
 *   }
 *
 *   Multipart: archivo=<XLSX>, cliente/cliente_id, lugar, dry_run
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/pedidos_service.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

function pedidos_api_responder(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function pedidos_api_token_valido(PDO $pdo, array $input): bool
{
    $stmt = $pdo->query("SELECT valor FROM configuracion WHERE clave IN ('api_token_1','api_token_2')");
    $validos = array_filter($stmt->fetchAll(PDO::FETCH_COLUMN));
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $token = '';

    if (!empty($headers['Authorization']) && preg_match('/Bearer\s+(.+)/i', $headers['Authorization'], $m)) {
        $token = trim($m[1]);
    }
    if ($token === '' && !empty($headers['X-API-Key'])) {
        $token = trim($headers['X-API-Key']);
    }
    if ($token === '' && !empty($_POST['api_key'])) {
        $token = trim((string) $_POST['api_key']);
    }
    if ($token === '' && !empty($input['api_key'])) {
        $token = trim((string) $input['api_key']);
    }

    return $token !== '' && in_array($token, $validos, true);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    pedidos_api_responder(['ok' => false, 'error' => 'Método no permitido. Usá POST.'], 405);
}

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '[]', true);
if (!is_array($input)) {
    $input = [];
}

if (!pedidos_api_token_valido($pdo, $input)) {
    pedidos_api_responder(['ok' => false, 'error' => 'Token inválido o no proporcionado.'], 401);
}

pedidos_asegurar_tablas($pdo);

try {
    // ---- Cliente ----
    $clienteId = 0;
    if (!empty($input['cliente_id'])) {
        $clienteId = (int) $input['cliente_id'];
    } elseif (!empty($input['cliente'])) {
        $stmt = $pdo->prepare("SELECT id FROM clientes WHERE razon_social = ? LIMIT 1");
        $stmt->execute([trim((string) $input['cliente'])]);
        $clienteId = (int) ($stmt->fetchColumn() ?: 0);
    } elseif (!empty($_POST['cliente_id'])) {
        $clienteId = (int) $_POST['cliente_id'];
    } elseif (!empty($_POST['cliente'])) {
        $stmt = $pdo->prepare("SELECT id FROM clientes WHERE razon_social = ? LIMIT 1");
        $stmt->execute([trim((string) $_POST['cliente'])]);
        $clienteId = (int) ($stmt->fetchColumn() ?: 0);
    } else {
        $fuxion = pedidos_cliente_fuxion($pdo);
        $clienteId = (int) ($fuxion['id'] ?? 0);
    }

    if ($clienteId <= 0) {
        pedidos_api_responder(['ok' => false, 'error' => 'Cliente no encontrado. Indicá "cliente" o "cliente_id".'], 400);
    }

    // ---- Lugar ----
    $lugarId = 0;
    $lugarCodigo = trim((string) ($input['lugar'] ?? $_POST['lugar'] ?? ''));
    if ($lugarCodigo !== '') {
        $stmt = $pdo->prepare("SELECT id FROM lugares WHERE codigo = ? LIMIT 1");
        $stmt->execute([$lugarCodigo]);
        $lugarId = (int) ($stmt->fetchColumn() ?: 0);
    }
    if ($lugarId <= 0) {
        $sug = pedidos_lugar_sugerido($pdo, $clienteId);
        $lugarId = (int) ($sug['lugar_id'] ?? 0);
    }
    if ($lugarId <= 0) {
        pedidos_api_responder(['ok' => false, 'error' => 'No hay un lugar de picking disponible.'], 400);
    }

    $dryRun = filter_var($input['dry_run'] ?? $_POST['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $usuarioId = !empty($input['usuario_id']) ? (int) $input['usuario_id'] : 1;
    $archivoNombre = '';
    $hash = '';
    $filas = 0;

    // ---- Origen: XLSX multipart o JSON ----
    if (!empty($_FILES['archivo']['tmp_name'])) {
        if (($_FILES['archivo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            pedidos_api_responder(['ok' => false, 'error' => 'Error al subir el archivo.'], 400);
        }
        if (strtolower(pathinfo($_FILES['archivo']['name'] ?? '', PATHINFO_EXTENSION)) !== 'xlsx') {
            pedidos_api_responder(['ok' => false, 'error' => 'El archivo debe ser .xlsx.'], 400);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'ped_') . '.xlsx';
        if (!move_uploaded_file($_FILES['archivo']['tmp_name'], $tmp)) {
            pedidos_api_responder(['ok' => false, 'error' => 'No se pudo procesar el archivo.'], 500);
        }
        $archivoNombre = $_FILES['archivo']['name'];
        $hash = hash_file('sha256', $tmp);
        $lectura = pedidos_leer_archivo($tmp);
        @unlink($tmp);
        $pedidos = $lectura['pedidos'];
        $erroresLectura = $lectura['errores'];
        $avisosLectura = $lectura['avisos'] ?? [];
    } else {
        $items = $input['pedidos'] ?? null;
        if ($items === null && !empty($input['orderid'])) {
            $items = [$input];
        }
        if (!is_array($items) || !$items) {
            pedidos_api_responder([
                'ok' => false,
                'error' => 'Enviá "pedidos" (array) o un archivo XLSX en el campo "archivo".',
            ], 400);
        }

        $filasCanon = [];
        $n = 0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $n++;
            $orderid = trim((string) ($item['orderid'] ?? ''));
            $dir = trim((string) ($item['direccion'] ?? ''));
            if (!empty($item['instrucciones'])) {
                $dir .= '|' . trim((string) $item['instrucciones']);
            }
            if (!empty($item['departamento'])) {
                $dir .= ' / ' . trim((string) $item['departamento']);
            }
            $lineas = $item['lineas'] ?? [];
            if (!$lineas) {
                $filasCanon[] = [
                    '_fila' => $n, 'orderid' => $orderid, 'fecha' => (string) ($item['fecha'] ?? ''),
                    'codigo' => '', 'cantidad' => '0', 'direccion' => $dir,
                    'nombre' => (string) ($item['destinatario'] ?? $item['nombre'] ?? ''),
                    'telefono' => (string) ($item['telefono'] ?? ''),
                    'email' => (string) ($item['email'] ?? ''),
                ];
            }
            foreach ($lineas as $linea) {
                if (!is_array($linea)) {
                    continue;
                }
                $filasCanon[] = [
                    '_fila' => $n,
                    'orderid' => $orderid,
                    'fecha' => (string) ($item['fecha'] ?? ''),
                    'codigo' => trim((string) ($linea['codigo'] ?? $linea['codigoProducto'] ?? '')),
                    'cantidad' => (string) ($linea['cantidad'] ?? ''),
                    'direccion' => $dir,
                    'nombre' => (string) ($item['destinatario'] ?? $item['nombre'] ?? ''),
                    'telefono' => (string) ($item['telefono'] ?? ''),
                    'email' => (string) ($item['email'] ?? ''),
                ];
            }
        }
        $filas = count($filasCanon);
        $norm = pedidos_normalizar($filasCanon);
        $pedidos = $norm['pedidos'];
        $erroresLectura = $norm['errores'];
        $avisosLectura = $norm['avisos'];
    }

    if (!$pedidos) {
        pedidos_api_responder([
            'ok' => false,
            'error' => 'No se encontraron pedidos válidos.',
            'errores' => $erroresLectura,
        ], 400);
    }

    if ($dryRun) {
        $plan = pedidos_previsualizar($pdo, $pedidos, $clienteId, $lugarId);
        $plan['errores'] = array_merge($erroresLectura, $plan['errores']);
        $plan['avisos'] = array_merge($avisosLectura, $plan['avisos']);
        pedidos_api_responder([
            'ok' => empty($plan['errores']),
            'dry_run' => true,
            'resumen' => $plan['resumen'],
            'errores' => $plan['errores'],
            'avisos' => $plan['avisos'],
            'pedidos' => array_map(static function ($p) {
                return [
                    'orderid' => $p['orderid'],
                    'omitido' => !empty($p['omitido']),
                    'motivo' => $p['motivo_omitido'] ?? '',
                    'faltantes' => $p['faltantes'] ?? [],
                ];
            }, $plan['pedidos']),
        ]);
    }

    $resultado = pedidos_importar($pdo, $pedidos, $clienteId, $lugarId, $usuarioId, $archivoNombre, $hash, $filas ?: count($pedidos));
    if (empty($resultado['ok'])) {
        pedidos_api_responder([
            'ok' => false,
            'error' => $resultado['error'] ?? 'No se pudo importar.',
            'errores' => $erroresLectura,
            'plan' => isset($resultado['plan']) ? $resultado['plan']['errores'] ?? [] : [],
        ], 422);
    }

    $resultado['avisos'] = array_merge($avisosLectura, $resultado['avisos'] ?? []);
    pedidos_api_responder($resultado);
} catch (Throwable $e) {
    error_log('API pedidos: ' . $e->getMessage());
    pedidos_api_responder(['ok' => false, 'error' => 'Error interno: ' . $e->getMessage()], 500);
}

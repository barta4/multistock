<?php
/**
 * Handler para el Chatbot del WMS.
 * Utiliza la API de Gemini para interpretar el lenguaje natural y ejecutar herramientas locales.
 */

header('Content-Type: application/json');
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/env.php';
require_login();

function responder_al_chat($mensaje) {
    echo json_encode(['respuesta' => $mensaje]);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$history = $input['history'] ?? [];

if (empty($history)) {
    responder_al_chat("No recibí un historial de conversación válido.");
}

/**
 * Llama a la API de Gemini con la conversación y las herramientas disponibles.
 */
function call_gemini_api($conversation_history) {
    $api_key = env('GEMINI_API_KEY');
    if (!$api_key || $api_key === 'TU_GEMINI_API_KEY') {
        return ['error' => 'La clave de API de Gemini no está configurada.'];
    }
    $url = "https://generativelanguage.googleapis.com/v1beta/models/gemini-flash-latest:generateContent?key=" . $api_key;

    $user_id = $_SESSION['user_id'] ?? 1;
    $system_prompt = "Eres un asistente experto de un Sistema de Gestión de Almacenes (WMS). Tu función es ayudar a los usuarios a consultar y gestionar el stock. Puedes listar productos, clientes, terceros, consultar stock, registrar entradas y salidas, y crear terceros. Solo puedes responder usando las herramientas proporcionadas. Si el usuario pregunta algo más, responde amablemente que solo puedes asistirlo con tareas del WMS. El ID del usuario que realiza la acción es {$user_id}.";

    $tools = [
        [
            'functionDeclarations' => [
                [
                    'name' => 'listar_stock',
                    'description' => 'Consulta y lista el stock disponible. Puede ser filtrado por producto, cliente, lugar o depósito.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'producto' => ['type' => 'STRING', 'description' => 'Nombre del producto a filtrar.'],
                            'cliente' => ['type' => 'STRING', 'description' => 'Nombre del cliente a filtrar.'],
                            'lugar' => ['type' => 'STRING', 'description' => 'Código del lugar a filtrar.'],
                            'deposito' => ['type' => 'STRING', 'description' => 'Nombre del depósito a filtrar.']
                        ]
                    ]
                ],
                [
                    'name' => 'entrada_stock',
                    'description' => 'Registra una entrada de stock para un producto y cliente específicos.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'cantidad' => ['type' => 'NUMBER', 'description' => 'Cantidad del producto a ingresar.'],
                            'producto' => ['type' => 'STRING', 'description' => 'Nombre o descripción del producto.'],
                            'cliente' => ['type' => 'STRING', 'description' => 'Nombre del cliente propietario del stock.'],
                            'lugar' => ['type' => 'STRING', 'description' => 'Código del lugar o ubicación en el almacén.'],
                            'lote' => ['type' => 'STRING', 'description' => 'Código de lote del producto.'],
                            'fecha_vencimiento' => ['type' => 'STRING', 'description' => 'Fecha de vencimiento en formato AAAA-MM-DD.'],
                        ],
                        'required' => ['cantidad', 'producto', 'cliente']
                    ]
                ],
                [
                    'name' => 'retirar_stock',
                    'description' => 'Registra una salida de stock para un producto y cliente, opcionalmente para un tercero.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'cantidad' => ['type' => 'NUMBER', 'description' => 'Cantidad del producto a retirar.'],
                            'producto' => ['type' => 'STRING', 'description' => 'Nombre o descripción del producto.'],
                            'cliente' => ['type' => 'STRING', 'description' => 'Nombre del cliente propietario del stock.'],
                            'tercero_id' => ['type' => 'STRING', 'description' => 'ID numérico del tercero que retira. Si se provee, se crea un remito.'],
                        ],
                        'required' => ['cantidad', 'producto', 'cliente']
                    ]
                ],
                [
                    'name' => 'listar_productos',
                    'description' => 'Obtiene una lista de todos los productos registrados en el sistema.',
                    'parameters' => ['type' => 'OBJECT', 'properties' => new stdClass()]
                ],
                [
                    'name' => 'listar_clientes',
                    'description' => 'Obtiene una lista de todos los clientes registrados en el sistema.',
                    'parameters' => ['type' => 'OBJECT', 'properties' => new stdClass()]
                ],
                [
                    'name' => 'listar_terceros',
                    'description' => 'Obtiene una lista de todos los terceros (destinatarios) registrados.',
                    'parameters' => ['type' => 'OBJECT', 'properties' => new stdClass()]
                ],
                [
                    'name' => 'crear_tercero',
                    'description' => 'Crea un nuevo tercero (destinatario) en el sistema.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'id' => ['type' => 'STRING', 'description' => 'El número de identificación único del tercero (ej: DNI, CUIT).'],
                            'nombre' => ['type' => 'STRING', 'description' => 'Nombre del tercero.'],
                            'apellido' => ['type' => 'STRING', 'description' => 'Apellido del tercero.'],
                            'cliente' => ['type' => 'STRING', 'description' => 'Nombre del cliente al que está asociado este tercero.'],
                            'email' => ['type' => 'STRING', 'description' => 'Email del tercero (opcional).'],
                            'celular' => ['type' => 'STRING', 'description' => 'Número de celular del tercero (opcional).']
                        ],
                        'required' => ['id', 'nombre', 'apellido', 'cliente']
                    ]
                ],
                [
                    'name' => 'listar_movimientos',
                    'description' => 'Lista los últimos movimientos de stock. Puede ser filtrado por estado, tipo o cliente.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'estado' => ['type' => 'STRING', 'description' => "Filtrar por estado: 'pendiente', 'revisado_operario', 'aprobado', 'rechazado'."],
                            'tipo' => ['type' => 'STRING', 'description' => "Filtrar por tipo: 'entrada', 'salida', 'ajuste'."],
                            'cliente' => ['type' => 'STRING', 'description' => 'Nombre del cliente a filtrar.']
                        ]
                    ]
                ],
                [
                    'name' => 'ajustar_stock',
                    'description' => 'Registra un ajuste de stock, positivo o negativo, para un producto en un lugar específico.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'producto' => ['type' => 'STRING', 'description' => 'Nombre del producto a ajustar.'],
                            'cliente' => ['type' => 'STRING', 'description' => 'Nombre del cliente propietario del stock.'],
                            'lugar' => ['type' => 'STRING', 'description' => 'Código del lugar donde se realiza el ajuste.'],
                            'cantidad' => ['type' => 'NUMBER', 'description' => 'La cantidad a ajustar. Positivo para sumar, negativo para restar.'],
                            'motivo' => ['type' => 'STRING', 'description' => 'Motivo del ajuste (ej: "merma", "conteo físico").']
                        ],
                        'required' => ['producto', 'cliente', 'lugar', 'cantidad', 'motivo']
                    ]
                ],
                [
                    'name' => 'transferir_stock',
                    'description' => 'Registra una transferencia de stock de un producto entre dos lugares.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'producto' => ['type' => 'STRING', 'description' => 'Nombre del producto a transferir.'],
                            'cliente' => ['type' => 'STRING', 'description' => 'Nombre del cliente propietario del stock.'],
                            'cantidad' => ['type' => 'NUMBER', 'description' => 'La cantidad a transferir.'],
                            'lugar_origen' => ['type' => 'STRING', 'description' => 'Código del lugar de origen.'],
                            'lugar_destino' => ['type' => 'STRING', 'description' => 'Código del lugar de destino.'],
                            'observaciones' => ['type' => 'STRING', 'description' => 'Observaciones sobre la transferencia (opcional).']
                        ],
                        'required' => ['producto', 'cliente', 'cantidad', 'lugar_origen', 'lugar_destino']
                    ]
                ],
                [
                    'name' => 'obtener_estado_movimiento',
                    'description' => 'Consulta el estado de una operación (entrada, salida, ajuste, etc.) usando su ID de grupo de operación.',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'grupo_operacion' => ['type' => 'STRING', 'description' => 'El ID único del grupo de operación a consultar.']
                        ],
                        'required' => ['grupo_operacion']
                    ]
                ]
            ]
        ]
    ];

    $data = [
        // El historial ya contiene los roles 'user' y 'model'
        'contents' => $conversation_history,
        'systemInstruction' => [
            'parts' => [
                ['text' => $system_prompt]
            ]
        ],
        'tools' => $tools
    ];

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    $response = curl_exec($ch);
    if (curl_errno($ch)) {
        $error = curl_error($ch);
        curl_close($ch);
        return ['error' => "Error de cURL llamando a Gemini: " . $error];
    }
    curl_close($ch);

    return json_decode($response, true);
}

/**
 * Permisos RBAC requeridos por herramienta de la API.
 * El chatbot NUNCA debe poder hacer más que el usuario en la UI.
 */
function permiso_requerido_tool($tool_name) {
    $mapa = [
        'entrada_stock'       => 'stock.entrada.crear',
        'retirar_stock'       => 'stock.salida.crear',
        'aprobar_movimiento'  => 'stock.revision.supervisor',
        'rechazar_movimiento' => 'stock.revision.supervisor',
    ];
    return $mapa[$tool_name] ?? null;
}

/**
 * Llama a la API local mcp_stock.php para ejecutar la acción.
 */
function execute_local_api_tool($tool_name, $args) {
    global $pdo;

    // Control de permisos: el chat hereda los permisos del usuario
    $permiso = permiso_requerido_tool($tool_name);
    if ($permiso !== null && !can($permiso, $pdo)) {
        return ['error' => "No tenés permiso para realizar esta acción (se requiere: {$permiso})."];
    }

    $api_token = env('API_TOKEN_1');
    // CORRECCIÓN: Apuntar al endpoint correcto de la API.
    $api_url = 'https://' . $_SERVER['HTTP_HOST'] . '/api/mcp.php';

    $payload = $args;
    $payload['tool'] = $tool_name;
    $payload['usuario_id'] = $_SESSION['user_id'] ?? 1;

    if ($tool_name === 'retirar_stock' && isset($args['tercero_id'])) {
        $payload['crear_remito'] = true;
    }

    $ch = curl_init($api_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $api_token
    ]);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    $result = curl_exec($ch);
    if (curl_errno($ch)) {
        $error = curl_error($ch);
        curl_close($ch);
        return ['error' => "Error de cURL llamando a la API local: " . $error];
    }
    curl_close($ch);

    return json_decode($result, true);
}

// --- Flujo Principal ---
$gemini_response = call_gemini_api($history);

if (isset($gemini_response['error'])) {
    $error_message = $gemini_response['error'];
    if (is_array($error_message)) {
        // Si es un array, es un error estructurado de la API. Extraemos el mensaje.
        $error_message = $error_message['message'] ?? json_encode($error_message);
    }
    responder_al_chat("🤖 Hubo un problema conectando con la IA: " . $error_message);
}

$candidate = $gemini_response['candidates'][0] ?? null;
$function_call = $candidate['content']['parts'][0]['functionCall'] ?? null;

if ($function_call) {
    // Gemini quiere usar una herramienta -> validar permiso RBAC real del usuario en sesión
    $tool_name = $function_call['name'];
    $args = $function_call['args'];

    $permisos_por_tool = [
        'entrada_stock'             => 'stock.entrada.crear',
        'retirar_stock'             => 'stock.salida.crear',
        'ajustar_stock'             => 'stock.ajuste.crear',
        'transferir_stock'          => 'stock.transferencia.crear',
        'crear_tercero'             => 'terceros.crear',
        'listar_productos'          => 'productos.ver',
        'listar_clientes'           => 'clientes.ver',
        'listar_terceros'           => 'terceros.ver',
        'listar_remitos'            => 'remitos.ver',
        'obtener_estado_movimiento' => 'stock.pendientes.ver',
    ];
    if (isset($permisos_por_tool[$tool_name]) && !can($permisos_por_tool[$tool_name], $pdo)) {
        responder_al_chat("🔒 No tienes permiso ({$permisos_por_tool[$tool_name]}) para ejecutar esta acción.");
    }

    $api_result = execute_local_api_tool($tool_name, $args);

    if (!isset($api_result['ok']) || !$api_result['ok']) {
        $error_msg = 'Error desconocido en la API local.';
        if (isset($api_result['error']) && is_string($api_result['error'])) {
            $error_msg = $api_result['error'];
        }
        responder_al_chat("❌ Error al ejecutar la acción: " . $error_msg);
        return;
    }

    // Formatear la respuesta para que sea legible en el chat
    $respuesta_formateada = "✅ ¡Acción completada!";

    switch ($tool_name) {
        case 'entrada_stock':
        case 'retirar_stock':
            $respuesta_formateada = "✅ ¡Acción registrada como 'pendiente'!";
            if (isset($api_result['grupo_operacion'])) $respuesta_formateada .= "\nGrupo: " . $api_result['grupo_operacion'];
            if (isset($api_result['remito'])) $respuesta_formateada .= "\nRemito generado: " . $api_result['remito'];
            break;
        case 'ajustar_stock':
        case 'transferir_stock':
            $respuesta_formateada = "✅ ¡" . ucfirst($tool_name) . " registrada como 'pendiente'!";
            if (isset($api_result['grupo_operacion'])) $respuesta_formateada .= "\nGrupo: " . $api_result['grupo_operacion'];
            if (isset($api_result['remito'])) $respuesta_formateada .= "\nRemito generado: " . $api_result['remito'];
            break;

        case 'crear_tercero':
            $respuesta_formateada = "✅ ¡Tercero creado exitosamente!";
            break;

        case 'listar_stock':
            if (empty($api_result['stock'])) {
                $respuesta_formateada = "No encontré stock con esos criterios.";
            } else {
                $respuesta_formateada = "Aquí está el stock que encontré:\n\n";
                $stock_agrupado = [];
                foreach ($api_result['stock'] as $item) {
                    if ($item['stock_disponible'] > 0) {
                        $key = "{$item['producto']} @ {$item['cliente']}";
                        if (!isset($stock_agrupado[$key])) {
                            $stock_agrupado[$key] = ['total' => 0, 'lotes' => []];
                        }
                        $stock_agrupado[$key]['total'] += $item['stock_disponible'];
                        $stock_agrupado[$key]['lotes'][] = "- En `{$item['lugar']}`: **{$item['stock_disponible']}** unidades (Lote: {$item['lote']})";
                    }
                }

                foreach ($stock_agrupado as $producto_cliente => $data) {
                    $respuesta_formateada .= "📦 **{$producto_cliente}**: Total **{$data['total']}** unidades.\n" . implode("\n", $data['lotes']) . "\n\n";
                }
            }
            break;
        
        case 'obtener_estado_movimiento':
            if (isset($api_result['estado_general'])) {
                $respuesta_formateada = "El estado de la operación `{$api_result['grupo_operacion']}` es **{$api_result['estado_general']}**.\n";
                $respuesta_formateada .= "Contiene " . count($api_result['movimientos']) . " movimiento(s).";
            } else {
                $respuesta_formateada = "No pude obtener el estado de esa operación.";
            }
            break;

        default:
            // Para otras listas como listar_productos, listar_clientes, etc.
            $key = str_replace('listar_', '', $tool_name);
            if (isset($api_result[$key]) && !empty($api_result[$key])) {
                $respuesta_formateada = "Aquí tienes la lista de " . ucfirst($key) . ":\n\n- " . implode("\n- ", array_map(fn($i) => $i['descripcion'] ?? $i['razon_social'] ?? $i['nombre'], $api_result[$key]));
            }
            break;
    }
    responder_al_chat($respuesta_formateada);
} else {
    // Gemini respondió con texto plano
    $text_response = $candidate['content']['parts'][0]['text'] ?? "No pude procesar tu solicitud. Intenta ser más específico, por ejemplo: 'ingresar 10 cajas de tornillos para Ferretería Central'.";
    responder_al_chat("🤖 " . $text_response);
}
?>
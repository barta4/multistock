<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
require_once __DIR__.'/../includes/remito_helpers.php';
require_login();
require_permission('stock.salida.crear', $pdo);
asegurar_esquema_lotes($pdo);

// Establecer encoding UTF-8
header('Content-Type: text/html; charset=UTF-8');
mb_internal_encoding('UTF-8');

// Obtener cliente_id desde GET si viene de otra página
$selected_client_id = isset($_GET['cliente_id']) ? intval($_GET['cliente_id']) : (isset($_POST['cliente_id']) ? intval($_POST['cliente_id']) : 0);

$clientes  = $pdo->query("SELECT id, razon_social, direccion, localidad, departamento, telefono FROM clientes ORDER BY razon_social")->fetchAll(PDO::FETCH_ASSOC);
$lugares   = $pdo->query("
    SELECT l.id, CONCAT(d.nombre,' - ',l.codigo) as nombre
    FROM lugares l
    LEFT JOIN depositos d ON l.deposito_id = d.id
    ORDER BY d.nombre, l.codigo
")->fetchAll();

// Obtener terceros con cliente_id y datos de entrega para filtrado por cliente
asegurar_permisos_movimientos($pdo);
$terceros = $pdo->query("SELECT id, cliente_id, nombre, apellido, celular, direccion, localidad FROM terceros ORDER BY nombre, apellido")->fetchAll(PDO::FETCH_ASSOC);
$agencias = $pdo->query("SELECT id, nombre, telefono FROM agencias WHERE activo = 1 ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__.'/../includes/remito_helpers.php';

$error = "";
$success = "";
$debug_info = [];
// Fecha de salida elegida por el operador (hoy por defecto)
$fecha_salida_form = trim((string)($_POST['fecha_salida'] ?? '')) ?: date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar'])) {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
    } else {
        generate_csrf_token();
        $debug_info[] = "--- INICIO PROCESO POST ---";
        $cliente_id = intval($_POST['cliente_id']);
        $lugar_id = intval($_POST['lugar_id']);
        $tipo_transporte = trim($_POST['tipo_transporte'] ?? 'tercero'); // 'tercero', 'agencia', 'directo'
        $tercero_id_final = null;
        $agencia_id_final = null;
        $numero_guia_final = null;
        $receptor_nombre_final = null;
        $cedula_final = null;
        $celular_final = null;
        $direccion_entrega_final = null;
        $localidad_entrega_final = null;
        $numero_documento_cliente = trim($_POST['numero_documento_cliente'] ?? '');

        // Determinar datos de transporte / destinatario según el panel activo
        if ($tipo_transporte === 'agencia') {
            $observaciones_remito = trim($_POST['observaciones_remito_agencia'] ?? '');
            $agencia_id_final = !empty($_POST['agencia_id']) ? intval($_POST['agencia_id']) : null;
            $numero_guia_final = !empty($_POST['numero_guia']) ? trim($_POST['numero_guia']) : null;
            $receptor_nombre_final = trim($_POST['receptor_nombre_agencia'] ?? '') ?: null;
            $celular_final = trim($_POST['celular_agencia'] ?? '') ?: null;
            $direccion_entrega_final = trim($_POST['direccion_entrega_agencia'] ?? '') ?: null;
            $localidad_entrega_final = trim($_POST['localidad_entrega_agencia'] ?? '') ?: null;

            // Permite combinar Agencia + Tercero destinatario del cliente
            $tercero_ag = !empty($_POST['tercero_agencia_id']) ? trim($_POST['tercero_agencia_id']) : null;
            if ($tercero_ag) {
                $stmt_val_ta = $pdo->prepare("SELECT id, nombre, apellido, celular, direccion, localidad FROM terceros WHERE id = ? AND cliente_id = ?");
                $stmt_val_ta->execute([$tercero_ag, $cliente_id]);
                $row_ta = $stmt_val_ta->fetch(PDO::FETCH_ASSOC);
                if (!$row_ta) {
                    $error = "El tercero destinatario seleccionado no corresponde al cliente elegido.";
                } else {
                    $tercero_id_final = $row_ta['id'];
                    if (!$receptor_nombre_final) $receptor_nombre_final = trim($row_ta['nombre'] . ' ' . $row_ta['apellido']);
                    if (!$celular_final && !empty($row_ta['celular'])) $celular_final = $row_ta['celular'];
                    if (!$direccion_entrega_final && !empty($row_ta['direccion'])) $direccion_entrega_final = $row_ta['direccion'];
                    if (!$localidad_entrega_final && !empty($row_ta['localidad'])) $localidad_entrega_final = $row_ta['localidad'];
                }
            }
        } elseif ($tipo_transporte === 'directo') {
            $observaciones_remito = trim($_POST['observaciones_remito_directo'] ?? '');
            $receptor_nombre_final = trim($_POST['receptor_nombre_directo'] ?? '') ?: null;
            $cedula_final = trim($_POST['cedula_directo'] ?? '') ?: null;
            $celular_final = trim($_POST['celular_directo'] ?? '') ?: null;
            $direccion_entrega_final = trim($_POST['direccion_entrega_directo'] ?? '') ?: null;
            $localidad_entrega_final = trim($_POST['localidad_entrega_directo'] ?? '') ?: null;
        } else {
            // Tercero del cliente
            $observaciones_remito = trim($_POST['observaciones_remito'] ?? '');
            $tercero_cand = !empty($_POST['tercero_id']) ? trim($_POST['tercero_id']) : null;
            if ($tercero_cand) {
                // Validar que pertenezca al cliente seleccionado
                $stmt_val_t = $pdo->prepare("SELECT id, direccion, localidad, celular FROM terceros WHERE id = ? AND cliente_id = ?");
                $stmt_val_t->execute([$tercero_cand, $cliente_id]);
                $row_t = $stmt_val_t->fetch(PDO::FETCH_ASSOC);
                if ($row_t) {
                    $tercero_id_final = $row_t['id'];
                    $direccion_entrega_final = $row_t['direccion'] ?? null;
                    $localidad_entrega_final = $row_t['localidad'] ?? null;
                    $celular_final = $row_t['celular'] ?? null;
                } else {
                    $error = "El tercero seleccionado no corresponde al cliente elegido.";
                }
            }
        }

        $usuario_id = $_SESSION['user_id'];
        $observaciones = trim($_POST['observaciones'] ?? '');
        $numero_remito = null;
    
    // Datos de productos (arrays)
    $productos_ids = $_POST['producto_id'] ?? [];
    $cantidades_solicitadas = $_POST['cantidad'] ?? [];
    $stock_ids = $_POST['stock_id'] ?? []; // IDs específicos de stock (lotes)

    $debug_info[] = "Cliente: $cliente_id, Lugar: $lugar_id, Productos: " . implode(', ', $productos_ids);
    if (!empty($error)) {
        // Error previo de validación de tercero/destinatario
    } elseif (empty($productos_ids)) {
        $error = "Debe agregar al menos un producto.";
    } else {
        $pdo->beginTransaction();
        try {
            // Fecha de salida: obligatoria, válida y no futura
            $fecha_error = null;
            $fecha_salida = normalizar_fecha_salida($_POST['fecha_salida'] ?? null, $fecha_error);
            if ($fecha_salida === null) {
                throw new Exception($fecha_error);
            }
            $fecha_movimiento = fecha_movimiento_sql($fecha_salida);

            $grupo_operacion = date('Ymd_His') . '_' . $usuario_id . '_' . uniqid();

            // Número de remito generado DENTRO de la transacción (con lock)
            require_once __DIR__.'/../includes/remito_helpers.php';
            $numero_remito = generarNumeroRemito($pdo);

            // --- OPTIMIZACIÓN: VALIDACIÓN MASIVA ---
            // 1. Validar que todos los productos pertenecen al cliente en una sola consulta.
            $placeholders = implode(',', array_fill(0, count($productos_ids), '?'));
            $stmt_val_prods = $pdo->prepare("SELECT id, cliente_id FROM productos WHERE id IN ($placeholders)");
            $stmt_val_prods->execute($productos_ids);
            $productos_validos = $stmt_val_prods->fetchAll(PDO::FETCH_KEY_PAIR);

            foreach ($productos_ids as $index => $pid) {
                if (!isset($productos_validos[$pid]) || $productos_validos[$pid] != $cliente_id) {
                    throw new Exception("El producto en la fila " . ($index + 1) . " (ID: $pid) no existe o no pertenece al cliente seleccionado.");
                }
            }

            // --- OPTIMIZACIÓN: OBTENER TODO EL STOCK RELEVANTE DE UNA VEZ ---
            // 2. Stock disponible (físico a la fecha de salida - reservas pendientes con signo real).
            //    FOR UPDATE: serializa salidas concurrentes sobre los mismos lotes.
            $signo_rsv = movimientos_signo_sql('m');
            $ep_sql = movimientos_entradas_posteriores_sql('s.id', 'ep');
            $stmt_stock_masivo = $pdo->prepare("
                SELECT s.id, s.producto_id, s.lote, s.fecha_vencimiento, s.fecha_ingreso,
                       GREATEST(0, s.cantidad - COALESCE(({$ep_sql}), 0)) - COALESCE((
                           SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
                           FROM movimientos_stock m
                           WHERE m.stock_id = s.id AND m.estado IN ('pendiente', 'revisado_operario')
                             AND {$signo_rsv} = -1
                       ), 0) AS cantidad_disponible
                FROM stock s
                WHERE s.producto_id IN ($placeholders) AND s.cliente_id = ? AND s.lugar_id = ? AND s.cantidad > 0
                  AND s.fecha_ingreso <= ?
                HAVING cantidad_disponible > 0
                ORDER BY s.producto_id, CASE WHEN s.fecha_vencimiento IS NULL THEN 1 ELSE 0 END, s.fecha_vencimiento ASC, s.fecha_ingreso ASC
                FOR UPDATE
            ");
            $params_stock = array_merge([$fecha_salida], $productos_ids, [$cliente_id, $lugar_id, $fecha_salida]);
            $stmt_stock_masivo->execute($params_stock);
            $lotes_disponibles_raw = $stmt_stock_masivo->fetchAll(PDO::FETCH_ASSOC);
            
            // Agrupar manualmente los resultados por producto_id
            $stock_disponible_completo = [];
            foreach ($lotes_disponibles_raw as $lote) {
                $stock_disponible_completo[$lote['producto_id']][] = $lote;
            }

            $debug_info[] = "Stock disponible encontrado para productos: " . json_encode(array_keys($stock_disponible_completo));
            $debug_info[] = "Detalle de stock: " . json_encode($stock_disponible_completo);

            $salidas_registradas = 0;
            // Observaciones internas del movimiento separadas de las condiciones del remito (sin duplicación)
            $observaciones_completas = $observaciones;
            $doc_cli_db = $numero_documento_cliente !== '' ? $numero_documento_cliente : null;

            // --- PROCESAMIENTO EN PHP (MÁS RÁPIDO QUE EN BBDD) ---
            for ($i = 0; $i < count($productos_ids); $i++) {
                $producto_id = intval($productos_ids[$i]);
                $raw_cant = trim(strval($cantidades_solicitadas[$i] ?? ''));
                if ($producto_id > 0) {
                    // Validar estrictamente número entero mayor a cero (sin decimales)
                    if ($raw_cant === '' || strpos($raw_cant, '.') !== false || strpos($raw_cant, ',') !== false || !ctype_digit($raw_cant) || intval($raw_cant) <= 0) {
                        throw new Exception("En la fila " . ($i + 1) . ": La cantidad a retirar debe ser un número entero mayor a cero (sin decimales). Se recibió '{$raw_cant}'.");
                    }
                }
                $cantidad_solicitada = intval($raw_cant);
                $stock_id = !empty($stock_ids[$i]) ? intval($stock_ids[$i]) : null;

                $debug_info[] = "Procesando Fila " . ($i+1) . ": Producto ID $producto_id, Cantidad: $cantidad_solicitada, Stock ID: " . ($stock_id ?: 'AUTO');

                if ($producto_id > 0 && $cantidad_solicitada > 0) {
                    // Si se especificó un lote, validarlo contra el stock ya obtenido y descontar del pool en memoria.
                    if ($stock_id) {
                        $lote_encontrado = null;
                        $lote_idx_encontrado = null;
                        if (isset($stock_disponible_completo[$producto_id])) {
                            foreach ($stock_disponible_completo[$producto_id] as $l_idx => $lote) {
                                if ($lote['id'] == $stock_id) {
                                    $lote_encontrado = $lote;
                                    $lote_idx_encontrado = $l_idx;
                                    break;
                                }
                            }
                        }

                        if (!$lote_encontrado || $lote_encontrado['cantidad_disponible'] < $cantidad_solicitada) {
                            // Si el lote existe pero ingresó después de la fecha de salida, explicarlo
                            if (!$lote_encontrado) {
                                $stmt_lote_fecha = $pdo->prepare("SELECT lote, fecha_ingreso FROM stock WHERE id = ? AND producto_id = ? AND cliente_id = ? AND lugar_id = ?");
                                $stmt_lote_fecha->execute([$stock_id, $producto_id, $cliente_id, $lugar_id]);
                                $lote_fecha = $stmt_lote_fecha->fetch(PDO::FETCH_ASSOC);
                                if ($lote_fecha && $lote_fecha['fecha_ingreso'] > $fecha_salida) {
                                    throw new Exception("Fila " . ($i + 1) . ": El lote '" . $lote_fecha['lote'] . "' ingresó el " . date('d/m/Y', strtotime($lote_fecha['fecha_ingreso'])) . " y no puede retirarse con fecha de salida " . date('d/m/Y', strtotime($fecha_salida)) . ".");
                                }
                            }
                            $debug_info[] = "ERROR: Stock insuficiente para lote específico. Lote encontrado: " . json_encode($lote_encontrado);
                            $disponible = $lote_encontrado ? $lote_encontrado['cantidad_disponible'] : 0;
                            throw new Exception("Fila " . ($i + 1) . ": Lote no válido o stock insuficiente. Disponible: {$disponible}, Solicitado: {$cantidad_solicitada}");
                        }

                        $stmt_mov = $pdo->prepare("
                            INSERT INTO movimientos_stock
                            (producto_id, cliente_id, lugar_id, stock_id, tipo, cantidad, usuario_id, tercero_id, agencia_id, numero_guia, numero_documento_cliente, observaciones, estado, fecha, fecha_creacion, grupo_operacion)
                            VALUES (?, ?, ?, ?, 'salida', ?, ?, ?, ?, ?, ?, ?, 'pendiente', ?, NOW(), ?)
                        ");
                        $stmt_mov->execute([
                            $producto_id, $cliente_id, $lugar_id, $stock_id, $cantidad_solicitada,
                            $usuario_id, $tercero_id_final, $agencia_id_final, $numero_guia_final, $doc_cli_db, $observaciones_completas, $fecha_movimiento, $grupo_operacion
                        ]);

                        // Descontar del pool en memoria para que filas siguientes no sobre-reserven el mismo lote
                        $stock_disponible_completo[$producto_id][$lote_idx_encontrado]['cantidad_disponible'] -= $cantidad_solicitada;

                    } else {
                        // Aplicar FEFO/FIFO automático usando el stock ya obtenido (actualizado por filas previas).
                        $lotes_disponibles = $stock_disponible_completo[$producto_id] ?? [];

                        $stock_total_disponible = array_sum(array_map(
                            static fn($l) => max(0, floatval($l['cantidad_disponible'])),
                            $lotes_disponibles
                        ));
                        $debug_info[] = "Producto ID $producto_id (AUTO): Stock total disponible: $stock_total_disponible";

                        // Lógica de Backorder: determinar cuánto se puede enviar y cuánto queda pendiente.
                        $cantidad_a_enviar = min($cantidad_solicitada, $stock_total_disponible);
                        $cantidad_backorder = $cantidad_solicitada - $cantidad_a_enviar;

                        $debug_info[] = "Producto ID $producto_id: Cantidad a enviar: $cantidad_a_enviar, Cantidad en backorder: $cantidad_backorder";

                        // Procesar la parte que sí se puede enviar
                        if ($cantidad_a_enviar > 0) {
                            $debug_info[] = "Producto ID $producto_id: Procesando envío de $cantidad_a_enviar unidades.";
                            $cantidad_restante = $cantidad_a_enviar;
                            foreach ($stock_disponible_completo[$producto_id] as $l_idx => $lote) {
                                if ($cantidad_restante <= 0) break;
                                if ($lote['cantidad_disponible'] <= 0) continue;

                                $cantidad_a_retirar = min($cantidad_restante, $lote['cantidad_disponible']);

                                $stmt_mov = $pdo->prepare("
                                    INSERT INTO movimientos_stock
                                    (producto_id, cliente_id, lugar_id, stock_id, tipo, cantidad, usuario_id, tercero_id, agencia_id, numero_guia, numero_documento_cliente, observaciones, estado, fecha, fecha_creacion, grupo_operacion)
                                    VALUES (?, ?, ?, ?, 'salida', ?, ?, ?, ?, ?, ?, ?, 'pendiente', ?, NOW(), ?)
                                ");
                                $stmt_mov->execute([
                                    $producto_id, $cliente_id, $lugar_id, $lote['id'], $cantidad_a_retirar,
                                    $usuario_id, $tercero_id_final, $agencia_id_final, $numero_guia_final, $doc_cli_db, $observaciones_completas, $fecha_movimiento, $grupo_operacion
                                ]);

                                // Descontar del pool en memoria para filas subsiguientes del mismo envío
                                $stock_disponible_completo[$producto_id][$l_idx]['cantidad_disponible'] -= $cantidad_a_retirar;
                                $cantidad_restante -= $cantidad_a_retirar;
                            }
                        }

                        // Procesar la parte que queda en backorder
                        if ($cantidad_backorder > 0) {
                            $debug_info[] = "Producto ID $producto_id: Creando backorder por $cantidad_backorder unidades.";
                            $obs_backorder = "BACKORDER" . ($observaciones_completas !== '' ? ": " . $observaciones_completas : '');
                            $stmt_mov = $pdo->prepare("
                                INSERT INTO movimientos_stock
                                (producto_id, cliente_id, lugar_id, stock_id, tipo, cantidad, usuario_id, tercero_id, agencia_id, numero_guia, numero_documento_cliente, observaciones, estado, fecha, fecha_creacion, grupo_operacion)
                                VALUES (?, ?, ?, NULL, 'salida', ?, ?, ?, ?, ?, ?, ?, 'backorder', ?, NOW(), ?)
                            ");
                            $stmt_mov->execute([
                                $producto_id, $cliente_id, $lugar_id, $cantidad_backorder,
                                $usuario_id, $tercero_id_final, $agencia_id_final, $numero_guia_final, $doc_cli_db, $obs_backorder, $fecha_movimiento, $grupo_operacion
                            ]);
                        }
                    }
                    $salidas_registradas++;
                }
            }
            
            // Si se generó número de remito, crear registro en tabla remitos con datos de destino/retiro
            if ($numero_remito) {
                $stmt_remito = $pdo->prepare("
                    INSERT INTO remitos
                        (numero_remito, grupo_operacion, tercero_id, agencia_id, numero_guia, fecha_emision,
                         condiciones_entrega, estado, receptor_nombre, cedula, celular, direccion_entrega, localidad_entrega)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'borrador', ?, ?, ?, ?, ?)
                ");
                $stmt_remito->execute([
                    $numero_remito, $grupo_operacion, $tercero_id_final, $agencia_id_final, $numero_guia_final,
                    $fecha_movimiento, $observaciones_remito ?: '',
                    $receptor_nombre_final, $cedula_final, $celular_final, $direccion_entrega_final, $localidad_entrega_final
                ]);
            }
            
            $pdo->commit();
            $mensaje_exito = "Se procesaron {$salidas_registradas} líneas de salida con fecha " . date('d/m/Y', strtotime($fecha_salida)) . ". ";
            $mensaje_exito .= "Las cantidades con stock disponible se registraron como <strong>PENDIENTES DE APROBACIÓN</strong>. ";
            $mensaje_exito .= "Las cantidades sin stock se registraron como <strong>BACKORDER</strong>.";

            $mensaje_exito .= " El stock se descontará cuando un supervisor apruebe los movimientos.";
            if ($numero_remito) {
                $mensaje_exito .= " Número de remito asignado: <strong>{$numero_remito}</strong>. ";
                $mensaje_exito .= "<a href='../remitos/genera_remito.php?grupo_operacion=" . urlencode($grupo_operacion) . "' target='_blank' class='btn btn-sm btn-primary ms-2 shadow-sm'><i class='bi bi-printer me-1'></i> Imprimir Remito</a>";
            }
            $success = $mensaje_exito;
            
            // Limpiar formulario después del éxito
            $_POST = [];
        } catch (Exception $e) {
            $pdo->rollBack();
            $debug_info[] = "EXCEPTION: " . $e->getMessage();
            $error = "Error: " . $e->getMessage();
        }
    }
}
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Salida de Stock Multi-producto - MultiStock Manager</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/style.css">
    <style>
        .main-card {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(20px);
            border-radius: 24px;
            box-shadow: 0 20px 60px -10px rgba(13, 28, 39, 0.4);
            border: 1px solid rgba(255, 255, 255, 0.2);
            /* overflow: hidden; Eliminated to allow dropdowns to show */
            max-width: 1600px;
            margin: 0 auto;
        }

        .card-header {
            background: linear-gradient(135deg, #ff6b6b 0%, #ee5a6f 100%);
            color: white;
            padding: 2rem;
            text-align: center;
            position: relative;
        }

        .card-header h3 {
            font-weight: 700;
            font-size: 1.75rem;
            margin: 0;
        }

        .card-body {
            padding: 2.5rem;
        }

        .remito-section {
            background: linear-gradient(135deg, rgba(79, 172, 254, 0.05) 0%, rgba(0, 242, 254, 0.05) 100%);
            border: 2px solid rgba(79, 172, 254, 0.2);
            border-radius: 16px;
            padding: 1.5rem;
            margin: 2rem 0;
        }

        .remito-section h5 {
            color: #0d6efd;
            font-weight: 600;
            margin-bottom: 1rem;
        }

        .table-container {
            background: rgba(255, 255, 255, 0.7);
            border-radius: 20px;
            padding: 1.5rem;
            margin: 2rem 0;
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.3);
            overflow: visible;
        }

        .table {
            margin: 0;
            border-radius: 12px;
            overflow: visible !important;
            position: relative;
            z-index: 1;
        }

        .table thead th {
            background: linear-gradient(135deg, #ff6b6b 0%, #ee5a6f 100%);
            color: white;
            border: none;
            padding: 1rem 0.5rem;
            font-weight: 600;
            text-align: center;
            font-size: 0.9rem;
        }

        .table tbody td {
            padding: 0.5rem;
            vertical-align: middle;
            border-color: rgba(0,0,0,0.1);
        }

        .search-input {
            border: 1px solid #dee2e6 !important;
            border-radius: 8px !important;
            padding: 0.5rem !important;
            font-size: 0.85rem !important;
            color: #212529 !important;
            background-color: #ffffff !important;
        }

        .search-input:focus {
            border-color: #ff6b6b !important;
            box-shadow: 0 0 0 0.2rem rgba(255, 107, 107, 0.25) !important;
        }

        .product-search-container {
            position: relative;
        }

        /* Portal dropdown — fuera del flujo de la tabla */
        #searchDropdownPortal {
            position: fixed;
            background: #ffffff;
            border: 2px solid #007bff;
            border-radius: 6px;
            max-height: 240px;
            overflow-y: auto;
            z-index: 99999;
            display: none;
            box-shadow: 0 6px 20px rgba(0,0,0,0.25);
            min-width: 200px;
        }

        #searchDropdownPortal.visible {
            display: block;
        }

        .search-dropdown {
            position: absolute;
            top: calc(100% + 2px);
            left: 0;
            right: 0;
            background: #ffffff;
            border: 2px solid #007bff;
            border-radius: 4px;
            max-height: 220px;
            overflow-y: auto;
            z-index: 999999;
            display: none;
            box-shadow: 0 4px 12px rgba(0,0,0,0.3);
        }

        .search-dropdown.visible {
            display: block !important;
            visibility: visible !important;
            opacity: 1 !important;
        }

        .dropdown-item {
            padding: 12px 15px !important;
            cursor: pointer !important;
            background: white !important;
            color: #333 !important;
            border-bottom: 1px solid #ddd !important;
            font-size: 0.9rem !important;
        }

        .dropdown-item:hover {
            background: #e6f3ff !important;
            color: #1976d2 !important;
        }

        .stock-info {
            font-size: 0.75rem;
            color: #6c757d;
            margin-top: 2px;
        }

        .stock-sufficient {
            color: #198754;
        }

        .stock-insufficient {
            color: #dc3545;
            font-weight: bold;
        }

        .lote-info {
            font-size: 0.8rem;
            color: #6b7280;
            margin-top: 2px;
            padding: 0.25rem 0.5rem;
            background: rgba(79, 172, 254, 0.1);
            border-radius: 4px;
            border-left: 3px solid #4facfe;
        }

        .lote-auto {
            background: rgba(16, 185, 129, 0.1);
            border-left-color: #10b981;
            color: #059669;
        }

        .fade-in {
            animation: fadeIn 0.5s ease-in;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @media (max-width: 768px) {
            .card-body {
                padding: 1.5rem;
            }
            
            .table-container {
                overflow-x: auto;
            }
            
            .table-container {
                overflow-x: auto !important;
            }
            
            .table thead th,
            .table tbody td {
                padding: 0.25rem;
                font-size: 0.8rem;
                white-space: nowrap; /* Ensure content doesn't wrap awkwardly */
            }
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'operaciones'); ?>

    <div class="container">
        <div class="main-card fade-in">
            <div class="card-header">
                <h3><i class="bi bi-box-arrow-up me-2"></i>Salida de Stock Multi-producto</h3>
                <p class="mb-0 mt-2 opacity-90">Un lote por fila - Sistema simplificado</p>
            </div>
            
            <div class="card-body">
                <?php if($error): ?>
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <?php if($success): ?>
                    <div class="alert alert-success">
                        <i class="bi bi-check-circle-fill me-2"></i>
                        <?= $success ?>
                    </div>
                <?php endif; ?>

                <?php if(false): // Debug deshabilitado en producción (antes: ?debug=1) ?>
                     <div class="alert alert-warning">
                         <h5 class="alert-heading">Información de Depuración</h5>
                         <pre style="white-space: pre-wrap; word-wrap: break-word;"><?= htmlspecialchars(implode("\n", $debug_info), ENT_QUOTES, 'UTF-8') ?></pre>
                     </div>
                 <?php endif; ?>

                <form method="post" autocomplete="off" id="stockForm">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                    <div class="row g-4 mb-4">
                        <div class="col-md-4">
                            <label for="clienteSearchInput" class="form-label fw-semibold">Cliente <span class="text-danger">*</span></label>
                            <div class="product-search-container">
                                <input type="text" class="form-control search-input" id="clienteSearchInput"
                                       placeholder="Buscar cliente por nombre o RUC..."
                                       autocomplete="off"
                                       onkeyup="searchClient(this)"
                                       required>
                                <input type="hidden" name="cliente_id" id="clienteIdInput" value="<?= htmlspecialchars($selected_client_id, ENT_QUOTES, 'UTF-8') ?>">
                                <div class="search-dropdown" id="clienteSearchDropdown"></div>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label for="fechaSalida" class="form-label fw-semibold">Fecha de Salida <span class="text-danger">*</span></label>
                            <input type="date" name="fecha_salida" id="fechaSalida" class="form-select" required
                                   max="<?= date('Y-m-d') ?>"
                                   value="<?= htmlspecialchars($fecha_salida_form, ENT_QUOTES, 'UTF-8') ?>">
                            <small class="text-muted">Solo se usarán lotes ingresados hasta esta fecha.</small>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Lugar <span class="text-danger">*</span></label>
                            <select name="lugar_id" id="lugarSelect" class="form-select" required>
                                <option value="">Seleccione un lugar...</option>
                                <?php foreach($lugares as $l): ?>
                                    <option value="<?= $l['id'] ?>" <?= (isset($_POST['lugar_id']) && $_POST['lugar_id'] == $l['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($l['nombre'], ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="row g-3 mb-4">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">N° Orden / Doc. Cliente</label>
                            <input type="text" name="numero_documento_cliente" class="form-control" maxlength="100"
                                   placeholder="Ej: OC-4510 / Pedido #..."
                                   value="<?= isset($_POST['numero_documento_cliente']) ? htmlspecialchars($_POST['numero_documento_cliente'], ENT_QUOTES, 'UTF-8') : '' ?>">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label fw-semibold">Observaciones internas de la salida</label>
                            <input type="text" name="observaciones" class="form-control" 
                                   placeholder="Observaciones internas para preparación / depósito..."
                                   value="<?= isset($_POST['observaciones']) ? htmlspecialchars($_POST['observaciones'], ENT_QUOTES, 'UTF-8') : '' ?>">
                        </div>
                    </div>

                    <!-- Sección de Remito y Transporte -->
                    <div class="remito-section">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                            <h5 class="mb-0"><i class="bi bi-file-text me-2"></i>Información para Remito y Despacho</h5>
                            <div class="btn-group btn-group-sm" role="group" id="tipoTransporteGroup">
                                <input type="radio" class="btn-check" name="tipo_transporte" id="tipo_tercero" value="tercero" autocomplete="off" <?= (!isset($_POST['tipo_transporte']) || $_POST['tipo_transporte'] === 'tercero') ? 'checked' : '' ?>>
                                <label class="btn btn-outline-primary" for="tipo_tercero">
                                    <i class="bi bi-people me-1"></i> Tercero del Cliente
                                </label>

                                <input type="radio" class="btn-check" name="tipo_transporte" id="tipo_agencia" value="agencia" autocomplete="off" <?= (isset($_POST['tipo_transporte']) && $_POST['tipo_transporte'] === 'agencia') ? 'checked' : '' ?>>
                                <label class="btn btn-outline-primary" for="tipo_agencia">
                                    <i class="bi bi-truck me-1"></i> Agencia de Transporte
                                </label>

                                <input type="radio" class="btn-check" name="tipo_transporte" id="tipo_directo" value="directo" autocomplete="off" <?= (isset($_POST['tipo_transporte']) && $_POST['tipo_transporte'] === 'directo') ? 'checked' : '' ?>>
                                <label class="btn btn-outline-primary" for="tipo_directo">
                                    <i class="bi bi-building me-1"></i> Entrega Directa
                                </label>
                            </div>
                        </div>

                        <!-- Bloque dinámico: Tercero del Cliente -->
                        <div id="panel_tercero" class="tipo-panel" style="<?= (isset($_POST['tipo_transporte']) && $_POST['tipo_transporte'] !== 'tercero') ? 'display: none;' : '' ?>">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">
                                        <i class="bi bi-person-badge text-primary me-1"></i> Tercero Asociado al Cliente
                                    </label>
                                    <select name="tercero_id" id="terceroSelect" class="form-select">
                                        <option value="">Seleccione un cliente primero...</option>
                                    </select>
                                    <small id="terceroHelp" class="text-muted d-block mt-1">
                                        <i class="bi bi-info-circle me-1"></i>
                                        Solo se listan los terceros autorizados para este cliente.
                                    </small>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">Observaciones del Remito</label>
                                    <textarea name="observaciones_remito" class="form-control" rows="2" 
                                              placeholder="Condiciones de entrega, instrucciones especiales..."><?= isset($_POST['observaciones_remito']) ? htmlspecialchars($_POST['observaciones_remito'], ENT_QUOTES, 'UTF-8') : '' ?></textarea>
                                </div>
                            </div>
                        </div>

                        <!-- Bloque dinámico: Agencia de Transporte Global + Datos de Destino -->
                        <div id="panel_agencia" class="tipo-panel" style="<?= (!isset($_POST['tipo_transporte']) || $_POST['tipo_transporte'] !== 'agencia') ? 'display: none;' : '' ?>">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">
                                        <i class="bi bi-truck text-primary me-1"></i> Agencia de Transporte
                                    </label>
                                    <select name="agencia_id" id="agenciaSelect" class="form-select">
                                        <option value="">Seleccione una agencia de carga...</option>
                                        <?php foreach($agencias as $ag): ?>
                                            <option value="<?= $ag['id'] ?>" <?= (isset($_POST['agencia_id']) && $_POST['agencia_id'] == $ag['id']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($ag['nombre'], ENT_QUOTES, 'UTF-8') ?><?= !empty($ag['telefono']) ? ' (' . htmlspecialchars($ag['telefono'], ENT_QUOTES, 'UTF-8') . ')' : '' ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small class="text-muted d-block mt-1">
                                        Flete o encomienda. <a href="../agencias/list.php" target="_blank" class="text-decoration-none"><i class="bi bi-gear"></i> Gestionar</a>
                                    </small>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">
                                        <i class="bi bi-upc-scan text-primary me-1"></i> N° de Guía / Rastreo
                                    </label>
                                    <input type="text" name="numero_guia" id="numeroGuiaInput" class="form-control" 
                                           placeholder="Ej: 12345678 o tracking" 
                                           value="<?= isset($_POST['numero_guia']) ? htmlspecialchars($_POST['numero_guia'], ENT_QUOTES, 'UTF-8') : '' ?>">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">
                                        <i class="bi bi-person-badge text-primary me-1"></i> Tercero Destinatario (opcional)
                                    </label>
                                    <select name="tercero_agencia_id" id="terceroAgenciaSelect" class="form-select" onchange="autocompletarDestinoDesdeTercero(this.value)">
                                        <option value="">(Opcional: cargar desde Tercero)</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">Destinatario / Quién recibe</label>
                                    <input type="text" name="receptor_nombre_agencia" id="receptorNombreAgencia" class="form-control"
                                           placeholder="Nombre del destinatario"
                                           value="<?= isset($_POST['receptor_nombre_agencia']) ? htmlspecialchars($_POST['receptor_nombre_agencia'], ENT_QUOTES, 'UTF-8') : '' ?>">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">Dirección de Entrega</label>
                                    <input type="text" name="direccion_entrega_agencia" id="direccionEntregaAgencia" class="form-control"
                                           placeholder="Calle, puerta, apto / referencia"
                                           value="<?= isset($_POST['direccion_entrega_agencia']) ? htmlspecialchars($_POST['direccion_entrega_agencia'], ENT_QUOTES, 'UTF-8') : '' ?>">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label fw-semibold">Localidad / Dpto.</label>
                                    <input type="text" name="localidad_entrega_agencia" id="localidadEntregaAgencia" class="form-control"
                                           placeholder="Ej: Salto"
                                           value="<?= isset($_POST['localidad_entrega_agencia']) ? htmlspecialchars($_POST['localidad_entrega_agencia'], ENT_QUOTES, 'UTF-8') : '' ?>">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label fw-semibold">Teléfono Destino</label>
                                    <input type="text" name="celular_agencia" id="celularAgencia" class="form-control"
                                           placeholder="099..."
                                           value="<?= isset($_POST['celular_agencia']) ? htmlspecialchars($_POST['celular_agencia'], ENT_QUOTES, 'UTF-8') : '' ?>">
                                </div>
                                <div class="col-md-12">
                                    <label class="form-label fw-semibold">Condiciones de Entrega (Remito)</label>
                                    <textarea name="observaciones_remito_agencia" class="form-control" rows="2" 
                                              placeholder="Condiciones de entrega para el remito..."><?= isset($_POST['observaciones_remito_agencia']) ? htmlspecialchars($_POST['observaciones_remito_agencia'], ENT_QUOTES, 'UTF-8') : '' ?></textarea>
                                </div>
                            </div>
                        </div>

                        <!-- Bloque dinámico: Retiro en Depósito / Entrega Directa -->
                        <div id="panel_directo" class="tipo-panel" style="<?= (!isset($_POST['tipo_transporte']) || $_POST['tipo_transporte'] !== 'directo') ? 'display: none;' : '' ?>">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold"><i class="bi bi-person me-1 text-primary"></i> Persona que retira (opcional)</label>
                                    <input type="text" name="receptor_nombre_directo" class="form-control"
                                           placeholder="Nombre y apellido de quien retira"
                                           value="<?= isset($_POST['receptor_nombre_directo']) ? htmlspecialchars($_POST['receptor_nombre_directo'], ENT_QUOTES, 'UTF-8') : '' ?>">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold"><i class="bi bi-card-text me-1 text-primary"></i> C.I. / Documento</label>
                                    <input type="text" name="cedula_directo" class="form-control"
                                           placeholder="Cédula de quien retira"
                                           value="<?= isset($_POST['cedula_directo']) ? htmlspecialchars($_POST['cedula_directo'], ENT_QUOTES, 'UTF-8') : '' ?>">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold"><i class="bi bi-telephone me-1 text-primary"></i> Teléfono</label>
                                    <input type="text" name="celular_directo" id="celularDirecto" class="form-control"
                                           placeholder="Celular de contacto"
                                           value="<?= isset($_POST['celular_directo']) ? htmlspecialchars($_POST['celular_directo'], ENT_QUOTES, 'UTF-8') : '' ?>">
                                </div>
                                <div class="col-md-8">
                                    <label class="form-label fw-semibold"><i class="bi bi-geo-alt me-1 text-primary"></i> Dirección de Entrega</label>
                                    <input type="text" name="direccion_entrega_directo" id="direccionEntregaDirecto" class="form-control"
                                           placeholder="Dirección del cliente o destino de entrega..."
                                           value="<?= isset($_POST['direccion_entrega_directo']) ? htmlspecialchars($_POST['direccion_entrega_directo'], ENT_QUOTES, 'UTF-8') : '' ?>">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold"><i class="bi bi-pin-map me-1 text-primary"></i> Localidad / Dpto.</label>
                                    <input type="text" name="localidad_entrega_directo" id="localidadEntregaDirecto" class="form-control"
                                           placeholder="Ej: Montevideo"
                                           value="<?= isset($_POST['localidad_entrega_directo']) ? htmlspecialchars($_POST['localidad_entrega_directo'], ENT_QUOTES, 'UTF-8') : '' ?>">
                                </div>
                                <div class="col-md-12">
                                    <label class="form-label fw-semibold">Condiciones de Entrega (Remito)</label>
                                    <textarea name="observaciones_remito_directo" class="form-control" rows="2" 
                                              placeholder="Condiciones de retiro / entrega directa..."><?= isset($_POST['observaciones_remito_directo']) ? htmlspecialchars($_POST['observaciones_remito_directo'], ENT_QUOTES, 'UTF-8') : '' ?></textarea>
                                </div>
                            </div>
                        </div>

                        <div class="mt-2">
                            <small class="text-info d-flex align-items-center">
                                <i class="bi bi-info-circle me-1"></i>
                                Se asignará automáticamente un número de remito correlativo (Formato: R000001, etc.).
                            </small>
                        </div>
                    </div>

                    <div class="table-container">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <label class="form-label fw-semibold mb-0">Productos a retirar <span class="text-danger">*</span></label>
                            <div>
                                <button type="button" class="btn btn-primary btn-sm me-2" id="openQuickProductBtn" data-bs-toggle="modal" data-bs-target="#quickProductModal">
                                    <i class="bi bi-plus-lg"></i> Nuevo Producto
                                </button>
                                <button type="button" class="btn btn-outline-success btn-sm" id="addRowBtn">
                                    <i class="bi bi-plus-circle"></i> Agregar producto
                                </button>
                            </div>
                        </div>
                        
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle me-2"></i>
                            <strong>Importante:</strong> Si un producto tiene múltiples lotes, agregue una fila separada para cada lote. 
                            Esto le permite controlar exactamente de qué lote se retiran los productos.
                        </div>
                        
                        <div class="table-responsive">
                            <table class="table" id="tabla_productos">
                                <thead>
                                    <tr>
                                        <th width="35%">Producto</th>
                                        <th width="15%">Cantidad a retirar</th>
                                        <th width="25%">Stock disponible / Lote</th>
                                        <th width="15%">Seleccionar Lote</th>
                                        <th width="10%">Acción</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td>
                                            <div class="product-search-container">
                                                <input type="text" class="form-control search-input" 
                                                       placeholder="Seleccione cliente primero..." 
                                                       autocomplete="off"
                                                       readonly
                                                       onkeyup="searchProduct(this)"
                                                       onclick="handleProductClick(this)"
                                                       onfocus="handleProductFocus(this)">
                                                <input type="hidden" name="producto_id[]" value="">
                                                <input type="hidden" name="stock_id[]" value="">
                                            </div>
                                        </td>
                                        <td>
                                            <input type="number" step="1" min="1" name="cantidad[]" class="form-control" 
                                                   required placeholder="1" title="Cantidad entera a retirar (sin decimales)"
                                                   onchange="checkStock(this)"
                                                   onkeydown="if(event.key === '.' || event.key === ',' || event.key === 'e' || event.key === 'E' || event.key === '-' || event.key === '+') event.preventDefault();"
                                                   oninput="this.value = this.value.replace(/[^0-9]/g, ''); checkStock(this);">
                                        </td>
                                        <td>
                                            <div class="stock-info">Seleccione producto</div>
                                        </td>
                                        <td>
                                            <select class="form-select lote-select" name="lote_select[]" onchange="selectLote(this)" disabled>
                                                <option value="">Automático (FEFO)</option>
                                            </select>
                                        </td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-outline-danger btn-remove-row" 
                                                    tabindex="-1" title="Eliminar fila">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="form-actions">
                        <a href="list.php" class="btn btn-secondary">
                            <i class="bi bi-arrow-left-circle"></i> Volver
                        </a>
                        <button type="submit" name="guardar" class="btn btn-danger">
                            <i class="bi bi-box-arrow-up"></i> Registrar salidas
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Portal global para el dropdown de búsqueda de productos -->
    <div id="searchDropdownPortal"></div>

    <!-- Modal Alta Rápida de Producto -->
    <div class="modal fade" id="quickProductModal" tabindex="-1" aria-labelledby="quickProductModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content shadow-lg border-0 rounded-4">
                <div class="modal-header bg-primary text-white rounded-top-4">
                    <h5 class="modal-title" id="quickProductModalLabel"><i class="bi bi-box-seam me-2"></i>Alta Rápida de Producto</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="quickProductForm">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                    <div class="modal-body p-4">
                        <div id="quickProductAlert" class="alert alert-danger d-none"></div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Cliente <span class="text-danger">*</span></label>
                                <select name="cliente_id" id="qp_cliente_id" class="form-select" required>
                                    <option value="">Seleccione un cliente...</option>
                                    <?php foreach($clientes as $c): ?>
                                        <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['razon_social'], ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Código Producto</label>
                                <input type="text" name="codigo" id="qp_codigo" class="form-control" placeholder="Autogenerado si se deja vacío">
                            </div>
                            <div class="col-md-12">
                                <label class="form-label fw-semibold">Descripción del Producto <span class="text-danger">*</span></label>
                                <input type="text" name="descripcion" id="qp_descripcion" class="form-control" placeholder="Ej: Pallet Harina 000 x 25kg" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Unidad de Medida</label>
                                <input type="text" name="unidad" id="qp_unidad" class="form-control" placeholder="Ej: unidades, kg" value="unidades">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Precio Unitario ($)</label>
                                <input type="number" step="0.01" min="0" name="precio" id="qp_precio" class="form-control" value="0.00" placeholder="0.00" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Volumen Unitario (m³)</label>
                                <input type="number" step="0.0001" min="0" name="volumen" id="qp_volumen" class="form-control" placeholder="0.0004">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer bg-light rounded-bottom-4">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-primary" id="qp_saveBtn">
                            <i class="bi bi-check-lg me-1"></i> Guardar Producto
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Datos de clientes y terceros desde PHP
        const clientes = <?= json_encode($clientes, JSON_UNESCAPED_UNICODE) ?>;
        const todosTerceros = <?= json_encode($terceros, JSON_UNESCAPED_UNICODE) ?>;
        const agencias = <?= json_encode($agencias, JSON_UNESCAPED_UNICODE) ?>;
        let filteredClients = [];
        let filteredProducts = []; // Productos filtrados por cliente
        let stockData = {};

        // Referencias a elementos
        const lugarSelect = document.getElementById('lugarSelect');
        const terceroSelect = document.getElementById('terceroSelect');
        const stockForm = document.getElementById('stockForm');
        const fechaSalidaInput = document.getElementById('fechaSalida');
        const clienteSearchInput = document.getElementById('clienteSearchInput');
        const clienteIdInput = document.getElementById('clienteIdInput');

        // Clave de caché del stock: incluye la fecha de salida
        function stockKey(productoId, clienteId, lugarId) {
            const fecha = fechaSalidaInput ? fechaSalidaInput.value : '';
            return `${productoId}-${clienteId}-${lugarId}-${fecha}`;
        }

        // Precargar dirección/localidad/teléfono del cliente en Entrega Directa
        function precargarDatosClienteDirecto(clienteId) {
            const inpDir = document.getElementById('direccionEntregaDirecto');
            const inpLoc = document.getElementById('localidadEntregaDirecto');
            const inpCel = document.getElementById('celularDirecto');
            const cl = clientes.find(c => String(c.id) === String(clienteId));
            if (!cl) return;
            if (inpDir && !inpDir.value.trim() && cl.direccion) inpDir.value = cl.direccion;
            if (inpLoc && !inpLoc.value.trim()) {
                const locPartes = [cl.localidad || '', cl.departamento || ''].filter(Boolean);
                if (locPartes.length) inpLoc.value = locPartes.join(', ');
            }
            if (inpCel && !inpCel.value.trim() && cl.telefono) inpCel.value = cl.telefono;
        }

        // Función para actualizar terceros asociados al cliente
        function actualizarTercerosPorCliente(clienteId, preselectedId = null) {
            precargarDatosClienteDirecto(clienteId);
            const select = document.getElementById('terceroSelect');
            const help = document.getElementById('terceroHelp');
            if (!select) return;

            select.innerHTML = '';

            if (!clienteId) {
                select.innerHTML = '<option value="">Seleccione un cliente primero...</option>';
                if (help) help.innerHTML = '<i class="bi bi-info-circle me-1"></i>Seleccione un cliente para ver sus terceros asociados.';
                return;
            }

            const filtrados = todosTerceros.filter(t => String(t.cliente_id) === String(clienteId));

            if (filtrados.length === 0) {
                const opt = document.createElement('option');
                opt.value = '';
                opt.textContent = '(Sin terceros registrados para este cliente)';
                select.appendChild(opt);
                if (help) {
                    help.innerHTML = '<span class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Este cliente no tiene terceros asociados. Puede crearlos en <a href="../terceros/add.php" target="_blank" class="fw-semibold">Terceros</a> o elegir <a href="#" id="linkCambiarAgencia" class="fw-semibold">Agencia de Transporte</a>.</span>';
                    const linkAg = document.getElementById('linkCambiarAgencia');
                    if (linkAg) {
                        linkAg.onclick = (e) => {
                            e.preventDefault();
                            const rAg = document.getElementById('tipo_agencia');
                            if (rAg) { rAg.checked = true; rAg.dispatchEvent(new Event('change')); }
                        };
                    }
                }
            } else {
                const optDefault = document.createElement('option');
                optDefault.value = '';
                optDefault.textContent = 'Seleccione un tercero (' + filtrados.length + ' disponible' + (filtrados.length > 1 ? 's' : '') + ')...';
                select.appendChild(optDefault);

                filtrados.forEach(t => {
                    const opt = document.createElement('option');
                    opt.value = t.id;
                    opt.textContent = `${t.nombre} ${t.apellido}`;
                    if (preselectedId && String(preselectedId) === String(t.id)) {
                        opt.selected = true;
                    }
                    select.appendChild(opt);
                });

                if (help) {
                    help.innerHTML = `<i class="bi bi-check-circle text-success me-1"></i>Mostrando ${filtrados.length} tercero(s) exclusivos de este cliente.`;
                }
            }

            // Poblar también el selector opcional de tercero destinatario dentro del bloque Agencia
            const selectAg = document.getElementById('terceroAgenciaSelect');
            if (selectAg) {
                selectAg.innerHTML = '<option value="">(Opcional: cargar desde Tercero)</option>';
                filtrados.forEach(t => {
                    const optAg = document.createElement('option');
                    optAg.value = t.id;
                    const locTxt = t.localidad ? ` - ${t.localidad}` : '';
                    optAg.textContent = `${t.nombre} ${t.apellido}${locTxt}`;
                    selectAg.appendChild(optAg);
                });
            }
        }

        function autocompletarDestinoDesdeTercero(terceroId) {
            if (!terceroId) return;
            const t = todosTerceros.find(item => String(item.id) === String(terceroId));
            if (!t) return;
            const inpNom = document.getElementById('receptorNombreAgencia');
            const inpDir = document.getElementById('direccionEntregaAgencia');
            const inpLoc = document.getElementById('localidadEntregaAgencia');
            const inpCel = document.getElementById('celularAgencia');
            if (inpNom) inpNom.value = `${t.nombre || ''} ${t.apellido || ''}`.trim();
            if (inpDir && t.direccion) inpDir.value = t.direccion;
            if (inpLoc && t.localidad) inpLoc.value = t.localidad;
            if (inpCel && t.celular) inpCel.value = t.celular;
        }

        // Función para filtrar productos por cliente (vía AJAX)
        function filterProductsByClient(clienteId, clearSelections = false) {
            if (!clienteId) {
                filteredProducts = [];
                updateAllProductInputs(false, 'Seleccione cliente primero...');
                if (clearSelections) clearAllProductSelections();
                return;
            }

            fetch(`buscar_productos.php?cliente_id=${encodeURIComponent(clienteId)}&limit=1`)
                .then(res => res.json())
                .then(rows => {
                    if (!rows || rows.length === 0) {
                        updateAllProductInputs(false, 'Cliente sin productos registrados');
                        showAlert('Este cliente no tiene productos registrados', 'warning');
                    } else {
                        updateAllProductInputs(true, 'Buscar producto...');
                    }
                })
                .catch(() => updateAllProductInputs(true, 'Buscar producto...'));

            if (clearSelections) {
                // Limpiar todas las búsquedas activas
                clearAllProductSelections();
                // Limpiar cache de stock
                stockData = {};
            }
        }

        // Función para actualizar todos los inputs de productos
        function updateAllProductInputs(enabled, placeholder) {
            document.querySelectorAll('#tabla_productos .search-input').forEach(input => {
                input.readOnly = !enabled;
                input.placeholder = placeholder;
                hideSearchResults(input);
                
                if (enabled) {
                    input.style.backgroundColor = '#ffffff';
                    input.style.cursor = 'text';
                    input.removeAttribute('readonly');
                } else {
                    input.style.backgroundColor = '#f8f9fa';
                    input.style.cursor = 'not-allowed';
                    input.setAttribute('readonly', 'readonly');
                }
            });
        }

        // Función para limpiar todas las selecciones de productos
        function clearAllProductSelections() {
            // CORRECCIÓN: Usar un selector específico para no afectar al input del cliente.
            document.querySelectorAll('#tabla_productos .search-input').forEach(input => {
                input.value = '';
                const hiddenInputs = input.parentNode.querySelectorAll('input[type="hidden"]');
                hiddenInputs.forEach(hidden => hidden.value = '');
                hideSearchResults(input);
                
                // Limpiar también el stock info y lotes
                const row = input.closest('tr');
                if (!row) return; // Si no está en una fila, no hacer nada.
                updateStockInfo(row, null);
                
                // Limpiar el campo de cantidad
                const cantidadInput = row.querySelector('input[name="cantidad[]"]');
                if (cantidadInput) {
                    cantidadInput.value = '';
                    cantidadInput.style.borderColor = '#dee2e6';
                }
                
                // Limpiar select de lotes
                const loteSelect = row.querySelector('.lote-select');
                if (loteSelect) {
                    loteSelect.disabled = true;
                    loteSelect.innerHTML = '<option value="">Automático (FEFO)</option>';
                }
            });
        }

        // Función para buscar productos vía AJAX (stock/buscar_productos.php)
        function buscarProductosServidor(input, termino) {
            const clienteId = clienteIdInput.value;
            if (!clienteId || input.readOnly) return;

            if (input._searchAbort) input._searchAbort.abort();
            const controller = new AbortController();
            input._searchAbort = controller;

            fetch(`buscar_productos.php?cliente_id=${encodeURIComponent(clienteId)}&q=${encodeURIComponent(termino)}`, { signal: controller.signal })
                .then(res => res.json())
                .then(rows => showSearchResults(input, rows || []))
                .catch(err => {
                    if (err.name !== 'AbortError') console.error('Error al buscar productos:', err);
                });
        }

        // Función para manejar click en campo de producto
        function handleProductClick(input) {
            if (input.readOnly) return;
            buscarProductosServidor(input, '');
        }

        // Función para manejar focus en campo de producto
        function handleProductFocus(input) {
            if (input.readOnly) {
                input.blur();
                return;
            }

            if (!input.value || input.value.trim() === '') {
                buscarProductosServidor(input, '');
            }
        }

        // Función para buscar productos
        function searchProduct(input) {
            if (input.readOnly) return;

            clearTimeout(input._searchTimer);
            input._searchTimer = setTimeout(() => {
                if (document.activeElement !== input) return;
                buscarProductosServidor(input, input.value.trim());
            }, 200);
        }

        // Referencia al portal global
        const searchPortal = document.getElementById('searchDropdownPortal');
        let activeSearchInput = null;

        // Función para mostrar resultados de búsqueda (usando portal)
        function showSearchResults(input, matches = []) {
            activeSearchInput = input;
            searchPortal.innerHTML = '';

            if (!matches || matches.length === 0) {
                searchPortal.innerHTML = '<div class="dropdown-item text-muted">Sin productos</div>';
            } else {
                const limite = 50;
                matches.slice(0, limite).forEach(producto => {
                    const item = document.createElement('div');
                    item.className = 'dropdown-item';
                    const unidad = producto.unidad ? ` <span class="badge bg-light text-dark border ms-1">${producto.unidad}</span>` : '';
                    item.innerHTML = `${producto.descripcion}${unidad}`;
                    // mousedown en vez de click para que dispare antes del blur
                    item.addEventListener('mousedown', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        selectProduct(input, producto);
                    });
                    searchPortal.appendChild(item);
                });
                if (matches.length > limite) {
                    const more = document.createElement('div');
                    more.className = 'dropdown-item text-muted';
                    more.textContent = `... y ${matches.length - limite} más. Escriba para refinar la búsqueda.`;
                    searchPortal.appendChild(more);
                }
            }

            // Posicionar el portal justo debajo del input
            const rect = input.getBoundingClientRect();
            searchPortal.style.top  = (rect.bottom + window.scrollY + 2) + 'px';
            searchPortal.style.left = (rect.left  + window.scrollX)      + 'px';
            searchPortal.style.width = rect.width + 'px';
            // Usar position fixed (sin scroll offset) para que siga al viewport
            searchPortal.style.top  = (rect.bottom + 2) + 'px';
            searchPortal.style.left = rect.left + 'px';
            searchPortal.style.position = 'fixed';
            searchPortal.classList.add('visible');
        }

        // Función para ocultar resultados
        function hideSearchResults(input) {
            if (activeSearchInput === input || input === null) {
                searchPortal.classList.remove('visible');
                activeSearchInput = null;
            }
        }

        // Función para seleccionar un producto
        function selectProduct(input, producto) {
            console.log('Producto seleccionado:', producto.descripcion);
            input.value = producto.descripcion;
            
            const hiddenInputProducto = input.parentNode.querySelector('input[name="producto_id[]"]');
            if (hiddenInputProducto) {
                hiddenInputProducto.value = producto.id;
            }
            
            hideSearchResults(input);
            
            // Limpiar stock anterior y mostrar "Cargando..."
            const row = input.closest('tr');
            updateStockInfo(row, 'loading');
            
            // Limpiar select de lotes
            const loteSelect = row.querySelector('.lote-select');
            if (loteSelect) {
                loteSelect.disabled = true;
                loteSelect.innerHTML = '<option value="">Cargando lotes...</option>';
            }
            
            // Cargar stock del producto
            setTimeout(() => {
                loadStockInfo(row, producto.id);
            }, 300);
        }

        // Función para cargar información de stock
        function loadStockInfo(row, productoId) {
            // --- CORRECCIÓN CRÍTICA ---
            // El ID del cliente se obtiene del input oculto, no de un 'clienteSelect' que no existe.
            const clienteId = document.getElementById('clienteIdInput').value;
            const lugarId = lugarSelect.value;
            
            if (!clienteId || !lugarId) {
                updateStockInfo(row, null);
                console.error('[DEBUG] Error en loadStockInfo: Falta clienteId o lugarId.', { clienteId, lugarId });
                return;
            }

            const key = stockKey(productoId, clienteId, lugarId);
            
            if (stockData[key] !== undefined) {
                updateStockInfo(row, stockData[key]);
                loadLotesSelect(row, stockData[key]);
                return;
            }

            // Consulta AJAX real al stock
            console.log(`[DEBUG] 5. loadStockInfo: Consultando stock para producto ${productoId}, cliente ${clienteId}, lugar ${lugarId}`);
            
            fetch(`stock_disponible.php?producto_id=${productoId}&cliente_id=${clienteId}&lugar_id=${lugarId}&fecha_salida=${encodeURIComponent(fechaSalidaInput ? fechaSalidaInput.value : '')}`, {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/json'
                }
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    console.log(`[DEBUG] 6. loadStockInfo: Stock obtenido ->`, data);
                    stockData[key] = data;
                    updateStockInfo(row, data);
                    loadLotesSelect(row, data);
                } else {
                    console.error('Error en respuesta:', data.error);
                    stockData[key] = { stock_disponible: 0, lotes: [] };
                    updateStockInfo(row, stockData[key]);
                    loadLotesSelect(row, stockData[key]);
                }
            })
            .catch(error => {
                console.error('Error consultando stock:', error);
                stockData[key] = { stock_disponible: 0, lotes: [] };
                updateStockInfo(row, stockData[key]);
                loadLotesSelect(row, stockData[key]);
            });
        }

        // Función para actualizar información de stock
        function updateStockInfo(row, stockInfo) {
            const stockInfoCell = row.cells[2];
            const cantidadInput = row.querySelector('input[name="cantidad[]"]');
            
            if (stockInfo === null) {
                stockInfoCell.innerHTML = '<div class="stock-info">Seleccione producto</div>';
                return;
            }
            
            if (stockInfo === 'loading') {
                stockInfoCell.innerHTML = '<div class="stock-info">Consultando stock...</div>';
                return;
            }

            const stockTotal = parseFloat(stockInfo.stock_disponible) || 0;
            let stockHtml = `<div class="stock-info"><strong>${stockTotal.toFixed(3)}</strong> total disponible</div>`;
            
            // Mostrar información del lote seleccionado si existe
            const loteSelect = row.querySelector('.lote-select');
            if (loteSelect && loteSelect.value && stockInfo.lotes) {
                const loteSeleccionado = stockInfo.lotes.find(l => l.id == loteSelect.value);
                if (loteSeleccionado) {
                    const fechaVenc = loteSeleccionado.fecha_vencimiento ? 
                        new Date(loteSeleccionado.fecha_vencimiento).toLocaleDateString('es-ES') : 
                        'Sin fecha';
                    
                    stockHtml += `<div class="lote-info">
                        Lote: ${loteSeleccionado.lote || 'Sin código'} | 
                        ${parseFloat(loteSeleccionado.cantidad).toFixed(3)} disponibles | 
                        Vence: ${fechaVenc}
                    </div>`;
                }
            } else if (stockInfo.lotes && stockInfo.lotes.length > 0) {
                stockHtml += `<div class="lote-info lote-auto">
                    Modo automático FEFO | ${stockInfo.lotes.length} lote(s) disponible(s)
                </div>`;
            }
            
            stockInfoCell.innerHTML = stockHtml;
            
            // Verificar si la cantidad solicitada es válida
            if (cantidadInput && cantidadInput.value) {
                checkStock(cantidadInput);
            }
        }

        // Función para cargar select de lotes
        function loadLotesSelect(row, stockInfo) {
            const loteSelect = row.querySelector('.lote-select');
            if (!loteSelect || !stockInfo.lotes) return;
            
            loteSelect.innerHTML = '<option value="">Automático (FEFO)</option>';
            
            if (stockInfo.lotes && stockInfo.lotes.length > 0) {
                stockInfo.lotes.forEach(lote => {
                    const fechaVenc = lote.fecha_vencimiento ? 
                        new Date(lote.fecha_vencimiento).toLocaleDateString('es-ES') : 
                        'Sin fecha';
                    
                    const option = document.createElement('option');
                    option.value = lote.id;
                    option.textContent = `Lote: ${lote.lote || 'S/C'} | ${parseFloat(lote.cantidad).toFixed(3)} disp. | Vence: ${fechaVenc}`;
                    loteSelect.appendChild(option);
                });
                
                loteSelect.disabled = false;
            } else {
                loteSelect.disabled = true;
            }
        }

        // Función para manejar selección de lote
        function selectLote(select) {
            const row = select.closest('tr');
            const stockIdInput = row.querySelector('input[name="stock_id[]"]');
            const productoIdInput = row.querySelector('input[name="producto_id[]"]');
            
            if (stockIdInput) {
                stockIdInput.value = select.value || '';
            }
            
            // Actualizar información de stock mostrada
            if (productoIdInput && productoIdInput.value) {
                // CORRECCIÓN: Usar el input oculto para el ID del cliente.
                const clienteId = document.getElementById('clienteIdInput').value;
                const lugarId = lugarSelect.value;
                const key = `${productoIdInput.value}-${clienteId}-${lugarId}`;
                
                if (stockData[key]) {
                    updateStockInfo(row, stockData[key]);
                }
            }
            
            // Revalidar cantidad si hay una ingresada
            const cantidadInput = row.querySelector('input[name="cantidad[]"]');
            if (cantidadInput && cantidadInput.value) {
                checkStock(cantidadInput);
            }
        }

        // Función para verificar stock
        function checkStock(input) {
            // Eliminar cualquier caracter no numérico (decimales, signos, letras)
            input.value = input.value.replace(/[^0-9]/g, '');

            const row = input.closest('tr');
            const loteSelect = row.querySelector('.lote-select');
            const productoIdInput = row.querySelector('input[name="producto_id[]"]');
            const cantidadSolicitada = parseInt(input.value, 10) || 0;
            
            if (!productoIdInput || !productoIdInput.value) return;
            
            // CORRECCIÓN: Usar el input oculto para el ID del cliente.
            const clienteId = document.getElementById('clienteIdInput').value;
            const lugarId = lugarSelect.value;
            const key = `${productoIdInput.value}-${clienteId}-${lugarId}`;
            
            if (!stockData[key]) return;
            
            let stockDisponible = parseFloat(stockData[key].stock_disponible) || 0;
            
            // Si hay un lote específico seleccionado, usar su cantidad
            if (loteSelect && loteSelect.value && stockData[key].lotes) {
                const loteSeleccionado = stockData[key].lotes.find(l => l.id == loteSelect.value);
                if (loteSeleccionado) {
                    stockDisponible = parseFloat(loteSeleccionado.cantidad) || 0;
                }
            }
            
            const stockInfoCell = row.cells[2];
            const dispStr = Number.isInteger(stockDisponible) ? stockDisponible.toString() : stockDisponible.toFixed(3);
            
            if (cantidadSolicitada > stockDisponible) {
                input.style.borderColor = '#dc3545';
                
                // Actualizar mensaje de error
                let errorMsg = `Stock insuficiente. Disponible: ${dispStr}`;
                if (loteSelect && loteSelect.value) {
                    errorMsg = `Cantidad excede lo disponible en el lote seleccionado: ${dispStr}`;
                }
                
                const currentHtml = stockInfoCell.innerHTML;
                if (!currentHtml.includes('Stock insuficiente')) {
                    stockInfoCell.innerHTML = currentHtml.replace(
                        /<div class="stock-info[^"]*">[^<]+<\/div>/,
                        `<div class="stock-info stock-insufficient">${errorMsg}</div>`
                    );
                }
            } else if (cantidadSolicitada > 0) {
                input.style.borderColor = '#198754';
                
                // Restaurar información normal
                // CORRECCIÓN: Usar el input oculto para el ID del cliente.
                const clienteId = document.getElementById('clienteIdInput').value;
                const lugarId = lugarSelect.value;
                const key = `${productoIdInput.value}-${clienteId}-${lugarId}`;
                if (stockData[key]) {
                    updateStockInfo(row, stockData[key]);
                }
            } else {
                input.style.borderColor = '#dee2e6';
            }
        }

        // --- LÓGICA DE BÚSQUEDA DE CLIENTES ---
        function searchClient(input) {
            const searchTerm = input.value.toLowerCase().trim();
            let matches = [];
            if (searchTerm.length > 0) {
                matches = clientes.filter(cliente => 
                    cliente.razon_social.toLowerCase().includes(searchTerm) || 
                    (cliente.ruc && cliente.ruc.toLowerCase().includes(searchTerm))
                );
            } else {
                matches = clientes; // Mostrar todos si está vacío
            }
            showClientResults(input, matches);
        }

        function showClientResults(input, matches) {
            const dropdown = document.getElementById('clienteSearchDropdown');
            dropdown.innerHTML = '';
            
            if (matches.length === 0) {
                dropdown.innerHTML = '<div class="dropdown-message">No se encontraron clientes</div>';
            } else {
                matches.slice(0, 10).forEach(cliente => {
                    const item = document.createElement('div');
                    item.className = 'dropdown-item';
                    item.textContent = cliente.razon_social;
                    item.onclick = (e) => {
                        e.stopPropagation();
                        selectClient(input, cliente);
                    };
                    dropdown.appendChild(item);
                });
            }
            dropdown.classList.add('visible');
        }

        function selectClient(input, cliente) {
            const isDifferentClient = clienteIdInput.value && clienteIdInput.value != cliente.id;
            clienteSearchInput.value = cliente.razon_social;
            document.getElementById('clienteIdInput').value = cliente.id;
            document.getElementById('clienteSearchDropdown').classList.remove('visible');
            
            // MEJORA: Limpiar la caché de stock al cambiar de cliente para forzar nuevas consultas.
            stockData = {};

            // Disparar el filtrado de productos
            filterProductsByClient(document.getElementById('clienteIdInput').value, isDifferentClient);

            // Filtrar terceros estrictamente para este cliente
            actualizarTercerosPorCliente(cliente.id);
        }

        // Control de visibilidad de paneles de transporte (Tercero / Agencia / Directo)
        function syncPanelesTransporte() {
            const checkedRadio = document.querySelector('input[name="tipo_transporte"]:checked');
            const tipo = checkedRadio ? checkedRadio.value : 'tercero';
            const panelTercero = document.getElementById('panel_tercero');
            const panelAgencia = document.getElementById('panel_agencia');
            const panelDirecto = document.getElementById('panel_directo');

            if (panelTercero) panelTercero.style.display = (tipo === 'tercero') ? 'block' : 'none';
            if (panelAgencia) panelAgencia.style.display = (tipo === 'agencia') ? 'block' : 'none';
            if (panelDirecto) panelDirecto.style.display = (tipo === 'directo') ? 'block' : 'none';
        }

        document.querySelectorAll('input[name="tipo_transporte"]').forEach(radio => {
            radio.addEventListener('change', syncPanelesTransporte);
        });

        // Inicializar el campo de búsqueda de cliente si ya hay un ID
        document.addEventListener('DOMContentLoaded', function() {
            syncPanelesTransporte();

            if (clienteIdInput.value) {
                const selectedClient = clientes.find(c => c.id == clienteIdInput.value);
                if (selectedClient) {
                    console.log('[DEBUG] 0. DOMContentLoaded: Cliente precargado por URL ->', selectedClient);
                    clienteSearchInput.value = selectedClient.razon_social;
                    filterProductsByClient(selectedClient.id);
                }
                const preselectedTercero = <?= json_encode($_POST['tercero_id'] ?? '') ?>;
                actualizarTercerosPorCliente(clienteIdInput.value, preselectedTercero);
            }
        });

        // Ocultar dropdown de cliente al hacer clic fuera
        document.addEventListener('click', function(e) {
            if (!e.target.closest('#clienteSearchInput') && !e.target.closest('#clienteSearchDropdown')) {
                document.getElementById('clienteSearchDropdown').classList.remove('visible');
            }
        });

        // Event listeners
        // Al cambiar la fecha de salida se reconsulta el stock elegible para esa fecha
        if (fechaSalidaInput) {
            fechaSalidaInput.addEventListener('change', function() {
                stockData = {};
                document.querySelectorAll('input[name="producto_id[]"]').forEach(hiddenInput => {
                    if (hiddenInput.value) {
                        const row = hiddenInput.closest('tr');
                        updateStockInfo(row, 'loading');
                        setTimeout(() => {
                            loadStockInfo(row, hiddenInput.value);
                        }, 200);
                    }
                });
            });
        }

        lugarSelect.addEventListener('change', function() {
            console.log('Lugar cambiado, recalculando stock...');
            
            // Limpiar cache de stock al cambiar lugar
            stockData = {};
            
            // Recargar stock para todos los productos seleccionados
            document.querySelectorAll('input[name="producto_id[]"]').forEach(hiddenInput => {
                if (hiddenInput.value) {
                    const row = hiddenInput.closest('tr');
                    updateStockInfo(row, 'loading');
                    console.log(`[DEBUG] Recargando stock para producto ID: ${hiddenInput.value}`);
                    setTimeout(() => {
                        loadStockInfo(row, hiddenInput.value);
                    }, 200);
                }
            });
        });

        // Ocultar portal al hacer clic fuera
        document.addEventListener('click', function(e) {
            if (!e.target.closest('.product-search-container') && e.target !== searchPortal && !searchPortal.contains(e.target)) {
                searchPortal.classList.remove('visible');
                activeSearchInput = null;
            }
        });

        // Reubicar portal al hacer scroll o resize
        window.addEventListener('scroll', function() {
            if (activeSearchInput && searchPortal.classList.contains('visible')) {
                const rect = activeSearchInput.getBoundingClientRect();
                searchPortal.style.top  = (rect.bottom + 2) + 'px';
                searchPortal.style.left = rect.left + 'px';
                searchPortal.style.width = rect.width + 'px';
            }
        }, true);
        window.addEventListener('resize', function() {
            if (activeSearchInput && searchPortal.classList.contains('visible')) {
                const rect = activeSearchInput.getBoundingClientRect();
                searchPortal.style.top  = (rect.bottom + 2) + 'px';
                searchPortal.style.left = rect.left + 'px';
                searchPortal.style.width = rect.width + 'px';
            }
        });

        // Gestión de filas de la tabla
        document.getElementById('addRowBtn').addEventListener('click', function() {
            const table = document.getElementById('tabla_productos').getElementsByTagName('tbody')[0];
            const newRow = table.rows[0].cloneNode(true);
            
            // Limpiar valores de la nueva fila
            Array.from(newRow.querySelectorAll('input, select')).forEach(element => { 
                if (element.type === 'hidden') {
                    element.value = '';
                } else if (element.classList.contains('search-input')) {
                    element.value = '';
                    // Aplicar el estado actual del cliente
                    if (!clienteIdInput.value || element.readOnly) {
                        element.readOnly = true;
                        element.placeholder = clienteIdInput.value ? 'Cliente sin productos registrados' : 'Seleccione cliente primero...';
                        element.style.backgroundColor = '#f8f9fa';
                        element.style.cursor = 'not-allowed';
                    } else {
                        element.readOnly = false;
                        element.placeholder = 'Buscar producto...';
                        element.style.backgroundColor = '#ffffff';
                        element.style.cursor = 'text';
                    }
                    // Agregar los event handlers a la nueva fila
                    element.onclick = () => handleProductClick(element);
                    element.onfocus = () => handleProductFocus(element);
                    element.onkeyup = () => searchProduct(element);
                } else if (element.classList.contains('lote-select')) {
                    element.innerHTML = '<option value="">Automático (FEFO)</option>';
                    element.disabled = true;
                    element.onchange = () => selectLote(element);
                } else {
                    element.value = ''; 
                }
            });

            // Resetear información de stock
            newRow.cells[2].innerHTML = '<div class="stock-info">Seleccione producto</div>';
            
            table.appendChild(newRow);
            updateRemoveRowBtns();
        });

        function updateRemoveRowBtns() {
            document.querySelectorAll('.btn-remove-row').forEach(btn => {
                btn.onclick = function() {
                    const row = this.closest('tr');
                    const tbody = row.parentNode;
                    
                    if (tbody.rows.length > 1) {
                        row.remove();
                    } else {
                        showAlert('Debe mantener al menos una fila', 'warning');
                    }
                }
            });
        }
        
        // Función para mostrar alertas
        function showAlert(message, type = 'warning') {
            // Remover alertas existentes del mismo tipo
            document.querySelectorAll('.alert').forEach(alert => {
                if (alert.classList.contains(`alert-${type}`)) {
                    alert.remove();
                }
            });
            
            const alert = document.createElement('div');
            alert.className = `alert alert-${type} fade show`;
            alert.innerHTML = `<i class="bi bi-exclamation-triangle me-2"></i>${message}`;
            stockForm.insertBefore(alert, stockForm.firstChild);
            
            setTimeout(() => {
                alert.classList.remove('show');
                setTimeout(() => {
                    if (alert.parentNode) {
                        alert.remove();
                    }
                }, 150);
            }, 4000);
        }

        // Inicializar botones de eliminar fila
        updateRemoveRowBtns();

        // Validación del formulario
        stockForm.addEventListener('submit', function(e) {
            const productosIds = document.querySelectorAll('input[name="producto_id[]"]');
            const cantidades = document.querySelectorAll('input[name="cantidad[]"]');
            
            let hasValidRow = false;
            let hasStockError = false;

            for (let i = 0; i < productosIds.length; i++) {
                const productoId = productosIds[i].value;
                const cantVal = cantidades[i].value.trim();

                if (productoId || cantVal) {
                    const cantNum = Number(cantVal);
                    if (!cantVal || isNaN(cantNum) || !Number.isInteger(cantNum) || cantNum <= 0 || cantVal.includes('.') || cantVal.includes(',')) {
                        e.preventDefault();
                        showAlert('En la fila ' + (i + 1) + ': La cantidad debe ser un número entero mayor a cero (sin decimales).', 'danger');
                        cantidades[i].focus();
                        cantidades[i].style.borderColor = '#dc3545';
                        return false;
                    }
                }

                const cantidad = parseInt(cantVal, 10) || 0;

                if (productoId && cantidad > 0) {
                    hasValidRow = true;
                    
                    // Verificar stock disponible
                    const row = cantidades[i].closest('tr');
                    const loteSelect = row.querySelector('.lote-select');
                    // CORRECCIÓN: Usar el input oculto para el ID del cliente.
                    const clienteId = document.getElementById('clienteIdInput').value;
                    const lugarId = lugarSelect.value;
                    const key = stockKey(productoId, clienteId, lugarId);
                    
                    if (stockData[key]) {
                        let stockDisponible = parseFloat(stockData[key].stock_disponible) || 0;
                        
                        // Si hay un lote específico seleccionado, usar su cantidad
                        if (loteSelect && loteSelect.value && stockData[key].lotes) {
                            const loteSeleccionado = stockData[key].lotes.find(l => l.id == loteSelect.value);
                            if (loteSeleccionado) {
                                stockDisponible = parseFloat(loteSeleccionado.cantidad) || 0;
                            }
                        }
                        
                        if (cantidad > stockDisponible) {
                            hasStockError = true;
                            cantidades[i].style.borderColor = '#dc3545';
                        }
                    }
                }
            }

            if (!hasValidRow) {
                e.preventDefault();
                showAlert('Debe agregar al menos un producto con cantidad válida', 'warning');
                return false;
            }

            if (hasStockError) {
                e.preventDefault();
                showAlert('Hay productos con cantidades que exceden el stock disponible', 'danger');
                return false;
            }
        });

        // Auto-ocultar alertas existentes
        document.querySelectorAll('.alert').forEach(alert => {
            if (alert.id === 'draftBanner') return;
            setTimeout(() => {
                alert.style.transition = 'all 0.3s ease';
                alert.style.opacity = '0';
                alert.style.transform = 'translateY(-10px)';
                setTimeout(() => {
                    if (alert.parentNode) {
                        alert.remove();
                    }
                }, 300);
            }, 5000);
        });

        // --- FUNCIONALIDAD ALTA RÁPIDA DE PRODUCTO (AJAX) EN SALIDA ---
        const quickProductModal = document.getElementById('quickProductModal');
        const quickProductForm = document.getElementById('quickProductForm');
        const qpClienteSelect = document.getElementById('qp_cliente_id');
        const qpAlert = document.getElementById('quickProductAlert');

        if (quickProductModal) {
            quickProductModal.addEventListener('show.bs.modal', function() {
                qpAlert.classList.add('d-none');
                qpAlert.textContent = '';
                if (clienteIdInput.value) {
                    qpClienteSelect.value = clienteIdInput.value;
                }
            });

            quickProductForm.addEventListener('submit', function(e) {
                e.preventDefault();
                const formData = new FormData(quickProductForm);
                const btnSave = document.getElementById('qp_saveBtn');
                btnSave.disabled = true;
                btnSave.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Guardando...';

                fetch('../productos/api_add.php', {
                    method: 'POST',
                    body: formData
                })
                .then(res => res.json())
                .then(data => {
                    btnSave.disabled = false;
                    btnSave.innerHTML = '<i class="bi bi-check-lg me-1"></i> Guardar Producto';

                    if (data.success) {
                        const newProd = data.product;

                        if (clienteIdInput.value == newProd.cliente_id) {
                            filterProductsByClient(newProd.cliente_id, false);
                            const rows = document.querySelectorAll('#tabla_productos tbody tr');
                            let targetRow = null;
                            for (const r of rows) {
                                const prodId = r.querySelector('input[name="producto_id[]"]')?.value;
                                const cant = r.querySelector('input[name="cantidad[]"]')?.value;
                                if (!prodId && (!cant || cant === '0' || cant === '')) {
                                    targetRow = r;
                                    break;
                                }
                            }
                            if (!targetRow) {
                                document.getElementById('addRowBtn')?.click();
                                const allRows = document.querySelectorAll('#tabla_productos tbody tr');
                                targetRow = allRows[allRows.length - 1];
                            }
                            if (targetRow) {
                                const sInput = targetRow.querySelector('.search-input');
                                if (sInput) selectProduct(sInput, newProd);
                            }
                        } else if (!clienteIdInput.value) {
                            const cl = clientes.find(c => c.id == newProd.cliente_id);
                            if (cl) {
                                selectClient(clienteSearchInput, cl);
                                const firstRow = document.querySelector('#tabla_productos tbody tr');
                                if (firstRow) {
                                    const sInput = firstRow.querySelector('.search-input');
                                    if (sInput) selectProduct(sInput, newProd);
                                }
                            }
                        } else {
                            filterProductsByClient(clienteIdInput.value, false);
                            const cl = clientes.find(c => c.id == newProd.cliente_id);
                            const clName = cl ? cl.razon_social : 'otro cliente';
                            showAlert(`Producto <strong>${newProd.descripcion}</strong> creado para <strong>${clName}</strong>.`, 'info');
                        }

                        bootstrap.Modal.getInstance(quickProductModal).hide();
                        quickProductForm.reset();
                        showAlert(`¡Producto <strong>${newProd.descripcion}</strong> creado con éxito!`, 'success');
                        saveDraft();
                    } else {
                        qpAlert.textContent = data.error || 'Ocurrió un error al guardar el producto.';
                        qpAlert.classList.remove('d-none');
                    }
                })
                .catch(err => {
                    btnSave.disabled = false;
                    btnSave.innerHTML = '<i class="bi bi-check-lg me-1"></i> Guardar Producto';
                    qpAlert.textContent = 'Error de conexión con el servidor.';
                    qpAlert.classList.remove('d-none');
                });
            });
        }

        // --- AUTOGUARDADO DE BORRADOR (LOCALSTORAGE) EN SALIDA ---
        const CURRENT_USER_ID = <?= (int)($_SESSION['user_id'] ?? 0) ?>;
        const DRAFT_SALIDA_KEY = 'salida_stock_draft_u' + CURRENT_USER_ID;

        function saveDraft() {
            const rows = [];
            document.querySelectorAll('#tabla_productos tbody tr').forEach(r => {
                rows.push({
                    producto_id: r.querySelector('input[name="producto_id[]"]')?.value || '',
                    producto_text: r.querySelector('.search-input')?.value || '',
                    lote: r.querySelector('input[name="lote[]"]')?.value || '',
                    cantidad: r.querySelector('input[name="cantidad[]"]')?.value || ''
                });
            });

            const checkedRadio = document.querySelector('input[name="tipo_transporte"]:checked');
            const draftData = {
                cliente_id: clienteIdInput.value,
                cliente_text: clienteSearchInput.value,
                lugar_id: lugarSelect.value,
                fecha_salida: fechaSalidaInput ? fechaSalidaInput.value : '',
                tipo_transporte: checkedRadio ? checkedRadio.value : 'tercero',
                observaciones: document.querySelector('input[name="observaciones"]')?.value || '',
                tercero_id: document.getElementById('terceroSelect')?.value || '',
                agencia_id: document.getElementById('agenciaSelect')?.value || '',
                numero_guia: document.getElementById('numeroGuiaInput')?.value || '',
                observaciones_remito: document.querySelector('textarea[name="observaciones_remito"]')?.value || '',
                observaciones_remito_agencia: document.querySelector('textarea[name="observaciones_remito_agencia"]')?.value || '',
                observaciones_remito_directo: document.querySelector('textarea[name="observaciones_remito_directo"]')?.value || '',
                rows: rows
            };

            localStorage.setItem(DRAFT_SALIDA_KEY, JSON.stringify(draftData));
        }

        function clearDraft() {
            localStorage.removeItem(DRAFT_SALIDA_KEY);
            localStorage.removeItem('salida_stock_draft');
        }

        function checkAndPromptDraft() {
            const rawDraft = localStorage.getItem(DRAFT_SALIDA_KEY) || localStorage.getItem('salida_stock_draft');
            if (!rawDraft) return;

            try {
                const draft = JSON.parse(rawDraft);
                if (draft.cliente_id || (draft.rows && draft.rows.some(r => r.producto_id || r.cantidad))) {
                    showDraftBanner(draft);
                }
            } catch(e) {}
        }

        function showDraftBanner(draft) {
            const alertContainer = document.querySelector('.card-body');
            const banner = document.createElement('div');
            banner.className = 'alert alert-warning d-flex justify-content-between align-items-center mb-4';
            banner.id = 'draftBanner';
            banner.innerHTML = `
                <div>
                    <i class="bi bi-hdd-fill me-2"></i>
                    <strong>Borrador no guardado encontrado:</strong> Tienes datos de una salida anterior sin finalizar.
                </div>
                <div>
                    <button type="button" class="btn btn-sm btn-primary me-2" id="btnRestoreDraft"><i class="bi bi-arrow-counterclockwise"></i> Restaurar Borrador</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btnDiscardDraft"><i class="bi bi-x-circle"></i> Descartar</button>
                </div>
            `;
            alertContainer.insertBefore(banner, alertContainer.firstChild);

            document.getElementById('btnRestoreDraft').onclick = function() {
                restoreDraftData(draft);
                banner.remove();
                showAlert('Borrador restaurado con éxito.', 'success');
            };

            document.getElementById('btnDiscardDraft').onclick = function() {
                clearDraft();
                banner.remove();
            };
        }

        function restoreDraftData(draft) {
            if (draft.cliente_id) {
                clienteIdInput.value = draft.cliente_id;
                clienteSearchInput.value = draft.cliente_text || '';
                filterProductsByClient(draft.cliente_id);
                actualizarTercerosPorCliente(draft.cliente_id, draft.tercero_id || null);
            }
            if (draft.tipo_transporte) {
                const r = document.querySelector(`input[name="tipo_transporte"][value="${draft.tipo_transporte}"]`);
                if (r) {
                    r.checked = true;
                    syncPanelesTransporte();
                }
            }
            if (draft.lugar_id) lugarSelect.value = draft.lugar_id;
            if (draft.fecha_salida && fechaSalidaInput) fechaSalidaInput.value = draft.fecha_salida;
            if (draft.observaciones && document.querySelector('input[name="observaciones"]')) document.querySelector('input[name="observaciones"]').value = draft.observaciones;
            if (draft.agencia_id && document.getElementById('agenciaSelect')) document.getElementById('agenciaSelect').value = draft.agencia_id;
            if (draft.numero_guia && document.getElementById('numeroGuiaInput')) document.getElementById('numeroGuiaInput').value = draft.numero_guia;
            if (draft.observaciones_remito && document.querySelector('textarea[name="observaciones_remito"]')) document.querySelector('textarea[name="observaciones_remito"]').value = draft.observaciones_remito;
            if (draft.observaciones_remito_agencia && document.querySelector('textarea[name="observaciones_remito_agencia"]')) document.querySelector('textarea[name="observaciones_remito_agencia"]').value = draft.observaciones_remito_agencia;
            if (draft.observaciones_remito_directo && document.querySelector('textarea[name="observaciones_remito_directo"]')) document.querySelector('textarea[name="observaciones_remito_directo"]').value = draft.observaciones_remito_directo;

            if (draft.rows && draft.rows.length > 0) {
                const tbody = document.querySelector('#tabla_productos tbody');
                if (tbody && tbody.rows.length > 0) {
                    while (tbody.rows.length > 1) tbody.deleteRow(1);
                    const initialRow = tbody.rows[0];

                    draft.rows.forEach(r => {
                        document.getElementById('addRowBtn').click();
                        const lastRow = tbody.lastElementChild;
                        if (r.producto_id) {
                            const pidInput = lastRow.querySelector('input[name="producto_id[]"]');
                            if (pidInput) pidInput.value = r.producto_id;
                            const sInput = lastRow.querySelector('.search-input');
                            if (sInput) sInput.value = r.producto_text || '';
                        }
                        if (r.lote && lastRow.querySelector('input[name="lote[]"]')) lastRow.querySelector('input[name="lote[]"]').value = r.lote;
                        if (r.cantidad && lastRow.querySelector('input[name="cantidad[]"]')) lastRow.querySelector('input[name="cantidad[]"]').value = r.cantidad;
                    });

                    if (initialRow && tbody.rows.length > draft.rows.length) {
                        initialRow.remove();
                    }
                }
            }
        }

        if (stockForm) {
            stockForm.addEventListener('input', saveDraft);
            stockForm.addEventListener('change', saveDraft);

            // Si la carga fue procesada con éxito por el servidor, limpiar el borrador ahora
            <?php if (!empty($success)): ?>
                clearDraft();
            <?php endif; ?>
        }

        // Keep-Alive de sesión cada 3 minutos para evitar que la sesión PHP expire mientras se cargan datos
        setInterval(function() {
            fetch('../ajax/keepalive.php', { method: 'GET', credentials: 'same-origin' })
                .then(r => r.json())
                .then(res => {
                    if (res && res.logged_in === false) {
                        if (!document.getElementById('sessionWarningAlert')) {
                            const alertBox = document.createElement('div');
                            alertBox.id = 'sessionWarningAlert';
                            alertBox.className = 'alert alert-danger fixed-top m-3 shadow-lg d-flex justify-content-between align-items-center';
                            alertBox.style.zIndex = '9999';
                            alertBox.innerHTML = `
                                <div>
                                    <i class="bi bi-shield-exclamation fs-4 me-2"></i>
                                    <strong>¡Atención! Tu sesión de usuario ha expirado.</strong>
                                    <br><small>Tus datos están protegidos en este equipo. Abre otra pestaña para iniciar sesión y luego podrás guardar sin perder nada.</small>
                                </div>
                                <a href="../public/login.php" target="_blank" class="btn btn-danger btn-sm text-nowrap ms-3">
                                    <i class="bi bi-box-arrow-in-right me-1"></i> Iniciar Sesión en otra pestaña
                                </a>
                            `;
                            document.body.prepend(alertBox);
                        }
                    }
                })
                .catch(() => {});
        }, 180000); // Cada 3 minutos

        // Control estricto global: impedir caracteres no numéricos en cantidades
        document.addEventListener('input', function(e) {
            if (e.target && e.target.name === 'cantidad[]') {
                e.target.value = e.target.value.replace(/[^0-9]/g, '');
                checkStock(e.target);
            }
        });
        document.addEventListener('keydown', function(e) {
            if (e.target && e.target.name === 'cantidad[]') {
                if (e.key === '.' || e.key === ',' || e.key === 'e' || e.key === 'E' || e.key === '-' || e.key === '+') {
                    e.preventDefault();
                }
            }
        });

        setTimeout(checkAndPromptDraft, 300);
    </script>
</body>
</html>
<?php
// Desactivar display_errors para evitar corromper la salida binaria del PDF
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

function log_debug($message) {
    // Si se requiere debug, se puede activar mediante una constante o archivo
    if (defined('DEBUG_REMITOS') && DEBUG_REMITOS) {
        $logFile = __DIR__ . '/remito_debug.log';
        $timestamp = date('Y-m-d H:i:s');
        @file_put_contents($logFile, "[$timestamp] " . print_r($message, true) . "\n", FILE_APPEND);
    }
}

// Incluir autenticación y base de datos
require_once(__DIR__.'/../config/db.php');
require_once(__DIR__.'/../includes/auth.php');
require_login();
require_permission('remitos.ver', $pdo);

// Incluir FPDF
require_once(__DIR__.'/lib/fpdf.php');

// Obtener parámetros
$grupo_operacion = trim($_GET['grupo_operacion'] ?? '');

class RemitoPDF extends FPDF {
    public $config = [];

    function Header() {
        if (!empty($this->config)) {
            // Logo de la empresa
            if (!empty($this->config['logo_path']) && file_exists(__DIR__.'/../'.$this->config['logo_path'])) {
                $this->Image(__DIR__.'/../'.$this->config['logo_path'], 15, 12, 40);
            }

            // Datos de la empresa
            $this->SetFont('Arial', 'B', 12);
            $this->SetXY(110, 15);
            $this->CellUTF8(0, 6, $this->config['nombre_empresa'] ?? 'Nombre Empresa', 0, 1, 'R');
            $this->SetFont('Arial', '', 9);
            $this->CellUTF8(0, 5, $this->config['direccion'] ?? 'Direccion', 0, 1, 'R');
            $this->CellUTF8(0, 5, 'Tel: ' . ($this->config['telefono'] ?? 'N/A'), 0, 1, 'R');
            $this->CellUTF8(0, 5, 'RUC: ' . ($this->config['ruc'] ?? 'N/A'), 0, 1, 'R');
            $this->Ln(15); // Salto de línea después de la cabecera
        } else {
            // Si no hay cabecera, asegurar que el margen superior se respete
            $this->SetY($this->tMargin);
        }
    }

    function Footer()
    {
        // Posición a 1.5 cm del final
        $this->SetY(-15);
        // Arial italic 8
        $this->SetFont('Arial', 'I', 8);

        // Construir texto del pie de página
        $footer_text = '';
        if (!empty($this->config['sitio_web'])) {
            $footer_text .= $this->config['sitio_web'];
        }
        if (!empty($this->config['email'])) {
            $footer_text .= ($footer_text ? ' | ' : '') . 'Email: ' . $this->config['email'];
        }

        $this->CellUTF8(0, 5, $footer_text, 0, 0, 'L');
        $this->CellUTF8(0, 5, 'Pagina ' . $this->PageNo() . '/{nb}', 0, 1, 'R');
    }

    function CellUTF8($w, $h=0, $txt='', $border=0, $ln=0, $align='', $fill=false, $link='') { $this->Cell($w, $h, iconv('UTF-8', 'ISO-8859-1//IGNORE', (string)$txt), $border, $ln, $align, $fill, $link); }
    function MultiCellUTF8($w, $h, $txt, $border=0, $align='J', $fill=false) { $this->MultiCell($w, $h, iconv('UTF-8', 'ISO-8859-1//IGNORE', (string)$txt), $border, $align, $fill); }

    /**
     * Celda con ajuste automático de fuente y truncado inteligente.
     * Evita que el texto desborde o se solape con columnas adyacentes ("se junta el texto").
     */
    function CellFitUTF8($w, $h=0, $txt='', $border=0, $ln=0, $align='', $fill=false, $minFontSize=6.0) {
        $str = iconv('UTF-8', 'ISO-8859-1//IGNORE', (string)$txt);
        $origFontSize = $this->FontSizePt;
        $fontSize = $origFontSize;

        $maxW = $w - ($this->cMargin * 2);
        if ($maxW < 1) $maxW = $w;

        while ($this->GetStringWidth($str) > $maxW && $fontSize > $minFontSize) {
            $fontSize -= 0.5;
            $this->SetFontSize($fontSize);
        }

        if ($this->GetStringWidth($str) > $maxW) {
            while (strlen($str) > 2 && $this->GetStringWidth($str . '...') > $maxW) {
                $str = substr($str, 0, -1);
            }
            $str = $str . '...';
        }

        $this->Cell($w, $h, $str, $border, $ln, $align, $fill);
        $this->SetFontSize($origFontSize);
    }
}

if (!function_exists('formatearVolumen')) {
    function formatearVolumen($numero) {
        $numero = (float)$numero;
        if ($numero == 0) return '0';
        if ($numero == round($numero)) {
            return number_format($numero, 0);
        }
        $formatted = number_format($numero, 4, '.', '');
        return rtrim(rtrim($formatted, '0'), '.');
    }
}

// Resolver grupo_operacion si se pasó id o numero
require_once __DIR__ . '/../includes/lotes_helpers.php';
asegurar_esquema_lotes($pdo);
if (empty($grupo_operacion)) {
    $param_id = intval($_GET['id'] ?? $_GET['remito_id'] ?? 0);
    $param_num = trim($_GET['numero'] ?? $_GET['numero_remito'] ?? '');
    if ($param_id > 0) {
        $stmt_find = $pdo->prepare("SELECT grupo_operacion FROM remitos WHERE id = ?");
        $stmt_find->execute([$param_id]);
        $grupo_operacion = $stmt_find->fetchColumn() ?: '';
    } elseif ($param_num !== '') {
        $stmt_find = $pdo->prepare("SELECT grupo_operacion FROM remitos WHERE numero_remito = ?");
        $stmt_find->execute([$param_num]);
        $grupo_operacion = $stmt_find->fetchColumn() ?: '';
    }
}

if (empty($grupo_operacion)) {
    die('Error: Parámetro inválido. Se requiere un grupo de operación o ID de remito válido.');
}

log_debug("--- INICIO DE GENERACIÓN DE REMITO ---");
log_debug("Grupo de Operación recibido: " . $grupo_operacion);

try {
    // --- Cargar configuración de la empresa ---
    $config_data = [];
    $stmt_config = $pdo->query("SELECT clave, valor FROM configuracion");
    while ($row = $stmt_config->fetch()) {
        $config_data[$row['clave']] = $row['valor'];
    }
    log_debug("Configuración de la empresa cargada.");
    log_debug($config_data);

    // --- LÓGICA REESCRITA ---
    // No se depende de la tabla 'remitos' para los datos principales. Se construye el remito "al vuelo" desde los movimientos.
    log_debug("Preparando la consulta principal para obtener datos del remito...");
    $stmt = $pdo->prepare("
        SELECT 
            m.grupo_operacion,
            m.tipo as tipo_movimiento,
            COALESCE(r.fecha_emision, m.fecha_creacion, NOW()) as fecha_emision,
            r.numero_remito,
            r.condiciones_entrega,
            r.estado as remito_estado,
            r.fecha_entrega,
            r.receptor_nombre,
            r.cedula as remito_cedula,
            r.celular as remito_celular,
            r.direccion_entrega,
            r.localidad_entrega,
            u_ent.nombre as usuario_entrega_nombre,
            COALESCE(r.numero_guia, m.numero_guia) as numero_guia,
            COALESCE(r.agencia_id, m.agencia_id) as agencia_id,
            ag.nombre as agencia_nombre, ag.telefono as agencia_telefono, ag.direccion as agencia_direccion, ag.contacto as agencia_contacto,
            t.id as tercero_doc, t.nombre as tercero_nombre, t.apellido as tercero_apellido,
            t.email as tercero_email, t.celular as tercero_celular,
            t.direccion as tercero_direccion, t.localidad as tercero_localidad,
            c.razon_social, c.ruc, c.direccion, c.localidad, c.departamento,
            (SELECT GROUP_CONCAT(DISTINCT CONCAT(d.nombre, ' - ', l.codigo) SEPARATOR ', ') 
             FROM movimientos_stock m_loc 
             LEFT JOIN lugares l ON m_loc.lugar_id = l.id 
             LEFT JOIN depositos d ON l.deposito_id = d.id
             WHERE m_loc.grupo_operacion = m.grupo_operacion) as lugar_completo,
            (SELECT GROUP_CONCAT(DISTINCT m_obs.observaciones SEPARATOR ' | ') 
             FROM movimientos_stock m_obs WHERE m_obs.grupo_operacion = m.grupo_operacion) as observaciones,
            (SELECT GROUP_CONCAT(DISTINCT m_doc.numero_documento_cliente SEPARATOR ', ')
             FROM movimientos_stock m_doc 
             WHERE m_doc.grupo_operacion = m.grupo_operacion 
             AND m_doc.numero_documento_cliente IS NOT NULL 
             AND m_doc.numero_documento_cliente != '') as numero_documento_cliente
        FROM movimientos_stock m
        LEFT JOIN clientes c ON m.cliente_id = c.id
        LEFT JOIN terceros t ON m.tercero_id = t.id
        LEFT JOIN remitos r ON m.grupo_operacion = r.grupo_operacion
        LEFT JOIN usuarios u_ent ON r.usuario_entrega_id = u_ent.id
        LEFT JOIN agencias ag ON COALESCE(r.agencia_id, m.agencia_id) = ag.id
        WHERE m.grupo_operacion = ?
        LIMIT 1
    ");

    log_debug("Ejecutando consulta principal con grupo_operacion: " . $grupo_operacion);
    $stmt->execute([$grupo_operacion]);
    $datos = $stmt->fetch();
    log_debug("Datos del remito obtenidos:");
    log_debug($datos);

    if (!$datos) {
        log_debug("FATAL: No se encontraron datos para el remito. El script terminará.");
        die('Error: No se encontraron datos para el remito especificado. Revisa el log remito_debug.log para más detalles.');
    }

    // Obtener todos los productos del mismo grupo (tanto entrada como salida)
    $productos_grupo = [];
    log_debug("Preparando la consulta de productos...");
    $stmt_grupo = $pdo->prepare("
            SELECT 
                p.codigo, p.descripcion, p.unidad,
                p.volumen, p.precio,
                COALESCE(NULLIF(m.cantidad_revisada, 0), m.cantidad) as cantidad_final,
                COALESCE(s.lote, m.lote) as lote,
                COALESCE(s.fecha_vencimiento, m.fecha_vencimiento) as fecha_vencimiento,
                m.numero_documento_cliente
            FROM movimientos_stock m
            LEFT JOIN stock s ON m.stock_id = s.id
            LEFT JOIN productos p ON COALESCE(m.producto_id, s.producto_id) = p.id
            WHERE m.grupo_operacion = ? 
              AND m.tipo IN ('entrada', 'salida') 
              AND (m.estado IN ('pendiente', 'revisado_operario', 'aprobado') 
                   OR (SELECT r2.estado FROM remitos r2 WHERE r2.grupo_operacion = m.grupo_operacion LIMIT 1) = 'anulado'
                   OR (SELECT COUNT(*) FROM movimientos_stock m_chk WHERE m_chk.grupo_operacion = m.grupo_operacion AND m_chk.estado != 'rechazado') = 0)
            ORDER BY p.descripcion, COALESCE(s.lote, m.lote)
        ");
    
    log_debug("Ejecutando consulta de productos con grupo_operacion: " . $grupo_operacion);
    $stmt_grupo->execute([$grupo_operacion]);
    $productos_grupo = $stmt_grupo->fetchAll();
    log_debug("Productos del grupo obtenidos (" . count($productos_grupo) . " items):");
    log_debug($productos_grupo);

    if (empty($productos_grupo)) {
        log_debug("ADVERTENCIA: No se encontraron productos asociados a este grupo de operación. El remito podría salir vacío.");
    }

    // Modo Preimpreso (Hoja A4 de imprenta Las Marías con membrete y correlativo preimpreso)
    $formato_impresion = strtolower(trim((string)($_GET['formato'] ?? 'completo')));
    if (in_array($formato_impresion, ['preimpreso', 'preimpreso_salida', 'preimpreso_recepcion', 'preimpreso_despacho'], true)) {
        require_once __DIR__ . '/lib/remito_preimpreso_renderer.php';

        $es_entrada_pre = (($datos['tipo_movimiento'] ?? '') === 'entrada');
        if ($formato_impresion === 'preimpreso_recepcion') {
            $variante_pre = 'recepcion';
        } elseif ($formato_impresion === 'preimpreso_despacho') {
            $variante_pre = 'despacho';
        } elseif ($formato_impresion === 'preimpreso_salida') {
            $variante_pre = 'salida';
        } else {
            // Automático según operación: Entrada -> Recepción; Salida con agencia -> Despacho; Salida directa/tercero -> Salida
            if ($es_entrada_pre) {
                $variante_pre = 'recepcion';
            } elseif (!empty($datos['agencia_nombre'])) {
                $variante_pre = 'despacho';
            } else {
                $variante_pre = 'salida';
            }
        }

        $tercero_full = trim(($datos['tercero_nombre'] ?? '') . ' ' . ($datos['tercero_apellido'] ?? ''));
        $dest_base = !empty($datos['receptor_nombre'])
            ? (string)$datos['receptor_nombre']
            : ($tercero_full !== '' ? $tercero_full : (string)($datos['razon_social'] ?? 'Cliente'));
        $dest_nombre = $dest_base;
        if ($variante_pre === 'salida' && !empty($datos['agencia_nombre'])) {
            $guia_p = !empty($datos['numero_guia']) ? ' | Guia: ' . $datos['numero_guia'] : '';
            $dest_nombre = $dest_base . ' (Ag: ' . $datos['agencia_nombre'] . $guia_p . ')';
        }

        $dest_dir = trim((string)(!empty($datos['direccion_entrega'])
            ? $datos['direccion_entrega']
            : (!empty($datos['tercero_direccion']) ? $datos['tercero_direccion'] : ($datos['direccion'] ?? ''))));
        $dest_loc = trim((string)(!empty($datos['localidad_entrega'])
            ? $datos['localidad_entrega']
            : (!empty($datos['tercero_localidad']) ? $datos['tercero_localidad'] : trim(($datos['localidad'] ?? '') . (!empty($datos['departamento']) ? ', ' . $datos['departamento'] : '')))));
        $dest_dir_full = trim($dest_dir . ($dest_loc !== '' ? ($dest_dir !== '' ? ' - ' : '') . $dest_loc : ''));

        $contactos_dest = array_values(array_unique(array_filter([
            trim((string)($datos['remito_celular'] ?? '')),
            trim((string)($datos['tercero_celular'] ?? '')),
            trim((string)($datos['tercero_email'] ?? '')),
            !empty($datos['agencia_telefono']) ? ('Ag: ' . trim((string)$datos['agencia_telefono'])) : '',
        ])));

        $cond_pre = trim((string)($datos['condiciones_entrega'] ?? ''));
        $obs_pre  = trim((string)($datos['observaciones'] ?? ''));
        if ($cond_pre !== '' && $obs_pre !== '' && mb_strtolower($cond_pre, 'UTF-8') === mb_strtolower($obs_pre, 'UTF-8')) {
            $obs_pre = '';
        }
        $obs_combinada = trim(implode(' | ', array_filter([$cond_pre, $obs_pre])));

        $cli_dir_full = trim((string)($datos['direccion'] ?? ''));
        $cli_loc_full = trim((string)($datos['localidad'] ?? '') . (!empty($datos['departamento']) ? ', ' . $datos['departamento'] : ''));
        if ($cli_loc_full !== '') {
            $cli_dir_full = $cli_dir_full !== '' ? ($cli_dir_full . ' - ' . $cli_loc_full) : $cli_loc_full;
        }

        $ref_parts = [];
        if (!empty($datos['numero_remito'])) $ref_parts[] = 'Ref. WMS: ' . $datos['numero_remito'];
        if (!empty($datos['numero_documento_cliente'])) $ref_parts[] = 'Doc: ' . $datos['numero_documento_cliente'];

        $contacto_ag = trim(implode(' / ', array_filter([
            trim((string)($datos['agencia_contacto'] ?? '')),
            trim((string)($datos['agencia_telefono'] ?? '')),
        ])));
        $retira_txt = !empty($datos['agencia_nombre'])
            ? ('Agencia (' . $datos['agencia_nombre'] . ')')
            : ($tercero_full !== '' ? ('Tercero (' . $tercero_full . ')') : (!empty($datos['receptor_nombre']) ? ('Cliente (' . $datos['receptor_nombre'] . ')') : 'Cliente'));
        $fecha_desp = !empty($datos['fecha_entrega'])
            ? date('d/m/Y H:i', strtotime((string)$datos['fecha_entrega']))
            : (!empty($datos['fecha_emision']) ? date('d/m/Y H:i', strtotime((string)$datos['fecha_emision'])) : date('d/m/Y H:i'));

        $estado_rem_pre = strtolower((string)($datos['remito_estado'] ?? 'borrador'));
        $filename_pre = 'Remito_Preimpreso_' . ($datos['numero_remito'] ?? 'SIN_NUMERO') . '_' . date('Y-m-d') . '.pdf';

        renderizar_remito_preimpreso([
            'variante'           => $variante_pre,
            'fecha'              => date('d/m/Y', strtotime((string)($datos['fecha_emision'] ?? date('Y-m-d')))),
            'numero_orden'       => trim((string)($datos['numero_documento_cliente'] ?? '')),
            'cliente_nombre'     => (string)($datos['razon_social'] ?? 'N/A'),
            'cliente_ruc'        => (string)($datos['ruc'] ?? ''),
            'cliente_direccion'  => $cli_dir_full,
            'dest_nombre'        => $dest_nombre,
            'dest_direccion'     => $dest_dir_full,
            'dest_contacto'      => implode(' / ', array_slice($contactos_dest, 0, 2)),
            'items'              => $productos_grupo,
            'mostrar_col_remito' => false,
            'observaciones'      => $obs_combinada,
            'ref_footer'         => implode(' | ', $ref_parts),
            'es_borrador'        => ($estado_rem_pre === 'borrador'),
            'es_anulado'         => ($estado_rem_pre === 'anulado'),
            'despacho'           => [
                'agencia'             => (string)($datos['agencia_nombre'] ?? ''),
                'guia'                => (string)($datos['numero_guia'] ?? ''),
                'contacto_agencia'    => $contacto_ag,
                'retira'              => $retira_txt,
                'fecha_hora_despacho' => $fecha_desp,
                'destino_final'       => $dest_base,
                'direccion_entrega'   => $dest_dir,
                'localidad'           => $dest_loc,
                'telefono_destino'    => trim((string)($datos['remito_celular'] ?: ($datos['tercero_celular'] ?? ''))),
                'gastos_distribucion' => '',
                'pallet'              => '',
            ],
        ], $config_data, $filename_pre);
    }

    log_debug("Iniciando la creación del PDF...");
    // Crear instancia del PDF
    $pdf = new RemitoPDF('P', 'mm', 'A4'); // Orientación Portrait, mm, A4
    $pdf->config = $config_data; // Pasar la configuración al PDF
    $pdf->SetMargins(15, 15, 15);
    $pdf->SetAutoPageBreak(true, 15);
    $pdf->AliasNbPages(); // Habilitar el número total de páginas
    $pdf->AddPage();

    // --- El resto del código para generar el PDF sigue aquí ---
    // El cursor Y se establece automáticamente después de AddPage() y Header()

    $es_entrada = ($datos['tipo_movimiento'] ?? '') === 'entrada';

    // Información del remito y fecha
    $pdf->SetFont('Arial', 'B', 14);
    $pdf->CellUTF8(100, 8, 'Numero de Remito: ' . ($datos['numero_remito'] ?? '(Pendiente)'), 0, 0, 'L');
    $pdf->CellUTF8(80, 8, 'Fecha: ' . date('d/m/Y', strtotime($datos['fecha_emision'] ?? date('Y-m-d'))), 0, 1, 'R');
    
    $pdf->SetFont('Arial', 'B', 10);
    $estado_rem = strtolower($datos['remito_estado'] ?? 'borrador');
    if ($estado_rem === 'anulado') {
        $pdf->SetTextColor(220, 53, 69);
        $pdf->CellUTF8(0, 7, '*** DOCUMENTO ANULADO - MERCADERIA NO ENTREGADA / OPERACION CANCELADA ***', 1, 1, 'C');
        $pdf->Ln(1);
    } elseif ($estado_rem === 'borrador') {
        $pdf->SetTextColor(180, 83, 9);
        $pdf->CellUTF8(0, 7, '*** BORRADOR PROVISORIO - PENDIENTE DE APROBACION POR SUPERVISION ***', 1, 1, 'C');
        $pdf->Ln(1);
    } elseif ($estado_rem === 'entregado') {
        $pdf->SetTextColor(22, 101, 52);
        $info_ent = '*** MERCADERIA ENTREGADA / CONFORME';
        if (!empty($datos['fecha_entrega'])) {
            $info_ent .= ' - ' . date('d/m/Y H:i', strtotime($datos['fecha_entrega']));
        }
        if (!empty($datos['usuario_entrega_nombre'])) {
            $info_ent .= ' (Conf: ' . $datos['usuario_entrega_nombre'] . ')';
        }
        if (!empty($datos['receptor_nombre'])) {
            $info_ent .= ' [Recibio: ' . $datos['receptor_nombre'] . ']';
        }
        $info_ent .= ' ***';
        $pdf->CellUTF8(0, 7, $info_ent, 1, 1, 'C');
        $pdf->Ln(1);
    } else {
        // Emitido
        $pdf->SetTextColor(30, 64, 175);
        $pdf->CellUTF8(0, 7, '[ REMITO OFICIAL EMITIDO - DESPACHO Y TRASLADO AUTORIZADO ]', 1, 1, 'C');
        $pdf->Ln(1);
    }
    $pdf->SetTextColor(13, 110, 253);
    $pdf->CellUTF8(0, 6, $es_entrada ? '[ REMITO DE RECEPCION / INGRESO DE MERCADERIA ]' : '[ REMITO DE EGRESO / SALIDA DE MERCADERIA ]', 0, 1, 'L');
    $pdf->SetTextColor(0, 0, 0);
    
    if (!empty($datos['numero_documento_cliente'])) {
        $pdf->SetFont('Arial', 'I', 9);
        $pdf->CellUTF8(0, 5, 'Doc. Referencia / Cliente: ' . $datos['numero_documento_cliente'], 0, 1, 'L');
    }
    $pdf->Ln(3);

    // Marco para datos del emisor
    $pdf->SetFont('Arial', 'B', 12);
    $pdf->CellUTF8(0, 8, $es_entrada ? 'DATOS DEL CLIENTE / DEPOSITANTE' : 'DATOS DEL EMISOR', 0, 1, 'L');
    $pdf->SetFont('Arial', '', 10);

    // Crear marco
    $x = $pdf->GetX();
    $y = $pdf->GetY();
    $pdf->Rect($x, $y, 90, 35);

    $pdf->CellUTF8(90, 6, 'Razon Social: ' . ($datos['razon_social'] ?? 'N/A'), 0, 1, 'L');
    $pdf->CellUTF8(90, 6, 'RUT: ' . ($datos['ruc'] ?? 'N/A'), 0, 1, 'L');
    $pdf->CellUTF8(90, 6, 'Direccion: ' . ($datos['direccion'] ?? 'N/A'), 0, 1, 'L');
    if ($datos['localidad']) {
        $localidad_completa = $datos['localidad'] . ($datos['departamento'] ? ', ' . $datos['departamento'] : '');
        $pdf->CellUTF8(90, 6, 'Localidad: ' . $localidad_completa, 0, 1, 'L');
    } else {
        $pdf->Ln(6);
    }
    $pdf->CellUTF8(90, 6, '', 0, 1, 'L'); // Espacio adicional

    // Posicionar para datos del receptor / transportista al lado derecho
    $pdf->SetXY(110, $y);

    // Marco para datos del receptor / transportista
    $pdf->SetFont('Arial', 'B', 11);
    if (!empty($datos['agencia_nombre'])) {
        $pdf->CellUTF8(0, 8, 'TRANSPORTE Y DESTINO', 0, 1, 'L');
    } elseif (!empty($datos['tercero_nombre'])) {
        $pdf->CellUTF8(0, 8, $es_entrada ? 'DATOS DEL TRANSPORTISTA (TERCERO)' : 'DATOS DEL DESTINATARIO / TERCERO', 0, 1, 'L');
    } elseif (!empty($datos['receptor_nombre']) || !empty($datos['remito_cedula']) || !empty($datos['direccion_entrega'])) {
        $pdf->CellUTF8(0, 8, $es_entrada ? 'DATOS DE QUIEN ENTREGA' : 'DATOS DE RETIRO / DESTINO', 0, 1, 'L');
    } else {
        $pdf->CellUTF8(0, 8, $es_entrada ? 'DATOS DEL REMITENTE (CLIENTE)' : 'DATOS DEL RECEPTOR (CLIENTE)', 0, 1, 'L');
    }
    $pdf->SetFont('Arial', '', 9);

    // Crear marco para receptor / transporte
    $x2 = 110;
    $y2 = $pdf->GetY();
    $pdf->Rect($x2, $y2, 85, 35);

    $tercero_full = trim(($datos['tercero_nombre'] ?? '') . ' ' . ($datos['tercero_apellido'] ?? ''));
    $dest_nombre = !empty($datos['receptor_nombre'])
        ? $datos['receptor_nombre']
        : ($tercero_full !== '' ? $tercero_full : ($datos['razon_social'] ?? 'Cliente'));
    $dest_dir = !empty($datos['direccion_entrega'])
        ? $datos['direccion_entrega']
        : (!empty($datos['tercero_direccion']) ? $datos['tercero_direccion'] : ($datos['direccion'] ?? ''));
    $dest_loc = !empty($datos['localidad_entrega'])
        ? $datos['localidad_entrega']
        : (!empty($datos['tercero_localidad']) ? $datos['tercero_localidad'] : trim(($datos['localidad'] ?? '') . ($datos['departamento'] ? ', ' . $datos['departamento'] : '')));
    $dest_tel = !empty($datos['remito_celular'])
        ? $datos['remito_celular']
        : (!empty($datos['tercero_celular']) ? $datos['tercero_celular'] : '');

    $pdf->SetXY($x2 + 2, $y2 + 2);
    if (!empty($datos['agencia_nombre'])) {
        // Formato cuando se despacha por Agencia (combina agencia + destinatario/dirección real)
        $pdf->SetFont('Arial', 'B', 8.5);
        $guia_txt = !empty($datos['numero_guia']) ? ' | Guia: ' . $datos['numero_guia'] : '';
        $pdf->CellFitUTF8(81, 5, 'Agencia: ' . $datos['agencia_nombre'] . $guia_txt, 0, 1, 'L');
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetX($x2 + 2);
        $ci_dest = !empty($datos['remito_cedula']) ? ' (CI: ' . $datos['remito_cedula'] . ')' : (!empty($datos['tercero_doc']) && empty($datos['receptor_nombre']) ? ' (Doc: ' . $datos['tercero_doc'] . ')' : '');
        $pdf->CellFitUTF8(81, 5, 'Destinatario: ' . $dest_nombre . $ci_dest, 0, 1, 'L');
        $pdf->SetX($x2 + 2);
        $pdf->CellFitUTF8(81, 5, 'Direccion: ' . ($dest_dir ?: 'Sin especificar'), 0, 1, 'L');
        $pdf->SetX($x2 + 2);
        $pdf->CellFitUTF8(81, 5, 'Localidad: ' . ($dest_loc ?: 'Sin especificar'), 0, 1, 'L');
        $pdf->SetX($x2 + 2);
        $tel_linea = $dest_tel !== '' ? 'Tel. Destino: ' . $dest_tel : ('Tel. Agencia: ' . (!empty($datos['agencia_telefono']) ? $datos['agencia_telefono'] : 'N/A'));
        $pdf->CellFitUTF8(81, 5, $tel_linea, 0, 1, 'L');
    } elseif (!empty($datos['tercero_nombre'])) {
        // Formato cuando hay tercero asociado
        $pdf->SetFont('Arial', 'B', 8.5);
        $doc_t = !empty($datos['tercero_doc']) ? ' (Doc: ' . $datos['tercero_doc'] . ')' : '';
        $pdf->CellFitUTF8(81, 5, 'Tercero: ' . $tercero_full . $doc_t, 0, 1, 'L');
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetX($x2 + 2);
        $pdf->CellFitUTF8(81, 5, 'Tel: ' . ($dest_tel ?: 'N/A') . ($datos['tercero_email'] ? ' | ' . $datos['tercero_email'] : ''), 0, 1, 'L');
        if (!empty($datos['direccion_entrega']) || !empty($datos['tercero_direccion'])) {
            $pdf->SetX($x2 + 2);
            $dir_t = (!empty($datos['direccion_entrega']) ? $datos['direccion_entrega'] : $datos['tercero_direccion']);
            $loc_t = (!empty($datos['localidad_entrega']) ? $datos['localidad_entrega'] : ($datos['tercero_localidad'] ?? ''));
            $pdf->CellFitUTF8(81, 5, 'Entrega: ' . $dir_t . ($loc_t ? ', ' . $loc_t : ''), 0, 1, 'L');
        }
        $pdf->SetX($x2 + 2);
        $pdf->CellFitUTF8(81, 5, 'Cliente asoc.: ' . ($datos['razon_social'] ?? 'N/A'), 0, 1, 'L');
    } elseif (!empty($datos['receptor_nombre']) || !empty($datos['remito_cedula']) || !empty($datos['direccion_entrega'])) {
        // Retiro por persona o entrega directa con datos específicos
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->CellFitUTF8(81, 5, ($es_entrada ? 'Entrega: ' : 'Retira/Recibe: ') . ($datos['receptor_nombre'] ?: ($datos['razon_social'] ?? 'N/A')), 0, 1, 'L');
        $pdf->SetFont('Arial', '', 8.5);
        if (!empty($datos['remito_cedula']) || !empty($datos['remito_celular'])) {
            $pdf->SetX($x2 + 2);
            $partes_id = [];
            if (!empty($datos['remito_cedula'])) $partes_id[] = 'C.I.: ' . $datos['remito_cedula'];
            if (!empty($datos['remito_celular'])) $partes_id[] = 'Tel: ' . $datos['remito_celular'];
            $pdf->CellFitUTF8(81, 5, implode(' | ', $partes_id), 0, 1, 'L');
        }
        $pdf->SetX($x2 + 2);
        $pdf->CellFitUTF8(81, 5, 'Direccion: ' . ($dest_dir ?: 'Retiro en deposito'), 0, 1, 'L');
        if ($dest_loc !== '') {
            $pdf->SetX($x2 + 2);
            $pdf->CellFitUTF8(81, 5, 'Localidad: ' . $dest_loc, 0, 1, 'L');
        }
        $pdf->SetX($x2 + 2);
        $pdf->CellFitUTF8(81, 5, 'Cliente: ' . ($datos['razon_social'] ?? 'N/A'), 0, 1, 'L');
    } else {
        // Formato directo con el cliente
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->CellFitUTF8(81, 5, 'Razon Social: ' . ($datos['razon_social'] ?? 'N/A'), 0, 1, 'L');
        $pdf->SetFont('Arial', '', 9);
        $pdf->SetX($x2 + 2);
        $pdf->CellFitUTF8(81, 5, 'RUC: ' . ($datos['ruc'] ?? 'N/A'), 0, 1, 'L');
        $pdf->SetX($x2 + 2);
        $pdf->CellFitUTF8(81, 5, 'Direccion: ' . ($datos['direccion'] ?? 'N/A'), 0, 1, 'L');
        $pdf->SetX($x2 + 2);
        $pdf->CellFitUTF8(81, 5, 'Ubicacion: ' . trim(($datos['localidad'] ?? '') . ' ' . ($datos['departamento'] ?? '')), 0, 1, 'L');
    }

    // Continuar después de los marcos
    $pdf->SetXY(15, $y + 45);

    // Detalle de mercadería
    // Anchos de columna rebalanceados al ancho imprimible de 180 mm (210 - 15 - 15)
    $w_cod  = 22;
    $w_desc = 58;
    $w_cant = 18;
    $w_uni  = 18;
    $w_lote = 42; // Ampliado de 20 mm a 42 mm para dar espacio real a descripciones de lotes
    $w_venc = 22; // Ajustado de 25 mm a 22 mm
    $row_h  = 6.5;

    // Función auxiliar para imprimir encabezado de tabla
    $printTableHeader = function() use ($pdf, $w_cod, $w_desc, $w_cant, $w_uni, $w_lote, $w_venc) {
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetFillColor(230, 230, 230);
        $pdf->CellUTF8($w_cod, 7, 'Codigo', 1, 0, 'C', true);
        $pdf->CellUTF8($w_desc, 7, 'Descripcion', 1, 0, 'C', true);
        $pdf->CellUTF8($w_cant, 7, 'Cantidad', 1, 0, 'C', true);
        $pdf->CellUTF8($w_uni, 7, 'Unidad', 1, 0, 'C', true);
        $pdf->CellUTF8($w_lote, 7, 'Lote', 1, 0, 'C', true);
        $pdf->CellUTF8($w_venc, 7, 'Vencimiento', 1, 1, 'C', true);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetFillColor(255, 255, 255);
    };

    $pdf->SetFont('Arial', 'B', 11);
    $pdf->CellUTF8(0, 8, 'DETALLE DE LA MERCADERIA', 0, 1, 'L');
    $printTableHeader();

    // Datos de productos y cálculo de totales consolidados
    $total_cantidad = 0.0;
    $total_volumen  = 0.0;
    $total_valor    = 0.0;

    foreach ($productos_grupo as $producto) {
        // Control de salto de página si la siguiente fila sobrepasa el límite inferior
        if ($pdf->GetY() + $row_h > 270) {
            $pdf->AddPage();
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->CellUTF8(0, 6, 'DETALLE DE LA MERCADERIA (Continuacion)', 0, 1, 'L');
            $printTableHeader();
        }

        $cantidad_final = (float)($producto['cantidad_final'] ?? 0);
        $vol_unit       = (float)($producto['volumen'] ?? 0);
        $precio_unit    = (float)($producto['precio'] ?? 0);

        $total_cantidad += $cantidad_final;
        $total_volumen  += ($cantidad_final * $vol_unit);
        $total_valor    += ($cantidad_final * $precio_unit);

        $lote_txt = !empty($producto['lote']) ? $producto['lote'] : 'Sin Lote';
        $venc_txt = (!empty($producto['fecha_vencimiento']) && $producto['fecha_vencimiento'] !== '0000-00-00') ? date('d/m/Y', strtotime($producto['fecha_vencimiento'])) : '-';

        $pdf->CellFitUTF8($w_cod, $row_h, $producto['codigo'] ?? '', 1, 0, 'C');
        $pdf->CellFitUTF8($w_desc, $row_h, $producto['descripcion'] ?? '', 1, 0, 'L');
        $pdf->CellFitUTF8($w_cant, $row_h, number_format((float)$cantidad_final, 3), 1, 0, 'C');
        $pdf->CellFitUTF8($w_uni, $row_h, $producto['unidad'] ?? '', 1, 0, 'C');
        $pdf->CellFitUTF8($w_lote, $row_h, $lote_txt, 1, 0, 'C');
        $pdf->CellFitUTF8($w_venc, $row_h, $venc_txt, 1, 1, 'C');
    }

    // Fila resumen en tabla: Total Unidades / Bultos
    $pdf->SetFont('Arial', 'B', 8.5);
    $pdf->SetFillColor(245, 247, 250);
    $pdf->CellFitUTF8($w_cod + $w_desc, 6.5, 'TOTAL UNIDADES / BULTOS:', 1, 0, 'R', true);
    $pdf->CellFitUTF8($w_cant, 6.5, number_format((float)$total_cantidad, 3), 1, 0, 'C', true);
    $pdf->CellFitUTF8($w_uni + $w_lote + $w_venc, 6.5, '', 1, 1, 'C', true);

    $pdf->Ln(2);

    // Salto de página preventivo si el bloque resumen de carga no entra
    if ($pdf->GetY() + 18 > 270) {
        $pdf->AddPage();
    }

    // Tarjeta de Resumen Logístico de Carga (Cubicaje M³ y Valor Total)
    $box_y = $pdf->GetY();
    $pdf->SetFillColor(248, 250, 252);
    $pdf->SetDrawColor(203, 213, 225);
    $pdf->Rect(15, $box_y, 180, 15, 'DF');

    $pdf->SetXY(18, $box_y + 1.8);
    $pdf->SetFont('Arial', 'B', 8);
    $pdf->SetTextColor(100, 116, 139);
    $pdf->CellUTF8(60, 4, 'CANTIDAD TOTAL DE CARGA:', 0, 0, 'L');
    $pdf->CellUTF8(60, 4, 'VOLUMEN TOTAL (M' . chr(179) . '):', 0, 0, 'L');
    $pdf->CellUTF8(55, 4, 'VALOR DECLARADO TOTAL:', 0, 1, 'L');

    $pdf->SetXY(18, $box_y + 6.8);
    $pdf->SetFont('Arial', 'B', 10.5);

    // 1. Cantidad y renglones
    $pdf->SetTextColor(30, 41, 59);
    $pdf->CellUTF8(60, 6, count($productos_grupo) . ' renglones (' . number_format($total_cantidad, 0) . ' u.)', 0, 0, 'L');

    // 2. Volumen Total m³
    $pdf->SetTextColor(2, 132, 199);
    $vol_txt = formatearVolumen($total_volumen) . ' m' . chr(179);
    $pdf->CellUTF8(60, 6, $vol_txt, 0, 0, 'L');

    // 3. Valor Total $
    $pdf->SetTextColor(22, 101, 52);
    $val_txt = '$ ' . number_format($total_valor, 2, ',', '.');
    $pdf->CellUTF8(55, 6, $val_txt, 0, 1, 'L');

    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetDrawColor(0, 0, 0);
    $pdf->SetY($box_y + 18);

    // Evitar duplicación entre Condiciones de Entrega (remito) y Observaciones (movimientos),
    // incluyendo registros históricos que guardaron " | Remito: <condiciones>" en observaciones.
    $cond_print = trim((string)($datos['condiciones_entrega'] ?? ''));
    $obs_print  = trim((string)($datos['observaciones'] ?? ''));
    if ($cond_print !== '' && $obs_print !== '') {
        // Quitar la porción base sin eventuales sufijos " | [ANULADO]..." para comparar también con históricos
        $cond_base = trim(preg_replace('/\s*\|?\s*\[ANULADO.*$/i', '', $cond_print));
        foreach (array_unique(array_filter([$cond_print, $cond_base])) as $c_cmp) {
            $obs_print = str_replace([' | Remito: ' . $c_cmp, 'Remito: ' . $c_cmp], '', $obs_print);
            if (mb_strtolower(trim($obs_print), 'UTF-8') === mb_strtolower(trim($c_cmp), 'UTF-8')) {
                $obs_print = '';
            }
        }
        $obs_print = trim($obs_print, " |\t\n\r\0\x0B");
    }

    // Comprobar si cabe el bloque final (condiciones + observaciones + firmas)
    $espacio_necesario = 55;
    if ($cond_print !== '') $espacio_necesario += 15;
    if ($obs_print !== '') $espacio_necesario += 15;

    // Si el bloque de firmas no cabe completo, mover a página siguiente para evitar firmas huérfanas
    if ($pdf->GetY() + $espacio_necesario > 275) {
        $pdf->AddPage();
    }

    // Condiciones de entrega
    if ($cond_print !== '') {
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->CellUTF8(0, 6, 'CONDICIONES DE ENTREGA:', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 9);
        $pdf->MultiCellUTF8(0, 5, $cond_print, 0, 'L');
        $pdf->Ln(2);
    }

    // Observaciones si existen (sin duplicar condiciones de entrega)
    if ($obs_print !== '') {
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->CellUTF8(0, 6, 'OBSERVACIONES:', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 9);
        $pdf->MultiCellUTF8(0, 5, $obs_print, 0, 'L');
        $pdf->Ln(2);
    }

    // Espacio para firmas
    $pdf->Ln(4);
    $pdf->SetFont('Arial', 'B', 10);
    $pdf->CellUTF8(0, 6, 'FIRMAS Y CONFORMIDAD', 0, 1, 'C');
    $pdf->Ln(6);

    // Líneas de firma
    $pdf->SetFont('Arial', '', 9);
    $pdf->CellUTF8(90, 5, '________________________________', 0, 0, 'C');
    $pdf->CellUTF8(90, 5, '________________________________', 0, 1, 'C');

    $pdf->CellUTF8(90, 5, $es_entrada ? 'Firma del Entregador/Transportista' : 'Firma del Emisor/Expedidor', 0, 0, 'C');
    $pdf->CellUTF8(90, 5, $es_entrada ? 'Firma y Aclaracion de Almacen (Receptor)' : 'Firma y Aclaracion del Receptor', 0, 1, 'C');

    $pdf->Ln(4);
    $pdf->CellUTF8(90, 5, 'Nombre: ____________________', 0, 0, 'C');
    $pdf->CellUTF8(90, 5, 'Nombre: ____________________', 0, 1, 'C');

    $pdf->CellUTF8(90, 5, 'Fecha: ______________________', 0, 0, 'C');
    $pdf->CellUTF8(90, 5, 'Fecha: ______________________', 0, 1, 'C');

    // Pie de página con información adicional
    $pdf->Ln(6);
    $pdf->SetFont('Arial', 'I', 8);
    $pdf->CellUTF8(0, 4, ($es_entrada ? 'Ubicacion de destino: ' : 'Ubicacion de origen: ') . ($datos['lugar_completo'] ?? 'No especificada'), 0, 1, 'L');
    if (!empty($datos['grupo_operacion'])) {
        $pdf->CellUTF8(0, 4, 'ID de operacion: ' . $datos['grupo_operacion'], 0, 1, 'L');
    }

    log_debug("Generación del PDF completada. Enviando al navegador...");
    // Salida del PDF
    $filename = 'Remito_' . ($datos['numero_remito'] ?? 'SIN_NUMERO') . '_' . date('Y-m-d') . '.pdf';

    // Enviar headers para PDF
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    $pdf->Output('I', $filename);

} catch (PDOException $e) {
    log_debug("--- !!! ERROR DE BASE DE DATOS !!! ---");
    log_debug("Mensaje: " . $e->getMessage());
    log_debug("Trace: " . $e->getTraceAsString());
    http_response_code(500);
    die('Error fatal de base de datos. Revise el archivo remito_debug.log para más detalles.');
} catch (Exception $e) {
    log_debug("--- !!! ERROR INESPERADO !!! ---");
    log_debug("Mensaje: " . $e->getMessage());
    log_debug("Trace: " . $e->getTraceAsString());
    http_response_code(500);
    die('Error inesperado. Revise el archivo remito_debug.log para más detalles.');
}
?>
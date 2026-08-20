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

    function CellUTF8($w, $h=0, $txt='', $border=0, $ln=0, $align='', $fill=false, $link='') { $this->Cell($w, $h, iconv('UTF-8', 'ISO-8859-1//IGNORE', $txt), $border, $ln, $align, $fill, $link); }
    function MultiCellUTF8($w, $h, $txt, $border=0, $align='J', $fill=false) { $this->MultiCell($w, $h, iconv('UTF-8', 'ISO-8859-1//IGNORE', $txt), $border, $align, $fill); }
}

// Resolver grupo_operacion si se pasó id o numero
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
            t.nombre as tercero_nombre, t.apellido as tercero_apellido,
            t.email as tercero_email, t.celular as tercero_celular,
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
                COALESCE(m.cantidad_revisada, m.cantidad) as cantidad_final,
                COALESCE(s.lote, m.lote) as lote,
                COALESCE(s.fecha_vencimiento, m.fecha_vencimiento) as fecha_vencimiento,
                m.numero_documento_cliente
            FROM movimientos_stock m
            LEFT JOIN productos p ON m.producto_id = p.id
            LEFT JOIN stock s ON m.stock_id = s.id
            WHERE m.grupo_operacion = ? AND m.tipo IN ('entrada', 'salida') AND m.estado IN ('pendiente', 'revisado_operario', 'aprobado')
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

    log_debug("Iniciando la creación del PDF...");
    // Crear instancia del PDF
    $pdf = new RemitoPDF('P', 'mm', 'A4'); // Orientación Portrait, mm, A4
    $pdf->config = $config_data; // Pasar la configuración al PDF
    $pdf->AliasNbPages(); // Habilitar el número total de páginas
    $pdf->AddPage();
    $pdf->SetMargins(15, 15, 15);

    // --- El resto del código para generar el PDF sigue aquí ---
    // El cursor Y se establece automáticamente después de AddPage() y Header()

    $es_entrada = ($datos['tipo_movimiento'] ?? '') === 'entrada';

    // Información del remito y fecha
    $pdf->SetFont('Arial', 'B', 14);
    $pdf->CellUTF8(100, 8, 'Numero de Remito: ' . ($datos['numero_remito'] ?? '(Pendiente)'), 0, 0, 'L');
    $pdf->CellUTF8(80, 8, 'Fecha: ' . date('d/m/Y', strtotime($datos['fecha_emision'] ?? time())), 0, 1, 'R');
    
    $pdf->SetFont('Arial', 'B', 10);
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
    $pdf->SetFont('Arial', 'B', 12);
    $pdf->CellUTF8(0, 8, $es_entrada ? 'DATOS DEL TRANSPORTISTA / TERCERO' : 'DATOS DEL RECEPTOR', 0, 1, 'L');
    $pdf->SetFont('Arial', '', 10);

    // Crear marco para receptor
    $x2 = 110;
    $y2 = $pdf->GetY();
    $pdf->Rect($x2, $y2, 80, 35);

    $pdf->SetXY($x2, $y2);
    // --- LÓGICA MEJORADA: Si no hay tercero, usar datos del cliente como receptor ---
    if (!empty($datos['tercero_nombre'])) {
        $pdf->CellUTF8(80, 6, 'Nombre: ' . ($datos['tercero_nombre'] ?? '') . ' ' . ($datos['tercero_apellido'] ?? ''), 0, 1, 'L');
    } else {
        $pdf->CellUTF8(80, 6, 'Razon Social: ' . ($datos['razon_social'] ?? 'N/A'), 0, 1, 'L');
        $pdf->SetX($x2);
        $pdf->CellUTF8(80, 6, 'RUC: ' . ($datos['ruc'] ?? 'N/A'), 0, 1, 'L');
    }

    $pdf->SetX($x2);
    if ($datos['tercero_email']) {
        $pdf->CellUTF8(80, 6, 'Email: ' . $datos['tercero_email'], 0, 1, 'L');
        $pdf->SetX($x2);
    } else {
        $pdf->Ln(6);
        $pdf->SetX($x2);
    }
    if ($datos['tercero_celular']) {
        $pdf->CellUTF8(80, 6, 'Telefono: ' . $datos['tercero_celular'], 0, 1, 'L');
    } else {
        $pdf->Ln(6);
    }

    // Continuar después de los marcos
    $pdf->SetXY(15, $y + 45);

    // Detalle de mercadería
    $pdf->SetFont('Arial', 'B', 12);
    $pdf->CellUTF8(0, 10, 'DETALLE DE LA MERCADERIA', 0, 1, 'L');

    // Encabezado de tabla
    $pdf->SetFont('Arial', 'B', 9);
    $pdf->SetFillColor(230, 230, 230);
    $pdf->CellUTF8(25, 8, 'Codigo', 1, 0, 'C', true);
    $pdf->CellUTF8(70, 8, 'Descripcion', 1, 0, 'C', true);
    $pdf->CellUTF8(20, 8, 'Cantidad', 1, 0, 'C', true);
    $pdf->CellUTF8(15, 8, 'Unidad', 1, 0, 'C', true);
    $pdf->CellUTF8(20, 8, 'Lote', 1, 0, 'C', true);
    $pdf->CellUTF8(25, 8, 'Vencimiento', 1, 1, 'C', true);

    // Datos de productos
    $pdf->SetFont('Arial', '', 9);
    $pdf->SetFillColor(255, 255, 255);

    foreach ($productos_grupo as $producto) {
        $cantidad_final = $producto['cantidad_final'];
        $descripcion = strlen($producto['descripcion']) > 35 ? 
                      substr($producto['descripcion'], 0, 32) . '...' : 
                      $producto['descripcion'];
        
        $pdf->CellUTF8(25, 7, $producto['codigo'], 1, 0, 'C');
        $pdf->CellUTF8(70, 7, $descripcion, 1, 0, 'L');
        $pdf->CellUTF8(20, 7, number_format($cantidad_final, 3), 1, 0, 'C');
        $pdf->CellUTF8(15, 7, $producto['unidad'], 1, 0, 'C');
        $pdf->CellUTF8(20, 7, $producto['lote'] ?? 'N/A', 1, 0, 'C');
        $pdf->CellUTF8(25, 7, ($producto['fecha_vencimiento']) ? date('d/m/Y', strtotime($producto['fecha_vencimiento'])) : '-', 1, 1, 'C');
    }

    $pdf->Ln(5);

    // Condiciones de entrega
    if ($datos['condiciones_entrega']) {
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->CellUTF8(0, 8, 'CONDICIONES DE ENTREGA:', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 10);
        $pdf->MultiCellUTF8(0, 6, $datos['condiciones_entrega'], 0, 'L');
        $pdf->Ln(5);
    }

    // Observaciones si existen
    if ($datos['observaciones']) {
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->CellUTF8(0, 8, 'OBSERVACIONES:', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 10);
        $pdf->MultiCellUTF8(0, 6, $datos['observaciones'], 0, 'L');
        $pdf->Ln(5);
    }

    // Espacio para firmas
    $pdf->Ln(15);
    $pdf->SetFont('Arial', 'B', 11);
    $pdf->CellUTF8(0, 8, 'FIRMAS Y CONFORMIDAD', 0, 1, 'C');
    $pdf->Ln(10);

    // Líneas de firma
    $pdf->SetFont('Arial', '', 10);
    $pdf->CellUTF8(90, 6, '', 0, 0, 'C');
    $pdf->CellUTF8(90, 6, '', 0, 1, 'C');

    $pdf->CellUTF8(90, 6, '________________________________', 0, 0, 'C');
    $pdf->CellUTF8(90, 6, '________________________________', 0, 1, 'C');

    $pdf->CellUTF8(90, 6, $es_entrada ? 'Firma del Entregador/Transportista' : 'Firma del Emisor/Expedidor', 0, 0, 'C');
    $pdf->CellUTF8(90, 6, $es_entrada ? 'Firma y Aclaracion de Almacen (Receptor)' : 'Firma y Aclaracion del Receptor', 0, 1, 'C');

    $pdf->Ln(5);
    $pdf->CellUTF8(90, 6, 'Nombre: ____________________', 0, 0, 'C');
    $pdf->CellUTF8(90, 6, 'Nombre: ____________________', 0, 1, 'C');

    $pdf->CellUTF8(90, 6, 'Fecha: ______________________', 0, 0, 'C');
    $pdf->CellUTF8(90, 6, 'Fecha: ______________________', 0, 1, 'C');

    // Pie de página con información adicional
    $pdf->Ln(10);
    $pdf->SetFont('Arial', 'I', 8);
    $pdf->CellUTF8(0, 4, ($es_entrada ? 'Ubicacion de destino: ' : 'Ubicacion de origen: ') . ($datos['lugar_completo'] ?? 'No especificada'), 0, 1, 'L');
    if ($datos['grupo_operacion']) {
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
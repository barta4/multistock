<?php
// Desactivar display_errors para evitar corromper la salida binaria del PDF
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_login();
require_permission('remitos.ver', $pdo);

require_once __DIR__ . '/../includes/lotes_helpers.php';
asegurar_esquema_lotes($pdo);

require_once __DIR__ . '/lib/fpdf.php';

function responder_error_agrupado(string $mensaje, int $codigo = 400): void {
    http_response_code($codigo);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>Error - Remito Agrupado</title>'
        . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">'
        . '</head><body class="bg-light p-4"><div class="container" style="max-width:640px;">'
        . '<div class="alert alert-danger shadow-sm">'
        . '<h5 class="alert-heading mb-2">No se pudo generar el Remito Agrupado</h5>'
        . '<p class="mb-3">' . htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<a href="/remitos/list.php" class="btn btn-outline-danger btn-sm">Volver a Remitos</a>'
        . '</div></div></body></html>';
    exit;
}

// Parsear IDs de remitos (?ids=1,2,3 o ?ids[]=1&ids[]=2)
$raw_ids = $_GET['ids'] ?? [];
if (is_string($raw_ids)) {
    $raw_ids = array_filter(array_map('trim', explode(',', $raw_ids)), static fn($v) => $v !== '');
}
$remito_ids = [];
if (is_array($raw_ids)) {
    foreach ($raw_ids as $val) {
        if (ctype_digit((string)$val) && (int)$val > 0) {
            $remito_ids[] = (int)$val;
        }
    }
}
$remito_ids = array_values(array_unique($remito_ids));

if (count($remito_ids) < 2) {
    responder_error_agrupado('Debes seleccionar al menos 2 remitos de salida del mismo cliente para generar un remito agrupado.');
}

$modo = strtolower(trim((string)($_GET['modo'] ?? 'detallado')));
if (!in_array($modo, ['detallado', 'consolidado'], true)) {
    $modo = 'detallado';
}

class RemitoAgrupadoPDF extends FPDF {
    public $config = [];

    function Header() {
        if (!empty($this->config)) {
            if (!empty($this->config['logo_path']) && file_exists(__DIR__ . '/../' . $this->config['logo_path'])) {
                $this->Image(__DIR__ . '/../' . $this->config['logo_path'], 15, 12, 40);
            }
            $this->SetFont('Arial', 'B', 12);
            $this->SetXY(110, 15);
            $this->CellUTF8(0, 6, $this->config['nombre_empresa'] ?? 'Nombre Empresa', 0, 1, 'R');
            $this->SetFont('Arial', '', 9);
            $this->CellUTF8(0, 5, $this->config['direccion'] ?? 'Direccion', 0, 1, 'R');
            $this->CellUTF8(0, 5, 'Tel: ' . ($this->config['telefono'] ?? 'N/A'), 0, 1, 'R');
            $this->CellUTF8(0, 5, 'RUC: ' . ($this->config['ruc'] ?? 'N/A'), 0, 1, 'R');
            $this->Ln(15);
        } else {
            $this->SetY($this->tMargin);
        }
    }

    function Footer() {
        $this->SetY(-15);
        $this->SetFont('Arial', 'I', 8);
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

    function CellUTF8($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '') {
        $this->Cell($w, $h, iconv('UTF-8', 'ISO-8859-1//IGNORE', (string)$txt), $border, $ln, $align, $fill, $link);
    }

    function MultiCellUTF8($w, $h, $txt, $border = 0, $align = 'J', $fill = false) {
        $this->MultiCell($w, $h, iconv('UTF-8', 'ISO-8859-1//IGNORE', (string)$txt), $border, $align, $fill);
    }

    function CellFitUTF8($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $minFontSize = 6.0) {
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
            $str .= '...';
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

try {
    // 1. Configuración de la empresa
    $config_data = [];
    $stmt_config = $pdo->query("SELECT clave, valor FROM configuracion");
    while ($row = $stmt_config->fetch(PDO::FETCH_ASSOC)) {
        $config_data[$row['clave']] = $row['valor'];
    }

    // 2. Obtener los remitos seleccionados
    $placeholders = implode(',', array_fill(0, count($remito_ids), '?'));
    $stmt_rems = $pdo->prepare("
        SELECT
            r.id, r.numero_remito, r.grupo_operacion, r.estado, r.fecha_emision,
            r.condiciones_entrega, r.receptor_nombre, r.cedula AS remito_cedula,
            r.celular AS remito_celular, r.direccion_entrega, r.localidad_entrega,
            r.numero_guia, r.agencia_id, r.tercero_id,
            ag.nombre AS agencia_nombre, ag.telefono AS agencia_telefono,
            t.id AS tercero_doc, t.nombre AS tercero_nombre, t.apellido AS tercero_apellido,
            t.celular AS tercero_celular, t.direccion AS tercero_direccion, t.localidad AS tercero_localidad,
            t.cliente_id AS tercero_cliente_id
        FROM remitos r
        LEFT JOIN agencias ag ON r.agencia_id = ag.id
        LEFT JOIN terceros t ON r.tercero_id = t.id
        WHERE r.id IN ($placeholders)
        ORDER BY r.fecha_emision ASC, r.id ASC
    ");
    $stmt_rems->execute($remito_ids);
    $remitos_sel = $stmt_rems->fetchAll(PDO::FETCH_ASSOC);

    if (count($remitos_sel) !== count($remito_ids)) {
        responder_error_agrupado('Uno o más remitos seleccionados no existen.');
    }

    $grupos = [];
    $remitos_por_grupo = [];
    foreach ($remitos_sel as $rem) {
        $est = strtolower((string)($rem['estado'] ?? ''));
        if (!in_array($est, ['emitido', 'entregado'], true)) {
            responder_error_agrupado(
                'Solo se pueden agrupar remitos en estado Emitido o Entregado. El remito '
                . ($rem['numero_remito'] ?: '#' . $rem['id'])
                . ' está en estado "' . $est . '".'
            );
        }
        $grp = trim((string)($rem['grupo_operacion'] ?? ''));
        if ($grp === '') {
            responder_error_agrupado(
                'El remito ' . ($rem['numero_remito'] ?: '#' . $rem['id']) . ' no tiene una operación asociada.'
            );
        }
        $grupos[] = $grp;
        $remitos_por_grupo[$grp] = $rem;
    }

    // 3. Validar que todos los movimientos pertenezcan a SALIDAS y a UN SOLO CLIENTE
    $grp_placeholders = implode(',', array_fill(0, count($grupos), '?'));
    $stmt_val = $pdo->prepare("
        SELECT
            m.grupo_operacion,
            m.cliente_id,
            m.tipo,
            m.estado
        FROM movimientos_stock m
        WHERE m.grupo_operacion IN ($grp_placeholders)
          AND m.estado = 'aprobado'
    ");
    $stmt_val->execute($grupos);
    $movs_val = $stmt_val->fetchAll(PDO::FETCH_ASSOC);

    if (empty($movs_val)) {
        responder_error_agrupado('Los remitos seleccionados no tienen movimientos aprobados.');
    }

    $grupos_con_movs = [];
    $clientes_detectados = [];
    foreach ($movs_val as $mv) {
        if (($mv['tipo'] ?? '') !== 'salida') {
            $num_err = $remitos_por_grupo[$mv['grupo_operacion']]['numero_remito'] ?? $mv['grupo_operacion'];
            responder_error_agrupado("Solo se pueden agrupar remitos de SALIDA. El remito {$num_err} corresponde a otro tipo de movimiento.");
        }
        $cid = (int)($mv['cliente_id'] ?? 0);
        if ($cid <= 0) {
            responder_error_agrupado('Uno de los remitos seleccionados no tiene un cliente válido asociado.');
        }
        $clientes_detectados[$cid] = true;
        $grupos_con_movs[$mv['grupo_operacion']] = true;
    }

    foreach ($grupos as $g) {
        if (empty($grupos_con_movs[$g])) {
            $num_err = $remitos_por_grupo[$g]['numero_remito'] ?? $g;
            responder_error_agrupado("El remito {$num_err} no tiene movimientos aprobados para incluir.");
        }
    }

    if (count($clientes_detectados) !== 1) {
        responder_error_agrupado('Error: Todos los remitos seleccionados deben pertenecer a un mismo cliente. No se permite mezclar clientes distintos en un remito agrupado.');
    }

    $cliente_id_unico = (int)array_key_first($clientes_detectados);
    $stmt_cli = $pdo->prepare("SELECT id, razon_social, ruc, direccion, localidad, departamento FROM clientes WHERE id = ?");
    $stmt_cli->execute([$cliente_id_unico]);
    $cliente = $stmt_cli->fetch(PDO::FETCH_ASSOC);
    if (!$cliente) {
        responder_error_agrupado('No se encontraron los datos del cliente asociado.');
    }

    // 4. Obtener los productos aprobados de todos los grupos seleccionados
    $stmt_items = $pdo->prepare("
        SELECT
            m.grupo_operacion,
            r.numero_remito,
            COALESCE(m.producto_id, s.producto_id) AS producto_id,
            p.codigo,
            p.descripcion,
            p.unidad,
            p.volumen,
            p.precio,
            COALESCE(NULLIF(m.cantidad_revisada, 0), m.cantidad) AS cantidad_final,
            COALESCE(s.lote, m.lote) AS lote,
            COALESCE(s.fecha_vencimiento, m.fecha_vencimiento) AS fecha_vencimiento,
            m.numero_documento_cliente,
            m.observaciones,
            CONCAT(d.nombre, ' - ', l.codigo) AS lugar_desc
        FROM movimientos_stock m
        INNER JOIN remitos r ON r.grupo_operacion = m.grupo_operacion
        LEFT JOIN stock s ON m.stock_id = s.id
        LEFT JOIN productos p ON COALESCE(m.producto_id, s.producto_id) = p.id
        LEFT JOIN lugares l ON m.lugar_id = l.id
        LEFT JOIN depositos d ON l.deposito_id = d.id
        WHERE m.grupo_operacion IN ($grp_placeholders)
          AND m.tipo = 'salida'
          AND m.estado = 'aprobado'
        ORDER BY r.numero_remito ASC, p.descripcion ASC, COALESCE(s.lote, m.lote) ASC
    ");
    $stmt_items->execute($grupos);
    $items_raw = $stmt_items->fetchAll(PDO::FETCH_ASSOC);

    if (empty($items_raw)) {
        responder_error_agrupado('No se encontraron productos aprobados en los remitos seleccionados.');
    }

    // Consolidar si el usuario eligió modo=consolidado
    if ($modo === 'consolidado') {
        $consolidado = [];
        foreach ($items_raw as $it) {
            $lote_k = trim((string)($it['lote'] ?? ''));
            $venc_k = trim((string)($it['fecha_vencimiento'] ?? ''));
            $key = (int)$it['producto_id'] . '|' . $lote_k . '|' . $venc_k;
            if (!isset($consolidado[$key])) {
                $consolidado[$key] = $it;
                $consolidado[$key]['cantidad_final'] = (float)$it['cantidad_final'];
            } else {
                $consolidado[$key]['cantidad_final'] += (float)$it['cantidad_final'];
            }
        }
        $items_pdf = array_values($consolidado);
        usort($items_pdf, static function ($a, $b) {
            return strcmp((string)($a['descripcion'] ?? ''), (string)($b['descripcion'] ?? ''))
                ?: strcmp((string)($a['lote'] ?? ''), (string)($b['lote'] ?? ''));
        });
    } else {
        $items_pdf = $items_raw;
    }

    // Metadatos consolidados de los remitos
    $numeros_remitos = array_values(array_filter(array_map(static fn($r) => trim((string)$r['numero_remito']), $remitos_sel)));
    $docs_cliente = [];
    $lugares_set = [];
    $obs_set = [];
    foreach ($items_raw as $it) {
        $doc = trim((string)($it['numero_documento_cliente'] ?? ''));
        if ($doc !== '') $docs_cliente[$doc] = true;
        $lug = trim((string)($it['lugar_desc'] ?? ''));
        if ($lug !== '' && $lug !== ' - ') $lugares_set[$lug] = true;
        $ob = trim((string)($it['observaciones'] ?? ''));
        if ($ob !== '') $obs_set[$ob] = true;
    }
    $cond_set = [];
    foreach ($remitos_sel as $rem) {
        $cnd = trim((string)($rem['condiciones_entrega'] ?? ''));
        if ($cnd !== '') $cond_set[$cnd] = true;
    }

    // Resolver bloque de transporte / destino
    $agencias_unicas = [];
    $guias_unicas = [];
    $terceros_unicos = [];
    $destinos_unicos = [];
    foreach ($remitos_sel as $rem) {
        if (!empty($rem['agencia_nombre'])) {
            $agencias_unicas[$rem['agencia_nombre']] = $rem;
        }
        if (!empty($rem['numero_guia'])) {
            $guias_unicas[$rem['numero_guia']] = true;
        }
        $tf = trim(($rem['tercero_nombre'] ?? '') . ' ' . ($rem['tercero_apellido'] ?? ''));
        if ($tf !== '') {
            $terceros_unicos[$tf] = $rem;
        }
        $dir_eff = trim((string)($rem['direccion_entrega'] ?: ($rem['tercero_direccion'] ?: '')));
        if ($dir_eff !== '') {
            $destinos_unicos[$dir_eff] = $rem;
        }
    }

    // Modo Preimpreso (Hoja A4 de imprenta Las Marías)
    $formato_impresion = strtolower(trim((string)($_GET['formato'] ?? 'completo')));
    if (in_array($formato_impresion, ['preimpreso', 'preimpreso_salida', 'preimpreso_despacho'], true)) {
        require_once __DIR__ . '/lib/remito_preimpreso_renderer.php';

        if ($formato_impresion === 'preimpreso_despacho') {
            $variante_agr = 'despacho';
        } elseif ($formato_impresion === 'preimpreso_salida') {
            $variante_agr = 'salida';
        } else {
            $variante_agr = !empty($agencias_unicas) ? 'despacho' : 'salida';
        }

        $loc_cli = trim(($cliente['localidad'] ?? '') . (!empty($cliente['departamento']) ? ', ' . $cliente['departamento'] : ''));
        $cli_dir_full = trim((string)($cliente['direccion'] ?? ''));
        if ($loc_cli !== '') {
            $cli_dir_full = $cli_dir_full !== '' ? ($cli_dir_full . ' - ' . $loc_cli) : $loc_cli;
        }

        if (count($agencias_unicas) === 1) {
            $ag_n = (string)array_key_first($agencias_unicas);
            $dest_nombre = ($variante_agr === 'despacho')
                ? (count($terceros_unicos) === 1 ? (string)array_key_first($terceros_unicos) : (string)($cliente['razon_social'] ?? 'Entrega por agencia'))
                : ('Agencia: ' . $ag_n . (!empty($guias_unicas) ? ' | Guias: ' . implode(', ', array_keys($guias_unicas)) : ''));
        } elseif (count($agencias_unicas) > 1) {
            $dest_nombre = ($variante_agr === 'despacho')
                ? (string)($cliente['razon_social'] ?? 'Varios destinos')
                : ('Agencias: ' . implode(', ', array_keys($agencias_unicas)));
        } elseif (count($terceros_unicos) === 1) {
            $dest_nombre = (string)array_key_first($terceros_unicos);
        } elseif (count($terceros_unicos) > 1) {
            $dest_nombre = 'Terceros: ' . implode(', ', array_keys($terceros_unicos));
        } else {
            $dest_nombre = (string)($cliente['razon_social'] ?? 'Entrega directa');
        }

        $dest_dir_solo = '';
        $dest_loc_solo = '';
        if (count($destinos_unicos) === 1) {
            $dir_u = (string)array_key_first($destinos_unicos);
            $rem_u = $destinos_unicos[$dir_u];
            $loc_u = trim((string)($rem_u['localidad_entrega'] ?: ($rem_u['tercero_localidad'] ?: $loc_cli)));
            $dest_dir_solo = $dir_u;
            $dest_loc_solo = $loc_u;
            $dest_dir_full = trim($dir_u . ($loc_u !== '' ? ' - ' . $loc_u : ''));
        } elseif (count($destinos_unicos) > 1) {
            $dest_dir_solo = 'Multiples direcciones (' . count($destinos_unicos) . ' destinos)';
            $dest_dir_full = $dest_dir_solo;
        } else {
            $dest_dir_solo = (string)($cliente['direccion'] ?? '');
            $dest_loc_solo = $loc_cli;
            $dest_dir_full = $cli_dir_full;
        }

        $tels_set = [];
        $ag_tels_set = [];
        foreach ($remitos_sel as $rem) {
            foreach ([$rem['remito_celular'] ?? '', $rem['tercero_celular'] ?? ''] as $t_val) {
                $t_val = trim((string)$t_val);
                if ($t_val !== '') $tels_set[$t_val] = true;
            }
            $at = trim((string)($rem['agencia_telefono'] ?? ''));
            if ($at !== '') $ag_tels_set[$at] = true;
        }
        $tels_all = array_unique(array_merge(array_keys($tels_set), array_keys($ag_tels_set)));

        $cond_print = implode(' | ', array_keys($cond_set));
        $obs_print  = implode(' | ', array_keys($obs_set));
        if ($cond_print !== '' && mb_strtolower($obs_print, 'UTF-8') === mb_strtolower($cond_print, 'UTF-8')) {
            $obs_print = '';
        }
        $obs_combinada = trim(implode(' | ', array_filter([$cond_print, $obs_print])));

        $ref_parts = ['Ref. WMS (' . count($numeros_remitos) . '): ' . implode(', ', $numeros_remitos)];
        if (!empty($docs_cliente)) {
            $ref_parts[] = 'Docs: ' . implode(', ', array_keys($docs_cliente));
        }

        $filename_pre = 'Remito_Agrupado_Preimpreso_' . date('Y-m-d_Hi') . '.pdf';
        renderizar_remito_preimpreso([
            'variante'           => $variante_agr,
            'fecha'              => date('d/m/Y'),
            'numero_orden'       => implode(', ', array_slice(array_keys($docs_cliente), 0, 3)),
            'cliente_nombre'     => (string)($cliente['razon_social'] ?? 'N/A'),
            'cliente_ruc'        => (string)($cliente['ruc'] ?? ''),
            'cliente_direccion'  => $cli_dir_full,
            'dest_nombre'        => $dest_nombre,
            'dest_direccion'     => $dest_dir_full,
            'dest_contacto'      => implode(' / ', array_slice($tels_all, 0, 2)),
            'items'              => $items_pdf,
            'mostrar_col_remito' => ($modo === 'detallado'),
            'observaciones'      => $obs_combinada,
            'ref_footer'         => implode(' | ', $ref_parts),
            'es_borrador'        => false,
            'es_anulado'         => false,
            'despacho'           => [
                'agencia'             => implode(', ', array_keys($agencias_unicas)),
                'guia'                => implode(', ', array_keys($guias_unicas)),
                'contacto_agencia'    => implode(' / ', array_keys($ag_tels_set)),
                'retira'              => !empty($agencias_unicas) ? ('Agencia (' . implode(', ', array_keys($agencias_unicas)) . ')') : 'Cliente',
                'fecha_hora_despacho' => date('d/m/Y H:i'),
                'destino_final'       => $dest_nombre,
                'direccion_entrega'   => $dest_dir_solo,
                'localidad'           => $dest_loc_solo,
                'telefono_destino'    => implode(' / ', array_slice(array_keys($tels_set), 0, 2)),
                'gastos_distribucion' => '',
                'pallet'              => '',
            ],
        ], $config_data, $filename_pre);
    }

    // 5. Generar PDF
    $pdf = new RemitoAgrupadoPDF('P', 'mm', 'A4');
    $pdf->config = $config_data;
    $pdf->SetMargins(15, 15, 15);
    $pdf->SetAutoPageBreak(true, 15);
    $pdf->AliasNbPages();
    $pdf->AddPage();

    $pdf->SetFont('Arial', 'B', 14);
    $pdf->CellUTF8(115, 8, 'REMITO AGRUPADO (' . count($remitos_sel) . ' Salidas)', 0, 0, 'L');
    $pdf->CellUTF8(65, 8, 'Fecha: ' . date('d/m/Y'), 0, 1, 'R');

    $pdf->SetFont('Arial', 'B', 9.5);
    $pdf->SetTextColor(30, 64, 175);
    $modo_label = $modo === 'consolidado' ? 'CONSOLIDADO POR PRODUCTO/LOTE' : 'DETALLADO POR REMITO';
    $pdf->CellUTF8(0, 7, '[ REMITO CONSOLIDADO DE SALIDAS - ' . $modo_label . ' ]', 1, 1, 'C');
    $pdf->Ln(1.5);
    $pdf->SetTextColor(0, 0, 0);

    $pdf->SetFont('Arial', 'B', 9);
    $pdf->MultiCellUTF8(0, 5, 'Remitos incluidos: ' . implode(', ', $numeros_remitos), 0, 'L');
    if (!empty($docs_cliente)) {
        $pdf->SetFont('Arial', 'I', 8.5);
        $pdf->MultiCellUTF8(0, 4.5, 'Docs. Referencia / Ordenes: ' . implode(', ', array_keys($docs_cliente)), 0, 'L');
    }
    $pdf->Ln(2.5);

    // Marco izquierdo: Cliente
    $pdf->SetFont('Arial', 'B', 11);
    $y_start = $pdf->GetY();
    $pdf->CellUTF8(90, 7, 'DATOS DEL CLIENTE', 0, 0, 'L');
    $pdf->SetX(110);
    $pdf->CellUTF8(85, 7, 'TRANSPORTE Y DESTINO', 0, 1, 'L');

    $y_box = $pdf->GetY();
    $pdf->Rect(15, $y_box, 90, 32);
    $pdf->Rect(110, $y_box, 85, 32);

    $pdf->SetFont('Arial', '', 9);
    $pdf->SetXY(17, $y_box + 2);
    $pdf->CellFitUTF8(86, 5.5, 'Razon Social: ' . ($cliente['razon_social'] ?? 'N/A'), 0, 1, 'L');
    $pdf->SetX(17);
    $pdf->CellFitUTF8(86, 5.5, 'RUT: ' . ($cliente['ruc'] ?? 'N/A'), 0, 1, 'L');
    $pdf->SetX(17);
    $pdf->CellFitUTF8(86, 5.5, 'Direccion: ' . ($cliente['direccion'] ?? 'N/A'), 0, 1, 'L');
    $pdf->SetX(17);
    $loc_cli = trim(($cliente['localidad'] ?? '') . (!empty($cliente['departamento']) ? ', ' . $cliente['departamento'] : ''));
    $pdf->CellFitUTF8(86, 5.5, 'Localidad: ' . ($loc_cli ?: 'N/A'), 0, 1, 'L');

    // Marco derecho: Transporte / Destino
    $pdf->SetXY(112, $y_box + 2);
    $pdf->SetFont('Arial', '', 8.5);
    $primer_rem = $remitos_sel[0];

    if (count($agencias_unicas) === 1 && count($remitos_sel) === count(array_filter($remitos_sel, static fn($r) => !empty($r['agencia_nombre'])))) {
        $ag_nombre = (string)array_key_first($agencias_unicas);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->CellFitUTF8(81, 5, 'Agencia: ' . $ag_nombre, 0, 1, 'L');
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetX(112);
        $pdf->CellFitUTF8(81, 5, 'Guias: ' . (!empty($guias_unicas) ? implode(', ', array_keys($guias_unicas)) : 'Sin especificar'), 0, 1, 'L');
    } elseif (count($agencias_unicas) > 1) {
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->CellFitUTF8(81, 5, 'Agencias: ' . implode(', ', array_keys($agencias_unicas)), 0, 1, 'L');
        $pdf->SetFont('Arial', '', 8.5);
        if (!empty($guias_unicas)) {
            $pdf->SetX(112);
            $pdf->CellFitUTF8(81, 5, 'Guias: ' . implode(', ', array_keys($guias_unicas)), 0, 1, 'L');
        }
    } elseif (count($terceros_unicos) === 1) {
        $t_nom = (string)array_key_first($terceros_unicos);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->CellFitUTF8(81, 5, 'Tercero: ' . $t_nom, 0, 1, 'L');
        $pdf->SetFont('Arial', '', 8.5);
    } elseif (count($terceros_unicos) > 1) {
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->CellFitUTF8(81, 5, 'Terceros: ' . implode(', ', array_keys($terceros_unicos)), 0, 1, 'L');
        $pdf->SetFont('Arial', '', 8.5);
    } else {
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->CellFitUTF8(81, 5, 'Entrega Directa al Cliente', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 8.5);
    }

    $pdf->SetX(112);
    if (count($destinos_unicos) === 1) {
        $dir_u = (string)array_key_first($destinos_unicos);
        $rem_u = $destinos_unicos[$dir_u];
        $loc_u = trim((string)($rem_u['localidad_entrega'] ?: ($rem_u['tercero_localidad'] ?: $loc_cli)));
        $pdf->CellFitUTF8(81, 5, 'Direccion: ' . $dir_u, 0, 1, 'L');
        $pdf->SetX(112);
        $pdf->CellFitUTF8(81, 5, 'Localidad: ' . ($loc_u ?: 'Sin especificar'), 0, 1, 'L');
    } elseif (count($destinos_unicos) > 1) {
        $pdf->CellFitUTF8(81, 5, 'Direcciones: Multiples (' . count($destinos_unicos) . ' destinos)', 0, 1, 'L');
    } else {
        $pdf->CellFitUTF8(81, 5, 'Direccion: ' . ($cliente['direccion'] ?: 'Sin especificar'), 0, 1, 'L');
        $pdf->SetX(112);
        $pdf->CellFitUTF8(81, 5, 'Localidad: ' . ($loc_cli ?: 'Sin especificar'), 0, 1, 'L');
    }

    if (!empty($primer_rem['receptor_nombre']) && count($remitos_sel) === count(array_filter($remitos_sel, static fn($r) => ($r['receptor_nombre'] ?? '') === $primer_rem['receptor_nombre']))) {
        $pdf->SetX(112);
        $pdf->CellFitUTF8(81, 5, 'Receptor: ' . $primer_rem['receptor_nombre'], 0, 1, 'L');
    }

    $pdf->SetXY(15, $y_box + 37);

    // Tabla de mercadería (180 mm exactos)
    $row_h = 6.5;
    if ($modo === 'detallado') {
        $w_rem  = 20;
        $w_cod  = 20;
        $w_desc = 50;
        $w_cant = 16;
        $w_uni  = 14;
        $w_lote = 38;
        $w_venc = 22;
    } else {
        $w_rem  = 0;
        $w_cod  = 22;
        $w_desc = 58;
        $w_cant = 18;
        $w_uni  = 18;
        $w_lote = 42;
        $w_venc = 22;
    }

    $printTableHeader = function () use ($pdf, $modo, $w_rem, $w_cod, $w_desc, $w_cant, $w_uni, $w_lote, $w_venc) {
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetFillColor(230, 230, 230);
        if ($modo === 'detallado') {
            $pdf->CellUTF8($w_rem, 7, 'Remito', 1, 0, 'C', true);
        }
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

    $total_cantidad = 0.0;
    $total_volumen  = 0.0;
    $total_valor    = 0.0;

    foreach ($items_pdf as $prod) {
        if ($pdf->GetY() + $row_h > 270) {
            $pdf->AddPage();
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->CellUTF8(0, 6, 'DETALLE DE LA MERCADERIA (Continuacion)', 0, 1, 'L');
            $printTableHeader();
        }

        $cant = (float)($prod['cantidad_final'] ?? 0);
        $total_cantidad += $cant;
        $total_volumen  += ($cant * (float)($prod['volumen'] ?? 0));
        $total_valor    += ($cant * (float)($prod['precio'] ?? 0));

        $lote_txt = !empty($prod['lote']) ? $prod['lote'] : 'Sin Lote';
        $venc_txt = (!empty($prod['fecha_vencimiento']) && $prod['fecha_vencimiento'] !== '0000-00-00')
            ? date('d/m/Y', strtotime($prod['fecha_vencimiento']))
            : '-';

        if ($modo === 'detallado') {
            $pdf->CellFitUTF8($w_rem, $row_h, $prod['numero_remito'] ?? '', 1, 0, 'C');
        }
        $pdf->CellFitUTF8($w_cod, $row_h, $prod['codigo'] ?? '', 1, 0, 'C');
        $pdf->CellFitUTF8($w_desc, $row_h, $prod['descripcion'] ?? '', 1, 0, 'L');
        $pdf->CellFitUTF8($w_cant, $row_h, number_format($cant, 3), 1, 0, 'C');
        $pdf->CellFitUTF8($w_uni, $row_h, $prod['unidad'] ?? '', 1, 0, 'C');
        $pdf->CellFitUTF8($w_lote, $row_h, $lote_txt, 1, 0, 'C');
        $pdf->CellFitUTF8($w_venc, $row_h, $venc_txt, 1, 1, 'C');
    }

    // Fila de total
    $pdf->SetFont('Arial', 'B', 8.5);
    $pdf->SetFillColor(245, 247, 250);
    $pdf->CellFitUTF8($w_rem + $w_cod + $w_desc, 6.5, 'TOTAL UNIDADES / BULTOS:', 1, 0, 'R', true);
    $pdf->CellFitUTF8($w_cant, 6.5, number_format($total_cantidad, 3), 1, 0, 'C', true);
    $pdf->CellFitUTF8($w_uni + $w_lote + $w_venc, 6.5, '', 1, 1, 'C', true);

    $pdf->Ln(2);

    if ($pdf->GetY() + 18 > 270) {
        $pdf->AddPage();
    }

    // Tarjeta de resumen logístico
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
    $pdf->SetTextColor(30, 41, 59);
    $pdf->CellUTF8(60, 6, count($items_pdf) . ' renglones (' . number_format($total_cantidad, 0) . ' u.)', 0, 0, 'L');
    $pdf->SetTextColor(2, 132, 199);
    $pdf->CellUTF8(60, 6, formatearVolumen($total_volumen) . ' m' . chr(179), 0, 0, 'L');
    $pdf->SetTextColor(22, 101, 52);
    $pdf->CellUTF8(55, 6, '$ ' . number_format($total_valor, 2, ',', '.'), 0, 1, 'L');

    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetDrawColor(0, 0, 0);
    $pdf->SetY($box_y + 18);

    $cond_print = implode(' | ', array_keys($cond_set));
    $obs_print  = implode(' | ', array_keys($obs_set));
    if ($cond_print !== '' && mb_strtolower($obs_print, 'UTF-8') === mb_strtolower($cond_print, 'UTF-8')) {
        $obs_print = '';
    }

    $espacio_necesario = 55;
    if ($cond_print !== '') $espacio_necesario += 15;
    if ($obs_print !== '') $espacio_necesario += 15;
    if ($pdf->GetY() + $espacio_necesario > 275) {
        $pdf->AddPage();
    }

    if ($cond_print !== '') {
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->CellUTF8(0, 6, 'CONDICIONES DE ENTREGA:', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 9);
        $pdf->MultiCellUTF8(0, 5, $cond_print, 0, 'L');
        $pdf->Ln(2);
    }

    if ($obs_print !== '') {
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->CellUTF8(0, 6, 'OBSERVACIONES:', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 9);
        $pdf->MultiCellUTF8(0, 5, $obs_print, 0, 'L');
        $pdf->Ln(2);
    }

    // Firmas
    $pdf->Ln(4);
    $pdf->SetFont('Arial', 'B', 10);
    $pdf->CellUTF8(0, 6, 'FIRMAS Y CONFORMIDAD', 0, 1, 'C');
    $pdf->Ln(6);

    $pdf->SetFont('Arial', '', 9);
    $pdf->CellUTF8(90, 5, '________________________________', 0, 0, 'C');
    $pdf->CellUTF8(90, 5, '________________________________', 0, 1, 'C');
    $pdf->CellUTF8(90, 5, 'Firma del Emisor/Expedidor', 0, 0, 'C');
    $pdf->CellUTF8(90, 5, 'Firma y Aclaracion del Receptor', 0, 1, 'C');
    $pdf->Ln(4);
    $pdf->CellUTF8(90, 5, 'Nombre: ____________________', 0, 0, 'C');
    $pdf->CellUTF8(90, 5, 'Nombre: ____________________', 0, 1, 'C');
    $pdf->CellUTF8(90, 5, 'Fecha: ______________________', 0, 0, 'C');
    $pdf->CellUTF8(90, 5, 'Fecha: ______________________', 0, 1, 'C');

    $pdf->Ln(6);
    $pdf->SetFont('Arial', 'I', 8);
    $pdf->CellUTF8(0, 4, 'Ubicacion de origen: ' . (!empty($lugares_set) ? implode(', ', array_keys($lugares_set)) : 'No especificada'), 0, 1, 'L');
    $pdf->CellUTF8(0, 4, 'Documento consolidado al vuelo - No genera numeracion adicional ni modifica stock.', 0, 1, 'L');

    $filename = 'Remito_Agrupado_' . date('Y-m-d_Hi') . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    $pdf->Output('I', $filename);

} catch (Throwable $e) {
    responder_error_agrupado('Error al generar el remito agrupado: ' . $e->getMessage(), 500);
}

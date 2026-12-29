<?php
/**
 * Renderizador de Remitos en formato Preimpreso (Imprenta Las Marías - A4).
 *
 * Respeta la zona superior preimpresa (~48 mm: logo, datos de Sapriza y Muñoz,
 * RUT, número correlativo de imprenta y título) y soporta las 3 plantillas:
 *  - 'salida'    : Remito de salida simple (01 Datos de salida, 02 Detalle, 03 Obs, 04 Firmas)
 *  - 'recepcion' : Remito de recepción/entrada (01 Datos de recepción, 02 Detalle, 03 Obs, 04 Firmas)
 *  - 'despacho'  : Remito de despacho y envío por agencia/transporte (N.º orden + Fecha,
 *                  01 Emisor y destinatario, 02 Detalle sin código, 03 Datos del despacho y envío,
 *                  04 Condiciones y observaciones, 05 Firmas y conformidad) — sin QR.
 */

require_once __DIR__ . '/fpdf.php';

if (!class_exists('RemitoPreimpresoPDF')) {
    class RemitoPreimpresoPDF extends FPDF {
        public float $offsetX = 0.0;
        public float $offsetY = 0.0;
        public string $refFooter = '';
        public string $fechaTexto = '';
        public string $numeroOrden = '';
        public bool $mostrarOrdenHeader = false;
        public bool $esBorrador = false;
        public bool $esAnulado = false;

        public function Header(): void {
            // Dejar libre la zona superior donde la hoja A4 trae el membrete preimpreso
            $this->SetY(50 + $this->offsetY);

            if ($this->PageNo() === 1) {
                $fy = 33 + $this->offsetY;

                // En plantilla Despacho, mostrar "N.º de orden" a la izquierda de "Fecha"
                if ($this->mostrarOrdenHeader) {
                    $ox = 122 + $this->offsetX;
                    $this->SetXY($ox, $fy);
                    $this->SetFont('Arial', '', 8);
                    $this->SetTextColor(100, 116, 139);
                    $this->CellUTF8(34, 4, 'N.' . chr(186) . ' de orden', 0, 1, 'L');

                    $this->SetX($ox);
                    $this->SetFont('Arial', 'B', 9.5);
                    $this->SetTextColor(30, 41, 59);
                    $this->CellFitUTF8(34, 5.5, $this->numeroOrden, 0, 1, 'L');

                    $this->SetDrawColor(203, 213, 225);
                    $this->SetLineWidth(0.25);
                    $this->Line($ox, $fy + 10.5, $ox + 34, $fy + 10.5);
                }

                if ($this->fechaTexto !== '') {
                    $fx = 160 + $this->offsetX;
                    $this->SetXY($fx, $fy);
                    $this->SetFont('Arial', '', 8);
                    $this->SetTextColor(100, 116, 139);
                    $this->CellUTF8(36, 4, 'Fecha', 0, 1, 'L');

                    $this->SetX($fx);
                    $this->SetFont('Arial', 'B', 10);
                    $this->SetTextColor(30, 41, 59);
                    $this->CellUTF8(36, 5.5, $this->fechaTexto, 0, 1, 'L');

                    $this->SetDrawColor(203, 213, 225);
                    $this->SetLineWidth(0.25);
                    $this->Line($fx, $fy + 10.5, $fx + 36, $fy + 10.5);
                }

                $this->SetDrawColor(0, 0, 0);
                $this->SetTextColor(0, 0, 0);
                $this->SetY(50 + $this->offsetY);
            }

            if ($this->esAnulado) {
                $this->SetXY(14 + $this->offsetX, 46 + $this->offsetY);
                $this->SetFont('Arial', 'B', 8.5);
                $this->SetTextColor(220, 38, 38);
                $this->CellUTF8(182, 4.5, '*** DOCUMENTO ANULADO ***', 0, 1, 'C');
                $this->SetTextColor(0, 0, 0);
            } elseif ($this->esBorrador) {
                $this->SetXY(14 + $this->offsetX, 46 + $this->offsetY);
                $this->SetFont('Arial', 'B', 8.5);
                $this->SetTextColor(180, 83, 9);
                $this->CellUTF8(182, 4.5, '*** BORRADOR PROVISORIO - SIN APROBACION FINAL ***', 0, 1, 'C');
                $this->SetTextColor(0, 0, 0);
            }
        }

        public function Footer(): void {
            $this->SetY(-12 + $this->offsetY);
            $this->SetX(14 + $this->offsetX);
            $this->SetFont('Arial', '', 7.5);
            $this->SetTextColor(120, 130, 145);
            $this->CellFitUTF8(142, 4.5, $this->refFooter, 0, 0, 'L', false, 6.0);
            $this->CellUTF8(40, 4.5, 'Pagina ' . $this->PageNo() . '/{nb}', 0, 0, 'R');
            $this->SetTextColor(0, 0, 0);
        }

        public function CellUTF8($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = ''): void {
            $this->Cell($w, $h, iconv('UTF-8', 'ISO-8859-1//IGNORE', (string)$txt), $border, $ln, $align, $fill, $link);
        }

        public function MultiCellUTF8($w, $h, $txt, $border = 0, $align = 'L', $fill = false): void {
            $this->MultiCell($w, $h, iconv('UTF-8', 'ISO-8859-1//IGNORE', (string)$txt), $border, $align, $fill);
        }

        public function CellFitUTF8($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $minFontSize = 6.0): void {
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

        public function RoundedRect($x, $y, $w, $h, $r, $style = ''): void {
            $k = $this->k;
            $hp = $this->h;
            if ($style === 'F') {
                $op = 'f';
            } elseif ($style === 'FD' || $style === 'DF') {
                $op = 'B';
            } else {
                $op = 'S';
            }
            $MyArc = 4 / 3 * (sqrt(2) - 1);
            $this->_out(sprintf('%.2F %.2F m', ($x + $r) * $k, ($hp - $y) * $k));
            $xc = $x + $w - $r;
            $yc = $y + $r;
            $this->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - $y) * $k));
            $this->_arc($xc + $r * $MyArc, $yc - $r, $xc + $r, $yc - $r * $MyArc, $xc + $r, $yc);
            $xc = $x + $w - $r;
            $yc = $y + $h - $r;
            $this->_out(sprintf('%.2F %.2F l', ($x + $w) * $k, ($hp - $yc) * $k));
            $this->_arc($xc + $r, $yc + $r * $MyArc, $xc + $r * $MyArc, $yc + $r, $xc, $yc + $r);
            $xc = $x + $r;
            $yc = $y + $h - $r;
            $this->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - ($y + $h)) * $k));
            $this->_arc($xc - $r * $MyArc, $yc + $r, $xc - $r, $yc + $r * $MyArc, $xc - $r, $yc);
            $xc = $x + $r;
            $yc = $y + $r;
            $this->_out(sprintf('%.2F %.2F l', $x * $k, ($hp - $yc) * $k));
            $this->_arc($xc - $r, $yc - $r * $MyArc, $xc - $r * $MyArc, $yc - $r, $xc, $yc - $r);
            $this->_out($op);
        }

        protected function _arc($x1, $y1, $x2, $y2, $x3, $y3): void {
            $h = $this->h;
            $this->_out(sprintf(
                '%.2F %.2F %.2F %.2F %.2F %.2F c ',
                $x1 * $this->k, ($h - $y1) * $this->k,
                $x2 * $this->k, ($h - $y2) * $this->k,
                $x3 * $this->k, ($h - $y3) * $this->k
            ));
        }

        public function SectionTitle(string $num, string $title, float $y): void {
            $x = 14 + $this->offsetX;
            $this->SetXY($x, $y);
            $this->SetFont('Arial', 'B', 9);
            $this->SetTextColor(11, 79, 48);
            $this->CellUTF8(7, 6, $num, 0, 0, 'L');
            $this->SetFont('Arial', 'B', 11.5);
            $this->SetTextColor(30, 41, 59);
            $this->CellUTF8(175, 6, $title, 0, 1, 'L');
            $this->SetTextColor(0, 0, 0);
        }

        public function FieldLine(float $x, float $y, float $w, string $label, string $value): void {
            $this->SetXY($x, $y);
            $this->SetFont('Arial', '', 7.2);
            $this->SetTextColor(100, 116, 139);
            $this->CellFitUTF8($w, 3.6, $label, 0, 1, 'L');

            $this->SetXY($x, $y + 3.4);
            $this->SetFont('Arial', 'B', 8.2);
            $this->SetTextColor(15, 23, 42);
            $this->CellFitUTF8($w, 4.4, $value, 0, 1, 'L');

            $this->SetDrawColor(226, 232, 240);
            $this->SetLineWidth(0.2);
            $this->Line($x, $y + 8.1, $x + $w, $y + 8.1);
        }
    }
}

if (!function_exists('renderizar_remito_preimpreso')) {
    /**
     * Genera y envía al navegador el PDF en formato Preimpreso (A4 Imprenta).
     *
     * @param array  $payload  Datos normalizados del remito (individual o agrupado).
     * @param array  $config   Mapa clave => valor de tabla `configuracion`.
     * @param string $filename Nombre de archivo PDF para Content-Disposition.
     */
    function renderizar_remito_preimpreso(array $payload, array $config, string $filename): void {
        $variante = strtolower(trim((string)($payload['variante'] ?? 'salida')));
        if (!in_array($variante, ['salida', 'recepcion', 'despacho'], true)) {
            $variante = 'salida';
        }

        $offsetX = isset($config['remito_preimpreso_offset_x']) ? (float)$config['remito_preimpreso_offset_x'] : 0.0;
        $offsetY = isset($config['remito_preimpreso_offset_y']) ? (float)$config['remito_preimpreso_offset_y'] : 0.0;
        $offsetX = max(-25.0, min(25.0, $offsetX));
        $offsetY = max(-25.0, min(25.0, $offsetY));

        $pdf = new RemitoPreimpresoPDF('P', 'mm', 'A4');
        $pdf->offsetX            = $offsetX;
        $pdf->offsetY            = $offsetY;
        $pdf->fechaTexto         = (string)($payload['fecha'] ?? date('d/m/Y'));
        $pdf->numeroOrden        = trim((string)($payload['numero_orden'] ?? ''));
        $pdf->mostrarOrdenHeader = ($variante === 'despacho');
        $pdf->refFooter          = (string)($payload['ref_footer'] ?? '');
        $pdf->esBorrador         = !empty($payload['es_borrador']);
        $pdf->esAnulado          = !empty($payload['es_anulado']);

        $left = 14 + $offsetX;
        $pdf->SetMargins($left, 50 + $offsetY, max(5, 14 - $offsetX));
        $pdf->SetAutoPageBreak(true, 18);
        $pdf->AliasNbPages();
        $pdf->AddPage();

        $boxW = 89;
        $gap  = 4;
        $lx   = $left + 3.5;
        $lw   = $boxW - 7;
        $rx   = $left + $boxW + $gap + 3.5;
        $rw   = $boxW - 7;

        // =========================================================================
        // SECCIÓN 01 (varía según plantilla: recepcion / salida / despacho)
        // =========================================================================
        $y = 51 + $offsetY;
        $boxY = $y + 7;

        if ($variante === 'recepcion') {
            $pdf->SectionTitle('01', 'Datos de recepcion', $y);
            $boxH = 19;
            $pdf->SetDrawColor(203, 213, 225);
            $pdf->SetLineWidth(0.3);
            $pdf->RoundedRect($left, $boxY, 182, $boxH, 2.5, 'D');

            $pdf->SetXY($lx, $boxY + 2.5);
            $pdf->SetFont('Arial', '', 8);
            $pdf->SetTextColor(100, 116, 139);
            $pdf->CellUTF8(175, 4, 'Cliente', 0, 1, 'L');

            $cli_txt = (string)($payload['cliente_nombre'] ?? 'N/A');
            $cli_rut = trim((string)($payload['cliente_ruc'] ?? ''));
            if ($cli_rut !== '') {
                $cli_txt .= '   |   RUT: ' . $cli_rut;
            }
            $pdf->SetX($lx);
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->CellFitUTF8(175, 6, $cli_txt, 0, 1, 'L');

            $pdf->SetDrawColor(226, 232, 240);
            $pdf->Line($lx, $boxY + 14.5, $left + 178.5, $boxY + 14.5);
        } elseif ($variante === 'despacho') {
            $pdf->SectionTitle('01', 'Emisor y destinatario', $y);
            $boxH = 29;
            $pdf->SetDrawColor(203, 213, 225);
            $pdf->SetLineWidth(0.3);
            $pdf->RoundedRect($left, $boxY, $boxW, $boxH, 2.5, 'D');
            $pdf->RoundedRect($left + $boxW + $gap, $boxY, $boxW, $boxH, 2.5, 'D');

            // Emisor (Cliente + Dirección y localidad)
            $pdf->SetXY($lx, $boxY + 2.2);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->CellFitUTF8($lw, 4.5, 'Emisor', 0, 1, 'L');
            $pdf->FieldLine($lx, $boxY + 7.2, $lw, 'Cliente', (string)($payload['cliente_nombre'] ?? 'N/A'));
            $pdf->FieldLine($lx, $boxY + 17.5, $lw, 'Direccion y localidad', trim((string)($payload['cliente_direccion'] ?? '')));

            // Destinatario (Nombre + Teléfono)
            $pdf->SetXY($rx, $boxY + 2.2);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->CellFitUTF8($rw, 4.5, 'Destinatario', 0, 1, 'L');
            $pdf->FieldLine($rx, $boxY + 7.2, $rw, 'Nombre', (string)($payload['dest_nombre'] ?? 'Sin especificar'));
            $pdf->FieldLine($rx, $boxY + 17.5, $rw, 'Telefono', trim((string)($payload['dest_contacto'] ?? '')));
        } else {
            // Salida simple
            $pdf->SectionTitle('01', 'Datos de salida', $y);
            $boxH = 34;
            $pdf->SetDrawColor(203, 213, 225);
            $pdf->SetLineWidth(0.3);
            $pdf->RoundedRect($left, $boxY, $boxW, $boxH, 2.5, 'D');
            $pdf->RoundedRect($left + $boxW + $gap, $boxY, $boxW, $boxH, 2.5, 'D');

            // Izquierda: Emisor / expedidor
            $pdf->SetXY($lx, $boxY + 2.5);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->CellFitUTF8($lw, 5, 'Emisor / expedidor', 0, 1, 'L');

            $pdf->SetX($lx);
            $pdf->SetFont('Arial', '', 7.5);
            $pdf->SetTextColor(100, 116, 139);
            $pdf->CellUTF8($lw, 4, 'Cliente', 0, 1, 'L');

            $pdf->SetX($lx);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->CellFitUTF8($lw, 5.5, (string)($payload['cliente_nombre'] ?? 'N/A'), 0, 1, 'L');

            $pdf->SetDrawColor(226, 232, 240);
            $pdf->Line($lx, $boxY + 18, $lx + $lw, $boxY + 18);

            $pdf->SetXY($lx, $boxY + 19.5);
            $pdf->SetFont('Arial', '', 8);
            $pdf->SetTextColor(71, 85, 105);
            $cli_rut = trim((string)($payload['cliente_ruc'] ?? ''));
            if ($cli_rut !== '') {
                $pdf->CellFitUTF8($lw, 4.5, 'RUT: ' . $cli_rut, 0, 1, 'L');
                $pdf->SetX($lx);
            }
            $cli_dir = trim((string)($payload['cliente_direccion'] ?? ''));
            if ($cli_dir !== '') {
                $pdf->CellFitUTF8($lw, 4.5, $cli_dir, 0, 1, 'L');
            }

            // Derecha: Destinatario
            $pdf->SetXY($rx, $boxY + 2.5);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->CellFitUTF8($rw, 5, 'Destinatario', 0, 1, 'L');

            $pdf->SetX($rx);
            $pdf->SetFont('Arial', '', 7.5);
            $pdf->SetTextColor(100, 116, 139);
            $pdf->CellUTF8($rw, 4, 'Nombre / razon social', 0, 1, 'L');

            $pdf->SetX($rx);
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->CellFitUTF8($rw, 5, (string)($payload['dest_nombre'] ?? 'Sin especificar'), 0, 1, 'L');

            $pdf->SetDrawColor(226, 232, 240);
            $pdf->Line($rx, $boxY + 17.2, $rx + $rw, $boxY + 17.2);

            $dest_extra = trim((string)($payload['dest_direccion'] ?? ''));
            $dest_contacto = trim((string)($payload['dest_contacto'] ?? ''));

            $pdf->SetXY($rx, $boxY + 18.2);
            if ($dest_extra !== '') {
                $pdf->SetFont('Arial', '', 7.8);
                $pdf->SetTextColor(71, 85, 105);
                $pdf->CellFitUTF8($rw, 4.3, $dest_extra, 0, 1, 'L');
                $pdf->SetX($rx);
            }

            $pdf->SetFont('Arial', '', 7.2);
            $pdf->SetTextColor(100, 116, 139);
            $pdf->CellUTF8($rw, 3.6, 'Telefono o correo', 0, 1, 'L');

            $pdf->SetX($rx);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->CellFitUTF8($rw, 4.5, $dest_contacto !== '' ? $dest_contacto : '-', 0, 1, 'L');
        }

        // =========================================================================
        // SECCIÓN 02: DETALLE DE LA MERCADERÍA
        // =========================================================================
        $yTabla = $boxY + $boxH + 5.5;
        $pdf->SectionTitle('02', 'Detalle de la mercaderia', $yTabla);

        $mostrarColRemito = !empty($payload['mostrar_col_remito']);
        $mostrarColCodigo = ($variante !== 'despacho');

        if ($variante === 'despacho') {
            if ($mostrarColRemito) {
                $w_rem  = 20;
                $w_cod  = 0;
                $w_desc = 74;
                $w_cant = 18;
                $w_uni  = 16;
                $w_lote = 34;
                $w_venc = 20;
            } else {
                $w_rem  = 0;
                $w_cod  = 0;
                $w_desc = 94;
                $w_cant = 18;
                $w_uni  = 16;
                $w_lote = 34;
                $w_venc = 20;
            }
            $rowH = 6.6;
            $minFilasPag1 = 7;
            $maxYPad = 152 + $offsetY;
        } else {
            if ($mostrarColRemito) {
                $w_rem  = 20;
                $w_cod  = 20;
                $w_desc = 52;
                $w_cant = 16;
                $w_uni  = 14;
                $w_lote = 38;
                $w_venc = 22;
            } else {
                $w_rem  = 0;
                $w_cod  = 22;
                $w_desc = 62;
                $w_cant = 18;
                $w_uni  = 18;
                $w_lote = 40;
                $w_venc = 22;
            }
            $rowH = 7.0;
            $minFilasPag1 = ($variante === 'recepcion') ? 12 : 9;
            $maxYPad = 198 + $offsetY;
        }

        $printHeader = static function () use (
            $pdf, $left, $mostrarColRemito, $mostrarColCodigo,
            $w_rem, $w_cod, $w_desc, $w_cant, $w_uni, $w_lote, $w_venc
        ): void {
            $pdf->SetX($left);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetFillColor(11, 79, 48); // Verde corporativo Las Marías
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetDrawColor(11, 79, 48);
            $pdf->SetLineWidth(0.25);

            if ($mostrarColRemito) {
                $pdf->CellUTF8($w_rem, 7.2, 'Remito', 1, 0, 'C', true);
            }
            if ($mostrarColCodigo) {
                $pdf->CellUTF8($w_cod, 7.2, 'Codigo', 1, 0, 'L', true);
            }
            $pdf->CellUTF8($w_desc, 7.2, 'Descripcion', 1, 0, 'L', true);
            $pdf->CellUTF8($w_cant, 7.2, 'Cantidad', 1, 0, 'C', true);
            $pdf->CellUTF8($w_uni, 7.2, 'Unidad', 1, 0, 'C', true);
            $pdf->CellUTF8($w_lote, 7.2, 'Lote', 1, 0, 'C', true);
            $pdf->CellUTF8($w_venc, 7.2, 'Vencimiento', 1, 1, 'C', true);

            $pdf->SetTextColor(15, 23, 42);
            $pdf->SetDrawColor(213, 220, 227);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
        };

        $pdf->SetY($yTabla + 6.8);
        $printHeader();

        $items = $payload['items'] ?? [];
        $total_cantidad = 0.0;
        $total_volumen  = 0.0;
        $total_valor    = 0.0;
        $filas_impresas_pag1 = 0;

        foreach ($items as $prod) {
            if ($pdf->GetY() + $rowH > 266 + $offsetY) {
                $pdf->AddPage();
                $pdf->SectionTitle('02', 'Detalle de la mercaderia (Continuacion)', 51 + $offsetY);
                $pdf->SetY(58 + $offsetY);
                $printHeader();
            }

            $cant = (float)($prod['cantidad_final'] ?? 0);
            $total_cantidad += $cant;
            $total_volumen  += ($cant * (float)($prod['volumen'] ?? 0));
            $total_valor    += ($cant * (float)($prod['precio'] ?? 0));

            $lote_txt = !empty($prod['lote']) ? (string)$prod['lote'] : '-';
            $venc_txt = (!empty($prod['fecha_vencimiento']) && $prod['fecha_vencimiento'] !== '0000-00-00')
                ? date('d/m/Y', strtotime((string)$prod['fecha_vencimiento']))
                : '-';

            $pdf->SetX($left);
            if ($mostrarColRemito) {
                $pdf->CellFitUTF8($w_rem, $rowH, (string)($prod['numero_remito'] ?? ''), 1, 0, 'C');
            }
            if ($mostrarColCodigo) {
                $pdf->CellFitUTF8($w_cod, $rowH, (string)($prod['codigo'] ?? ''), 1, 0, 'L');
            }
            $pdf->CellFitUTF8($w_desc, $rowH, (string)($prod['descripcion'] ?? ''), 1, 0, 'L');
            $cant_fmt = ($cant == round($cant)) ? number_format($cant, 0) : number_format($cant, 3);
            $pdf->CellFitUTF8($w_cant, $rowH, $cant_fmt, 1, 0, 'C');
            $pdf->CellFitUTF8($w_uni, $rowH, (string)($prod['unidad'] ?? ''), 1, 0, 'C');
            $pdf->CellFitUTF8($w_lote, $rowH, $lote_txt, 1, 0, 'C');
            $pdf->CellFitUTF8($w_venc, $rowH, $venc_txt, 1, 1, 'C');

            if ($pdf->PageNo() === 1) {
                $filas_impresas_pag1++;
            }
        }

        // Mantener un mínimo visual de filas en hoja 1 acorde a cada plantilla
        if ($pdf->PageNo() === 1 && $filas_impresas_pag1 < $minFilasPag1) {
            for ($i = $filas_impresas_pag1; $i < $minFilasPag1; $i++) {
                if ($pdf->GetY() + $rowH > $maxYPad) break;
                $pdf->SetX($left);
                if ($mostrarColRemito) $pdf->Cell($w_rem, $rowH, '', 1, 0);
                if ($mostrarColCodigo) $pdf->Cell($w_cod, $rowH, '', 1, 0);
                $pdf->Cell($w_desc, $rowH, '', 1, 0);
                $pdf->Cell($w_cant, $rowH, '', 1, 0);
                $pdf->Cell($w_uni, $rowH, '', 1, 0);
                $pdf->Cell($w_lote, $rowH, '', 1, 0);
                $pdf->Cell($w_venc, $rowH, '', 1, 1);
            }
        }

        // Fila resumen discreta al pie de la tabla
        $pdf->SetX($left);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetFillColor(244, 247, 245);
        $pdf->SetTextColor(30, 41, 59);
        $tot_cant_fmt = ($total_cantidad == round($total_cantidad)) ? number_format($total_cantidad, 0) : number_format($total_cantidad, 3);
        $pdf->CellFitUTF8($w_rem + $w_cod + $w_desc, 6.5, 'TOTAL UNIDADES / BULTOS:', 1, 0, 'R', true);
        $pdf->CellFitUTF8($w_cant, 6.5, $tot_cant_fmt, 1, 0, 'C', true);
        $vol_str = $total_volumen > 0 ? ('Vol: ' . rtrim(rtrim(number_format($total_volumen, 4, '.', ''), '0'), '.') . ' m' . chr(179)) : '';
        $pdf->CellFitUTF8($w_uni + $w_lote + $w_venc, 6.5, $vol_str, 1, 1, 'C', true);

        // =========================================================================
        // SECCIÓN 03 (SOLO DESPACHO): DATOS DEL DESPACHO Y ENVÍO (SIN QR)
        // =========================================================================
        if ($variante === 'despacho') {
            $yDesp = $pdf->GetY() + 5;
            if ($yDesp + 58 > 272 + $offsetY) {
                $pdf->AddPage();
                $yDesp = 51 + $offsetY;
            }
            $pdf->SectionTitle('03', 'Datos del despacho y envio', $yDesp);

            $despBoxY = $yDesp + 6.5;
            $despBoxH = 51;
            $pdf->SetDrawColor(71, 85, 105);
            $pdf->SetLineWidth(0.3);
            $pdf->RoundedRect($left, $despBoxY, 182, $despBoxH, 2.5, 'D');

            $desp = $payload['despacho'] ?? [];
            $col1X = $left + 3.5;
            $col1W = 58;
            $col2X = $col1X + $col1W + 4.5;
            $col2W = 60;
            $col3X = $col2X + $col2W + 4.5;
            $col3W = 48;

            $rowStep = 9.5;
            $sy = $despBoxY + 2.2;

            // Columna 1
            $pdf->FieldLine($col1X, $sy + $rowStep * 0, $col1W, 'Agencia de transporte', (string)($desp['agencia'] ?? ''));
            $pdf->FieldLine($col1X, $sy + $rowStep * 1, $col1W, 'Guia / rastreo', (string)($desp['guia'] ?? ''));
            $pdf->FieldLine($col1X, $sy + $rowStep * 2, $col1W, 'Contacto de la agencia', (string)($desp['contacto_agencia'] ?? ''));
            $pdf->FieldLine($col1X, $sy + $rowStep * 3, $col1W, 'Retira (agencia / cliente / dueno)', (string)($desp['retira'] ?? ''));
            $pdf->FieldLine($col1X, $sy + $rowStep * 4, $col1W, 'Fecha / hora de despacho', (string)($desp['fecha_hora_despacho'] ?? ''));

            // Columna 2
            $val_dec = $total_valor > 0 ? ('$ ' . number_format($total_valor, 2, ',', '.')) : '';
            $pdf->FieldLine($col2X, $sy + $rowStep * 0, $col2W, 'Destino final', (string)($desp['destino_final'] ?? ''));
            $pdf->FieldLine($col2X, $sy + $rowStep * 1, $col2W, 'Direccion de entrega', (string)($desp['direccion_entrega'] ?? ''));
            $pdf->FieldLine($col2X, $sy + $rowStep * 2, $col2W, 'Localidad', (string)($desp['localidad'] ?? ''));
            $pdf->FieldLine($col2X, $sy + $rowStep * 3, $col2W, 'Telefono de contacto del destino', (string)($desp['telefono_destino'] ?? ''));
            $pdf->FieldLine($col2X, $sy + $rowStep * 4, $col2W, 'Valor declarado', $val_dec);

            // Columna 3 (sin QR — se deja limpia para datos logísticos)
            $pdf->FieldLine($col3X, $sy + $rowStep * 0, $col3W, 'Gastos de distribucion', (string)($desp['gastos_distribucion'] ?? ''));
            $pdf->FieldLine($col3X, $sy + $rowStep * 1, $col3W, 'Pallet', (string)($desp['pallet'] ?? ''));
            if ($total_volumen > 0) {
                $pdf->FieldLine($col3X, $sy + $rowStep * 2, $col3W, 'Volumen total (m' . chr(179) . ')', rtrim(rtrim(number_format($total_volumen, 4, '.', ''), '0'), '.') . ' m' . chr(179));
            }

            $pdf->SetY($despBoxY + $despBoxH);
        }

        // =========================================================================
        // SECCIÓN CONDICIONES / OBSERVACIONES (03 en salida/recepcion, 04 en despacho)
        // =========================================================================
        $numObs   = ($variante === 'despacho') ? '04' : '03';
        $titObs   = ($variante === 'recepcion') ? 'Observaciones de recepcion' : 'Condiciones de entrega y observaciones';
        $condBoxH = ($variante === 'despacho') ? 15 : 25;

        $yCond = $pdf->GetY() + 5;
        if ($yCond + $condBoxH + 10 > 272 + $offsetY) {
            $pdf->AddPage();
            $yCond = 51 + $offsetY;
        }
        $pdf->SectionTitle($numObs, $titObs, $yCond);

        $condBoxY = $yCond + 6.5;
        $pdf->SetDrawColor(203, 213, 225);
        $pdf->SetLineWidth(0.3);
        $pdf->RoundedRect($left, $condBoxY, 182, $condBoxH, 2.5, 'D');

        $pdf->SetDrawColor(232, 237, 242);
        if ($variante === 'despacho') {
            $pdf->Line($left + 3, $condBoxY + 7.5, $left + 179, $condBoxY + 7.5);
        } else {
            $pdf->Line($left + 3, $condBoxY + 8.5, $left + 179, $condBoxY + 8.5);
            $pdf->Line($left + 3, $condBoxY + 17, $left + 179, $condBoxY + 17);
        }

        $texto_obs = trim((string)($payload['observaciones'] ?? ''));
        if ($texto_obs !== '') {
            $pdf->SetXY($left + 3.5, $condBoxY + 2);
            $pdf->SetFont('Arial', '', 8.3);
            $pdf->SetTextColor(30, 41, 59);
            $maxChars = ($variante === 'despacho') ? 210 : 350;
            if (mb_strlen($texto_obs, 'UTF-8') > $maxChars) {
                $texto_obs = mb_substr($texto_obs, 0, $maxChars - 3, 'UTF-8') . '...';
            }
            $pdf->MultiCellUTF8(175, 4.8, $texto_obs, 0, 'L');
        }

        // =========================================================================
        // SECCIÓN FIRMAS Y CONFORMIDAD (04 en salida/recepcion, 05 en despacho)
        // =========================================================================
        $numFirm  = ($variante === 'despacho') ? '05' : '04';
        $firmBoxH = ($variante === 'despacho') ? 28 : 33;

        $yFirm = $condBoxY + $condBoxH + 5;
        if ($yFirm + $firmBoxH + 8 > 282 + $offsetY) {
            $pdf->AddPage();
            $yFirm = 51 + $offsetY;
        }
        $pdf->SectionTitle($numFirm, 'Firmas y conformidad', $yFirm);

        $firmBoxY = $yFirm + 6.5;
        $pdf->SetDrawColor(71, 85, 105);
        $pdf->SetLineWidth(0.35);
        $pdf->RoundedRect($left, $firmBoxY, $boxW, $firmBoxH, 2.5, 'D');
        $pdf->RoundedRect($left + $boxW + $gap, $firmBoxY, $boxW, $firmBoxH, 2.5, 'D');

        $tituloIzq = ($variante === 'recepcion')
            ? 'Firma de quien entrega'
            : (($variante === 'despacho') ? 'Firma del emisor' : 'Firma del emisor / expedidor');
        $tituloDer = ($variante === 'recepcion')
            ? 'Firma de quien recibe'
            : 'Firma del receptor';
        $aclaracionDer = ($variante !== 'recepcion');

        $lineaY = $firmBoxY + $firmBoxH - 11.5;

        // Caja firma izquierda
        $pdf->SetXY($lx, $firmBoxY + 2.8);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->CellUTF8($lw, 5, $tituloIzq, 0, 1, 'L');
        $pdf->SetDrawColor(51, 65, 85);
        $pdf->Line($lx, $lineaY, $lx + $lw, $lineaY);
        $pdf->SetXY($lx, $lineaY + 2);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(71, 85, 105);
        $pdf->CellUTF8($lw, 4.5, 'Aclaracion', 0, 1, 'L');

        // Caja firma derecha
        $pdf->SetXY($rx, $firmBoxY + 2.8);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->CellUTF8($rw, 5, $tituloDer, 0, 1, 'L');
        if ($aclaracionDer) {
            $pdf->Line($rx, $lineaY, $rx + $rw, $lineaY);
            $pdf->SetXY($rx, $lineaY + 2);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(71, 85, 105);
            $pdf->CellUTF8($rw, 4.5, 'Aclaracion', 0, 1, 'L');
        } else {
            // En recepción, línea de firma al pie (igual a plantilla PDF A)
            $pdf->Line($rx, $firmBoxY + $firmBoxH - 5.5, $rx + $rw, $firmBoxY + $firmBoxH - 5.5);
        }

        // Enviar PDF
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Cache-Control: private, max-age=0, must-revalidate');
        header('Pragma: public');

        $pdf->Output('I', $filename);
        exit;
    }
}

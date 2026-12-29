<?php
/**
 * Helper ligero para generar archivos Excel reales (.xlsx OpenXML) sin dependencias externas.
 * Produce archivos 100% compatibles con Microsoft Excel sin alertas de formato.
 */

class SimpleXlsxBuilder {
    private array $cols = [];
    private array $rows = [];
    private string $sheetName = 'Stock';

    public function __construct(string $sheetName = 'Stock') {
        $this->sheetName = preg_replace('/[\\\\\\/?*\\[\\]:]/', '', substr($sheetName, 0, 31)) ?: 'Stock';
    }

    public function setColWidths(array $widths): void {
        $this->cols = $widths;
    }

    public function addRow(array $cells): void {
        $this->rows[] = $cells;
    }

    public function download(string $filename): void {
        if (substr($filename, -5) !== '.xlsx') {
            $filename .= '.xlsx';
        }

        $xmlSheet = $this->buildSheetXml();
        $xmlStyles = $this->buildStylesXml();
        $xmlWorkbook = $this->buildWorkbookXml();
        $xmlWorkbookRels = $this->buildWorkbookRelsXml();
        $xmlRels = $this->buildRelsXml();
        $xmlContentTypes = $this->buildContentTypesXml();

        $tempFile = tempnam(sys_get_temp_dir(), 'xlsx_');
        $zip = new ZipArchive();

        if ($zip->open($tempFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new Exception("No se pudo crear el archivo ZIP temporal para Excel.");
        }

        $zip->addFromString('[Content_Types].xml', $xmlContentTypes);
        $zip->addFromString('_rels/.rels', $xmlRels);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $xmlWorkbookRels);
        $zip->addFromString('xl/workbook.xml', $xmlWorkbook);
        $zip->addFromString('xl/styles.xml', $xmlStyles);
        $zip->addFromString('xl/worksheets/sheet1.xml', $xmlSheet);
        $zip->close();

        // Limpiar cualquier buffer previo
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($tempFile));
        header('Cache-Control: max-age=0, no-cache, no-store, must-revalidate');
        header('Pragma: public');
        header('Expires: 0');

        readfile($tempFile);
        @unlink($tempFile);
        exit;
    }

    private function buildSheetXml(): string {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' . "\n";
        $xml .= '  <sheetViews><sheetView tabSelected="1" workbookViewId="0"><pane state="frozen" ySplit="7" topLeftCell="A8" activePane="bottomLeft"/></sheetView></sheetViews>' . "\n";
        $xml .= '  <sheetFormatPr defaultRowHeight="16"/>' . "\n";

        if (!empty($this->cols)) {
            $xml .= '  <cols>' . "\n";
            foreach ($this->cols as $i => $w) {
                $idx = $i + 1;
                $xml .= '    <col min="' . $idx . '" max="' . $idx . '" width="' . $w . '" customWidth="1"/>' . "\n";
            }
            $xml .= '  </cols>' . "\n";
        }

        $xml .= '  <sheetData>' . "\n";
        foreach ($this->rows as $rIndex => $rowCells) {
            $rowNum = $rIndex + 1;
            $xml .= '    <row r="' . $rowNum . '">' . "\n";
            foreach ($rowCells as $cIndex => $cell) {
                $colLetter = $this->getColLetter($cIndex + 1);
                $cellRef = $colLetter . $rowNum;
                $style = $cell['style'] ?? 0;
                $type = $cell['type'] ?? 's';
                $val = $cell['val'] ?? '';

                if ($val === '' || $val === null) {
                    $xml .= '      <c r="' . $cellRef . '" s="' . $style . '"/>' . "\n";
                } elseif ($type === 'n') {
                    $numVal = is_numeric($val) ? $val : 0;
                    $xml .= '      <c r="' . $cellRef . '" s="' . $style . '"><v>' . $numVal . '</v></c>' . "\n";
                } else {
                    $escaped = htmlspecialchars((string)$val, ENT_XML1, 'UTF-8');
                    $xml .= '      <c r="' . $cellRef . '" s="' . $style . '" t="inlineStr"><is><t>' . $escaped . '</t></is></c>' . "\n";
                }
            }
            $xml .= '    </row>' . "\n";
        }
        $xml .= '  </sheetData>' . "\n";
        $xml .= '</worksheet>';
        return $xml;
    }

    private function buildStylesXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <numFmts count="3">
    <numFmt numFmtId="164" formatCode="0.0000"/>
    <numFmt numFmtId="165" formatCode="&quot;$&quot;#,##0.00"/>
    <numFmt numFmtId="166" formatCode="dd/mm/yyyy"/>
  </numFmts>
  <fonts count="5">
    <font><sz val="11"/><name val="Calibri"/><color rgb="FF000000"/></font>
    <font><b/><sz val="15"/><name val="Calibri"/><color rgb="FF1E3C72"/></font>
    <font><b/><sz val="11"/><name val="Calibri"/><color rgb="FFFFFFFF"/></font>
    <font><b/><sz val="11"/><name val="Calibri"/><color rgb="FF000000"/></font>
    <font><b/><sz val="10"/><name val="Calibri"/><color rgb="FF495057"/></font>
  </fonts>
  <fills count="5">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF1E3C72"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFF1F3F5"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFE9ECEF"/></patternFill></fill>
  </fills>
  <borders count="3">
    <border><left/><right/><top/><bottom/><diagonal/></border>
    <border>
      <left style="thin"><color rgb="FFDCDFE6"/></left>
      <right style="thin"><color rgb="FFDCDFE6"/></right>
      <top style="thin"><color rgb="FFDCDFE6"/></top>
      <bottom style="thin"><color rgb="FFDCDFE6"/></bottom>
    </border>
    <border>
      <left style="thin"><color rgb="FFDCDFE6"/></left>
      <right style="thin"><color rgb="FFDCDFE6"/></right>
      <top style="medium"><color rgb="FF1E3C72"/></top>
      <bottom style="double"><color rgb="FF1E3C72"/></bottom>
    </border>
  </borders>
  <cellStyleXfs count="1">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
  </cellStyleXfs>
  <cellXfs count="16">
    <!-- 0: Regular text default -->
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="center"/></xf>
    <!-- 1: Title -->
    <xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>
    <!-- 2: Info label banner -->
    <xf numFmtId="0" fontId="4" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="left"/></xf>
    <!-- 3: Info value banner -->
    <xf numFmtId="0" fontId="3" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="left"/></xf>
    <!-- 4: Table header center -->
    <xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="center" wrapText="1"/></xf>
    <!-- 5: Table header left -->
    <xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="left" wrapText="1"/></xf>
    <!-- 6: Data text center -->
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="center"/></xf>
    <!-- 7: Data text left -->
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="left"/></xf>
    <!-- 8: Number (Cantidad) 2 dec -->
    <xf numFmtId="2" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 9: Volume (m3) 4 dec -->
    <xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 10: Currency ($) -->
    <xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 11: Totals label -->
    <xf numFmtId="0" fontId="3" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 12: Totals number -->
    <xf numFmtId="2" fontId="3" fillId="4" borderId="2" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 13: Totals volume -->
    <xf numFmtId="164" fontId="3" fillId="4" borderId="2" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 14: Totals currency -->
    <xf numFmtId="165" fontId="3" fillId="4" borderId="2" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="right"/></xf>
    <!-- 15: Totals center dash -->
    <xf numFmtId="0" fontId="3" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" horizontal="center"/></xf>
  </cellXfs>
</styleSheet>';
    }

    private function buildWorkbookXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="' . htmlspecialchars($this->sheetName, ENT_XML1, 'UTF-8') . '" sheetId="1" r:id="rId1"/>
  </sheets>
</workbook>';
    }

    private function buildWorkbookRelsXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>';
    }

    private function buildRelsXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>';
    }

    private function buildContentTypesXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>';
    }

    private function getColLetter(int $colIndex): string {
        $letter = '';
        while ($colIndex > 0) {
            $mod = ($colIndex - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $colIndex = intval(($colIndex - $mod) / 26);
        }
        return $letter;
    }
}

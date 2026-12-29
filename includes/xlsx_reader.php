<?php
/**
 * Lector XLSX minimalista (sin Composer).
 * Lee la primera hoja o una hoja por nombre y devuelve filas asociativas
 * usando la primera fila como encabezado.
 */
class SimpleXlsxReader
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_REL  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    public static function read(string $path, string $sheetName = ''): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('La extensión zip no está disponible');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('No se pudo abrir el archivo XLSX');
        }
        try {
            $shared = self::sharedStrings($zip);
            $sheetPath = self::sheetPath($zip, $sheetName);
            $xml = $zip->getFromName($sheetPath);
            if ($xml === false) {
                throw new RuntimeException("No se encontró la hoja en {$sheetPath}");
            }
            return self::parseSheet($xml, $shared);
        } finally {
            $zip->close();
        }
    }

    private static function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }
        $root = simplexml_load_string($xml);
        if (!$root) {
            return [];
        }
        $out = [];
        foreach ($root->children(self::NS_MAIN)->si as $si) {
            $text = '';
            foreach ($si->children(self::NS_MAIN) as $node) {
                if ($node->getName() === 't') {
                    $text .= (string) $node;
                } elseif ($node->getName() === 'r') {
                    foreach ($node->children(self::NS_MAIN)->t as $t) {
                        $text .= (string) $t;
                    }
                }
            }
            $out[] = $text;
        }
        return $out;
    }

    private static function sheetPath(ZipArchive $zip, string $sheetName): string
    {
        $wb = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wb === false || $rels === false) {
            return 'xl/worksheets/sheet1.xml';
        }
        $wbXml = simplexml_load_string($wb);
        $relsXml = simplexml_load_string($rels);
        if (!$wbXml || !$relsXml) {
            return 'xl/worksheets/sheet1.xml';
        }

        $rid = null;
        $firstRid = null;
        foreach ($wbXml->children(self::NS_MAIN)->sheets->sheet as $sheet) {
            $attrs = $sheet->attributes();
            $relAttrs = $sheet->attributes(self::NS_REL);
            $rel = (string) ($relAttrs['id'] ?? '');
            if ($firstRid === null) {
                $firstRid = $rel;
            }
            $nombreHoja = (string) ($attrs['name'] ?? '');
            if ($sheetName !== '' && strcasecmp($nombreHoja, $sheetName) === 0) {
                $rid = $rel;
                break;
            }
        }
        $rid = $rid ?: $firstRid;

        foreach ($relsXml->children('http://schemas.openxmlformats.org/package/2006/relationships')->Relationship as $rel) {
            $relAttrs = $rel->attributes();
            if ((string) ($relAttrs['Id'] ?? '') === $rid) {
                $target = ltrim((string) ($relAttrs['Target'] ?? ''), '/');
                if (strpos($target, 'xl/') !== 0) {
                    $target = 'xl/' . $target;
                }
                return $target;
            }
        }
        return 'xl/worksheets/sheet1.xml';
    }

    private static function parseSheet(string $xml, array $shared): array
    {
        $root = simplexml_load_string($xml);
        if (!$root) {
            throw new RuntimeException('Hoja XLSX inválida');
        }
        $sheetData = $root->children(self::NS_MAIN)->sheetData;
        if (!$sheetData) {
            return [];
        }

        $rows = [];
        foreach ($sheetData->row as $row) {
            $cells = [];
            foreach ($row->children(self::NS_MAIN)->c as $c) {
                $attrs = $c->attributes();
                $ref = (string) ($attrs['r'] ?? '');
                $col = preg_replace('/\d+/', '', $ref);
                $type = (string) ($attrs['t'] ?? '');
                $value = '';

                if ($type === 'inlineStr') {
                    $is = $c->children(self::NS_MAIN)->is;
                    $value = $is ? (string) $is->t : '';
                } else {
                    $v = $c->children(self::NS_MAIN)->v;
                    $raw = $v ? (string) $v : '';
                    if ($type === 's') {
                        $value = $shared[(int) $raw] ?? '';
                    } elseif ($type === 'b') {
                        $value = $raw === '1' ? '1' : '0';
                    } else {
                        $value = $raw;
                    }
                }
                $cells[self::colIndex($col)] = trim($value);
            }
            if ($cells) {
                $rows[] = $cells;
            }
        }

        if (!$rows) {
            return [];
        }

        $headerRow = array_shift($rows);
        $header = [];
        foreach ($headerRow as $idx => $name) {
            $header[$idx] = trim((string) $name);
        }

        $out = [];
        foreach ($rows as $cells) {
            $assoc = [];
            $empty = true;
            foreach ($header as $idx => $name) {
                if ($name === '') {
                    continue;
                }
                $assoc[$name] = $cells[$idx] ?? '';
                if ($assoc[$name] !== '') {
                    $empty = false;
                }
            }
            if (!$empty) {
                $out[] = $assoc;
            }
        }
        return $out;
    }

    private static function colIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $n = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $n = $n * 26 + (ord($letters[$i]) - 64);
        }
        return $n - 1;
    }
}

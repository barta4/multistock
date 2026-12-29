<?php
// Desactivar display_errors para no corromper la salida binaria del PDF
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../remitos/lib/Code128.php';
require_once __DIR__.'/../includes/auth.php';

require_permission('remitos.etiqueta.ver', $pdo);

// --- Parámetros de entrada ---
$tipo = $_GET['tipo'] ?? ''; // 'producto' o 'lugar'
$ids_str = $_GET['ids'] ?? ($_GET['id'] ?? '');
$ids = [];
if (!empty($ids_str)) {
    $ids = array_map('intval', explode(',', $ids_str));
}

if (empty($tipo) || empty($ids)) {
    die("Error: Parámetro 'tipo' y al menos un 'id' o 'ids' son requeridos.");
}

// --- Configuración de la etiqueta (en milímetros) ---
$anchoEtiqueta = 80;
$altoEtiqueta = 40;

// --- Creación del PDF ---
$pdf = new PDF_Code128('L', 'mm', [$anchoEtiqueta, $altoEtiqueta]);
$pdf->SetMargins(3, 3, 3);
$pdf->SetAutoPageBreak(false);

foreach ($ids as $id) {
    if ($id <= 0) continue;

    $pdf->AddPage();

    $codigo_barra = '';
    $linea1 = '';
    $linea2 = '';
    $linea3 = '';

    // --- Lógica para obtener datos según el tipo ---
    try {
        if ($tipo === 'producto') {
            $stmt = $pdo->prepare("
                SELECT 
                    p.codigo, 
                    p.descripcion, 
                    c.razon_social as cliente_nombre 
                FROM productos p
                LEFT JOIN clientes c ON p.cliente_id = c.id
                WHERE p.id = ?
            ");
            $stmt->execute([$id]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$data) {
                // En lugar de detenerse, solo saltamos esta etiqueta
                $pdf->SetFont('Arial', 'B', 12);
                $pdf->Cell(0, 10, 'Producto ID ' . $id . ' no encontrado.', 0, 1, 'C');
                continue;
            }

            $codigo_barra = $data['codigo'];
            $linea1 = $data['descripcion'];
            $linea2 = 'Cliente: ' . ($data['cliente_nombre'] ?? 'N/A');
            $linea3 = $data['codigo'];

        } elseif ($tipo === 'lugar') {
            $stmt = $pdo->prepare("
                SELECT 
                    l.codigo, 
                    l.descripcion, 
                    d.nombre as deposito_nombre
                FROM lugares l
                LEFT JOIN depositos d ON l.deposito_id = d.id
                WHERE l.id = ?
            ");
            $stmt->execute([$id]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$data) {
                $pdf->SetFont('Arial', 'B', 12);
                $pdf->Cell(0, 10, 'Lugar ID ' . $id . ' no encontrado.', 0, 1, 'C');
                continue;
            }

            $codigo_barra = $data['codigo'];
            $linea1 = 'UBICACION';
            $linea2 = $data['deposito_nombre'] ?? 'N/A';
            $linea3 = $data['codigo'];

        } else {
            die("Tipo de etiqueta no válido.");
        }
    } catch (Exception $e) {
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->MultiCell(0, 5, 'Error BBDD para ID ' . $id . ':\n' . $e->getMessage(), 0, 'C');
        continue;
    }

    // --- Dibujar la etiqueta en el PDF ---
    $drawFitText = static function($pdfObj, float $w, float $h, string $text, float $startSize, float $minSize = 6.5) {
        $str = iconv('UTF-8', 'ISO-8859-1//IGNORE', $text);
        $size = $startSize;
        $pdfObj->SetFontSize($size);
        while ($pdfObj->GetStringWidth($str) > ($w - 2) && $size > $minSize) {
            $size -= 0.5;
            $pdfObj->SetFontSize($size);
        }
        if ($pdfObj->GetStringWidth($str) > ($w - 2)) {
            while (strlen($str) > 3 && $pdfObj->GetStringWidth($str . '...') > ($w - 2)) {
                $str = substr($str, 0, -1);
            }
            $str .= '...';
        }
        $pdfObj->Cell($w, $h, $str, 0, 1, 'C');
    };

    // Línea 1 (Descripción principal)
    $pdf->SetFont('Arial', 'B', 11);
    $pdf->SetXY(3, 4);
    $drawFitText($pdf, $anchoEtiqueta - 6, 6, (string)$linea1, 11.0, 6.5);

    // Línea 2 (Información secundaria)
    $pdf->SetFont('Arial', '', 8.5);
    $pdf->SetXY(3, 10.5);
    $drawFitText($pdf, $anchoEtiqueta - 6, 5, (string)$linea2, 8.5, 6.0);

    // Código de Barras (solo caracteres ASCII seguros para Code128)
    $anchoCodigo = 60;
    $altoCodigo = 12;
    $x_codigo = ($anchoEtiqueta - $anchoCodigo) / 2;
    $y_codigo = 17;
    $codigo_limpio = preg_replace('/[^\x20-\x7E]/', '', trim((string)$codigo_barra));
    if ($codigo_limpio !== '') {
        $pdf->Code128($x_codigo, $y_codigo, $codigo_limpio, $anchoCodigo, $altoCodigo);
    } else {
        $pdf->SetFont('Arial', 'I', 8);
        $pdf->SetXY(3, $y_codigo + 3);
        $pdf->Cell($anchoEtiqueta - 6, 6, '(Sin codigo para barras)', 0, 1, 'C');
    }

    // Línea 3 (Texto del código de barras)
    $pdf->SetFont('Arial', '', 9.5);
    $pdf->SetXY(3, $y_codigo + $altoCodigo + 0.5);
    $drawFitText($pdf, $anchoEtiqueta - 6, 5.5, (string)$linea3, 9.5, 6.5);
}

$pdf->Output('I', 'etiquetas-'.$tipo.'.pdf');

?>
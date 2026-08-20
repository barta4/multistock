<?php
// --- INICIO SECCIÓN DE DEBUG ---
// Habilitar la visualización de errores para depuración (desactivar en producción)
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
// --- FIN SECCIÓN DE DEBUG ---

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

    // Línea 1 (Descripción principal)
    $pdf->SetFont('Arial', 'B', 12);
    $pdf->SetXY(3, 4); // Ajuste para mejor centrado vertical
    $pdf->Cell($anchoEtiqueta - 6, 6, iconv('UTF-8', 'ISO-8859-1//IGNORE', $linea1), 0, 1, 'C');

    // Línea 2 (Información secundaria)
    $pdf->SetFont('Arial', '', 9);
    $pdf->SetXY(3, 11);
    $pdf->Cell($anchoEtiqueta - 6, 5, iconv('UTF-8', 'ISO-8859-1//IGNORE', $linea2), 0, 1, 'C');

    // Código de Barras
    $anchoCodigo = 60;
    $altoCodigo = 12;
    $x_codigo = ($anchoEtiqueta - $anchoCodigo) / 2; // Centrar el código
    $y_codigo = 17;
    $pdf->Code128($x_codigo, $y_codigo, $codigo_barra, $anchoCodigo, $altoCodigo);

    // Línea 3 (Texto del código de barras)
    $pdf->SetFont('Arial', '', 10);
    $pdf->SetXY(3, $y_codigo + $altoCodigo);
    $pdf->Cell($anchoEtiqueta - 6, 6, $linea3, 0, 1, 'C');
}

$pdf->Output('I', 'etiquetas-'.$tipo.'.pdf');

?>
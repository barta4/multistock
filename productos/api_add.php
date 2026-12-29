<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/lotes_helpers.php';
require_login();
asegurar_esquema_lotes($pdo);

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Método no permitido.']);
    exit;
}

// Permiso: crear o editar productos
if (!(can('productos.crear', $pdo) || can('productos.editar', $pdo))) {
    echo json_encode(['success' => false, 'error' => 'Sin permiso']);
    exit;
}

// Leer datos desde POST o JSON
$input = $_POST;
if (empty($input)) {
    $raw = file_get_contents('php://input');
    $input = json_decode($raw, true) ?? [];
}

// Validar CSRF
if (!validate_csrf_token($input['csrf_token'] ?? '')) {
    echo json_encode(['success' => false, 'error' => 'CSRF']);
    exit;
}

$descripcion  = trim($input['descripcion'] ?? '');
$cliente_id   = isset($input['cliente_id']) ? intval($input['cliente_id']) : 0;
$codigo       = trim($input['codigo'] ?? '');
$unidad       = trim($input['unidad'] ?? 'unidades');
$precio_raw   = trim($input['precio'] ?? '0');
$volumen_raw  = trim($input['volumen'] ?? '');
$peso_raw     = trim($input['peso_kg'] ?? '');
$observaciones= trim($input['observaciones'] ?? '');
$categoria_id = !empty($input['categoria_id']) ? intval($input['categoria_id']) : null;
$marca_nombre = trim($input['marca_nombre'] ?? '');
$modelo       = trim($input['modelo'] ?? '');
$controla_lote        = !empty($input['controla_lote']) ? 1 : 0;
$controla_vencimiento = !empty($input['controla_vencimiento']) ? 1 : 0;

$error = '';

if (empty($descripcion)) {
    $error .= 'La descripción del producto es obligatoria. ';
}
if ($cliente_id <= 0) {
    $error .= 'El cliente es obligatorio. ';
}

// Autogenerar código si está vacío
if (empty($codigo)) {
    $lastId = $pdo->query("SELECT MAX(id) FROM productos")->fetchColumn();
    $codigo = 'PRD-' . str_pad(($lastId + 1), 5, '0', STR_PAD_LEFT);
} else {
    // Verificar unicidad de código
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM productos WHERE codigo = ?");
    $stmt->execute([$codigo]);
    if ($stmt->fetchColumn() > 0) {
        $error .= "El código '{$codigo}' ya está registrado. ";
    }
}

// Validar precio
$precio = 0.0;
if ($precio_raw !== '') {
    $precio_clean = str_replace([' ', ','], ['', '.'], $precio_raw);
    if (!is_numeric($precio_clean) || floatval($precio_clean) < 0) {
        $error .= 'El precio debe ser un número mayor o igual a cero. ';
    } else {
        $precio = round(floatval($precio_clean), 2);
    }
}

// Validar volumen
$volumen = null;
if ($volumen_raw !== '') {
    $volumen_clean = str_replace([' ', ','], ['', '.'], $volumen_raw);
    if (!is_numeric($volumen_clean) || floatval($volumen_clean) < 0) {
        $error .= 'El volumen debe ser un número no negativo. ';
    } else {
        $volumen = round(floatval($volumen_clean), 4);
    }
}

// Validar peso
$peso_kg = null;
if ($peso_raw !== '') {
    $peso_clean = str_replace([' ', ','], ['', '.'], $peso_raw);
    if (!is_numeric($peso_clean) || floatval($peso_clean) < 0) {
        $error .= 'El peso debe ser un número no negativo. ';
    } else {
        $peso_kg = round(floatval($peso_clean), 3);
    }
}

// Manejar Marca
$marca_id = null;
if (!empty($marca_nombre)) {
    $stmt = $pdo->prepare("SELECT id FROM marcas WHERE nombre = ?");
    $stmt->execute([$marca_nombre]);
    $marca_id = $stmt->fetchColumn();
    if (!$marca_id) {
        $stmt = $pdo->prepare("INSERT INTO marcas (nombre) VALUES (?)");
        $stmt->execute([$marca_nombre]);
        $marca_id = $pdo->lastInsertId();
    }
}

if (!empty($error)) {
    echo json_encode(['success' => false, 'error' => trim($error)]);
    exit;
}

try {
    $stmt = $pdo->prepare("
        INSERT INTO productos
        (codigo, descripcion, categoria_id, marca_id, modelo, volumen, peso_kg, unidad, controla_lote, controla_vencimiento, precio, observaciones, cliente_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $codigo,
        $descripcion,
        $categoria_id,
        $marca_id,
        $modelo,
        $volumen,
        $peso_kg,
        $unidad,
        $controla_lote,
        $controla_vencimiento,
        $precio,
        $observaciones,
        $cliente_id
    ]);

    $newId = $pdo->lastInsertId();

    echo json_encode([
        'success' => true,
        'product' => [
            'id' => intval($newId),
            'codigo' => $codigo,
            'descripcion' => $descripcion,
            'unidad' => $unidad,
            'cliente_id' => $cliente_id,
            'precio' => $precio,
            'volumen' => $volumen,
            'controla_lote' => $controla_lote,
            'controla_vencimiento' => $controla_vencimiento
        ]
    ]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => 'Error al guardar producto: ' . $e->getMessage()]);
}

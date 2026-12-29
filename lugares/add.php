<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();
require_admin();

// Obtener depositos para el combo
$stmt = $pdo->query("SELECT id, nombre FROM depositos ORDER BY nombre");
$depositos = $stmt->fetchAll();

/**
 * Genera un código único para una tabla basado en un prefijo.
 * Busca el número más alto en los códigos existentes y lo incrementa.
 *
 * @param PDO $pdo Conexión a la base de datos.
 * @param string $tabla La tabla donde buscar (ej. 'lugares').
 * @param string $prefijo El prefijo para el código (ej. 'LUG-').
 * @return string El nuevo código generado (ej. 'LUG-000001').
 */
function generarCodigoUnico($pdo, $tabla, $prefijo) {
    // Usamos SUBSTRING para extraer la parte numérica del código y la convertimos a UNSIGNED.
    // Esto asegura que 'LUG-10' se ordene después de 'LUG-9'.
    $stmt = $pdo->prepare("SELECT codigo FROM $tabla WHERE codigo LIKE ? ORDER BY CAST(SUBSTRING(codigo, " . (strlen($prefijo) + 1) . ") AS UNSIGNED) DESC LIMIT 1");
    $stmt->execute([$prefijo . '%']);
    $ultimo_codigo = $stmt->fetchColumn();

    if ($ultimo_codigo) {
        $numero = (int) substr($ultimo_codigo, strlen($prefijo));
        $nuevo_numero = $numero + 1;
    } else {
        $nuevo_numero = 1;
    }

    // Formateamos el nuevo número con ceros a la izquierda para mantener un largo fijo.
    return $prefijo . str_pad($nuevo_numero, 6, '0', STR_PAD_LEFT);
}

$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validate_csrf_token($_POST['csrf_token'] ?? '')) {
    $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    generate_csrf_token();
    $deposito_id = $_POST['deposito_id'] ? intval($_POST['deposito_id']) : 0;
    $codigo = trim($_POST['codigo']);
    $descripcion = trim($_POST['descripcion']);

    if (empty($codigo)) {
        $codigo = generarCodigoUnico($pdo, 'lugares', 'LUG-');
    }

    if ($deposito_id <= 0 || empty($descripcion)) {
        $error = "Debe seleccionar un depósito y proporcionar una descripción.";
    } else {
        $stmt = $pdo->prepare("INSERT INTO lugares (deposito_id, codigo, descripcion) VALUES (?, ?, ?)");
        $stmt->execute([$deposito_id, $codigo, $descripcion]);
        header("Location: list.php");
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Agregar Lugar - MultiStock Manager</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'almacen'); ?>

    <div class="container">
        <div class="main-card">
            <!-- Header -->
            <div class="header-section">
                <h1 class="header-title">
                    <i class="bi bi-geo-alt-fill"></i>
                    Nuevo Lugar en Deposito
                </h1>
                <p class="header-subtitle">Agregar una nueva ubicacion dentro de un deposito</p>
            </div>

            <!-- Content -->
            <div class="content-section">
                <?php if($error): ?>
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-triangle-fill"></i>
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <div class="form-section">
                    <form method="post" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                        <div class="mb-4">
                            <label for="deposito_id" class="form-label fw-bold">
                                <i class="bi bi-building"></i>
                                Deposito 
                                <span class="text-danger">*</span>
                            </label>
                            <select name="deposito_id" id="deposito_id" class="form-control" required>
                                <option value="">Seleccione un deposito...</option>
                                <?php foreach($depositos as $d): ?>
                                    <option value="<?= $d['id'] ?>"><?= htmlspecialchars($d['nombre']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-4">
                            <label for="codigo" class="form-label fw-bold">
                                <i class="bi bi-upc-scan"></i>
                                Código (Opcional)
                            </label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="codigo"
                                name="codigo"
                                placeholder="Dejar en blanco para generar automáticamente"
                            >
                            <div class="form-text">Si se deja en blanco, se generará un código único (ej: LUG-000001).</div>
                        </div>

                        <div class="mb-4">
                            <label for="descripcion" class="form-label fw-bold">
                                <i class="bi bi-card-text"></i>
                                Descripción
                                <span class="text-danger">*</span>
                            </label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="descripcion"
                                name="descripcion"
                                placeholder="Descripcion del lugar"
                                required
                            >
                        </div>

                        <div class="d-flex justify-content-end gap-2 mt-4">
                            <a href="list.php" class="btn btn-secondary">
                                <i class="bi bi-arrow-left-circle"></i>
                                Cancelar
                            </a>
                            <button type="submit" class="btn btn-success">
                                <i class="bi bi-check-circle"></i>
                                Crear Lugar
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
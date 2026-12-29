<?php
require_once __DIR__.'/../includes/auth.php';
require_login();
require_admin();

$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validate_csrf_token($_POST['csrf_token'] ?? '')) {
    $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    generate_csrf_token();
    $nombre = trim($_POST['nombre']);
    $ubicacion = trim($_POST['ubicacion']);
    $descripcion = trim($_POST['descripcion']);
    if (empty($nombre)) {
        $error = "El nombre es obligatorio.";
    } else {
        $stmt = $pdo->prepare("INSERT INTO depositos (nombre, ubicacion, descripcion) VALUES (?, ?, ?)");
        $stmt->execute([$nombre, $ubicacion, $descripcion]);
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
    <title>Agregar Deposito - MultiStock Manager</title>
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
                    <i class="bi bi-building-add"></i>
                    Nuevo Deposito
                </h1>
                <p class="header-subtitle">Agregar un nuevo deposito al sistema</p>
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
                            <label for="nombre" class="form-label fw-bold">
                                <i class="bi bi-building"></i>
                                Nombre del Deposito 
                                <span class="text-danger">*</span>
                            </label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="nombre"
                                name="nombre" 
                                placeholder="Ingrese el nombre del dep�sito"
                                required 
                                autofocus
                            >
                        </div>

                        <div class="mb-4">
                            <label for="ubicacion" class="form-label fw-bold">
                                <i class="bi bi-geo-alt"></i>
                                Ubicacion
                            </label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="ubicacion"
                                name="ubicacion"
                                placeholder="Direccion o ubicacion fisica del deposito"
                            >
                        </div>

                        <div class="mb-4">
                            <label for="descripcion" class="form-label fw-bold">
                                <i class="bi bi-card-text"></i>
                                Descripcion
                            </label>
                            <textarea 
                                class="form-control" 
                                id="descripcion"
                                name="descripcion"
                                rows="3"
                                placeholder="Descripcion adicional del deposito"
                            ></textarea>
                        </div>

                        <div class="d-flex justify-content-end gap-2 mt-4">
                            <a href="list.php" class="btn btn-secondary">
                                <i class="bi bi-arrow-left-circle"></i>
                                Cancelar
                            </a>
                            <button type="submit" class="btn btn-success">
                                <i class="bi bi-check-circle"></i>
                                Crear Deposito
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
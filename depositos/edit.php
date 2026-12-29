<?php
require_once __DIR__.'/../includes/auth.php';
require_login();
require_admin();

$id = intval($_GET['id'] ?? 0);
if ($id <= 0) { echo "ID invalido."; exit; }

$stmt = $pdo->prepare("SELECT * FROM depositos WHERE id=?");
$stmt->execute([$id]);
$deposito = $stmt->fetch();
if (!$deposito) { echo "Deposito no encontrado."; exit; }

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
        $stmt = $pdo->prepare("UPDATE depositos SET nombre=?, ubicacion=?, descripcion=? WHERE id=?");
        $stmt->execute([$nombre, $ubicacion, $descripcion, $id]);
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
    <title>Editar Deposito - MultiStock Manager</title>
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
                    <i class="bi bi-pencil-square"></i>
                    Editar Deposito
                </h1>
                <p class="header-subtitle">Modificar informacion del deposito: <strong><?= htmlspecialchars($deposito['nombre']) ?></strong></p>
            </div>

            <!-- Content -->
            <div class="content-section">
                <?php if($error): ?>
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-triangle-fill"></i>
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <!-- Info Card -->
                <div class="grupo-card mb-4">
                    <div class="grupo-header">
                        <div class="grupo-info">
                            <h5>
                                <i class="bi bi-info-circle"></i>
                                Informacion Actual
                            </h5>
                            <div class="grupo-details">
                                <p><strong>ID:</strong> <?= $deposito['id'] ?></p>
                                <p><strong>Nombre actual:</strong> <?= htmlspecialchars($deposito['nombre']) ?></p>
                                <p><strong>Ubicacion actual:</strong> <?= htmlspecialchars($deposito['ubicacion']) ?: 'Sin ubicaci�n' ?></p>
                                <p><strong>Descripcion actual:</strong> <?= htmlspecialchars($deposito['descripcion']) ?: 'Sin descripci�n' ?></p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="form-section">
                    <div class="section-header">
                        <i class="bi bi-gear"></i>
                        <h4>Modificar Datos</h4>
                    </div>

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
                                value="<?= htmlspecialchars($deposito['nombre']) ?>"
                                placeholder="Ingrese el nombre del deposito"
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
                                value="<?= htmlspecialchars($deposito['ubicacion']) ?>"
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
                            ><?= htmlspecialchars($deposito['descripcion']) ?></textarea>
                        </div>

                        <div class="d-flex justify-content-end gap-2 mt-4">
                            <a href="list.php" class="btn btn-secondary">
                                <i class="bi bi-arrow-left-circle"></i>
                                Cancelar
                            </a>
                            <button type="submit" class="btn btn-success">
                                <i class="bi bi-save"></i>
                                Guardar Cambios
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
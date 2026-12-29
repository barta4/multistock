<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();
require_admin();

$id = intval($_GET['id'] ?? 0);
if ($id <= 0) { echo "ID inválido."; exit; }

$stmt = $pdo->prepare("SELECT * FROM marcas WHERE id=?");
$stmt->execute([$id]);
$marca = $stmt->fetch();
if (!$marca) { echo "Marca no encontrada."; exit; }

$marca = array_map(function($v){ return $v ?? ''; }, $marca);

$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validate_csrf_token($_POST['csrf_token'] ?? '')) {
    $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    generate_csrf_token();
    $nombre = trim($_POST['nombre']);
    if (empty($nombre)) {
        $error = "El nombre es obligatorio.";
    } else {
        try {
            $stmt = $pdo->prepare("UPDATE marcas SET nombre=? WHERE id=?");
            $stmt->execute([$nombre, $id]);
            header("Location: list.php");
            exit;
        } catch (Exception $e) {
            $error = "Error: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Editar Marca - MultiStock Manager</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'maestros'); ?>

    <div class="container">
        <div class="main-card">
            <!-- Header -->
            <div class="header-section">
                <h1 class="header-title">
                    <i class="bi bi-pencil-square"></i>
                    Editar Marca
                </h1>
                <p class="header-subtitle">Modificar información de la marca: <strong><?= htmlspecialchars($marca['nombre']) ?></strong></p>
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
                                Información Actual
                            </h5>
                            <div class="grupo-details">
                                <p><strong>ID:</strong> <?= $marca['id'] ?></p>
                                <p><strong>Nombre actual:</strong> <?= htmlspecialchars($marca['nombre']) ?></p>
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
                                <i class="bi bi-tag"></i>
                                Nombre de la Marca 
                                <span class="text-danger">*</span>
                            </label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="nombre"
                                name="nombre" 
                                value="<?= htmlspecialchars($marca['nombre']) ?>"
                                placeholder="Ingrese el nombre de la marca"
                                required 
                                autofocus
                            >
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
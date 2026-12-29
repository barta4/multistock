<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();
require_admin();

$id = intval($_GET['id'] ?? 0);
if ($id <= 0) { echo "ID invalido."; exit; }

$stmt = $pdo->prepare("SELECT * FROM lugares WHERE id=?");
$stmt->execute([$id]);
$lugar = $stmt->fetch();
if (!$lugar) { echo "Lugar no encontrado."; exit; }

$lugar = array_map(fn($v) => $v ?? '', $lugar);

$stmt2 = $pdo->query("SELECT id, nombre FROM depositos ORDER BY nombre");
$depositos = $stmt2->fetchAll();

$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validate_csrf_token($_POST['csrf_token'] ?? '')) {
    $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    generate_csrf_token();
    $deposito_id = $_POST['deposito_id'] ? intval($_POST['deposito_id']) : 0;
    $codigo = trim($_POST['codigo']);
    $descripcion = trim($_POST['descripcion']);

    if ($deposito_id <= 0) {
        $error = "Debe seleccionar un deposito.";
    } else {
        $stmt = $pdo->prepare("UPDATE lugares SET deposito_id=?, codigo=?, descripcion=? WHERE id=?");
        $stmt->execute([$deposito_id, $codigo, $descripcion, $id]);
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
    <title>Editar Lugar - MultiStock Manager</title>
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
                    Editar Lugar
                </h1>
                <p class="header-subtitle">Modificar informacion del lugar: <strong><?= htmlspecialchars($lugar['codigo'] ?: 'ID #'.$lugar['id']) ?></strong></p>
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
                                <p><strong>ID:</strong> <?= $lugar['id'] ?></p>
                                <p><strong>Codigo actual:</strong> <?= htmlspecialchars($lugar['codigo']) ?: 'Sin codigo' ?></p>
                                <p><strong>Descripcion actual:</strong> <?= htmlspecialchars($lugar['descripcion']) ?: 'Sin descripcion' ?></p>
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
                            <label for="deposito_id" class="form-label fw-bold">
                                <i class="bi bi-building"></i>
                                Deposito 
                                <span class="text-danger">*</span>
                            </label>
                            <select name="deposito_id" id="deposito_id" class="form-control" required>
                                <option value="">Seleccione un deposito...</option>
                                <?php foreach($depositos as $d): ?>
                                    <option value="<?= $d['id'] ?>"<?= $d['id']==$lugar['deposito_id']?' selected':'' ?>>
                                        <?= htmlspecialchars($d['nombre']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-4">
                            <label for="codigo" class="form-label fw-bold">
                                <i class="bi bi-upc-scan"></i>
                                Codigo
                            </label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="codigo"
                                name="codigo"
                                value="<?= htmlspecialchars($lugar['codigo']) ?>"
                                placeholder="Codigo de identificacion del lugar"
                            >
                        </div>

                        <div class="mb-4">
                            <label for="descripcion" class="form-label fw-bold">
                                <i class="bi bi-card-text"></i>
                                Descripcion
                            </label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="descripcion"
                                name="descripcion"
                                value="<?= htmlspecialchars($lugar['descripcion']) ?>"
                                placeholder="Descripcion del lugar"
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
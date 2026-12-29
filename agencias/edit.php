<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_login();
require_permission('agencias.editar', $pdo);

asegurar_permisos_movimientos($pdo);

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($id <= 0) {
    header("Location: list.php");
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM agencias WHERE id = ?");
$stmt->execute([$id]);
$agencia = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$agencia) {
    header("Location: list.php");
    exit;
}

$error = "";
$nombre = $agencia['nombre'];
$telefono = $agencia['telefono'] ?? '';
$direccion = $agencia['direccion'] ?? '';
$contacto = $agencia['contacto'] ?? '';
$activo = (int)$agencia['activo'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
    } else {
        $nombre = trim($_POST['nombre'] ?? '');
        $telefono = trim($_POST['telefono'] ?? '');
        $direccion = trim($_POST['direccion'] ?? '');
        $contacto = trim($_POST['contacto'] ?? '');
        $activo = isset($_POST['activo']) ? 1 : 0;

        if (empty($nombre)) {
            $error = "El nombre de la agencia es obligatorio.";
        } else {
            // Verificar duplicados por nombre excluyendo el actual
            $stmt_check = $pdo->prepare("SELECT id FROM agencias WHERE LOWER(nombre) = LOWER(?) AND id != ?");
            $stmt_check->execute([$nombre, $id]);
            if ($stmt_check->fetch()) {
                $error = "Ya existe otra agencia registrada con ese nombre.";
            } else {
                try {
                    $stmt_up = $pdo->prepare("
                        UPDATE agencias 
                        SET nombre = ?, telefono = ?, direccion = ?, contacto = ?, activo = ? 
                        WHERE id = ?
                    ");
                    $stmt_up->execute([$nombre, $telefono ?: null, $direccion ?: null, $contacto ?: null, $activo, $id]);
                    header("Location: list.php?status=updated");
                    exit;
                } catch (Exception $e) {
                    $error = "Error al actualizar la agencia: " . $e->getMessage();
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Editar Agencia - MultiStock Manager</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'maestros'); ?>

    <div class="container py-4" style="max-width: 750px;">
        <div class="main-card">
            <!-- Header -->
            <div class="header-section">
                <h1 class="header-title">
                    <i class="bi bi-pencil-square text-primary me-2"></i>
                    Editar Agencia de Transporte
                </h1>
                <p class="header-subtitle">Modificar datos de la empresa de transporte #<?= $agencia['id'] ?></p>
            </div>

            <!-- Content -->
            <div class="content-section p-4">
                <?php if ($error): ?>
                    <div class="alert alert-danger d-flex align-items-center mb-4">
                        <i class="bi bi-exclamation-triangle-fill me-2 fs-5"></i>
                        <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                <?php endif; ?>

                <form method="post" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">

                    <div class="mb-3">
                        <label for="nombre" class="form-label fw-bold">
                            Nombre de la Agencia <span class="text-danger">*</span>
                        </label>
                        <input type="text" class="form-control form-control-lg" id="nombre" name="nombre" 
                               value="<?= htmlspecialchars($nombre, ENT_QUOTES, 'UTF-8') ?>" required autofocus>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="telefono" class="form-label fw-semibold">
                                <i class="bi bi-telephone me-1 text-primary"></i> Teléfono / Línea de Contacto
                            </label>
                            <input type="text" class="form-control" id="telefono" name="telefono" 
                                   value="<?= htmlspecialchars($telefono, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="contacto" class="form-label fw-semibold">
                                <i class="bi bi-person me-1 text-primary"></i> Persona o Sector de Contacto
                            </label>
                            <input type="text" class="form-control" id="contacto" name="contacto" 
                                   value="<?= htmlspecialchars($contacto, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="direccion" class="form-label fw-semibold">
                            <i class="bi bi-geo-alt me-1 text-primary"></i> Dirección / Sucursal
                        </label>
                        <input type="text" class="form-control" id="direccion" name="direccion" 
                               value="<?= htmlspecialchars($direccion, ENT_QUOTES, 'UTF-8') ?>">
                    </div>

                    <div class="card p-3 bg-light-subtle border mb-4">
                        <div class="form-check form-switch fs-5">
                            <input class="form-check-input" type="checkbox" role="switch" id="activo" name="activo" value="1" <?= $activo ? 'checked' : '' ?>>
                            <label class="form-check-label fw-semibold fs-6 ms-2" for="activo">
                                Agencia Activa
                            </label>
                        </div>
                        <small class="text-muted ms-5">Si se desactiva, no aparecerá en el listado para nuevas salidas/entradas, pero se preservará su historial en remitos previos.</small>
                    </div>

                    <div class="d-flex justify-content-end gap-2 mt-4">
                        <a href="list.php" class="btn btn-secondary">
                            <i class="bi bi-x-circle me-1"></i> Cancelar
                        </a>
                        <button type="submit" class="btn btn-primary px-4">
                            <i class="bi bi-check-circle me-1"></i> Actualizar Agencia
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

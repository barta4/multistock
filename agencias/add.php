<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_login();
require_permission('agencias.crear', $pdo);

asegurar_permisos_movimientos($pdo);

$error = "";
$nombre = "";
$telefono = "";
$direccion = "";
$contacto = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
    } else {
        $nombre = trim($_POST['nombre'] ?? '');
        $telefono = trim($_POST['telefono'] ?? '');
        $direccion = trim($_POST['direccion'] ?? '');
        $contacto = trim($_POST['contacto'] ?? '');

        if (empty($nombre)) {
            $error = "El nombre de la agencia es obligatorio.";
        } else {
            // Verificar duplicados por nombre
            $stmt_check = $pdo->prepare("SELECT id FROM agencias WHERE LOWER(nombre) = LOWER(?)");
            $stmt_check->execute([$nombre]);
            if ($stmt_check->fetch()) {
                $error = "Ya existe una agencia registrada con ese nombre.";
            } else {
                try {
                    $stmt = $pdo->prepare("
                        INSERT INTO agencias (nombre, telefono, direccion, contacto, activo) 
                        VALUES (?, ?, ?, ?, 1)
                    ");
                    $stmt->execute([$nombre, $telefono ?: null, $direccion ?: null, $contacto ?: null]);
                    header("Location: list.php?status=created");
                    exit;
                } catch (Exception $e) {
                    $error = "Error al guardar la agencia: " . $e->getMessage();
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
    <title>Nueva Agencia de Transporte - MultiStock Manager</title>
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
                    <i class="bi bi-building-add text-primary me-2"></i>
                    Nueva Agencia de Transporte
                </h1>
                <p class="header-subtitle">Registrar una empresa global de transporte para remitos y despachos</p>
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
                               placeholder="Ej: DAC (Grupo Agencia), De Punta, Mirtrans..." 
                               value="<?= htmlspecialchars($nombre, ENT_QUOTES, 'UTF-8') ?>" required autofocus>
                        <small class="text-muted">Nombre comercial de la agencia de carga o logística.</small>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="telefono" class="form-label fw-semibold">
                                <i class="bi bi-telephone me-1 text-primary"></i> Teléfono / Línea de Contacto
                            </label>
                            <input type="text" class="form-control" id="telefono" name="telefono" 
                                   placeholder="Ej: 2900 0000 o 0800..." 
                                   value="<?= htmlspecialchars($telefono, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="contacto" class="form-label fw-semibold">
                                <i class="bi bi-person me-1 text-primary"></i> Persona o Sector de Contacto
                            </label>
                            <input type="text" class="form-control" id="contacto" name="contacto" 
                                   placeholder="Ej: Despacho Cargas / Juan Pérez" 
                                   value="<?= htmlspecialchars($contacto, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                    </div>

                    <div class="mb-4">
                        <label for="direccion" class="form-label fw-semibold">
                            <i class="bi bi-geo-alt me-1 text-primary"></i> Dirección / Terminal / Sucursal
                        </label>
                        <input type="text" class="form-control" id="direccion" name="direccion" 
                               placeholder="Ej: Terminal Tres Cruces / Sucursal Central..." 
                               value="<?= htmlspecialchars($direccion, ENT_QUOTES, 'UTF-8') ?>">
                    </div>

                    <div class="alert alert-info py-2 small d-flex align-items-center">
                        <i class="bi bi-globe me-2 fs-5"></i>
                        <span>Esta agencia estará disponible globalmente para todos los clientes en salidas y entradas de stock.</span>
                    </div>

                    <div class="d-flex justify-content-end gap-2 mt-4">
                        <a href="list.php" class="btn btn-secondary">
                            <i class="bi bi-x-circle me-1"></i> Cancelar
                        </a>
                        <button type="submit" class="btn btn-primary px-4">
                            <i class="bi bi-check-circle me-1"></i> Guardar Agencia
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

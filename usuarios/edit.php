<?php
require_once __DIR__.'/../includes/auth.php';
require_permission('usuarios.editar', $pdo);

$id = intval($_GET['id'] ?? 0);
if ($id <= 0) { echo "ID inválido."; exit; }

// Cargar usuario y roles
$stmt = $pdo->prepare("SELECT * FROM usuarios WHERE id=?");
$stmt->execute([$id]);
$usuario = $stmt->fetch();
if (!$usuario) { echo "Usuario no encontrado."; exit; }

$stmt = $pdo->query("SELECT id, nombre FROM roles");
$roles = $stmt->fetchAll();

$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validate_csrf_token($_POST['csrf_token'] ?? '')) {
    $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    $username = trim($_POST['username']);
    $nombre = trim($_POST['nombre']);
    $email = trim($_POST['email']);
    $rol_id = intval($_POST['rol_id']);
    $activo = isset($_POST['activo']) ? 1 : 0;

    if (empty($username) || empty($rol_id)) {
        $error = "Usuario y rol son obligatorios.";
    } else {
        $stmt = $pdo->prepare("UPDATE usuarios SET username=?, nombre=?, email=?, rol_id=?, activo=? WHERE id=?");
        try {
            $stmt->execute([$username, $nombre, $email, $rol_id, $activo, $id]);
            header("Location: list.php");
            exit;
        } catch (Exception $e) {
            $error = "Error al actualizar: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Editar Usuario - MultiStock Manager</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'config'); ?>

    <div class="container">
        <div class="main-card">
            <!-- Header -->
            <div class="header-section">
                <h1 class="header-title">
                    <i class="bi bi-person-lines-fill"></i>
                    Editar Usuario
                </h1>
                <p class="header-subtitle">Modificar información del usuario: <strong><?= htmlspecialchars($usuario['username']) ?></strong></p>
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
                                <p><strong>ID:</strong> <?= $usuario['id'] ?></p>
                                <p><strong>Usuario actual:</strong> <?= htmlspecialchars($usuario['username']) ?></p>
                                <p><strong>Nombre actual:</strong> <?= htmlspecialchars($usuario['nombre']) ?: 'Sin nombre' ?></p>
                                <p><strong>Email actual:</strong> <?= htmlspecialchars($usuario['email']) ?: 'Sin email' ?></p>
                                <p><strong>Estado:</strong> <?= $usuario['activo'] ? '<span style="color: #059669;">Activo</span>' : '<span style="color: #dc2626;">Inactivo</span>' ?></p>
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
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                        <div class="mb-4">
                            <label for="username" class="form-label fw-bold">
                                <i class="bi bi-at"></i>
                                Usuario 
                                <span class="text-danger">*</span>
                            </label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="username"
                                name="username"
                                value="<?= htmlspecialchars($usuario['username']) ?>"
                                placeholder="Nombre de usuario para login"
                                required
                                autofocus
                            >
                        </div>

                        <div class="mb-4">
                            <label for="nombre" class="form-label fw-bold">
                                <i class="bi bi-person"></i>
                                Nombre Completo
                            </label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="nombre"
                                name="nombre" 
                                value="<?= htmlspecialchars($usuario['nombre']) ?>"
                                placeholder="Nombre completo del usuario"
                            >
                        </div>

                        <div class="mb-4">
                            <label for="email" class="form-label fw-bold">
                                <i class="bi bi-envelope"></i>
                                Email
                            </label>
                            <input 
                                type="email" 
                                class="form-control" 
                                id="email"
                                name="email"
                                value="<?= htmlspecialchars($usuario['email']) ?>"
                                placeholder="correo@ejemplo.com"
                            >
                        </div>

                        <div class="mb-4">
                            <label for="rol_id" class="form-label fw-bold">
                                <i class="bi bi-shield-check"></i>
                                Rol 
                                <span class="text-danger">*</span>
                            </label>
                            <select name="rol_id" id="rol_id" class="form-control" required>
                                <option value="">Seleccione un rol...</option>
                                <?php foreach($roles as $rol): ?>
                                    <option value="<?= $rol['id'] ?>"<?= $rol['id'] == $usuario['rol_id'] ? ' selected' : '' ?>>
                                        <?= htmlspecialchars($rol['nombre']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-4">
                            <div style="background: rgba(248, 250, 252, 0.8); border-radius: 12px; padding: 1rem; border: 2px solid #e5e7eb;">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="activo" id="chkActivo" <?= $usuario['activo'] ? 'checked' : '' ?> style="transform: scale(1.2);">
                                    <label class="form-check-label fw-bold" for="chkActivo" style="margin-left: 0.5rem;">
                                        <i class="bi bi-toggle-on text-success"></i> Usuario activo
                                    </label>
                                    <div class="text-muted" style="font-size: 0.9rem; margin-top: 0.25rem;">
                                        Los usuarios inactivos no pueden acceder al sistema
                                    </div>
                                </div>
                            </div>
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
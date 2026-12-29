<?php
require_once __DIR__.'/../includes/auth.php';
require_permission('usuarios.editar', $pdo);

$id = intval($_GET['id'] ?? 0);
if ($id <= 0) { echo "ID inválido."; exit; }

// Buscar usuario
$stmt = $pdo->prepare("SELECT id, username FROM usuarios WHERE id=?");
$stmt->execute([$id]);
$usuario = $stmt->fetch();
if (!$usuario) { echo "Usuario no encontrado."; exit; }

$error = $msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF). Intente nuevamente.";
    } else {
        generate_csrf_token();
        $password = $_POST['password'] ?? '';
        $password2 = $_POST['password2'] ?? '';

        if (strlen($password) < 8) {
            $error = "La contraseña debe tener al menos 8 caracteres.";
        } elseif ($password !== $password2) {
            $error = "Las contraseñas no coinciden.";
        } else {
            $password_hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE usuarios SET password_hash=? WHERE id=?");
            $stmt->execute([$password_hash, $id]);
            $msg = "Contraseña actualizada correctamente.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cambiar Contraseña - MultiStock Manager</title>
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
                    <i class="bi bi-shield-lock"></i>
                    Cambiar Contraseña
                </h1>
                <p class="header-subtitle">Actualizar la contraseña del usuario: <strong><?= htmlspecialchars($usuario['username']) ?></strong></p>
            </div>

            <!-- Content -->
            <div class="content-section">
                <?php if($error): ?>
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-triangle-fill"></i>
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <?php if($msg): ?>
                    <div class="alert alert-success">
                        <i class="bi bi-check-circle-fill"></i>
                        <?= htmlspecialchars($msg) ?>
                    </div>
                <?php endif; ?>

                <!-- Info Card -->
                <div class="grupo-card mb-4">
                    <div class="grupo-header">
                        <div class="grupo-info">
                            <h5>
                                <i class="bi bi-info-circle"></i>
                                Información del Usuario
                            </h5>
                            <div class="grupo-details">
                                <p><strong>ID:</strong> <?= $usuario['id'] ?></p>
                                <p><strong>Usuario:</strong> <?= htmlspecialchars($usuario['username']) ?></p>
                                <p><strong>Acción:</strong> Cambio de contraseña de seguridad</p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="form-section">
                    <div class="section-header">
                        <i class="bi bi-key-fill"></i>
                        <h4>Nueva Contraseña</h4>
                    </div>

                    <!-- Security Notice -->
                    <div style="background: linear-gradient(135deg, rgba(59, 130, 246, 0.1) 0%, rgba(37, 99, 235, 0.1) 100%); border-left: 4px solid #3b82f6; padding: 1rem; border-radius: 8px; margin-bottom: 2rem;">
                        <div class="d-flex align-items-start gap-2">
                            <i class="bi bi-shield-check" style="color: #1d4ed8; font-size: 1.2rem; margin-top: 0.1rem;"></i>
                            <div>
                                <strong style="color: #1d4ed8;">Requisitos de Seguridad:</strong>
                                <ul style="margin: 0.5rem 0 0 0; color: #1e40af; font-size: 0.9rem;">
                                    <li>Mínimo 8 caracteres</li>
                                    <li>Se recomienda incluir mayúsculas, minúsculas y números</li>
                                    <li>Evitar contraseñas comunes o datos personales</li>
                                </ul>
                            </div>
                        </div>
                    </div>

                    <form method="post" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                        <div class="mb-4">
                            <label for="password" class="form-label fw-bold">
                                <i class="bi bi-lock"></i>
                                Nueva Contraseña 
                                <span class="text-danger">*</span>
                            </label>
                            <input 
                                type="password" 
                                class="form-control" 
                                id="password"
                                name="password" 
                                minlength="8"
                                placeholder="Ingrese la nueva contraseña"
                                required 
                                autofocus
                            >
                        </div>

                        <div class="mb-4">
                            <label for="password2" class="form-label fw-bold">
                                <i class="bi bi-lock-fill"></i>
                                Repetir Contraseña 
                                <span class="text-danger">*</span>
                            </label>
                            <input 
                                type="password" 
                                class="form-control" 
                                id="password2"
                                name="password2" 
                                minlength="8"
                                placeholder="Confirme la nueva contraseña"
                                required
                            >
                        </div>

                        <div class="d-flex justify-content-end gap-2 mt-4">
                            <a href="list.php" class="btn btn-secondary">
                                <i class="bi bi-arrow-left-circle"></i>
                                Cancelar
                            </a>
                            <button type="submit" class="btn btn-success">
                                <i class="bi bi-shield-lock"></i>
                                Cambiar Contraseña
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- JavaScript para validación en tiempo real -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const password1 = document.getElementById('password');
            const password2 = document.getElementById('password2');
            
            function validatePasswords() {
                const val1 = password1.value;
                const val2 = password2.value;
                
                // Reset styles
                password1.classList.remove('is-invalid', 'is-valid');
                password2.classList.remove('is-invalid', 'is-valid');
                
                if (val1.length >= 8) {
                    password1.classList.add('is-valid');
                } else if (val1.length > 0) {
                    password1.classList.add('is-invalid');
                }
                
                if (val2.length > 0) {
                    if (val1 === val2 && val2.length >= 8) {
                        password2.classList.add('is-valid');
                    } else {
                        password2.classList.add('is-invalid');
                    }
                }
            }
            
            password1.addEventListener('input', validatePasswords);
            password2.addEventListener('input', validatePasswords);
        });
    </script>

    <style>
        .form-control.is-valid {
            border-color: #10b981;
            box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.1);
        }
        
        .form-control.is-invalid {
            border-color: #ef4444;
            box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.1);
        }
        
        .form-control.is-valid:focus {
            border-color: #10b981;
            box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.2);
        }
        
        .form-control.is-invalid:focus {
            border-color: #ef4444;
            box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.2);
        }
    </style>
</body>
</html>
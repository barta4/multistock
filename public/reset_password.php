<?php
require_once __DIR__.'/../config/db.php';

$error = '';
$success = '';
$valid_token = false;
$user_data = null;

// Verificar token (en la BD se guarda el hash SHA-256; el link lleva el token original)
if (isset($_GET['token']) && $_GET['token'] !== '') {
    $token = hash('sha256', $_GET['token']);
    
    // Buscar token válido y no expirado
    $stmt = $pdo->prepare("
        SELECT pr.*, u.id as user_id, u.username, u.email 
        FROM password_resets pr 
        JOIN usuarios u ON pr.user_id = u.id 
        WHERE pr.token = ? AND pr.expires_at > NOW() AND pr.used = 0 AND u.activo = 1
    ");
    $stmt->execute([$token]);
    $reset_data = $stmt->fetch();
    
    if ($reset_data) {
        $valid_token = true;
        $user_data = $reset_data;
    } else {
        $error = "El enlace de recuperación es inválido o ha expirado.";
    }
} else {
    $error = "Token de recuperación no proporcionado.";
}

// Procesar nueva contraseña
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $valid_token) {
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    $token = hash('sha256', $_POST['token'] ?? '');
    
    // Validaciones
    if (empty($new_password)) {
        $error = "La nueva contraseña es obligatoria.";
    } elseif (strlen($new_password) < 8) {
        $error = "La contraseña debe tener al menos 8 caracteres.";
    } elseif ($new_password !== $confirm_password) {
        $error = "Las contraseñas no coinciden.";
    } else {
        // Verificar token nuevamente (por seguridad)
        $stmt = $pdo->prepare("
            SELECT pr.*, u.id as user_id 
            FROM password_resets pr 
            JOIN usuarios u ON pr.user_id = u.id 
            WHERE pr.token = ? AND pr.expires_at > NOW() AND pr.used = 0 AND u.activo = 1
        ");
        $stmt->execute([$token]);
        $reset_data = $stmt->fetch();
        
        if ($reset_data) {
            try {
                $pdo->beginTransaction();
                
                // Actualizar contraseña
                $password_hash = password_hash($new_password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("UPDATE usuarios SET password_hash = ? WHERE id = ?");
                $stmt->execute([$password_hash, $reset_data['user_id']]);
                
                // Marcar token como usado
                $stmt = $pdo->prepare("UPDATE password_resets SET used = 1 WHERE token = ?");
                $stmt->execute([$token]);
                
                // Eliminar otros tokens del mismo usuario
                $stmt = $pdo->prepare("DELETE FROM password_resets WHERE user_id = ? AND token != ?");
                $stmt->execute([$reset_data['user_id'], $token]);
                
                $pdo->commit();
                
                $success = "Tu contraseña ha sido actualizada exitosamente. Ya puedes iniciar sesión.";
                $valid_token = false; // Ocultar formulario
                
            } catch (Exception $e) {
                $pdo->rollBack();
                $error = "Error al actualizar la contraseña. Inténtalo nuevamente.";
            }
        } else {
            $error = "El token ha expirado o ya fue utilizado.";
            $valid_token = false;
        }
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Restablecer Contraseña</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        body { 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
        }
        .reset-container {
            width: 100%;
            max-width: 450px;
            margin: 0 auto;
            padding: 20px;
        }
        .reset-box { 
            background: #fff; 
            border-radius: 15px; 
            box-shadow: 0 15px 35px rgba(0,0,0,0.1);
            padding: 40px 35px;
            position: relative;
            overflow: hidden;
        }
        .reset-box::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, #667eea, #764ba2);
        }
        .logo-container {
            text-align: center;
            margin-bottom: 30px;
        }
        .logo {
            width: 80px;
            height: 80px;
            background: linear-gradient(135deg, #667eea, #764ba2);
            border-radius: 20px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 15px;
            box-shadow: 0 8px 20px rgba(102, 126, 234, 0.3);
        }
        .logo i {
            font-size: 35px;
            color: white;
        }
        .form-control {
            border: 2px solid #e9ecef;
            border-radius: 10px;
            padding: 12px 15px;
            transition: all 0.3s ease;
        }
        .form-control:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        }
        .btn-primary {
            background: linear-gradient(135deg, #667eea, #764ba2);
            border: none;
            border-radius: 10px;
            padding: 12px;
            font-weight: 600;
            transition: all 0.3s ease;
        }
        .btn-primary:hover {
            background: linear-gradient(135deg, #764ba2, #667eea);
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(102, 126, 234, 0.4);
        }
        .btn-secondary {
            border-radius: 10px;
            padding: 12px;
            font-weight: 600;
        }
        .form-label {
            font-weight: 600;
            color: #495057;
            margin-bottom: 8px;
        }
        .alert {
            border-radius: 10px;
            border: none;
        }
        .password-strength {
            margin-top: 5px;
            font-size: 12px;
        }
        .strength-weak { color: #dc3545; }
        .strength-medium { color: #ffc107; }
        .strength-strong { color: #198754; }
        .user-info {
            background: #f8f9fa;
            border-radius: 10px;
            padding: 15px;
            margin-bottom: 20px;
            text-align: center;
        }
    </style>
</head>
<body>
<div class="reset-container">
    <div class="reset-box">
        <div class="logo-container">
            <div class="logo">
                <i class="bi bi-key"></i>
            </div>
            <h2 class="text-center mb-0" style="color: #495057; font-weight: 700;">
                Restablecer Contraseña
            </h2>
        </div>

        <?php if($error): ?>
            <div class="alert alert-danger">
                <i class="bi bi-exclamation-triangle me-2"></i><?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <?php if($success): ?>
            <div class="alert alert-success">
                <i class="bi bi-check-circle me-2"></i><?= htmlspecialchars($success) ?>
            </div>
            <div class="text-center mt-4">
                <a href="login.php" class="btn btn-primary">
                    <i class="bi bi-box-arrow-in-right me-2"></i>Ir al Login
                </a>
            </div>
        <?php endif; ?>

        <?php if($valid_token && $user_data): ?>
            <div class="user-info">
                <i class="bi bi-person-circle me-2"></i>
                <strong>Usuario:</strong> <?= htmlspecialchars($user_data['username']) ?><br>
                <small class="text-muted">
                    <i class="bi bi-envelope me-1"></i><?= htmlspecialchars($user_data['email']) ?>
                </small>
            </div>

            <form method="post" id="resetForm">
                <input type="hidden" name="token" value="<?= htmlspecialchars($_GET['token']) ?>">
                
                <div class="mb-3">
                    <label class="form-label">
                        <i class="bi bi-lock me-2"></i>Nueva Contraseña
                    </label>
                    <input type="password" class="form-control" name="new_password" id="new_password" 
                           required minlength="8" placeholder="Mínimo 8 caracteres">
                    <div id="passwordStrength" class="password-strength"></div>
                </div>

                <div class="mb-4">
                    <label class="form-label">
                        <i class="bi bi-lock-fill me-2"></i>Confirmar Nueva Contraseña
                    </label>
                    <input type="password" class="form-control" name="confirm_password" id="confirm_password" 
                           required placeholder="Repite la nueva contraseña">
                    <div id="passwordMatch" class="password-strength"></div>
                </div>

                <button type="submit" class="btn btn-primary w-100 mb-3" id="submitBtn">
                    <i class="bi bi-check-circle me-2"></i>Actualizar Contraseña
                </button>
            </form>
        <?php endif; ?>

        <?php if(!$valid_token && !$success): ?>
            <div class="text-center">
                <p class="text-muted mb-4">
                    <i class="bi bi-info-circle me-2"></i>
                    El enlace puede haber expirado o ya fue utilizado.
                </p>
                <a href="login.php" class="btn btn-secondary me-2">
                    <i class="bi bi-arrow-left me-2"></i>Volver al Login
                </a>
                <a href="login.php?reset=1" class="btn btn-primary">
                    <i class="bi bi-envelope me-2"></i>Solicitar Nuevo Enlace
                </a>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const newPassword = document.getElementById('new_password');
    const confirmPassword = document.getElementById('confirm_password');
    const strengthDiv = document.getElementById('passwordStrength');
    const matchDiv = document.getElementById('passwordMatch');
    const submitBtn = document.getElementById('submitBtn');

    if (!newPassword) return;

    // Verificar fortaleza de contraseña
    function checkPasswordStrength(password) {
        let strength = 0;
        let feedback = [];

        if (password.length >= 8) strength++;
        else feedback.push('al menos 8 caracteres');

        if (password.match(/[a-z]/)) strength++;
        else feedback.push('una letra minúscula');

        if (password.match(/[A-Z]/)) strength++;
        else feedback.push('una letra mayúscula');

        if (password.match(/[0-9]/)) strength++;
        else feedback.push('un número');

        if (password.match(/[^a-zA-Z0-9]/)) strength++;
        else feedback.push('un carácter especial');

        return { strength, feedback };
    }

    newPassword.addEventListener('input', function() {
        const password = this.value;
        const result = checkPasswordStrength(password);
        
        let className = 'strength-weak';
        let text = '';
        
        if (result.strength < 2) {
            className = 'strength-weak';
            text = '🔴 Débil';
        } else if (result.strength < 4) {
            className = 'strength-medium';
            text = '🟡 Media';
        } else {
            className = 'strength-strong';
            text = '🟢 Fuerte';
        }
        
        if (password.length > 0) {
            strengthDiv.className = `password-strength ${className}`;
            strengthDiv.textContent = text;
            if (result.feedback.length > 0) {
                strengthDiv.textContent += ` (necesita: ${result.feedback.join(', ')})`;
            }
        } else {
            strengthDiv.textContent = '';
        }
        
        checkPasswordMatch();
    });

    confirmPassword.addEventListener('input', checkPasswordMatch);

    function checkPasswordMatch() {
        const password = newPassword.value;
        const confirm = confirmPassword.value;
        
        if (confirm.length > 0) {
            if (password === confirm) {
                matchDiv.className = 'password-strength strength-strong';
                matchDiv.textContent = '✅ Las contraseñas coinciden';
                submitBtn.disabled = false;
            } else {
                matchDiv.className = 'password-strength strength-weak';
                matchDiv.textContent = '❌ Las contraseñas no coinciden';
                submitBtn.disabled = true;
            }
        } else {
            matchDiv.textContent = '';
            submitBtn.disabled = password.length < 8;
        }
    }
});
</script>
</body>
</html>
<?php
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/auth.php';

$db_status = '';
try {
    $pdo->query("SELECT 1");
    $db_status = '<span style="color:green"></span>';
} catch (Exception $e) {
    error_log("Error de conexión a BD en login.php: " . $e->getMessage());
    $db_status = '<span style="color:red"><br>Error de conexión a la base de datos. Por favor contacte al administrador.</span>';
}

$error = '';
$success = '';
$debug = '';
$show_reset = isset($_GET['reset']) ? true : false;

// Función para enviar email de reset
function sendResetEmail($email, $token, $username) {
    $reset_link = "http://" . $_SERVER['HTTP_HOST'] . dirname($_SERVER['REQUEST_URI']) . "/reset_password.php?token=" . $token;
    
    $subject = "Recuperación de contraseña";
    $message = "
    <html>
    <head>
        <title>Recuperación de contraseña</title>
    </head>
    <body>
        <h2>Recuperación de contraseña</h2>
        <p>Hola <strong>$username</strong>,</p>
        <p>Has solicitado restablecer tu contraseña. Haz clic en el siguiente enlace para crear una nueva contraseña:</p>
        <p><a href='$reset_link' style='background: #007bff; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px;'>Restablecer contraseña</a></p>
        <p>Si no solicitaste este cambio, puedes ignorar este email.</p>
        <p>El enlace expirará en 1 hora.</p>
        <br>
        <p>Saludos,<br>El equipo de soporte</p>
    </body>
    </html>
    ";
    
    $headers = "MIME-Version: 1.0" . "\r\n";
    $headers .= "Content-type:text/html;charset=UTF-8" . "\r\n";
    $headers .= 'From: noreply@' . $_SERVER['HTTP_HOST'] . "\r\n";
    
    return mail($email, $subject, $message, $headers);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // Reset de contraseña
    if (isset($_POST['reset_password'])) {
        $email = trim($_POST['email'] ?? '');
        
        if (empty($email)) {
            $error = "Por favor ingresa tu email.";
        } else if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Email inválido.";
        } else {
            // Buscar usuario por email
            $stmt = $pdo->prepare("SELECT id, username, email FROM usuarios WHERE email = ? AND activo = 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch();
            
            if ($user) {
                // Generar token único
                $token = bin2hex(random_bytes(32));
                $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));
                
                // Guardar token en base de datos
                $stmt = $pdo->prepare("INSERT INTO password_resets (user_id, token, expires_at, created_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE token = VALUES(token), expires_at = VALUES(expires_at), created_at = NOW()");
                $stmt->execute([$user['id'], $token, $expires]);
                
                // Enviar email
                if (sendResetEmail($user['email'], $token, $user['username'])) {
                    $success = "Se ha enviado un enlace de recuperación a tu email.";
                    $show_reset = false;
                } else {
                    $error = "Error al enviar el email. Inténtalo más tarde.";
                }
            } else {
                // Por seguridad, no revelamos si el email existe o no
                $success = "Si el email existe en nuestro sistema, recibirás un enlace de recuperación.";
                $show_reset = false;
            }
        }
    }
    // Login normal
    else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $stmt = $pdo->prepare("SELECT * FROM usuarios WHERE username = ? AND activo = 1");
        $stmt->execute([$username]);
        $user = $stmt->fetch();



    if ($user && password_verify($password, $user['password_hash'])) {
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['nombre'] = $user['nombre'];
    $_SESSION['rol_id'] = $user['rol_id'];

    // Redirección según rol_id
    if ($user['rol_id'] == 2) { // Operario
        header('Location: /stock/pendientes_operario.php');
        exit;
    } elseif ($user['rol_id'] == 1) { // Administrador
        header('Location: /public/dashboard.php');
        exit;
    } else { // Otros roles (ej. Visor)
        header('Location: /public/dashboard.php');
        exit;
    }
} else {
    $error = "Usuario o contraseña incorrectos.";
}


    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Login</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        body { 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
        }
        .login-container {
            width: 100%;
            max-width: 420px;
            margin: 0 auto;
            padding: 20px;
        }
        .login-box { 
            background: #fff; 
            border-radius: 15px; 
            box-shadow: 0 15px 35px rgba(0,0,0,0.1);
            padding: 40px 35px;
            position: relative;
            overflow: hidden;
        }
        .login-box::before {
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
        .btn-link {
            color: #667eea;
            text-decoration: none;
            font-size: 14px;
        }
        .btn-link:hover {
            color: #764ba2;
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
        .reset-form {
            display: none;
        }
        .reset-form.show {
            display: block;
        }
        .login-form.hide {
            display: none;
        }
        .back-to-login {
            text-align: center;
            margin-top: 15px;
        }
    </style>
</head>
<body>
<div class="login-container">
    <div class="login-box">
        <div class="logo-container">
            <div class="logo">
                <i class="bi bi-shield-lock"></i>
            </div>
            <h2 class="text-center mb-0" style="color: #495057; font-weight: 700;">
                <span id="form-title">Iniciar sesión</span>
            </h2>
        </div>

        <?php if($db_status): ?>
            <div class="mb-3 text-center" style="font-size: 12px;"><?= $db_status ?></div>
        <?php endif; ?>

        <?php if($error): ?>
            <div class="alert alert-danger">
                <i class="bi bi-exclamation-triangle me-2"></i><?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <?php if($success): ?>
            <div class="alert alert-success">
                <i class="bi bi-check-circle me-2"></i><?= htmlspecialchars($success) ?>
            </div>
        <?php endif; ?>

        <!-- Muestra el debug solo si hay POST -->
        <?php if($_SERVER['REQUEST_METHOD'] === 'POST' && $debug && !isset($_POST['reset_password'])): ?>
            <?= $debug ?>
        <?php endif; ?>

        <!-- Formulario de Login -->
        <form method="post" class="login-form <?= $show_reset ? 'hide' : '' ?>" id="loginForm">
            <div class="mb-3">
                <label class="form-label">
                    <i class="bi bi-person me-2"></i>Usuario
                </label>
                <input type="text" class="form-control" name="username" required autofocus placeholder="Ingresa tu usuario">
            </div>
            <div class="mb-4">
                <label class="form-label">
                    <i class="bi bi-lock me-2"></i>Contraseña
                </label>
                <input type="password" class="form-control" name="password" required placeholder="Ingresa tu contraseña">
            </div>
            <button type="submit" class="btn btn-primary w-100 mb-3">
                <i class="bi bi-box-arrow-in-right me-2"></i>Entrar
            </button>
            <div class="text-center">
                <button type="button" class="btn btn-link" onclick="showResetForm()">
                    <i class="bi bi-question-circle me-1"></i>¿Olvidaste tu contraseña?
                </button>
            </div>
        </form>

        <!-- Formulario de Reset -->
        <form method="post" class="reset-form <?= $show_reset ? 'show' : '' ?>" id="resetForm">
            <div class="mb-3">
                <label class="form-label">
                    <i class="bi bi-envelope me-2"></i>Email
                </label>
                <input type="email" class="form-control" name="email" required placeholder="Ingresa tu email registrado">
                <div class="form-text">
                    <i class="bi bi-info-circle me-1"></i>Te enviaremos un enlace para restablecer tu contraseña
                </div>
            </div>
            <button type="submit" name="reset_password" class="btn btn-primary w-100 mb-3">
                <i class="bi bi-send me-2"></i>Enviar enlace de recuperación
            </button>
            <div class="back-to-login">
                <button type="button" class="btn btn-link" onclick="showLoginForm()">
                    <i class="bi bi-arrow-left me-1"></i>Volver al login
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function showResetForm() {
    document.getElementById('loginForm').classList.add('hide');
    document.getElementById('resetForm').classList.add('show');
    document.getElementById('form-title').textContent = 'Recuperar contraseña';
    document.querySelector('.logo i').className = 'bi bi-key';
}

function showLoginForm() {
    document.getElementById('loginForm').classList.remove('hide');
    document.getElementById('resetForm').classList.remove('show');
    document.getElementById('form-title').textContent = 'Iniciar sesión';
    document.querySelector('.logo i').className = 'bi bi-shield-lock';
}

// Mostrar formulario correcto al cargar la página
document.addEventListener('DOMContentLoaded', function() {
    <?php if($show_reset): ?>
    showResetForm();
    <?php endif; ?>
});
</script>
</body>
</html>
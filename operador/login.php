<?php
session_start();
require_once __DIR__.'/../config/db.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';

    if (empty($username) || empty($password)) {
        $error = 'Por favor, ingrese usuario y contraseña.';
    } else {
        // Se une con la tabla roles para obtener el nombre del rol.
        $stmt = $pdo->prepare("
            SELECT u.id, u.username, u.password_hash, u.rol_id, r.nombre as role_name
            FROM usuarios u
            JOIN roles r ON u.rol_id = r.id
            WHERE u.username = ? AND u.activo = 1
        ");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password_hash'])) {
            // Roles permitidos: Admin (ID 3) u Operador (ID 1)
            if ($user['rol_id'] == 3 || $user['rol_id'] == 1) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['rol_id'] = $user['rol_id']; // ESTA ES LA LÍNEA CLAVE
                header("Location: dashboard.php");
                exit;
            } else {
                $error = 'No tiene permisos para acceder a esta área.';
            }
        } else {
            $error = 'Usuario o contraseña incorrectos.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Login Operador - WMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/operador.css">
</head>
<body>
    <div class="container-fluid d-flex justify-content-center align-items-center vh-100">
        <div class="login-card">
            <div class="text-center mb-4">
                <i class="bi bi-box-arrow-in-right login-icon"></i>
                <h1 class="h3 mb-3 fw-normal">Acceso Operador</h1>
                <p class="text-muted">Sistema de Gestión de Almacén</p>
            </div>

            <?php if ($error): ?>
                <div class="alert alert-danger text-center">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST">
                <div class="form-floating mb-3">
                    <input type="text" class="form-control" id="username" name="username" placeholder="Usuario" required>
                    <label for="username">
                        <i class="bi bi-person-fill"></i> Usuario
                    </label>
                </div>
                <div class="form-floating mb-3">
                    <input type="password" class="form-control" id="password" name="password" placeholder="Contraseña" required>
                    <label for="password">
                        <i class="bi bi-lock-fill"></i> Contraseña
                    </label>
                </div>

                <button class="w-100 btn btn-lg btn-primary" type="submit">
                    <i class="bi bi-box-arrow-in-right"></i> Ingresar
                </button>
            </form>

            <p class="mt-5 mb-3 text-muted text-center">&copy; <?= date('Y') ?> - MultiStock WMS</p>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
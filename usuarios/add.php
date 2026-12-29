<?php
require_once __DIR__.'/../includes/auth.php';
require_permission('usuarios.crear', $pdo);

// Traer roles (asume tabla roles)
$roles = $pdo->query("SELECT id, nombre FROM roles ORDER BY nombre")->fetchAll();

$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validate_csrf_token($_POST['csrf_token'] ?? '')) {
    $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    $username = trim($_POST['username']);
    $nombre = trim($_POST['nombre']);
    $email = trim($_POST['email']);
    $rol_id = intval($_POST['rol_id']);
    $password = $_POST['password'];
    if (empty($username) || empty($nombre) || empty($email) || empty($password) || $rol_id <= 0) {
        $error = "Todos los campos son obligatorios.";
    } else {
        $stmt_dup = $pdo->prepare("SELECT id FROM usuarios WHERE username = ?");
        $stmt_dup->execute([$username]);
        if ($stmt_dup->fetch()) {
            $error = "El nombre de usuario ya existe. Elegí otro.";
        } else {
            try {
                $password_hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO usuarios (username, password_hash, nombre, email, rol_id) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$username, $password_hash, $nombre, $email, $rol_id]);
                header("Location: list.php");
                exit;
            } catch (PDOException $e) {
                $error = "No se pudo crear el usuario: " . $e->getMessage();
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
    <title>Agregar Usuario - MultiStock Manager</title>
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
                    <i class="bi bi-person-plus-fill"></i>
                    Nuevo Usuario
                </h1>
                <p class="header-subtitle">Agregar un nuevo usuario al sistema</p>
            </div>

            <!-- Content -->
            <div class="content-section">
                <?php if($error): ?>
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-triangle-fill"></i>
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <div class="form-section">
                    <form method="post" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                        <div class="mb-4">
                            <label for="nombre" class="form-label fw-bold">
                                <i class="bi bi-person"></i>
                                Nombre Completo 
                                <span class="text-danger">*</span>
                            </label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="nombre"
                                name="nombre" 
                                placeholder="Nombre completo del usuario"
                                required 
                                autofocus
                            >
                        </div>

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
                                placeholder="Nombre de usuario para login"
                                required
                            >
                        </div>

                        <div class="mb-4">
                            <label for="email" class="form-label fw-bold">
                                <i class="bi bi-envelope"></i>
                                Email 
                                <span class="text-danger">*</span>
                            </label>
                            <input 
                                type="email" 
                                class="form-control" 
                                id="email"
                                name="email"
                                placeholder="correo@ejemplo.com"
                                required
                            >
                        </div>

                        <div class="mb-4">
                            <label for="password" class="form-label fw-bold">
                                <i class="bi bi-lock"></i>
                                Contraseña 
                                <span class="text-danger">*</span>
                            </label>
                            <input 
                                type="password" 
                                class="form-control" 
                                id="password"
                                name="password"
                                placeholder="Contrase�a segura"
                                required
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
                                <?php foreach($roles as $r): ?>
                                    <option value="<?= $r['id'] ?>"><?= htmlspecialchars($r['nombre']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="d-flex justify-content-end gap-2 mt-4">
                            <a href="list.php" class="btn btn-secondary">
                                <i class="bi bi-arrow-left-circle"></i>
                                Cancelar
                            </a>
                            <button type="submit" class="btn btn-success">
                                <i class="bi bi-person-plus"></i>
                                Crear Usuario
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
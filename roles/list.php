<?php
require_once __DIR__.'/../includes/auth.php';
require_login();
$autorizado = can('roles.ver', $pdo);

$error = '';
$success = '';

if ($autorizado && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['crear_rol'])) {
    $nombre_rol = trim($_POST['nombre_rol']);
    if (empty($nombre_rol)) {
        $error = "El nombre del rol no puede estar vacío.";
    } else {
        // Verificar si ya existe
        $stmt_check = $pdo->prepare("SELECT COUNT(*) FROM roles WHERE nombre = ?");
        $stmt_check->execute([$nombre_rol]);
        if ($stmt_check->fetchColumn() > 0) {
            $error = "El rol '" . htmlspecialchars($nombre_rol) . "' ya existe.";
        } else {
            // Insertar nuevo rol
            $stmt_insert = $pdo->prepare("INSERT INTO roles (nombre) VALUES (?)");
            if ($stmt_insert->execute([$nombre_rol])) {
                header("Location: list.php?success=1");
                exit;
            } else {
                $error = "Error al crear el rol.";
            }
        }
    }
}

if ($autorizado) {
    $stmt = $pdo->query("SELECT * FROM roles");
    $roles = $stmt->fetchAll();
    $totalRoles = count($roles);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Roles de Usuario - MultiStock Manager</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <?php if (!$autorizado): ?>
        <!-- Modal de acceso denegado con overlay completo -->
        <div style="position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); z-index: 9999; display: flex; align-items: center; justify-content: center;">
            <div style="max-width: 500px; margin: 0 20px;">
                <div style="background: white; border-radius: 20px; overflow: hidden; box-shadow: 0 20px 60px rgba(0,0,0,0.3); border: 1px solid #e5e7eb;">
                    <!-- Header del modal -->
                    <div style="background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); color: white; padding: 2rem; text-align: center;">
                        <div style="font-size: 3rem; margin-bottom: 1rem;">
                            <i class="bi bi-shield-exclamation"></i>
                        </div>
                        <h2 style="margin: 0; font-weight: 700; font-size: 1.5rem;">
                            <i class="bi bi-lock-fill"></i> Acceso Denegado
                        </h2>
                        <p style="margin: 0.5rem 0 0 0; opacity: 0.9; font-size: 1rem;">
                            Permisos insuficientes
                        </p>
                    </div>
                    
                    <!-- Contenido del modal -->
                    <div style="padding: 2rem;">
                        <div style="background: linear-gradient(135deg, rgba(245, 158, 11, 0.1) 0%, rgba(217, 119, 6, 0.1) 100%); border-left: 4px solid #f59e0b; padding: 1rem; border-radius: 8px; margin-bottom: 2rem;">
                            <i class="bi bi-exclamation-triangle-fill" style="color: #f59e0b;"></i>
                            <strong style="color: #92400e;">�Atenci�n!</strong> No tienes permisos para acceder a este m�dulo.
                        </div>
                        
                        <p style="margin-bottom: 2rem; color: #374151; font-size: 1rem; line-height: 1.6;">
                            Los roles de usuario solo pueden ser consultados por administradores del sistema. 
                            Si necesitas acceso, contacta con tu supervisor.
                        </p>
                        
                        <div style="text-align: center;">
                            <a href="../public/dashboard.php" style="background: linear-gradient(135deg, #6b7280 0%, #4b5563 100%); color: white; text-decoration: none; padding: 1rem 2rem; border-radius: 10px; font-weight: 600; display: inline-flex; align-items: center; gap: 0.5rem; transition: all 0.3s ease;">
                                <i class="bi bi-house"></i>
                                Volver al Dashboard
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <script>
            document.body.style.overflow = 'hidden';
        </script>
    <?php else: ?>
        <div class="container">
            <div class="main-card">
                <!-- Header -->
                <div class="header-section">
                    <h1 class="header-title">
                        <i class="bi bi-person-gear"></i>
                        Roles de Usuario
                    </h1>
                    <p class="header-subtitle">Visualizar los roles y permisos del sistema</p>
                </div>

                <!-- Content -->
                <div class="content-section">
                    <?php if($error): ?>
                        <div class="alert alert-danger">
                            <i class="bi bi-exclamation-triangle-fill me-2"></i>
                            <?= htmlspecialchars($error) ?>
                        </div>
                    <?php endif; ?>
                    <?php if(isset($_GET['success'])): ?>
                        <div class="alert alert-success">
                            <i class="bi bi-check-circle-fill me-2"></i>
                            ¡Rol creado exitosamente! La lista ha sido actualizada.
                        </div>
                    <?php endif; ?>
                    <!-- Stats Section -->
                    <div class="stats-grid">
                        <div class="stat-card">
                            <div class="stat-icon">
                                <i class="bi bi-shield-check"></i>
                            </div>
                            <div class="stat-number"><?= $totalRoles ?></div>
                            <div class="stat-label">Roles Definidos</div>
                        </div>
                        <div class="stat-card">
                            <form method="post" class="d-flex flex-column h-100">
                                <div class="stat-icon">
                                    <i class="bi bi-plus-circle"></i>
                                </div>
                                <label class="form-label fw-bold">Nuevo Rol</label>
                                <input type="text" name="nombre_rol" class="form-control mb-2" placeholder="Nombre del nuevo rol" required>
                                <button type="submit" name="crear_rol" class="btn btn-success mt-auto">
                                    <i class="bi bi-plus-lg"></i> Crear Rol
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Table Section -->
                    <div class="section-header">
                        <i class="bi bi-list-ul"></i>
                        <h4>Lista de Roles Disponibles</h4>
                    </div>

                    <?php if ($totalRoles === 0): ?>
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle"></i>
                            No hay roles definidos en el sistema.
                        </div>
                    <?php else: ?>
                        <div class="table-container">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th style="width: 100px;">
                                            <i class="bi bi-hash"></i> ID
                                        </th>
                                        <th>
                                            <i class="bi bi-shield-check"></i> Nombre del Rol
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($roles as $rol): ?>
                                    <tr>
                                        <td class="fw-bold text-primary">#<?= $rol['id'] ?></td>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <?php
                                                $iconClass = 'bi-person';
                                                $colorClass = 'text-secondary';
                                                switch(strtolower($rol['nombre'])) {
                                                    case 'admin':
                                                        $iconClass = 'bi-person-fill-gear';
                                                        $colorClass = 'text-danger';
                                                        break;
                                                    case 'operador':
                                                        $iconClass = 'bi-person-fill-check';
                                                        $colorClass = 'text-success';
                                                        break;
                                                    case 'consulta':
                                                        $iconClass = 'bi-person-fill-dash';
                                                        $colorClass = 'text-info';
                                                        break;
                                                }
                                                ?>
                                                <i class="bi <?= $iconClass ?> <?= $colorClass ?>"></i>
                                                <span class="fw-bold"><?= htmlspecialchars($rol['nombre']) ?></span>
                                                <?php if (strtolower($rol['nombre']) === 'admin'): ?>
                                                    <span class="badge bg-danger ms-2">Privilegios Completos</span>
                                                <?php elseif (strtolower($rol['nombre']) === 'operador'): ?>
                                                    <span class="badge bg-success ms-2">Operativo</span>
                                                <?php elseif (strtolower($rol['nombre']) === 'consulta'): ?>
                                                    <span class="badge bg-info ms-2">Solo Lectura</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <!-- Info Section -->
                    <div class="grupo-card mt-4">
                        <div class="grupo-header">
                            <div class="grupo-info">
                                <h5>
                                    <i class="bi bi-lightbulb"></i>
                                    Informacion sobre Roles
                                </h5>
                                <div class="grupo-details">
                                    <p><strong>Admin:</strong> Acceso completo al sistema, puede gestionar usuarios, configuraciones y todos los modulos.</p>
                                    <p><strong>Operador:</strong> Puede realizar operaciones de stock, gestionar productos y realizar transacciones.</p>
                                    <p><strong>Consulta:</strong> Solo puede visualizar informacion, sin permisos de modificacion.</p>
                                    <p><strong>Nota:</strong> Los roles se asignan durante la creacion o edicion de usuarios.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Back Button -->
                    <div class="d-flex justify-content-center mt-4">
                        <a href="../usuarios/list.php" class="btn btn-secondary btn-lg">
                            <i class="bi bi-arrow-left-circle"></i>
                            Volver a Usuarios
                        </a>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</body>
</html>
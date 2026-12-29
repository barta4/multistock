<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
require_login();
require_permission('terceros.crear', $pdo);
asegurar_esquema_lotes($pdo);

// Obtener clientes existentes
$clientes = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll();

$error = "";
$id = isset($_POST['id']) ? trim($_POST['id']) : '';
$nombre = isset($_POST['nombre']) ? trim($_POST['nombre']) : '';
$apellido = isset($_POST['apellido']) ? trim($_POST['apellido']) : '';
$email = isset($_POST['email']) ? trim($_POST['email']) : '';
$celular = isset($_POST['celular']) ? trim($_POST['celular']) : '';
$direccion = isset($_POST['direccion']) ? trim($_POST['direccion']) : '';
$localidad = isset($_POST['localidad']) ? trim($_POST['localidad']) : '';
$cliente_id = isset($_POST['cliente_id']) ? ($_POST['cliente_id'] ? intval($_POST['cliente_id']) : null) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validate_csrf_token($_POST['csrf_token'] ?? '')) {
    $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    generate_csrf_token();
    // Actualizar valores desde POST
    $id = trim($_POST['id']);
    $nombre = trim($_POST['nombre']);
    $apellido = trim($_POST['apellido']);
    $email = trim($_POST['email'] ?? '');
    $celular = trim($_POST['celular'] ?? '');
    $direccion = trim($_POST['direccion'] ?? '');
    $localidad = trim($_POST['localidad'] ?? '');
    $cliente_id = $_POST['cliente_id'] ? intval($_POST['cliente_id']) : null;

    // Validaciones
    if (empty($id)) {
        $error .= "El ID/Documento es obligatorio. ";
    } else {
        // Verificar si el ID ya existe
        $stmt = $pdo->prepare("SELECT id FROM terceros WHERE id = ?");
        $stmt->execute([$id]);
        if ($stmt->rowCount() > 0) {
            $error .= "Ya existe un tercero con ese ID/Documento. ";
        }
    }
    
    if (empty($nombre)) { $error .= "El nombre es obligatorio. "; }
    if (empty($apellido)) { $error .= "El apellido es obligatorio. "; }
    if (empty($cliente_id)) { $error .= "El cliente asociado es obligatorio. "; }
    
    // Validar email si se proporciona
    if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error .= "El email no es válido. ";
    }

    if (empty($error)) {
        $stmt = $pdo->prepare(
            "INSERT INTO terceros (id, nombre, apellido, email, celular, direccion, localidad, cliente_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$id, $nombre, $apellido, $email, $celular, $direccion ?: null, $localidad ?: null, $cliente_id]);
        header("Location: list.php?status=added");
        exit;
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Agregar Tercero</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        .container {
            padding: 2rem 1rem;
        }
        .card {
            max-width: 800px;
            margin: 20px auto;
            background: rgba(255, 255, 255, 0.95);
            border-radius: 20px;
            box-shadow: 0 25px 50px rgba(0, 0, 0, 0.15);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            overflow: hidden;
        }
        .card-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 2rem;
            border: none;
        }
        .card-header h2 {
            margin: 0;
            font-weight: 700;
            font-size: 1.8rem;
        }
        .card-body {
            padding: 2.5rem;
        }
        .form-label {
            font-weight: 600;
            color: #4a5568;
            margin-bottom: 0.5rem;
            font-size: 0.9rem;
        }
        .form-control, .form-select {
            border: 2px solid #e2e8f0;
            border-radius: 12px;
            padding: 0.75rem 1rem;
            font-size: 0.95rem;
            transition: all 0.3s ease;
            background: #fff;
        }
        .form-control:focus, .form-select:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.15);
        }
        .btn {
            border-radius: 12px;
            padding: 0.75rem 1.5rem;
            font-weight: 600;
            transition: all 0.3s ease;
            font-size: 0.95rem;
        }
        .btn-success {
            background: linear-gradient(135deg, #56ab2f 0%, #a8e6cf 100%);
            border: none;
            box-shadow: 0 4px 15px rgba(86, 171, 47, 0.3);
        }
        .btn-success:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(86, 171, 47, 0.4);
        }
        .btn-secondary {
            background: linear-gradient(135deg, #6c757d 0%, #9ca3af 100%);
            border: none;
            color: white;
        }
        .alert {
            border: none;
            border-radius: 12px;
            padding: 1rem 1.5rem;
            margin-bottom: 1.5rem;
        }
        .alert-danger {
            background: linear-gradient(135deg, #ff6b6b 0%, #ee5a52 100%);
            color: white;
        }
        .text-danger {
            color: #e53e3e !important;
            font-weight: 600;
        }
        .text-muted {
            color: #718096 !important;
            font-size: 0.85rem;
        }
        .form-actions {
            background: #f8fafc;
            padding: 1.5rem 2.5rem;
            margin: 0 -2.5rem -2.5rem;
            border-top: 1px solid #e2e8f0;
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'maestros'); ?>

<div class="container">
    <div class="card">
        <div class="card-header">
            <h2><i class="bi bi-person-plus me-3"></i>Agregar Nuevo Tercero</h2>
        </div>
        <div class="card-body">
            <?php if($error): ?>
                <div class="alert alert-danger">
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    <?= nl2br(htmlspecialchars(trim($error))) ?>
                </div>
            <?php endif; ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-card-text me-1"></i>
                            ID/Documento <span class="text-danger">*</span>
                            <small class="text-muted d-block">Cédula o documento de identidad</small>
                        </label>
                        <input type="text"
                               class="form-control"
                               name="id"
                               required
                               placeholder="Ej: 12345678"
                               value="<?= htmlspecialchars($id) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-person-badge me-1"></i>
                            Cliente Asociado <span class="text-danger">*</span>
                        </label>
                        <select name="cliente_id" class="form-select" required>
                            <option value="">Seleccione un cliente...</option>
                            <?php foreach($clientes as $cli): ?>
                                <option value="<?= $cli['id'] ?>" <?= ($cliente_id == $cli['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($cli['razon_social']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-person me-1"></i>
                            Nombre <span class="text-danger">*</span>
                        </label>
                        <input type="text"
                               class="form-control"
                               name="nombre"
                               required
                               placeholder="Ingrese el nombre"
                               value="<?= htmlspecialchars($nombre) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-person me-1"></i>
                            Apellido <span class="text-danger">*</span>
                        </label>
                        <input type="text"
                               class="form-control"
                               name="apellido"
                               required
                               placeholder="Ingrese el apellido"
                               value="<?= htmlspecialchars($apellido) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-envelope me-1"></i>
                            Email
                        </label>
                        <input type="email"
                               class="form-control"
                               name="email"
                               placeholder="correo@ejemplo.com"
                               value="<?= htmlspecialchars($email) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">
                            <i class="bi bi-phone me-1"></i>
                            Celular
                        </label>
                        <input type="text"
                               class="form-control"
                               name="celular"
                               placeholder="Ej: 099123456"
                               value="<?= htmlspecialchars($celular) ?>">
                    </div>
                    <div class="col-md-8">
                        <label class="form-label">
                            <i class="bi bi-geo-alt me-1"></i>
                            Dirección de Entrega / Domicilio
                        </label>
                        <input type="text"
                               class="form-control"
                               name="direccion"
                               placeholder="Ej: Av. Italia 2540 Apto 101"
                               value="<?= htmlspecialchars($direccion) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">
                            <i class="bi bi-pin-map me-1"></i>
                            Localidad / Departamento
                        </label>
                        <input type="text"
                               class="form-control"
                               name="localidad"
                               placeholder="Ej: Montevideo"
                               value="<?= htmlspecialchars($localidad) ?>">
                    </div>
                </div>
                <div class="form-actions">
                    <div class="d-flex justify-content-between align-items-center">
                        <a href="list.php" class="btn btn-secondary">
                            <i class="bi bi-arrow-left-circle me-2"></i>Cancelar
                        </a>
                        <button type="submit" class="btn btn-success">
                            <i class="bi bi-check-circle me-2"></i>Crear Tercero
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // Formatear celular mientras se escribe
    const celularInput = document.querySelector('input[name="celular"]');
    if (celularInput) {
        celularInput.addEventListener('input', function(e) {
            // Permitir solo números, espacios y guiones
            this.value = this.value.replace(/[^0-9\s-]/g, '');
        });
    }
    
    // Formatear ID/Documento
    const idInput = document.querySelector('input[name="id"]');
    if (idInput) {
        idInput.addEventListener('input', function(e) {
            // Permitir números, letras y guiones
            this.value = this.value.replace(/[^a-zA-Z0-9-]/g, '');
        });
    }
});
</script>
</body>
</html>
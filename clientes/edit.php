<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();
require_permission('clientes.editar', $pdo);

$id = intval($_GET['id'] ?? 0);
if ($id <= 0) { echo "ID inválido."; exit; }

$stmt = $pdo->prepare("SELECT * FROM clientes WHERE id=?");
$stmt->execute([$id]);
$cliente = $stmt->fetch();
if (!$cliente) { echo "Cliente no encontrado."; exit; }

$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validate_csrf_token($_POST['csrf_token'] ?? '')) {
    $error = "Error de validación de seguridad (CSRF token inválido). Por favor reintente.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    generate_csrf_token();
    $razon_social      = trim($_POST['razon_social']);
    $ruc               = trim($_POST['ruc']);
    $tipo              = trim($_POST['tipo']);
    $nombre_fantasia   = trim($_POST['nombre_fantasia']);
    $direccion         = trim($_POST['direccion']);
    $localidad         = trim($_POST['localidad']);
    $departamento      = trim($_POST['departamento']);
    $pais              = trim($_POST['pais']);
    $telefono          = trim($_POST['telefono']);
    $email             = trim($_POST['email']);
    $sitio_web         = trim($_POST['sitio_web']);
    $contacto_nombre   = trim($_POST['contacto_nombre']);
    $contacto_telefono = trim($_POST['contacto_telefono']);
    $contacto_email    = trim($_POST['contacto_email']);
    $observaciones     = trim($_POST['observaciones']);

    if (empty($razon_social) || empty($ruc)) {
        $error = "Razón social y RUT son obligatorios.";
    } else {
        $stmt = $pdo->prepare("UPDATE clientes SET 
            razon_social=?, ruc=?, tipo=?, nombre_fantasia=?, direccion=?, localidad=?, departamento=?, pais=?, telefono=?, email=?, sitio_web=?, contacto_nombre=?, contacto_telefono=?, contacto_email=?, observaciones=?
            WHERE id=?");
        $stmt->execute([
            $razon_social, $ruc, $tipo, $nombre_fantasia, $direccion, $localidad, $departamento, $pais, $telefono, $email, $sitio_web,
            $contacto_nombre, $contacto_telefono, $contacto_email, $observaciones, $id
        ]);
        header("Location: list.php");
        exit;
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Editar Cliente - MultiStock Pro</title>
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
            max-width: 900px;
            margin: 20px auto;
            background: rgba(255, 255, 255, 0.98);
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
        .section-title {
            font-size: 1.2rem;
            font-weight: 700;
            color: #667eea;
            margin-top: 2rem;
            margin-bottom: 1.5rem;
            padding-bottom: 0.5rem;
            border-bottom: 2px solid #e2e8f0;
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'maestros'); ?>

<div class="container my-4">
    <div class="card">
        <div class="card-header">
            <h2><i class="bi bi-pencil-square me-3"></i>Editar Cliente</h2>
        </div>
        <div class="card-body">
            <?php if($error): ?>
                <div class="alert alert-danger">
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                <h5 class="section-title"><i class="bi bi-building me-2"></i>Datos de la Empresa</h5>
                <div class="row g-3 mb-3">
                    <div class="col-md-8">
                        <label class="form-label">Razón Social <span class="text-danger">*</span></label>
                        <input type="text" name="razon_social" class="form-control" value="<?= htmlspecialchars($cliente['razon_social']) ?>" required autofocus>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">RUT/RUC <span class="text-danger">*</span></label>
                        <input type="text" name="ruc" class="form-control" value="<?= htmlspecialchars($cliente['ruc']) ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Nombre Fantasía</label>
                        <input type="text" name="nombre_fantasia" class="form-control" value="<?= htmlspecialchars($cliente['nombre_fantasia']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Tipo</label>
                        <select name="tipo" class="form-select">
                            <option value="">Seleccione...</option>
                            <option value="cliente"<?= $cliente['tipo']=='cliente'?' selected':'' ?>>Cliente</option>
                            <option value="proveedor"<?= $cliente['tipo']=='proveedor'?' selected':'' ?>>Proveedor</option>
                            <option value="ambos"<?= $cliente['tipo']=='ambos'?' selected':'' ?>>Ambos</option>
                        </select>
                    </div>
                </div>

                <h5 class="section-title"><i class="bi bi-geo-alt-fill me-2"></i>Ubicación y Contacto</h5>
                <div class="row g-3 mb-3">
                    <div class="col-md-12">
                        <label class="form-label">Dirección</label>
                        <input type="text" name="direccion" class="form-control" value="<?= htmlspecialchars($cliente['direccion']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Localidad</label>
                        <input type="text" name="localidad" class="form-control" value="<?= htmlspecialchars($cliente['localidad']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Departamento</label>
                        <input type="text" name="departamento" class="form-control" value="<?= htmlspecialchars($cliente['departamento']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">País</label>
                        <input type="text" name="pais" class="form-control" value="<?= htmlspecialchars($cliente['pais']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Teléfono Principal</label>
                        <input type="tel" name="telefono" class="form-control" value="<?= htmlspecialchars($cliente['telefono']) ?>">
                    </div>
                    <div class="col-md-8">
                        <label class="form-label">Email Principal</label>
                        <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($cliente['email']) ?>">
                    </div>
                    <div class="col-md-12">
                        <label class="form-label">Sitio Web</label>
                        <input type="url" name="sitio_web" class="form-control" placeholder="https://www.ejemplo.com" value="<?= htmlspecialchars($cliente['sitio_web']) ?>">
                    </div>
                </div>

                <h5 class="section-title"><i class="bi bi-person-badge-fill me-2"></i>Persona de Contacto</h5>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label">Nombre</label>
                        <input type="text" name="contacto_nombre" class="form-control" value="<?= htmlspecialchars($cliente['contacto_nombre']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Teléfono de Contacto</label>
                        <input type="tel" name="contacto_telefono" class="form-control" value="<?= htmlspecialchars($cliente['contacto_telefono']) ?>">
                    </div>
                    <div class="col-md-12">
                        <label class="form-label">Email de Contacto</label>
                        <input type="email" name="contacto_email" class="form-control" value="<?= htmlspecialchars($cliente['contacto_email']) ?>">
                    </div>
                </div>

                <h5 class="section-title"><i class="bi bi-journal-text me-2"></i>Información Adicional</h5>
                <div class="mb-4">
                    <label class="form-label">Observaciones</label>
                    <textarea name="observaciones" class="form-control" rows="3"><?= htmlspecialchars($cliente['observaciones']) ?></textarea>
                </div>

                <div class="d-flex justify-content-between mt-4 pt-4 border-top">
                    <a href="list.php" class="btn btn-secondary"><i class="bi bi-arrow-left-circle me-2"></i>Volver</a>
                    <button type="submit" class="btn btn-success">
                        <i class="bi bi-check-circle me-2"></i>Guardar Cambios
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

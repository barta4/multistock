<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_permission('admin.configuracion', $pdo); // Solo los administradores pueden acceder
require_once __DIR__.'/../includes/audit.php';

$success = '';
$error = '';

// Procesar el formulario cuando se envía
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación de seguridad (CSRF). Recargá la página e intentá nuevamente.";
    } else {
    try {
        generate_csrf_token();
        $pdo->beginTransaction();

        // 1. Manejar la subida del logo si se proporciona un nuevo archivo
        if (isset($_FILES['logo_path']) && $_FILES['logo_path']['error'] == UPLOAD_ERR_OK) {
            $target_dir = __DIR__ . "/../img/";
            if (!is_dir($target_dir)) {
                mkdir($target_dir, 0755, true);
            }
            
            $original_filename = basename($_FILES["logo_path"]["name"]);
            $imageFileType = strtolower(pathinfo($original_filename, PATHINFO_EXTENSION));
            
            // Usar un nombre de archivo predecible para el logo
            $new_filename = 'logo.' . $imageFileType;
            $target_file = $target_dir . $new_filename;

            // Validaciones de seguridad
            $check = getimagesize($_FILES["logo_path"]["tmp_name"]);
            if($check === false) {
                throw new Exception("El archivo subido no es una imagen válida.");
            }
            if ($_FILES["logo_path"]["size"] > 500000) { // Límite de 500KB
                throw new Exception("El archivo es demasiado grande. El límite es 500KB.");
            }
            $allowed_types = ["jpg", "png", "jpeg", "gif"];
            if(!in_array($imageFileType, $allowed_types)) {
                throw new Exception("Solo se permiten archivos de tipo JPG, JPEG, PNG y GIF.");
            }

            if (move_uploaded_file($_FILES["logo_path"]["tmp_name"], $target_file)) {
                // Actualizar la ruta en la base de datos
                $stmt = $pdo->prepare("UPDATE configuracion SET valor = ? WHERE clave = 'logo_path'");
                $stmt->execute(['img/' . $new_filename]);
            } else {
                throw new Exception("Hubo un error al subir el archivo del logo.");
            }
        }

        // 2. Actualizar únicamente claves permitidas (whitelist explícita)
        $claves_permitidas = [
            'nombre_empresa', 'ruc', 'direccion', 'telefono',
            'email', 'sitio_web', 'api_token_1', 'api_token_2',
            'remito_preimpreso_offset_x', 'remito_preimpreso_offset_y',
        ];
        foreach ($claves_permitidas as $clave) {
            if (!array_key_exists($clave, $_POST)) continue;
            $valor = trim((string)$_POST[$clave]);
            $stmt = $pdo->prepare("
                INSERT INTO configuracion (clave, valor) VALUES (?, ?)
                ON DUPLICATE KEY UPDATE valor = VALUES(valor)
            ");
            $stmt->execute([$clave, $valor]);
        }

        $pdo->commit();
        $success = "¡Configuración actualizada con éxito!";

        // Registrar auditoría
        registrar_auditoria($pdo, 'CONFIGURACION_ACTUALIZADA', "El usuario actualizó la configuración del sistema.");

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = "Error al actualizar la configuración: " . $e->getMessage();
    }
    }
}

// Obtener la configuración actual para mostrar en el formulario
try {
    $stmt = $pdo->query("SELECT clave, valor FROM configuracion");
    $config_data = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Exception $e) {
    $error = "Error al cargar la configuración: " . $e->getMessage();
    $config_data = [];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Configuración del Sistema - WMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'config'); ?>

    <div class="container">
        <div class="main-card">
            <div class="header-section">
                <h1 class="header-title"><i class="bi bi-gear-fill"></i> Configuración del Sistema</h1>
                <p class="header-subtitle">Edita los datos generales de la empresa y del sistema.</p>
            </div>

            <div class="content-section">
                <?php if($success): ?>
                    <div class="alert alert-success"><i class="bi bi-check-circle-fill"></i> <?= htmlspecialchars($success) ?></div>
                <?php endif; ?>
                <?php if($error): ?>
                    <div class="alert alert-danger"><i class="bi bi-exclamation-triangle-fill"></i> <?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <form method="post" enctype="multipart/form-data" class="form-section">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token(); ?>">
                    <div class="row g-4">
                        <!-- Campos de texto -->
                        <div class="col-md-6">
                            <label for="nombre_empresa" class="form-label fw-bold">Nombre de la Empresa</label>
                            <input type="text" class="form-control" id="nombre_empresa" name="nombre_empresa" value="<?= htmlspecialchars($config_data['nombre_empresa'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="ruc" class="form-label fw-bold">RUC</label>
                            <input type="text" class="form-control" id="ruc" name="ruc" value="<?= htmlspecialchars($config_data['ruc'] ?? '') ?>">
                        </div>
                        <div class="col-12">
                            <label for="direccion" class="form-label fw-bold">Dirección</label>
                            <input type="text" class="form-control" id="direccion" name="direccion" value="<?= htmlspecialchars($config_data['direccion'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="telefono" class="form-label fw-bold">Teléfono</label>
                            <input type="text" class="form-control" id="telefono" name="telefono" value="<?= htmlspecialchars($config_data['telefono'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="email" class="form-label fw-bold">Email de Contacto</label>
                            <input type="email" class="form-control" id="email" name="email" value="<?= htmlspecialchars($config_data['email'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="sitio_web" class="form-label fw-bold">Sitio Web</label>
                            <input type="text" class="form-control" id="sitio_web" name="sitio_web" value="<?= htmlspecialchars($config_data['sitio_web'] ?? '') ?>">
                        </div>

                        <!-- Calibración de Impresión Preimpresa -->
                        <div class="col-12"><hr class="my-4"></div>
                        <div class="col-12">
                            <h5 class="fw-bold"><i class="bi bi-printer-fill"></i> Calibración de Remito Preimpreso (Imprenta A4)</h5>
                            <p class="text-muted small mb-0">Si al imprimir sobre la hoja preimpresa el texto sale levemente corrido, ajustá estos desplazamientos en milímetros (valores positivos mueven hacia la derecha / abajo; negativos hacia la izquierda / arriba).</p>
                        </div>
                        <div class="col-md-6">
                            <label for="remito_preimpreso_offset_x" class="form-label fw-bold">Desplazamiento Horizontal (mm)</label>
                            <input type="number" step="0.5" min="-25" max="25" class="form-control" id="remito_preimpreso_offset_x" name="remito_preimpreso_offset_x" value="<?= htmlspecialchars($config_data['remito_preimpreso_offset_x'] ?? '0') ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="remito_preimpreso_offset_y" class="form-label fw-bold">Desplazamiento Vertical (mm)</label>
                            <input type="number" step="0.5" min="-25" max="25" class="form-control" id="remito_preimpreso_offset_y" name="remito_preimpreso_offset_y" value="<?= htmlspecialchars($config_data['remito_preimpreso_offset_y'] ?? '0') ?>">
                        </div>

                        <!-- Sección de API Keys -->
                        <div class="col-12"><hr class="my-4"></div>
                        <div class="col-12">
                            <h5 class="fw-bold"><i class="bi bi-key-fill"></i> Gestión de Claves de API</h5>
                        </div>
                        <div class="col-md-6">
                            <label for="api_token_1" class="form-label fw-bold">API Token 1</label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="api_token_1" name="api_token_1" value="<?= htmlspecialchars($config_data['api_token_1'] ?? '') ?>" readonly>
                                <button class="btn btn-outline-secondary" type="button" onclick="generateApiToken('api_token_1')">Generar</button>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label for="api_token_2" class="form-label fw-bold">API Token 2</label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="api_token_2" name="api_token_2" value="<?= htmlspecialchars($config_data['api_token_2'] ?? '') ?>" readonly>
                                <button class="btn btn-outline-secondary" type="button" onclick="generateApiToken('api_token_2')">Generar</button>
                            </div>
                        </div>

                        <!-- Subida de logo -->
                        <div class="col-md-6">
                            <label for="logo_path" class="form-label fw-bold">Logo de la Empresa</label>
                            <input class="form-control" type="file" id="logo_path" name="logo_path" accept="image/png, image/jpeg, image/gif">
                            <div class="form-text">Sube un nuevo logo para reemplazar el actual. Se recomienda formato PNG con fondo transparente.</div>
                        </div>

                        <!-- Vista previa del logo actual -->
                        <div class="col-12">
                            <label class="form-label fw-bold">Logo Actual</label>
                            <div>
                                <?php if (!empty($config_data['logo_path']) && file_exists(__DIR__.'/../'.$config_data['logo_path'])): ?>
                                    <img src="../<?= htmlspecialchars($config_data['logo_path']) ?>?v=<?= time() ?>" alt="Logo Actual" style="max-height: 80px; background-color: #f0f0f0; padding: 10px; border-radius: 8px;">
                                <?php else: ?>
                                    <span class="text-muted">No hay un logo configurado.</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex justify-content-end gap-2 mt-5">
                        <button type="submit" name="guardar" class="btn btn-primary">
                            <i class="bi bi-save-fill"></i> Guardar Cambios
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <script>
        function generateApiToken(inputId) {
            const randomBytes = new Uint8Array(32);
            window.crypto.getRandomValues(randomBytes);
            const token = Array.from(randomBytes, byte => byte.toString(16).padStart(2, '0')).join('');
            document.getElementById(inputId).value = token;
        }
    </script>
</body>
</html>
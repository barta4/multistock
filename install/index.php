<?php
session_start();

$step = $_GET['step'] ?? 1;
$error_message = '';
$success_message = '';

// Define the path to the config file
$config_file = __DIR__ . '/../config/db.php';
$config_template_file = __DIR__ . '/../config/db.php.template';
$sql_dump_file = __DIR__ . '/dump.sql';

// Check if already installed
if (file_exists($config_file) && $step != 4) {
    $step = 4; // Already installed, show success
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($step == 1) { // Pre-installation checks
        // Simple check for PDO extension
        if (!extension_loaded('pdo_mysql')) {
            $error_message = 'La extensión PDO MySQL no está habilitada. Por favor, habilítala en tu configuración de PHP.';
        } else {
            $step = 2; // Move to database configuration
        }
    } elseif ($step == 2) { // Database configuration
        $db_host = $_POST['db_host'] ?? '';
        $db_name = $_POST['db_name'] ?? '';
        $db_user = $_POST['db_user'] ?? '';
        $db_pass = $_POST['db_pass'] ?? '';

        $_SESSION['db_host'] = $db_host;
        $_SESSION['db_name'] = $db_name;
        $_SESSION['db_user'] = $db_user;
        $_SESSION['db_pass'] = $db_pass;

        if (empty($db_host) || empty($db_name) || empty($db_user)) {
            $error_message = 'Por favor, completa todos los campos de la base de datos.';
        } else {
            // Test connection
            try {
                $dsn = "mysql:host={$db_host};dbname={$db_name};charset=utf8mb4";
                $pdo = new PDO($dsn, $db_user, $db_pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
                $step = 3; // Move to installation
            } catch (PDOException $e) {
                $error_message = 'Error de conexión a la base de datos: ' . $e->getMessage();
            }
        }
    } elseif ($step == 3) { // Installation
        $db_host = $_SESSION['db_host'];
        $db_name = $_SESSION['db_name'];
        $db_user = $_SESSION['db_user'];
        $db_pass = $_SESSION['db_pass'];

        // Create config file
        if (!file_exists($config_template_file)) {
            $error_message = 'Archivo de plantilla de configuración no encontrado.';
        } else {
            $template_content = file_get_contents($config_template_file);
            $config_content = str_replace(
                ['{{DB_HOST}}', '{{DB_NAME}}', '{{DB_USER}}', '{{DB_PASS}}'],
                [$db_host, $db_name, $db_user, $db_pass],
                $template_content
            );

            if (file_put_contents($config_file, $config_content) === false) {
                $error_message = 'No se pudo escribir el archivo de configuración. Verifica los permisos.';
            } else {
                // Import SQL dump
                try {
                    $dsn = "mysql:host={$db_host};dbname={$db_name};charset=utf8mb4";
                    $pdo = new PDO($dsn, $db_user, $db_pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

                    if (!file_exists($sql_dump_file)) {
                        throw new Exception('Archivo SQL dump no encontrado: ' . $sql_dump_file);
                    }
                    $sql = file_get_contents($sql_dump_file);
                     // Execute multi-query - BE CAREFUL with this in production if SQL is not trusted
                    $pdo->exec($sql);

                    $success_message = '¡Instalación completada con éxito!';
                    session_destroy(); // Clean up session
                    $step = 4; // Move to success page
                } catch (Exception $e) {
                    $error_message = 'Error durante la importación de la base de datos: ' . $e->getMessage();
                    // Attempt to clean up config file if DB import fails
                    if (file_exists($config_file)) {
                        unlink($config_file);
                    }
                }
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
    <title>Instalador del Sistema</title>
    <style>
        body { font-family: sans-serif; line-height: 1.6; padding: 20px; max-width: 700px; margin: auto; background-color: #f4f4f4; color: #333; }
        .container { background-color: #fff; padding: 30px; border-radius: 5px; box-shadow: 0 0 10px rgba(0,0,0,0.1); }
        h1, h2 { color: #333; }
        .error { background-color: #f8d7da; color: #721c24; padding: 10px; border: 1px solid #f5c6cb; border-radius: 4px; margin-bottom: 20px; }
        .success { background-color: #d4edda; color: #155724; padding: 10px; border: 1px solid #c3e6cb; border-radius: 4px; margin-bottom: 20px; }
        label { display: block; margin-bottom: 8px; font-weight: bold; }
        input[type="text"], input[type="password"] { width: calc(100% - 22px); padding: 10px; margin-bottom: 20px; border: 1px solid #ddd; border-radius: 4px; }
        button { background-color: #007bff; color: white; padding: 10px 15px; border: none; border-radius: 4px; cursor: pointer; font-size: 16px; }
        button:hover { background-color: #0056b3; }
        .footer-link { display: block; text-align: center; margin-top: 20px; }
        progress { width: 100%; height: 20px; margin-bottom: 20px; }
    </style>
</head>
<body>
    <div class="container">
        <h1>Instalador del Sistema</h1>

        <?php if ($error_message): ?>
            <div class="error"><?php echo htmlspecialchars($error_message); ?></div>
        <?php endif; ?>

        <?php if ($success_message && $step == 4): ?>
            <div class="success"><?php echo htmlspecialchars($success_message); ?></div>
        <?php endif; ?>

        <progress value="<?php echo $step; ?>" max="4"></progress>

        <?php if ($step == 1): ?>
            <h2>Paso 1: Comprobaciones Previas</h2>
            <p>Bienvenido al instalador. Este asistente te guiará a través del proceso de instalación.</p>
            <p>Se comprobarán algunos requisitos del sistema.</p>
            <form method="POST" action="index.php?step=1">
                <button type="submit">Comenzar</button>
            </form>
        <?php elseif ($step == 2): ?>
            <h2>Paso 2: Configuración de la Base de Datos</h2>
            <form method="POST" action="index.php?step=2">
                <div>
                    <label for="db_host">Host de la Base de Datos:</label>
                    <input type="text" id="db_host" name="db_host" value="<?php echo htmlspecialchars($_SESSION['db_host'] ?? 'localhost'); ?>" required>
                </div>
                <div>
                    <label for="db_name">Nombre de la Base de Datos:</label>
                    <input type="text" id="db_name" name="db_name" value="<?php echo htmlspecialchars($_SESSION['db_name'] ?? ''); ?>" required>
                </div>
                <div>
                    <label for="db_user">Usuario de la Base de Datos:</label>
                    <input type="text" id="db_user" name="db_user" value="<?php echo htmlspecialchars($_SESSION['db_user'] ?? ''); ?>" required>
                </div>
                <div>
                    <label for="db_pass">Contraseña de la Base de Datos:</label>
                    <input type="password" id="db_pass" name="db_pass" value="">
                </div>
                <button type="submit">Probar Conexión e Instalar</button>
                 <br><a href="index.php?step=1">Volver al Paso 1</a>
            </form>
        <?php elseif ($step == 3): ?>
            <h2>Paso 3: Instalación</h2>
            <p>Configuración de base de datos guardada. Ahora se procederá a crear el archivo de configuración e importar los datos iniciales.</p>
            <form method="POST" action="index.php?step=3">
                <button type="submit">Confirmar e Instalar</button>
                <br><a href="index.php?step=2">Volver al Paso 2</a>
            </form>
        <?php elseif ($step == 4): ?>
            <h2>Paso 4: Instalación Completada</h2>
            <?php if (!$success_message): /* Show generic message if user lands here directly after install */ ?>
                 <div class="success">El sistema ya parece estar instalado.</div>
            <?php endif; ?>
            <p>¡El sistema ha sido instalado y configurado correctamente!</p>
            <p><strong>Importante:</strong> Por razones de seguridad, elimina el directorio 'install' de tu servidor.</p>
            <a class="footer-link" href="../public/login.php">Acceder al Sistema</a>
        <?php endif; ?>
    </div>
</body>
</html>

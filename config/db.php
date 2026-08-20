<?php
/**
 * Configuración de Base de Datos
 * Usa variables de entorno para mayor seguridad
 * Las credenciales se cargan desde el archivo .env
 */

// Cargar variables de entorno
require_once __DIR__ . '/env.php';

// Obtener credenciales desde variables de entorno
$host    = env('DB_HOST', 'localhost');
$db      = env('DB_NAME', 'c2161936_stock');
$user    = env('DB_USER', 'wms');
$pass    = env('DB_PASS');
$charset = env('DB_CHARSET', 'utf8mb4');

// Validar que la contraseña esté configurada
if (empty($pass)) {
    throw new Exception('DB_PASS no está configurada en el archivo .env');
}

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
    // No revelar detalles de conexión en producción
    error_log("Error de conexión DB: " . $e->getMessage());
    throw new \PDOException("Error al conectar con la base de datos", (int)$e->getCode());
}

// Configuración de stock desde variables de entorno
define('LOW_STOCK_THRESHOLD', env('LOW_STOCK_THRESHOLD', 10));

$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

<?php
/**
 * Endpoint AJAX para buscar clientes por razón social o RUC.
 * Archivo: /ajax/buscar_clientes.php
 */

require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

header('Content-Type: application/json');

$query = isset($_GET['q']) ? trim($_GET['q']) : '';
$clientes = [];

if (strlen($query) >= 2) {
    try {
        // Buscamos por razón social o por RUC
        $stmt = $pdo->prepare("
            SELECT id, razon_social, ruc
            FROM clientes 
            WHERE razon_social LIKE :q1 OR ruc LIKE :q2
            ORDER BY razon_social 
            LIMIT 10
        ");
        $stmt->execute([':q1' => '%' . $query . '%', ':q2' => '%' . $query . '%']);
        $clientes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error en búsqueda de clientes: " . $e->getMessage());
    }
}

echo json_encode($clientes);
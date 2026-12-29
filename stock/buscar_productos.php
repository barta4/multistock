<?php
/**
 * Endpoint AJAX para buscar productos por descripción dentro de un cliente.
 * Archivo: /stock/buscar_productos.php
 *
 * Parámetros:
 *   q          (opcional) Texto a buscar. Vacío = primeros N productos del cliente.
 *   cliente_id (requerido) ID del cliente.
 *   limit      (opcional) Cantidad máxima de resultados. Default 50.
 */

require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
require_login();
asegurar_esquema_lotes($pdo);

header('Content-Type: application/json');

$query = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
$cliente_id = isset($_GET['cliente_id']) ? intval($_GET['cliente_id']) : 0;
$limit = isset($_GET['limit']) ? max(1, min(100, intval($_GET['limit']))) : 50;

$productos = [];

if ($cliente_id > 0) {
    try {
        if ($query !== '') {
            $termino = addcslashes($query, "\\%_");
            $stmt = $pdo->prepare("
                SELECT id, descripcion, unidad, cliente_id, controla_lote, controla_vencimiento
                FROM productos
                WHERE cliente_id = ? AND descripcion LIKE ?
                ORDER BY descripcion
                LIMIT {$limit}
            ");
            $stmt->execute([$cliente_id, '%' . $termino . '%']);
        } else {
            $stmt = $pdo->prepare("
                SELECT id, descripcion, unidad, cliente_id, controla_lote, controla_vencimiento
                FROM productos
                WHERE cliente_id = ?
                ORDER BY descripcion
                LIMIT {$limit}
            ");
            $stmt->execute([$cliente_id]);
        }
        $productos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error en búsqueda de productos: " . $e->getMessage());
    }
}

echo json_encode($productos);

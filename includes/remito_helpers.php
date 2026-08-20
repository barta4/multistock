<?php
/**
 * Helper para la gestión de remitos
 */

if (!function_exists('generarNumeroRemito')) {
    function generarNumeroRemito(PDO $pdo): string {
        try {
            $stmt = $pdo->query("SELECT MAX(CAST(SUBSTRING(numero_remito, 2) AS UNSIGNED)) as max_num FROM remitos WHERE numero_remito LIKE 'R%'");
            $result = $stmt->fetch();
            $max_num = $result['max_num'] ?? 0;
            return 'R' . str_pad($max_num + 1, 6, '0', STR_PAD_LEFT);
        } catch (Exception $e) {
            error_log("Error al generar número de remito: " . $e->getMessage());
            return 'R000001';
        }
    }
}

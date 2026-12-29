<?php
/**
 * Helper para la gestión de remitos
 */

if (!function_exists('generarNumeroRemito')) {
    /**
     * Genera el próximo número de remito correlativo de forma segura ante
     * concurrencia usando un lock nominal de MySQL/MariaDB (GET_LOCK).
     *
     * IMPORTANTE: llamar DENTRO de la transacción que inserta el remito.
     */
    function generarNumeroRemito(PDO $pdo): string {
        $lock_obtenido = false;
        try {
            // Lock exclusivo para generación de números (espera hasta 10s)
            $stmt_lock = $pdo->query("SELECT GET_LOCK('multistock_numero_remito', 10) AS l");
            $lock_obtenido = $stmt_lock && (int)($stmt_lock->fetch()['l'] ?? 0) === 1;

            if (!$lock_obtenido) {
                throw new Exception("No se pudo obtener el lock de numeración de remitos.");
            }

            $stmt = $pdo->query("SELECT MAX(CAST(SUBSTRING(numero_remito, 2) AS UNSIGNED)) as max_num FROM remitos WHERE numero_remito LIKE 'R%'");
            $result = $stmt->fetch();
            $max_num = $result['max_num'] ?? 0;
            return 'R' . str_pad($max_num + 1, 6, '0', STR_PAD_LEFT);
        } catch (Exception $e) {
            error_log("Error al generar número de remito: " . $e->getMessage());
            throw $e;
        } finally {
            if ($lock_obtenido) {
                try { $pdo->query("SELECT RELEASE_LOCK('multistock_numero_remito')"); } catch (Exception $e) {}
            }
        }
    }
}

if (!function_exists('generarCodigoProducto')) {
    /**
     * Genera el próximo código de producto (PRD-XXXXXX) con lock nominal
     * para evitar códigos duplicados por concurrencia.
     */
    function generarCodigoProducto(PDO $pdo): string {
        $lock_obtenido = false;
        try {
            $stmt_lock = $pdo->query("SELECT GET_LOCK('multistock_codigo_producto', 10) AS l");
            $lock_obtenido = $stmt_lock && (int)($stmt_lock->fetch()['l'] ?? 0) === 1;

            if (!$lock_obtenido) {
                throw new Exception("No se pudo obtener el lock de numeración de productos.");
            }

            $stmt = $pdo->query("SELECT MAX(CAST(SUBSTRING(codigo, 5) AS UNSIGNED)) as max_num FROM productos WHERE codigo LIKE 'PRD-%'");
            $result = $stmt->fetch();
            $max_num = $result['max_num'] ?? 0;
            return 'PRD-' . str_pad($max_num + 1, 6, '0', STR_PAD_LEFT);
        } catch (Exception $e) {
            error_log("Error al generar código de producto: " . $e->getMessage());
            throw $e;
        } finally {
            if ($lock_obtenido) {
                try { $pdo->query("SELECT RELEASE_LOCK('multistock_codigo_producto')"); } catch (Exception $e) {}
            }
        }
    }
}

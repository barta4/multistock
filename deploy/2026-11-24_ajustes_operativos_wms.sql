-- =============================================================================
-- Migración: Ajustes operativos WMS (Depósito Las Marías)
-- Fecha: 2026-11-24
-- Idempotente (MariaDB 10.5+ / 11.x)
-- =============================================================================

-- 1. Maestro de Terceros: dirección y localidad para entregas/distribuciones
ALTER TABLE `terceros`
    ADD COLUMN IF NOT EXISTS `direccion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `celular`,
    ADD COLUMN IF NOT EXISTS `localidad` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `direccion`;

-- 2. Maestro de Productos: obligatoriedad de lote y vencimiento por SKU
ALTER TABLE `productos`
    ADD COLUMN IF NOT EXISTS `controla_lote` tinyint(1) NOT NULL DEFAULT 0 AFTER `stock_minimo`,
    ADD COLUMN IF NOT EXISTS `controla_vencimiento` tinyint(1) NOT NULL DEFAULT 0 AFTER `controla_lote`;

-- 3. Remitos: datos explícitos de destino / retiro
ALTER TABLE `remitos`
    ADD COLUMN IF NOT EXISTS `cedula` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `celular` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `receptor_nombre` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `direccion_entrega` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `localidad_entrega` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL;

-- 4. Movimientos: flag para separar anulaciones cerradas de discrepancias pendientes de revisar
ALTER TABLE `movimientos_stock`
    ADD COLUMN IF NOT EXISTS `rechazo_resuelto` tinyint(1) NOT NULL DEFAULT 0 AFTER `estado`;

-- Marcar como resueltas las operaciones históricamente anuladas para que no queden colgadas
UPDATE `movimientos_stock`
SET `rechazo_resuelto` = 1
WHERE `estado` = 'rechazado'
  AND `rechazo_resuelto` = 0
  AND (
      `comentario_supervisor` LIKE '%[ANULADO%'
      OR `comentario_operario` LIKE '%[ANULADO%'
  );

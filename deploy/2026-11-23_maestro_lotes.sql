-- ============================================================================
-- WMS MultiStock Manager — Migración Maestro de Lotes e Inmutabilidad
-- Fecha: 23/11/2026
--
-- Cambios:
--   1. Nueva tabla maestra `lotes` con clave única (producto_id, codigo),
--      `fecha_vencimiento` y `fecha_fabricacion` únicas e inmutables por lote.
--   2. Columnas `lote_id` y `fecha_fabricacion` en `stock` y `movimientos_stock`.
--   3. Backfill idempotente de lotes existentes desde `stock` y vinculación
--      de `stock.lote_id` y `movimientos_stock.lote_id`.
--   4. Índice único en `stock(producto_id, cliente_id, lugar_id, lote)` si no
--      existen duplicados previos.
--
-- Requiere MySQL 5.7+ / MariaDB 10.x con permisos CREATE, ALTER e INDEX.
-- ¡HACER BACKUP ANTES! Las sentencias DDL no son transaccionales.
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- 1) Tabla maestra de lotes
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `lotes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `producto_id` int(11) NOT NULL,
  `cliente_id` int(11) NOT NULL,
  `codigo` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_vencimiento` date DEFAULT NULL,
  `fecha_fabricacion` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_lotes_producto_codigo` (`producto_id`, `codigo`),
  KEY `idx_lotes_cliente` (`cliente_id`),
  KEY `idx_lotes_vencimiento` (`fecha_vencimiento`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2) Columnas e índices idempotentes en `stock` y `movimientos_stock`
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS wms_ensure_lotes_schema;
DELIMITER $$
CREATE PROCEDURE wms_ensure_lotes_schema()
BEGIN
    -- stock.lote_id
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock' AND COLUMN_NAME = 'lote_id'
    ) THEN
        ALTER TABLE `stock` ADD COLUMN `lote_id` int(11) DEFAULT NULL AFTER `lote`;
    END IF;

    -- stock.fecha_fabricacion
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock' AND COLUMN_NAME = 'fecha_fabricacion'
    ) THEN
        ALTER TABLE `stock` ADD COLUMN `fecha_fabricacion` date DEFAULT NULL AFTER `fecha_vencimiento`;
    END IF;

    -- movimientos_stock.lote_id
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'movimientos_stock' AND COLUMN_NAME = 'lote_id'
    ) THEN
        ALTER TABLE `movimientos_stock` ADD COLUMN `lote_id` int(11) DEFAULT NULL AFTER `lote`;
    END IF;

    -- movimientos_stock.fecha_fabricacion
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'movimientos_stock' AND COLUMN_NAME = 'fecha_fabricacion'
    ) THEN
        ALTER TABLE `movimientos_stock` ADD COLUMN `fecha_fabricacion` date DEFAULT NULL AFTER `fecha_vencimiento`;
    END IF;

    -- Índices por lote_id
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock' AND INDEX_NAME = 'idx_stock_lote_id'
    ) THEN
        ALTER TABLE `stock` ADD KEY `idx_stock_lote_id` (`lote_id`);
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'movimientos_stock' AND INDEX_NAME = 'idx_mov_lote_id'
    ) THEN
        ALTER TABLE `movimientos_stock` ADD KEY `idx_mov_lote_id` (`lote_id`);
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'movimientos_stock' AND INDEX_NAME = 'idx_mov_prod_lote_estado'
    ) THEN
        ALTER TABLE `movimientos_stock` ADD KEY `idx_mov_prod_lote_estado` (`producto_id`, `lote`, `estado`);
    END IF;
END$$
DELIMITER ;

CALL wms_ensure_lotes_schema();
DROP PROCEDURE IF EXISTS wms_ensure_lotes_schema;

-- ----------------------------------------------------------------------------
-- 3) Backfill del maestro `lotes` a partir de `stock` existente
--    (Normaliza espacios y toma el primer registro por producto_id + lote)
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `lotes` (`producto_id`, `cliente_id`, `codigo`, `fecha_vencimiento`, `fecha_fabricacion`, `created_at`)
SELECT s.producto_id,
       s.cliente_id,
       TRIM(s.lote) AS codigo,
       s.fecha_vencimiento,
       s.fecha_fabricacion,
       COALESCE(s.created_at, CURRENT_TIMESTAMP)
FROM `stock` s
JOIN (
    SELECT producto_id, TRIM(lote) AS codigo_norm, MIN(id) AS min_id
    FROM `stock`
    WHERE lote IS NOT NULL AND TRIM(lote) <> ''
    GROUP BY producto_id, TRIM(lote)
) first_s ON first_s.min_id = s.id;

-- Vincular stock.lote_id
UPDATE `stock` s
JOIN `lotes` l ON l.producto_id = s.producto_id AND l.codigo = TRIM(s.lote)
SET s.lote_id = l.id
WHERE s.lote_id IS NULL
  AND s.lote IS NOT NULL
  AND TRIM(s.lote) <> '';

-- Vincular movimientos_stock.lote_id (priorizando vía stock_id)
UPDATE `movimientos_stock` m
JOIN `stock` s ON m.stock_id = s.id
SET m.lote_id = s.lote_id
WHERE m.lote_id IS NULL
  AND s.lote_id IS NOT NULL;

-- Vincular movimientos_stock.lote_id restantes por (producto_id, lote)
UPDATE `movimientos_stock` m
JOIN `lotes` l ON l.producto_id = m.producto_id AND l.codigo = TRIM(m.lote)
SET m.lote_id = l.id
WHERE m.lote_id IS NULL
  AND m.lote IS NOT NULL
  AND TRIM(m.lote) <> '';

-- Completar producto_id / cliente_id / lugar_id / lote en movimientos creados solo con stock_id
UPDATE `movimientos_stock` m
JOIN `stock` s ON m.stock_id = s.id
SET m.producto_id       = COALESCE(m.producto_id, s.producto_id),
    m.cliente_id        = COALESCE(m.cliente_id, s.cliente_id),
    m.lugar_id          = COALESCE(m.lugar_id, s.lugar_id),
    m.lote              = COALESCE(NULLIF(m.lote, ''), s.lote),
    m.lote_id           = COALESCE(m.lote_id, s.lote_id),
    m.fecha_vencimiento = COALESCE(m.fecha_vencimiento, s.fecha_vencimiento),
    m.fecha_fabricacion = COALESCE(m.fecha_fabricacion, s.fecha_fabricacion)
WHERE m.stock_id IS NOT NULL
  AND (m.producto_id IS NULL OR m.cliente_id IS NULL OR m.lugar_id IS NULL);

-- ----------------------------------------------------------------------------
-- 4) Índice único en `stock(producto_id, cliente_id, lugar_id, lote)`
--    (solo se crea si no existen filas duplicadas previas)
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS wms_ensure_stock_unique_lote;
DELIMITER $$
CREATE PROCEDURE wms_ensure_stock_unique_lote()
BEGIN
    DECLARE v_dups INT DEFAULT 0;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock' AND INDEX_NAME = 'uq_stock_prod_cli_lug_lote'
    ) THEN
        SELECT COUNT(*) INTO v_dups
        FROM (
            SELECT producto_id, cliente_id, lugar_id, lote
            FROM `stock`
            GROUP BY producto_id, cliente_id, lugar_id, lote
            HAVING COUNT(*) > 1
        ) d;

        IF v_dups = 0 THEN
            ALTER TABLE `stock`
                ADD UNIQUE KEY `uq_stock_prod_cli_lug_lote` (`producto_id`, `cliente_id`, `lugar_id`, `lote`);
        END IF;
    END IF;
END$$
DELIMITER ;

CALL wms_ensure_stock_unique_lote();
DROP PROCEDURE IF EXISTS wms_ensure_stock_unique_lote;

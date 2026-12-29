-- ============================================================================
-- WMS MultiStock Manager — Migración de producción
-- Fecha: 18/11/2026
--
-- Cambios de esta sesión:
--   1. movimientos_stock.estado: se agrega 'anulado' (backorders)
--   2. Nuevas tablas: importaciones, pedidos, pedido_lineas (importador XLSX/API)
--   3. Índices para reportes en movimientos_stock
--   4. Índice por token en password_resets (reset con token hasheado)
--
-- Requiere MySQL 5.7+ / MariaDB 10.x y un usuario con CREATE, ALTER e INDEX.
-- ¡HACER BACKUP ANTES!  Las sentencias DDL no son transaccionales.
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- 1) ENUM de estados de movimientos: agregar 'anulado'
--    (idempotente: solo modifica si falta el valor)
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS wms_ensure_mov_estado;
DELIMITER $$
CREATE PROCEDURE wms_ensure_mov_estado()
BEGIN
    DECLARE v_tipo TEXT;

    SELECT COLUMN_TYPE INTO v_tipo
      FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME   = 'movimientos_stock'
       AND COLUMN_NAME  = 'estado'
     LIMIT 1;

    IF v_tipo IS NOT NULL AND v_tipo NOT LIKE '%''anulado''%' THEN
        ALTER TABLE `movimientos_stock`
            MODIFY COLUMN `estado`
            ENUM('pendiente','revisado_operario','aprobado','rechazado','anulado','backorder')
            NOT NULL;
    END IF;
END$$
DELIMITER ;

CALL wms_ensure_mov_estado();
DROP PROCEDURE IF EXISTS wms_ensure_mov_estado;

-- ----------------------------------------------------------------------------
-- 2) Tablas del importador de pedidos
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `importaciones` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `archivo` varchar(255) NOT NULL,
  `hash` char(64) DEFAULT NULL,
  `usuario_id` int(11) DEFAULT NULL,
  `filas` int(11) NOT NULL DEFAULT 0,
  `pedidos_ok` int(11) NOT NULL DEFAULT 0,
  `pedidos_omitidos` int(11) NOT NULL DEFAULT 0,
  `lineas_ok` int(11) NOT NULL DEFAULT 0,
  `unidades` int(11) NOT NULL DEFAULT 0,
  `faltantes` int(11) NOT NULL DEFAULT 0,
  `errores` longtext DEFAULT NULL,
  `creado_en` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_import_hash` (`hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pedidos` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `orderid` varchar(40) NOT NULL,
  `cliente_id` int(11) NOT NULL,
  `lugar_id` int(11) DEFAULT NULL,
  `fecha` date NOT NULL,
  `destinatario` varchar(150) DEFAULT NULL,
  `telefono` varchar(40) DEFAULT NULL,
  `email` varchar(150) DEFAULT NULL,
  `direccion` varchar(255) DEFAULT NULL,
  `instrucciones` varchar(255) DEFAULT NULL,
  `departamento` varchar(60) DEFAULT NULL,
  `estado` enum('procesado','anulado') NOT NULL DEFAULT 'procesado',
  `grupo_operacion` varchar(80) DEFAULT NULL,
  `importacion_id` int(11) DEFAULT NULL,
  `creado_en` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pedido_orderid` (`orderid`),
  KEY `idx_pedido_cliente` (`cliente_id`),
  KEY `idx_pedido_grupo` (`grupo_operacion`),
  KEY `idx_pedido_importacion` (`importacion_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pedido_lineas` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `pedido_id` int(11) NOT NULL,
  `producto_id` int(11) NOT NULL,
  `codigo` varchar(50) DEFAULT NULL,
  `descripcion` varchar(255) DEFAULT NULL,
  `cantidad` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_linea_pedido` (`pedido_id`),
  CONSTRAINT `fk_linea_pedido` FOREIGN KEY (`pedido_id`)
    REFERENCES `pedidos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3 y 4) Índices (idempotentes)
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS wms_add_index;
DELIMITER $$
CREATE PROCEDURE wms_add_index(
    IN p_tabla    VARCHAR(64),
    IN p_indice   VARCHAR(64),
    IN p_columnas VARCHAR(255)
)
BEGIN
    IF NOT EXISTS (
        SELECT 1
          FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME   = p_tabla
           AND INDEX_NAME   = p_indice
    ) THEN
        SET @wms_ddl = CONCAT(
            'ALTER TABLE `', p_tabla, '` ADD INDEX `', p_indice, '` (', p_columnas, ')'
        );
        PREPARE wms_stmt FROM @wms_ddl;
        EXECUTE wms_stmt;
        DEALLOCATE PREPARE wms_stmt;
    END IF;
END$$
DELIMITER ;

-- Reportes de movimientos
CALL wms_add_index('movimientos_stock', 'idx_mov_fecha',          '`fecha`');
CALL wms_add_index('movimientos_stock', 'idx_mov_cliente_fecha',  '`cliente_id`,`fecha`');
CALL wms_add_index('movimientos_stock', 'idx_mov_producto_fecha', '`producto_id`,`fecha`');
CALL wms_add_index('movimientos_stock', 'idx_mov_tipo_fecha',     '`tipo`,`fecha`');

-- Recuperación de contraseña (búsqueda por token)
CALL wms_add_index('password_resets', 'idx_pr_token', '`token`');

DROP PROCEDURE IF EXISTS wms_add_index;

-- ============================================================================
-- Fin de la migración
-- ============================================================================

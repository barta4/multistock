-- ============================================================================
-- ROLLBACK de la migración 2026-11-18
--
-- ¡ATENCIÓN!
--   - El DROP de pedidos/importaciones BORRA los pedidos importados.
--   - El ENUM solo se revierte si NO hay movimientos con estado 'anulado'.
--   - Los índices se pueden volver a crear automáticamente con la app.
-- ============================================================================

SET NAMES utf8mb4;

-- 1) Volver el ENUM solo si no hay filas con 'anulado'
DROP PROCEDURE IF EXISTS wms_rollback_mov_estado;
DELIMITER $$
CREATE PROCEDURE wms_rollback_mov_estado()
BEGIN
    DECLARE v_anulados INT DEFAULT 0;

    SELECT COUNT(*) INTO v_anulados
      FROM `movimientos_stock`
     WHERE `estado` = 'anulado';

    IF v_anulados = 0 THEN
        ALTER TABLE `movimientos_stock`
            MODIFY COLUMN `estado`
            ENUM('pendiente','revisado_operario','aprobado','rechazado','backorder')
            NOT NULL;
    END IF;
END$$
DELIMITER ;

CALL wms_rollback_mov_estado();
DROP PROCEDURE IF EXISTS wms_rollback_mov_estado;

-- 2) Quitar índices agregados
DROP PROCEDURE IF EXISTS wms_drop_index;
DELIMITER $$
CREATE PROCEDURE wms_drop_index(IN p_tabla VARCHAR(64), IN p_indice VARCHAR(64))
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = p_tabla
           AND INDEX_NAME = p_indice
    ) THEN
        SET @wms_ddl = CONCAT('ALTER TABLE `', p_tabla, '` DROP INDEX `', p_indice, '`');
        PREPARE wms_stmt FROM @wms_ddl;
        EXECUTE wms_stmt;
        DEALLOCATE PREPARE wms_stmt;
    END IF;
END$$
DELIMITER ;

CALL wms_drop_index('movimientos_stock', 'idx_mov_fecha');
CALL wms_drop_index('movimientos_stock', 'idx_mov_cliente_fecha');
CALL wms_drop_index('movimientos_stock', 'idx_mov_producto_fecha');
CALL wms_drop_index('movimientos_stock', 'idx_mov_tipo_fecha');
CALL wms_drop_index('password_resets', 'idx_pr_token');

DROP PROCEDURE IF EXISTS wms_drop_index;

-- 3) Tablas nuevas (¡BORRA DATOS de pedidos importados!)
DROP TABLE IF EXISTS `pedido_lineas`;
DROP TABLE IF EXISTS `pedidos`;
DROP TABLE IF EXISTS `importaciones`;

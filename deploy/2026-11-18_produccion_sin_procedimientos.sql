-- ============================================================================
-- WMS — Migración de producción (versión SIN procedimientos)
-- Fecha: 18/11/2026
--
-- Usar SOLO si phpMyAdmin/hosting rechaza la versión principal por falta de
-- privilegios CREATE ROUTINE (procedimientos).
--
-- IMPORTANTE:
--   - Ejecutar UNA SOLA VEZ sobre una base que aún no tenga estos cambios.
--   - Si un índice ya existe, esa sentencia dará error 1061 (Duplicate key name);
--     podés ignorarla y continuar con las demás.
--   - No borra datos.
-- ============================================================================

SET NAMES utf8mb4;

-- 1) ENUM de movimientos: agrega 'anulado'
ALTER TABLE `movimientos_stock`
    MODIFY COLUMN `estado`
    ENUM('pendiente','revisado_operario','aprobado','rechazado','anulado','backorder')
    NOT NULL;

-- 2) Tablas del importador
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

-- 3) Índices de reportes
ALTER TABLE `movimientos_stock` ADD INDEX `idx_mov_fecha`          (`fecha`);
ALTER TABLE `movimientos_stock` ADD INDEX `idx_mov_cliente_fecha`  (`cliente_id`,`fecha`);
ALTER TABLE `movimientos_stock` ADD INDEX `idx_mov_producto_fecha` (`producto_id`,`fecha`);
ALTER TABLE `movimientos_stock` ADD INDEX `idx_mov_tipo_fecha`     (`tipo`,`fecha`);

-- 4) Índice de token de recuperación
ALTER TABLE `password_resets` ADD INDEX `idx_pr_token` (`token`);

-- Fin

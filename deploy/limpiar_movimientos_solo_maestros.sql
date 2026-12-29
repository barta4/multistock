-- =============================================================================
-- Limpieza de tablas transaccionales (movimientos, stock, lotes, remitos, pedidos)
-- CONSERVA intactos: clientes, productos, categorías, marcas, depósitos,
--                    lugares, terceros, agencias, usuarios, roles, permisos y configuración.
-- =============================================================================

SET FOREIGN_KEY_CHECKS = 0;

TRUNCATE TABLE `ediciones_movimiento`;
TRUNCATE TABLE `movimientos_stock`;
TRUNCATE TABLE `stock`;
TRUNCATE TABLE `lotes`;
TRUNCATE TABLE `remitos`;
TRUNCATE TABLE `pedido_lineas`;
TRUNCATE TABLE `pedidos`;
TRUNCATE TABLE `importaciones`;
TRUNCATE TABLE `notificaciones`;
TRUNCATE TABLE `auditoria`;

SET FOREIGN_KEY_CHECKS = 1;

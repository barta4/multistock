-- =============================================================================
-- MultiStock Pro - Warehouse Management System (WMS)
-- Esquema y Datos Iniciales de Base de Datos Unificada
-- Motor: InnoDB | Charset: utf8mb4 | Collation: utf8mb4_unicode_ci
-- =============================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";
SET foreign_key_checks = 0;

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

-- -----------------------------------------------------------------------------
-- 1. Tabla: roles
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `roles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(50) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_roles_nombre` (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. Tabla: permisos (Catálogo de permisos atómicos RBAC)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `permisos` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clave` varchar(100) NOT NULL,
  `descripcion` varchar(255) DEFAULT NULL,
  `modulo` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_clave` (`clave`),
  KEY `idx_modulo` (`modulo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. Tabla: rol_permisos (Asignación Rol -> Permisos)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `rol_permisos` (
  `rol_id` int(11) NOT NULL,
  `permiso_id` int(11) NOT NULL,
  PRIMARY KEY (`rol_id`, `permiso_id`),
  KEY `idx_rp_permiso` (`permiso_id`),
  CONSTRAINT `fk_rp_rol` FOREIGN KEY (`rol_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rp_permiso` FOREIGN KEY (`permiso_id`) REFERENCES `permisos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 4. Tabla: usuarios
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `usuarios` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(50) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `nombre` varchar(100) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `rol_id` int(11) DEFAULT NULL,
  `activo` tinyint(1) DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`),
  KEY `idx_usuarios_rol` (`rol_id`),
  CONSTRAINT `fk_usuarios_rol` FOREIGN KEY (`rol_id`) REFERENCES `roles` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 5. Tabla: usuario_permisos (Overrides por usuario individual)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `usuario_permisos` (
  `usuario_id` int(11) NOT NULL,
  `permiso_id` int(11) NOT NULL,
  `concedido` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1=grant, 0=deny',
  PRIMARY KEY (`usuario_id`, `permiso_id`),
  KEY `idx_up_permiso` (`permiso_id`),
  CONSTRAINT `fk_up_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_up_permiso` FOREIGN KEY (`permiso_id`) REFERENCES `permisos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 6. Tabla: password_resets
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `token` varchar(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  `used` tinyint(1) DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_password_resets_user` (`user_id`),
  CONSTRAINT `fk_password_resets_user` FOREIGN KEY (`user_id`) REFERENCES `usuarios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 7. Tabla: clientes
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `clientes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `razon_social` varchar(150) DEFAULT NULL,
  `ruc` varchar(30) DEFAULT NULL,
  `tipo` varchar(20) DEFAULT NULL,
  `nombre_fantasia` varchar(100) DEFAULT NULL,
  `direccion` varchar(255) DEFAULT NULL,
  `localidad` varchar(50) DEFAULT NULL,
  `departamento` varchar(50) DEFAULT NULL,
  `pais` varchar(50) DEFAULT NULL,
  `telefono` varchar(30) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `sitio_web` varchar(100) DEFAULT NULL,
  `contacto_nombre` varchar(100) DEFAULT NULL,
  `contacto_telefono` varchar(30) DEFAULT NULL,
  `contacto_email` varchar(100) DEFAULT NULL,
  `observaciones` text DEFAULT NULL,
  `foto` varchar(200) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_clientes_ruc` (`ruc`),
  KEY `idx_clientes_razon_social` (`razon_social`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 8. Tabla: categorias
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `categorias` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_categorias_nombre` (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 9. Tabla: marcas
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `marcas` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_marcas_nombre` (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 10. Tabla: depositos
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `depositos` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) NOT NULL,
  `ubicacion` varchar(255) DEFAULT NULL,
  `descripcion` text DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 11. Tabla: lugares (Ubicaciones físicas dentro de cada depósito)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `lugares` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `deposito_id` int(11) NOT NULL,
  `codigo` varchar(50) DEFAULT NULL,
  `descripcion` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_lugares_deposito` (`deposito_id`),
  CONSTRAINT `fk_lugares_deposito` FOREIGN KEY (`deposito_id`) REFERENCES `depositos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 12. Tabla: productos
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `productos` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `codigo` varchar(50) NOT NULL,
  `descripcion` varchar(255) NOT NULL,
  `categoria_id` int(11) DEFAULT NULL,
  `marca_id` int(11) DEFAULT NULL,
  `categoria` varchar(50) DEFAULT NULL,
  `marca` varchar(50) DEFAULT NULL,
  `modelo` varchar(50) DEFAULT NULL,
  `referencia_fabrica` varchar(100) DEFAULT NULL,
  `volumen` decimal(10,3) DEFAULT NULL COMMENT 'Volumen en metros cúbicos (m3)',
  `peso_kg` decimal(10,3) DEFAULT NULL COMMENT 'Peso en kilogramos',
  `unidad` varchar(10) DEFAULT NULL COMMENT 'Unidad de empaque/caja',
  `stock_minimo` decimal(10,3) DEFAULT NULL,
  `observaciones` text DEFAULT NULL,
  `precio` decimal(15,2) NOT NULL DEFAULT 0.00,
  `cliente_id` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_productos_categoria` (`categoria_id`),
  KEY `idx_productos_marca` (`marca_id`),
  KEY `idx_productos_cliente` (`cliente_id`),
  KEY `idx_productos_codigo` (`codigo`),
  CONSTRAINT `fk_productos_cliente` FOREIGN KEY (`cliente_id`) REFERENCES `clientes` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_productos_categoria` FOREIGN KEY (`categoria_id`) REFERENCES `categorias` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_productos_marca` FOREIGN KEY (`marca_id`) REFERENCES `marcas` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 13. Tabla: terceros (Choferes, transportistas y personas autorizadas)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `terceros` (
  `id` varchar(20) NOT NULL,
  `nombre` varchar(100) NOT NULL,
  `apellido` varchar(100) NOT NULL,
  `email` varchar(100) DEFAULT NULL,
  `celular` varchar(30) DEFAULT NULL,
  `cliente_id` int(11) NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_terceros_cliente` (`cliente_id`),
  CONSTRAINT `fk_terceros_cliente` FOREIGN KEY (`cliente_id`) REFERENCES `clientes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 14. Tabla: stock (Inventario actual por lote, vencimiento y ubicación)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `stock` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `producto_id` int(11) NOT NULL,
  `cliente_id` int(11) NOT NULL,
  `lugar_id` int(11) NOT NULL,
  `cantidad` decimal(10,3) NOT NULL,
  `fecha_ingreso` date NOT NULL,
  `fecha_vencimiento` date DEFAULT NULL,
  `fecha_proxima_llegada` date DEFAULT NULL COMMENT 'Fecha estimada de próxima llegada',
  `numero_documento_cliente` varchar(100) DEFAULT NULL COMMENT 'Número de documento del cliente',
  `lote` varchar(50) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_stock_producto` (`producto_id`),
  KEY `idx_stock_cliente` (`cliente_id`),
  KEY `idx_stock_lugar` (`lugar_id`),
  KEY `idx_stock_fechas` (`fecha_ingreso`,`fecha_vencimiento`),
  KEY `idx_fecha_proxima_llegada` (`fecha_proxima_llegada`),
  KEY `idx_numero_documento_cliente` (`numero_documento_cliente`),
  KEY `idx_stock_prod_cli_lug` (`producto_id`, `cliente_id`, `lugar_id`),
  KEY `idx_vencimiento` (`fecha_vencimiento`),
  CONSTRAINT `fk_stock_producto` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_stock_cliente` FOREIGN KEY (`cliente_id`) REFERENCES `clientes` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_stock_lugar` FOREIGN KEY (`lugar_id`) REFERENCES `lugares` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 15. Tabla: movimientos_stock (Historial y transacciones de stock)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `movimientos_stock` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `stock_id` int(11) DEFAULT NULL,
  `tipo` enum('entrada','salida','ajuste','transferencia') DEFAULT NULL,
  `cantidad` decimal(10,3) DEFAULT NULL,
  `fecha_creacion` datetime NOT NULL DEFAULT current_timestamp(),
  `usuario_id` int(11) DEFAULT NULL,
  `tercero_id` varchar(20) DEFAULT NULL,
  `fecha` timestamp NULL DEFAULT current_timestamp(),
  `observaciones` text DEFAULT NULL,
  `estado` enum('pendiente','revisado_operario','aprobado','rechazado','backorder') NOT NULL,
  `cantidad_revisada` decimal(15,3) DEFAULT NULL,
  `comentario_operario` text DEFAULT NULL,
  `comentario_supervisor` text DEFAULT NULL,
  `fecha_revision_operario` datetime DEFAULT NULL,
  `fecha_aprobacion` datetime DEFAULT NULL,
  `grupo_operacion` varchar(255) DEFAULT NULL,
  `producto_id` int(11) DEFAULT NULL,
  `cliente_id` int(11) DEFAULT NULL,
  `lugar_id` int(11) DEFAULT NULL,
  `lote` varchar(50) DEFAULT NULL,
  `fecha_ingreso` date DEFAULT NULL,
  `fecha_vencimiento` date DEFAULT NULL,
  `fecha_proxima_llegada` date DEFAULT NULL COMMENT 'Fecha estimada de próxima llegada',
  `numero_documento_cliente` varchar(100) DEFAULT NULL COMMENT 'Número de documento del cliente',
  PRIMARY KEY (`id`),
  KEY `idx_mov_stock_id` (`stock_id`),
  KEY `idx_mov_usuario_id` (`usuario_id`),
  KEY `idx_mov_tercero` (`tercero_id`),
  KEY `idx_mov_fecha_prox_llegada` (`fecha_proxima_llegada`),
  KEY `idx_mov_num_doc_cliente` (`numero_documento_cliente`),
  KEY `idx_grupo_operacion` (`grupo_operacion`(250)),
  KEY `idx_mov_stock_tipo_estado` (`stock_id`, `tipo`, `estado`),
  KEY `idx_mov_prod_cli_estado` (`producto_id`, `cliente_id`, `estado`),
  KEY `idx_estado_tipo` (`estado`, `tipo`),
  CONSTRAINT `fk_mov_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_mov_producto` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_mov_cliente` FOREIGN KEY (`cliente_id`) REFERENCES `clientes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_mov_lugar` FOREIGN KEY (`lugar_id`) REFERENCES `lugares` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 16. Tabla: remitos
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `remitos` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `numero_remito` varchar(50) NOT NULL,
  `grupo_operacion` varchar(255) DEFAULT NULL,
  `tercero_id` varchar(20) DEFAULT NULL,
  `fecha_emision` datetime NOT NULL DEFAULT current_timestamp(),
  `condiciones_entrega` text DEFAULT NULL,
  `estado` enum('borrador','emitido','entregado') DEFAULT 'borrador',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_numero_remito` (`numero_remito`),
  KEY `idx_remitos_tercero` (`tercero_id`),
  KEY `idx_remitos_grupo_op` (`grupo_operacion`(250)),
  KEY `idx_remitos_grupo` (`grupo_operacion`),
  KEY `idx_remitos_fecha` (`fecha_emision`),
  CONSTRAINT `fk_remitos_tercero` FOREIGN KEY (`tercero_id`) REFERENCES `terceros` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 17. Tabla: notificaciones
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `notificaciones` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `usuario_id` int(11) NOT NULL,
  `mensaje` varchar(255) NOT NULL,
  `url` varchar(255) DEFAULT NULL,
  `leido` tinyint(1) NOT NULL DEFAULT 0,
  `fecha_creacion` timestamp NOT NULL DEFAULT current_timestamp(),
  `tipo` varchar(20) DEFAULT 'info',
  PRIMARY KEY (`id`),
  KEY `idx_notificaciones_usuario` (`usuario_id`),
  KEY `idx_notificaciones_leido` (`usuario_id`, `leido`),
  CONSTRAINT `fk_notificaciones_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 18. Tabla: configuracion (Parámetros generales del sistema)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `configuracion` (
  `clave` varchar(100) NOT NULL,
  `valor` text DEFAULT NULL,
  PRIMARY KEY (`clave`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 19. Tabla: auditoria (Log de eventos y acciones críticas)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `auditoria` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `usuario_id` int(11) DEFAULT NULL,
  `accion` varchar(100) NOT NULL,
  `descripcion` text DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `fecha` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_auditoria_usuario` (`usuario_id`),
  KEY `idx_auditoria_fecha` (`fecha`),
  KEY `idx_auditoria_accion` (`accion`),
  CONSTRAINT `fk_auditoria_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 20. Tabla: ediciones_movimiento (Auditoría específica de ajustes de stock)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ediciones_movimiento` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `movimiento_id` int(11) NOT NULL,
  `admin_id` int(11) NOT NULL,
  `nota` text NOT NULL,
  `campo_editado` varchar(50) NOT NULL,
  `valor_anterior` text DEFAULT NULL,
  `valor_nuevo` text DEFAULT NULL,
  `fecha_edicion` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ediciones_mov` (`movimiento_id`),
  KEY `idx_ediciones_admin` (`admin_id`),
  CONSTRAINT `fk_em_movimiento` FOREIGN KEY (`movimiento_id`) REFERENCES `movimientos_stock` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_em_admin` FOREIGN KEY (`admin_id`) REFERENCES `usuarios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- DATOS INICIALES Y SEMILLAS DEL SISTEMA (SEEDS)
-- =============================================================================

-- -----------------------------------------------------------------------------
-- Semillas: roles
-- -----------------------------------------------------------------------------
INSERT INTO `roles` (`id`, `nombre`) VALUES
(1, 'Operador'),
(2, 'Consulta'),
(3, 'Admin'),
(4, 'Supervisor')
ON DUPLICATE KEY UPDATE `nombre` = VALUES(`nombre`);

-- -----------------------------------------------------------------------------
-- Semillas: permisos
-- -----------------------------------------------------------------------------
INSERT INTO `permisos` (`id`, `clave`, `descripcion`, `modulo`) VALUES
-- Stock
(1,  'stock.ver',                  'Ver listado y disponibilidad de stock',           'stock'),
(2,  'stock.entrada.crear',        'Registrar entradas de stock',                     'stock'),
(3,  'stock.salida.crear',         'Registrar salidas de stock',                      'stock'),
(4,  'stock.ajuste.crear',         'Realizar ajustes de inventario',                  'stock'),
(5,  'stock.pendientes.ver',       'Ver movimientos pendientes propios',               'stock'),
(6,  'stock.revision.operario',    'Revisar movimientos y enviar a supervisor',        'stock'),
(7,  'stock.revision.supervisor',  'Aprobar o rechazar movimientos revisados',         'stock'),
(8,  'stock.backorders.ver',       'Ver y gestionar backorders',                       'stock'),
-- Reportes
(9,  'reportes.ver',               'Ver reportes generales del sistema',               'reportes'),
(10, 'reportes.exportar',          'Exportar reportes a Excel/CSV',                    'reportes'),
(11, 'reportes.historial.ver',     'Ver historial de revisiones de movimientos',       'reportes'),
(12, 'reportes.mayores.ver',       'Ver reporte de cuentas mayores',                   'reportes'),
(13, 'reportes.configuracion',     'Configurar parámetros de reportes',                'reportes'),
-- Clientes
(14, 'clientes.ver',               'Ver listado de clientes',                          'clientes'),
(15, 'clientes.crear',             'Crear nuevos clientes',                            'clientes'),
(16, 'clientes.editar',            'Editar clientes existentes',                       'clientes'),
(17, 'clientes.eliminar',          'Eliminar clientes',                                'clientes'),
-- Productos
(18, 'productos.ver',              'Ver catálogo de productos',                        'productos'),
(19, 'productos.crear',            'Crear nuevos productos',                           'productos'),
(20, 'productos.editar',           'Editar productos existentes',                      'productos'),
(21, 'productos.eliminar',         'Eliminar productos',                               'productos'),
-- Remitos
(22, 'remitos.ver',                'Ver listado de remitos',                           'remitos'),
(23, 'remitos.crear',              'Emitir nuevos remitos',                            'remitos'),
(24, 'remitos.etiqueta.ver',       'Generar etiquetas PDF para remitos',               'remitos'),
-- Terceros
(25, 'terceros.ver',               'Ver listado de terceros/personas',                 'terceros'),
(26, 'terceros.crear',             'Crear nuevos terceros',                            'terceros'),
(27, 'terceros.editar',            'Editar terceros existentes',                       'terceros'),
-- Usuarios
(28, 'usuarios.ver',               'Ver listado de usuarios del sistema',              'usuarios'),
(29, 'usuarios.crear',             'Crear nuevos usuarios',                            'usuarios'),
(30, 'usuarios.editar',            'Editar datos de usuarios',                         'usuarios'),
(31, 'usuarios.eliminar',          'Eliminar usuarios del sistema',                    'usuarios'),
-- Roles
(32, 'roles.ver',                  'Ver roles del sistema',                            'roles'),
(33, 'roles.crear',                'Crear nuevos roles',                               'roles'),
-- Administración
(34, 'admin.configuracion',        'Gestionar configuración general del sistema',      'admin'),
(35, 'admin.auditoria.ver',        'Ver log de auditoría de acciones',                 'admin'),
(36, 'admin.api.gestionar',        'Generar y gestionar tokens de API',                'admin')
ON DUPLICATE KEY UPDATE `descripcion` = VALUES(`descripcion`), `modulo` = VALUES(`modulo`);

-- -----------------------------------------------------------------------------
-- Semillas: rol_permisos
-- -----------------------------------------------------------------------------

-- Rol Consulta (2)
INSERT IGNORE INTO `rol_permisos` (`rol_id`, `permiso_id`)
SELECT 2, id FROM `permisos` WHERE `clave` IN (
    'stock.ver', 'reportes.ver', 'clientes.ver', 'productos.ver', 'remitos.ver', 'remitos.etiqueta.ver', 'terceros.ver'
);

-- Rol Operador (1)
INSERT IGNORE INTO `rol_permisos` (`rol_id`, `permiso_id`)
SELECT 1, id FROM `permisos` WHERE `clave` IN (
    'stock.ver', 'stock.entrada.crear', 'stock.salida.crear', 'stock.pendientes.ver', 'stock.revision.operario',
    'reportes.ver', 'reportes.exportar', 'reportes.mayores.ver',
    'clientes.ver', 'productos.ver', 'productos.editar',
    'remitos.ver', 'remitos.crear', 'remitos.etiqueta.ver',
    'terceros.ver', 'terceros.crear', 'terceros.editar'
);

-- Rol Supervisor (4)
INSERT IGNORE INTO `rol_permisos` (`rol_id`, `permiso_id`)
SELECT 4, id FROM `permisos` WHERE `clave` IN (
    'stock.ver', 'stock.entrada.crear', 'stock.salida.crear', 'stock.ajuste.crear', 'stock.pendientes.ver',
    'stock.revision.operario', 'stock.revision.supervisor', 'stock.backorders.ver',
    'reportes.ver', 'reportes.exportar', 'reportes.historial.ver', 'reportes.mayores.ver',
    'clientes.ver', 'clientes.crear', 'clientes.editar',
    'productos.ver', 'productos.editar',
    'remitos.ver', 'remitos.crear', 'remitos.etiqueta.ver',
    'terceros.ver', 'terceros.crear', 'terceros.editar'
);

-- Rol Admin (3)
INSERT IGNORE INTO `rol_permisos` (`rol_id`, `permiso_id`)
SELECT 3, id FROM `permisos`;

-- -----------------------------------------------------------------------------
-- Semillas: usuarios
-- -----------------------------------------------------------------------------
INSERT INTO `usuarios` (`id`, `username`, `password_hash`, `nombre`, `email`, `rol_id`, `activo`, `created_at`) VALUES
(1, 'admin', '$2y$10$ZsFXVdYejUjgstNhs.aEt.181hFvLp8wUUvYpk76SU9IZBsgos/o.', 'Administrador', 'admin@admin.com', 3, 1, '2025-10-05 01:01:42'),
(2, 'Operador', '$2y$12$N.3dHWd.ydy4Q6mWW/c3pu5g0T5NZfanaMji1Ih9IYL/BySpZlEqi', 'Operador', 'operador@wms.com', 1, 1, '2025-10-05 18:49:06')
ON DUPLICATE KEY UPDATE `nombre` = VALUES(`nombre`), `email` = VALUES(`email`);

-- -----------------------------------------------------------------------------
-- Semillas: configuracion
-- -----------------------------------------------------------------------------
INSERT INTO `configuracion` (`clave`, `valor`) VALUES
('nombre_empresa', 'MultiStock WMS'),
('ruc', '219876540012'),
('direccion', 'Av. Central 1234, Parque Industrial'),
('telefono', '+598 2900 0000'),
('email', 'info@multistock.com'),
('sitio_web', 'https://multistock.com'),
('logo_path', 'img/logo.png'),
('api_token_1', 'e93bf07498c0dcbfceb68e98622f98e6ad1c8d506ab1d70e4e5e4952565c7da4'),
('api_token_2', 'a1f3c8297b83df39487bcfa0958189c256e451b689a742c3846d8194a085b37e')
ON DUPLICATE KEY UPDATE `valor` = VALUES(`valor`);

-- -----------------------------------------------------------------------------
-- Semillas básicas para pruebas y operación inicial
-- -----------------------------------------------------------------------------
INSERT INTO `categorias` (`id`, `nombre`) VALUES
(1, 'Electrónicos')
ON DUPLICATE KEY UPDATE `nombre` = VALUES(`nombre`);

INSERT INTO `marcas` (`id`, `nombre`) VALUES
(1, 'Verbatim'),
(2, 'Capton'),
(3, 'Salus')
ON DUPLICATE KEY UPDATE `nombre` = VALUES(`nombre`);

INSERT INTO `depositos` (`id`, `nombre`, `ubicacion`, `descripcion`) VALUES
(1, 'Depósito Principal', 'Sector A, Planta Baja', 'Depósito central para almacenamiento general')
ON DUPLICATE KEY UPDATE `nombre` = VALUES(`nombre`);

INSERT INTO `lugares` (`id`, `deposito_id`, `codigo`, `descripcion`) VALUES
(1, 1, 'RACK-01-A', 'Rack 1 Fila A Nivel 1')
ON DUPLICATE KEY UPDATE `codigo` = VALUES(`codigo`);

INSERT INTO `clientes` (`id`, `razon_social`, `ruc`, `tipo`, `nombre_fantasia`, `direccion`, `localidad`, `departamento`, `pais`, `telefono`, `email`, `sitio_web`, `contacto_nombre`, `contacto_telefono`, `contacto_email`, `observaciones`, `foto`) VALUES
(1, 'Distribuidora Central S.A.', '218596660011', 'ambos', 'DistriCentral', 'Calle Principal 123', 'Montevideo', 'Montevideo', 'Uruguay', '29001122', 'contacto@districentral.com', '', '', '', '', '', NULL),
(2, 'Salus S.A.', '2198750012', 'ambos', 'Salus', 'Ruta 8 km 240', 'San Carlos', 'Maldonado', 'Uruguay', '22223556', 'ventas@salus.com.uy', '', '', '', '', '', NULL)
ON DUPLICATE KEY UPDATE `razon_social` = VALUES(`razon_social`);

INSERT INTO `terceros` (`id`, `nombre`, `apellido`, `email`, `celular`, `cliente_id`, `created_at`, `updated_at`) VALUES
('39962825', 'Enrique', 'Bartaburu', 'alfredo@gmail.com', '096223610', 1, '2025-10-06 23:39:23', '2025-10-11 16:11:28')
ON DUPLICATE KEY UPDATE `nombre` = VALUES(`nombre`);

SET foreign_key_checks = 1;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;

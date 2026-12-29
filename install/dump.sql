-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Servidor: 127.0.0.1:3306
-- Tiempo de generación: 03-06-2025 a las 01:07:55
-- Versión del servidor: 9.1.0
-- Versión de PHP: 8.3.14

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Base de datos: `multistock_manager`
--

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `categorias`
--

DROP TABLE IF EXISTS `categorias`;
CREATE TABLE IF NOT EXISTS `categorias` (
  `id` int NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `nombre` (`nombre`)
) ENGINE=MyISAM AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volcado de datos para la tabla `categorias`
--

INSERT INTO `categorias` (`id`, `nombre`) VALUES
(2, 'papas');

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `clientes`
--

DROP TABLE IF EXISTS `clientes`;
CREATE TABLE IF NOT EXISTS `clientes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `razon_social` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ruc` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nombre_fantasia` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `direccion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `localidad` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `departamento` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pais` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sitio_web` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contacto_nombre` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contacto_telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contacto_email` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `observaciones` text COLLATE utf8mb4_unicode_ci,
  `foto` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=MyISAM AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volcado de datos para la tabla `clientes`
--

INSERT INTO `clientes` (`id`, `razon_social`, `ruc`, `tipo`, `nombre_fantasia`, `direccion`, `localidad`, `departamento`, `pais`, `telefono`, `email`, `sitio_web`, `contacto_nombre`, `contacto_telefono`, `contacto_email`, `observaciones`, `foto`) VALUES
(2, 'MultiserviciosUY SAS', '2189011222', 'ambos', 'deleden', 'susviela guarch 3167', 'Montevideo', '', 'Uruguay', '097479450', 'alfredobartaburu@gmail.com', '', 'alfredo', '097479450', 'deledengroupsas@gmail.com', '', 'cliente_2.png'),
(3, 'pepe', '22211111', 'ambos', 'pepesas', 'Lan Chile Mz 16 Solar 7', 'Ciudad de la costa', '', 'Uruguay', '096223614', 'deledengroupsas@gmail.com', '', '', '', '', '', 'cliente_3.png'),
(4, 'florencia', '21111445566', 'ambos', 'florencia sas', 'Lan Chile Mz 16 Solar 7', 'Montevideo', '', 'Uruguay', '', 'alfredobartaburu@gmail.com', '', '', '', '', '', NULL);

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `depositos`
--

DROP TABLE IF EXISTS `depositos`;
CREATE TABLE IF NOT EXISTS `depositos` (
  `id` int NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ubicacion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `descripcion` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`)
) ENGINE=MyISAM AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volcado de datos para la tabla `depositos`
--

INSERT INTO `depositos` (`id`, `nombre`, `ubicacion`, `descripcion`) VALUES
(2, 'Fondo', 'pasillo A2', 'fondo del pasillo');

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `lugares`
--

DROP TABLE IF EXISTS `lugares`;
CREATE TABLE IF NOT EXISTS `lugares` (
  `id` int NOT NULL AUTO_INCREMENT,
  `deposito_id` int NOT NULL,
  `codigo` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `descripcion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `deposito_id` (`deposito_id`)
) ENGINE=MyISAM AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volcado de datos para la tabla `lugares`
--

INSERT INTO `lugares` (`id`, `deposito_id`, `codigo`, `descripcion`) VALUES
(2, 2, '1', 'Florencias');

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `marcas`
--

DROP TABLE IF EXISTS `marcas`;
CREATE TABLE IF NOT EXISTS `marcas` (
  `id` int NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `nombre` (`nombre`)
) ENGINE=MyISAM AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volcado de datos para la tabla `marcas`
--

INSERT INTO `marcas` (`id`, `nombre`) VALUES
(4, 'Coca cola'),
(5, 'lays'),
(6, 'ancap'),
(7, 'Covulfix'),
(8, 'SanDisk'),
(9, 'huawey');

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `movimientos_stock`
--

DROP TABLE IF EXISTS `movimientos_stock`;
CREATE TABLE IF NOT EXISTS `movimientos_stock` (
  `id` int NOT NULL AUTO_INCREMENT,
  `stock_id` int DEFAULT NULL,
  `tipo` enum('entrada','salida','ajuste','transferencia') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cantidad` decimal(10,3) DEFAULT NULL,
  `fecha_creacion` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `usuario_id` int DEFAULT NULL,
  `fecha` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `observaciones` text COLLATE utf8mb4_unicode_ci,
  `estado` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pendiente',
  `cantidad_revisada` decimal(15,3) DEFAULT NULL,
  `comentario_operario` text COLLATE utf8mb4_unicode_ci,
  `comentario_supervisor` text COLLATE utf8mb4_unicode_ci,
  `fecha_revision_operario` datetime DEFAULT NULL,
  `fecha_aprobacion` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `stock_id` (`stock_id`),
  KEY `usuario_id` (`usuario_id`)
) ENGINE=MyISAM AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volcado de datos para la tabla `movimientos_stock`
--

INSERT INTO `movimientos_stock` (`id`, `stock_id`, `tipo`, `cantidad`, `fecha_creacion`, `usuario_id`, `fecha`, `observaciones`, `estado`, `cantidad_revisada`, `comentario_operario`, `comentario_supervisor`, `fecha_revision_operario`, `fecha_aprobacion`) VALUES
(5, 4, 'entrada', 10.000, '2025-06-02 13:56:35', 1, '2025-06-02 16:56:35', '', 'aprobado', 9.000, 'llego uno roto', 'listo confirmo ingreso', '2025-06-02 18:26:01', '2025-06-02 18:29:03'),
(6, 5, 'entrada', 2.000, '2025-06-02 13:56:59', 1, '2025-06-02 16:56:59', '', 'rechazado', 2.000, 'salio todo ok', '', '2025-06-02 18:27:09', '2025-06-02 18:29:46'),
(7, 3, 'salida', 10.000, '2025-06-02 14:06:39', 1, '2025-06-02 17:06:39', '', 'aprobado', 10.000, 'perfecto', '<br />\r\n<font size=\'1\'><table class=\'xdebug-error xe-deprecated\' dir=\'ltr\' border=\'1\' cellspacing=\'0\' cellpadding=\'1\'>\r\n<tr><th align=\'left\' bgcolor=\'#f57900\' colspan=\"5\"><span style=\'background-color: #cc0000; color: #fce94f; font-size: x-large;\'>( ! )</span> Deprecated: htmlspecialchars(): Passing null to parameter #1 ($string) of type string is deprecated in C:\\wamp64\\www\\stock\\pendientes_supervisor.php on line <i>110</i></th></tr>\r\n<tr><th align=\'left\' bgcolor=\'#e9b96e\' colspan=\'5\'>Call Stack</th></tr>\r\n<tr><th align=\'center\' bgcolor=\'#eeeeec\'>#</th><th align=\'left\' bgcolor=\'#eeeeec\'>Time</th><th align=\'left\' bgcolor=\'#eeeeec\'>Memory</th><th align=\'left\' bgcolor=\'#eeeeec\'>Function</th><th align=\'left\' bgcolor=\'#eeeeec\'>Location</th></tr>\r\n<tr><td bgcolor=\'#eeeeec\' align=\'center\'>1</td><td bgcolor=\'#eeeeec\' align=\'center\'>0.0002</td><td bgcolor=\'#eeeeec\' align=\'right\'>457216</td><td bgcolor=\'#eeeeec\'>{main}(  )</td><td title=\'C:\\wamp64\\www\\stock\\pendientes_supervisor.php\' bgcolor=\'#eeeeec\'>...\\pendientes_supervisor.php<b>:</b>0</td></tr>\r\n<tr><td bgcolor=\'#eeeeec\' align=\'center\'>2</td><td bgcolor=\'#eeeeec\' align=\'center\'>0.0132</td><td bgcolor=\'#eeeeec\' align=\'right\'>636120</td><td bgcolor=\'#eeeeec\'><a href=\'http://www.php.net/function.htmlspecialchars\' target=\'_new\'>htmlspecialchars</a>( <span>$string = </span><span>NULL</span> )</td><td title=\'C:\\wamp64\\www\\stock\\pendientes_supervisor.php\' bgcolor=\'#eeeeec\'>...\\pendientes_supervisor.php<b>:</b>110</td></tr>\r\n</table></font>', '2025-06-02 18:26:55', '2025-06-02 18:29:49'),
(8, 6, 'entrada', 10.000, '2025-06-02 18:24:10', 1, '2025-06-02 21:24:10', 'no deberia funcionar', 'aprobado', 11.000, 'llegaron uno de mas', 'ok perfecto', '2025-06-02 18:26:40', '2025-06-02 18:29:21'),
(9, 7, 'entrada', 2.000, '2025-06-02 18:41:30', 1, '2025-06-02 21:41:30', '', 'aprobado', 2.000, 'ok', '<br />\r\n<font size=\'1\'><table class=\'xdebug-error xe-deprecated\' dir=\'ltr\' border=\'1\' cellspacing=\'0\' cellpadding=\'1\'>\r\n<tr><th align=\'left\' bgcolor=\'#f57900\' colspan=\"5\"><span style=\'background-color: #cc0000; color: #fce94f; font-size: x-large;\'>( ! )</span> Deprecated: htmlspecialchars(): Passing null to parameter #1 ($string) of type string is deprecated in C:\\wamp64\\www\\stock\\pendientes_supervisor.php on line <i>110</i></th></tr>\r\n<tr><th align=\'left\' bgcolor=\'#e9b96e\' colspan=\'5\'>Call Stack</th></tr>\r\n<tr><th align=\'center\' bgcolor=\'#eeeeec\'>#</th><th align=\'left\' bgcolor=\'#eeeeec\'>Time</th><th align=\'left\' bgcolor=\'#eeeeec\'>Memory</th><th align=\'left\' bgcolor=\'#eeeeec\'>Function</th><th align=\'left\' bgcolor=\'#eeeeec\'>Location</th></tr>\r\n<tr><td bgcolor=\'#eeeeec\' align=\'center\'>1</td><td bgcolor=\'#eeeeec\' align=\'center\'>0.0368</td><td bgcolor=\'#eeeeec\' align=\'right\'>465288</td><td bgcolor=\'#eeeeec\'>{main}(  )</td><td title=\'C:\\wamp64\\www\\stock\\pendientes_supervisor.php\' bgcolor=\'#eeeeec\'>...\\pendientes_supervisor.php<b>:</b>0</td></tr>\r\n<tr><td bgcolor=\'#eeeeec\' align=\'center\'>2</td><td bgcolor=\'#eeeeec\' align=\'center\'>0.0633</td><td bgcolor=\'#eeeeec\' align=\'right\'>644064</td><td bgcolor=\'#eeeeec\'><a href=\'http://www.php.net/function.htmlspecialchars\' target=\'_new\'>htmlspecialchars</a>( <span>$string = </span><span>NULL</span> )</td><td title=\'C:\\wamp64\\www\\stock\\pendientes_supervisor.php\' bgcolor=\'#eeeeec\'>...\\pendientes_supervisor.php<b>:</b>110</td></tr>\r\n</table></font>', '2025-06-02 21:31:08', '2025-06-02 21:33:41'),
(10, 5, '', 2.000, '2025-06-02 21:32:30', 1, '2025-06-03 00:32:30', '', 'aprobado', 2.000, '', '<br />\r\n<font size=\'1\'><table class=\'xdebug-error xe-deprecated\' dir=\'ltr\' border=\'1\' cellspacing=\'0\' cellpadding=\'1\'>\r\n<tr><th align=\'left\' bgcolor=\'#f57900\' colspan=\"5\"><span style=\'background-color: #cc0000; color: #fce94f; font-size: x-large;\'>( ! )</span> Deprecated: htmlspecialchars(): Passing null to parameter #1 ($string) of type string is deprecated in C:\\wamp64\\www\\stock\\pendientes_supervisor.php on line <i>110</i></th></tr>\r\n<tr><th align=\'left\' bgcolor=\'#e9b96e\' colspan=\'5\'>Call Stack</th></tr>\r\n<tr><th align=\'center\' bgcolor=\'#eeeeec\'>#</th><th align=\'left\' bgcolor=\'#eeeeec\'>Time</th><th align=\'left\' bgcolor=\'#eeeeec\'>Memory</th><th align=\'left\' bgcolor=\'#eeeeec\'>Function</th><th align=\'left\' bgcolor=\'#eeeeec\'>Location</th></tr>\r\n<tr><td bgcolor=\'#eeeeec\' align=\'center\'>1</td><td bgcolor=\'#eeeeec\' align=\'center\'>0.0004</td><td bgcolor=\'#eeeeec\' align=\'right\'>455832</td><td bgcolor=\'#eeeeec\'>{main}(  )</td><td title=\'C:\\wamp64\\www\\stock\\pendientes_supervisor.php\' bgcolor=\'#eeeeec\'>...\\pendientes_supervisor.php<b>:</b>0</td></tr>\r\n<tr><td bgcolor=\'#eeeeec\' align=\'center\'>2</td><td bgcolor=\'#eeeeec\' align=\'center\'>0.0034</td><td bgcolor=\'#eeeeec\' align=\'right\'>635712</td><td bgcolor=\'#eeeeec\'><a href=\'http://www.php.net/function.htmlspecialchars\' target=\'_new\'>htmlspecialchars</a>( <span>$string = </span><span>NULL</span> )</td><td title=\'C:\\wamp64\\www\\stock\\pendientes_supervisor.php\' bgcolor=\'#eeeeec\'>...\\pendientes_supervisor.php<b>:</b>110</td></tr>\r\n</table></font>', '2025-06-02 21:47:32', '2025-06-02 21:47:57'),
(11, 5, '', 2.000, '2025-06-02 21:32:45', 1, '2025-06-03 00:32:45', '', 'aprobado', 2.000, '', '<br />\r\n<font size=\'1\'><table class=\'xdebug-error xe-deprecated\' dir=\'ltr\' border=\'1\' cellspacing=\'0\' cellpadding=\'1\'>\r\n<tr><th align=\'left\' bgcolor=\'#f57900\' colspan=\"5\"><span style=\'background-color: #cc0000; color: #fce94f; font-size: x-large;\'>( ! )</span> Deprecated: htmlspecialchars(): Passing null to parameter #1 ($string) of type string is deprecated in C:\\wamp64\\www\\stock\\pendientes_supervisor.php on line <i>110</i></th></tr>\r\n<tr><th align=\'left\' bgcolor=\'#e9b96e\' colspan=\'5\'>Call Stack</th></tr>\r\n<tr><th align=\'center\' bgcolor=\'#eeeeec\'>#</th><th align=\'left\' bgcolor=\'#eeeeec\'>Time</th><th align=\'left\' bgcolor=\'#eeeeec\'>Memory</th><th align=\'left\' bgcolor=\'#eeeeec\'>Function</th><th align=\'left\' bgcolor=\'#eeeeec\'>Location</th></tr>\r\n<tr><td bgcolor=\'#eeeeec\' align=\'center\'>1</td><td bgcolor=\'#eeeeec\' align=\'center\'>0.0001</td><td bgcolor=\'#eeeeec\' align=\'right\'>457216</td><td bgcolor=\'#eeeeec\'>{main}(  )</td><td title=\'C:\\wamp64\\www\\stock\\pendientes_supervisor.php\' bgcolor=\'#eeeeec\'>...\\pendientes_supervisor.php<b>:</b>0</td></tr>\r\n<tr><td bgcolor=\'#eeeeec\' align=\'center\'>2</td><td bgcolor=\'#eeeeec\' align=\'center\'>0.0285</td><td bgcolor=\'#eeeeec\' align=\'right\'>636080</td><td bgcolor=\'#eeeeec\'><a href=\'http://www.php.net/function.htmlspecialchars\' target=\'_new\'>htmlspecialchars</a>( <span>$string = </span><span>NULL</span> )</td><td title=\'C:\\wamp64\\www\\stock\\pendientes_supervisor.php\' bgcolor=\'#eeeeec\'>...\\pendientes_supervisor.php<b>:</b>110</td></tr>\r\n</table></font>', '2025-06-02 21:47:35', '2025-06-02 21:47:57');

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `password_resets`
--

DROP TABLE IF EXISTS `password_resets`;
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  `used` tinyint(1) DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_user` (`user_id`)
) ENGINE=MyISAM AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volcado de datos para la tabla `password_resets`
--

INSERT INTO `password_resets` (`id`, `user_id`, `token`, `expires_at`, `created_at`, `used`) VALUES
(1, 2, '07a46c74ece1d755bdf9d43034b2c6ebe486e04e4dab01d9bc67f6d35d4d82b4', '2025-06-02 03:38:36', '2025-06-01 23:38:36', 0);

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `productos`
--

DROP TABLE IF EXISTS `productos`;
CREATE TABLE IF NOT EXISTS `productos` (
  `id` int NOT NULL AUTO_INCREMENT,
  `codigo` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descripcion` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `categoria_id` int DEFAULT NULL,
  `marca_id` int DEFAULT NULL,
  `categoria` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `marca` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `modelo` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `referencia_fabrica` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `volumen` decimal(10,3) DEFAULT NULL,
  `unidad` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stock_minimo` decimal(10,3) DEFAULT NULL,
  `observaciones` text COLLATE utf8mb4_unicode_ci,
  `precio` decimal(15,2) NOT NULL DEFAULT '0.00',
  `cliente_id` int NOT NULL,
  PRIMARY KEY (`id`),
  KEY `categoria_id` (`categoria_id`),
  KEY `marca_id` (`marca_id`),
  KEY `fk_productos_clientes` (`cliente_id`)
) ENGINE=MyISAM AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volcado de datos para la tabla `productos`
--

INSERT INTO `productos` (`id`, `codigo`, `descripcion`, `categoria_id`, `marca_id`, `categoria`, `marca`, `modelo`, `referencia_fabrica`, `volumen`, `unidad`, `stock_minimo`, `observaciones`, `precio`, `cliente_id`) VALUES
(5, 'PRD-00001', 'tanque', NULL, 6, NULL, NULL, '200 litros', '09993222', 200.000, '1', 1.000, 'Tanque aceite pruebas', 5000.00, 2),
(6, 'PRD-00006', 'Covulfix R Adhesivo Universal', NULL, 7, NULL, NULL, 'Covulfix', '90021111', 1.000, '1', 1.000, '', 8520.00, 3),
(7, 'PRD-00007', 'SSDx110', NULL, 8, NULL, NULL, 'SD6SB1M-128G', 'SD6SB1M-128G', 0.000, '1', 1.000, 'disco ssd sandisk', 234.00, 2),
(11, 'PRD-00011', 'y 9 2019 prime', NULL, 9, NULL, NULL, 'y9', 'china', 0.100, 'm3', 1.000, '', 342.00, 2);

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `roles`
--

DROP TABLE IF EXISTS `roles`;
CREATE TABLE IF NOT EXISTS `roles` (
  `id` int NOT NULL AUTO_INCREMENT,
  `nombre` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=MyISAM AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volcado de datos para la tabla `roles`
--

INSERT INTO `roles` (`id`, `nombre`) VALUES
(1, 'admin'),
(2, 'operador'),
(3, 'consulta');

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `stock`
--

DROP TABLE IF EXISTS `stock`;
CREATE TABLE IF NOT EXISTS `stock` (
  `id` int NOT NULL AUTO_INCREMENT,
  `producto_id` int NOT NULL,
  `cliente_id` int NOT NULL,
  `lugar_id` int NOT NULL,
  `cantidad` decimal(10,3) NOT NULL,
  `fecha_ingreso` date NOT NULL,
  `fecha_vencimiento` date DEFAULT NULL,
  `lote` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_stock_producto` (`producto_id`),
  KEY `idx_stock_cliente` (`cliente_id`),
  KEY `idx_stock_lugar` (`lugar_id`),
  KEY `idx_stock_fechas` (`fecha_ingreso`,`fecha_vencimiento`)
) ENGINE=MyISAM AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volcado de datos para la tabla `stock`
--

INSERT INTO `stock` (`id`, `producto_id`, `cliente_id`, `lugar_id`, `cantidad`, `fecha_ingreso`, `fecha_vencimiento`, `lote`, `created_at`) VALUES
(3, 5, 2, 2, 0.000, '2025-06-02', '2025-06-20', '1', '2025-06-02 16:47:55'),
(4, 5, 2, 2, 10.000, '2025-06-02', '2025-06-20', '1', '2025-06-02 16:56:35'),
(5, 5, 2, 2, -2.000, '2025-06-02', '2025-06-25', '2233', '2025-06-02 16:56:59'),
(6, 6, 3, 2, 10.000, '2025-06-02', '2025-06-30', '2', '2025-06-02 21:24:10'),
(7, 6, 3, 2, 2.000, '2025-06-02', '2025-06-09', '1111', '2025-06-02 21:41:30');

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `usuarios`
--

DROP TABLE IF EXISTS `usuarios`;
CREATE TABLE IF NOT EXISTS `usuarios` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rol_id` int DEFAULT NULL,
  `activo` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  KEY `rol_id` (`rol_id`)
) ENGINE=MyISAM AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volcado de datos para la tabla `usuarios`
--

INSERT INTO `usuarios` (`id`, `username`, `password_hash`, `nombre`, `email`, `rol_id`, `activo`, `created_at`) VALUES
(1, 'admin', '$2y$10$Mz3C8a4BEvNEBKkHn9ziwe/9k6IgXEfq8zlpSWnTdrXpppiyvCmge', 'Administrador', 'admin@demo.com', 1, 1, '2025-06-01 23:32:08'),
(2, 'usuario', '$2y$10$3OJClNctQP3yqX5U4IBds.mTJzbnhKuGScJaKh8hIhMxVE5R9Unjq', 'usuario', 'alfredobartaburu@gmail.com', 2, 1, '2025-06-02 02:05:36');
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;

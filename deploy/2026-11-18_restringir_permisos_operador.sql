-- ============================================================
-- WMS MultiStock Manager — Restringir permisos del rol Operador
-- Fecha: 2026-11-18
--
-- Deja al Operador solamente su circuito de trabajo:
--   revisar entradas/salidas, consultar stock y contar inventario.
--
-- Quita permisos de reportes, edición de maestros y eliminación
-- definitiva de movimientos.
--
-- Idempotente: se puede ejecutar varias veces sin error.
-- No borra ni modifica datos de stock, pedidos ni usuarios.
--
-- IMPORTANTE: los permisos se cachean en la sesión. Después de
-- ejecutar este script, cada operador debe cerrar sesión y volver
-- a entrar para que se apliquen.
-- ============================================================

-- ------------------------------------------------------------
-- 0) ANTES: permisos actuales del rol Operador (referencia)
-- ------------------------------------------------------------
SELECT p.clave AS permiso_actual
FROM rol_permisos rp
JOIN roles r    ON r.id = rp.rol_id
JOIN permisos p ON p.id = rp.permiso_id
WHERE LOWER(r.nombre) = 'operador'
ORDER BY p.clave;

-- ------------------------------------------------------------
-- 1) Quitar los permisos que no corresponden al operador
-- ------------------------------------------------------------
DELETE rp
FROM rol_permisos rp
JOIN roles r    ON r.id = rp.rol_id
JOIN permisos p ON p.id = rp.permiso_id
WHERE LOWER(r.nombre) = 'operador'
  AND p.clave IN (
      'reportes.ver',
      'reportes.exportar',
      'reportes.mayores.ver',
      'productos.editar',
      'agencias.crear',
      'terceros.crear',
      'terceros.editar',
      'stock.movimientos.eliminar'
  );

-- ------------------------------------------------------------
-- 2) Quitar concesiones individuales de esos permisos
--    (si algún usuario con rol Operador las tenía asignadas
--     a mano, seguiría teniendo acceso sin este paso)
-- ------------------------------------------------------------
DELETE up
FROM usuario_permisos up
JOIN usuarios u ON u.id = up.usuario_id
JOIN roles r    ON r.id = u.rol_id
JOIN permisos p ON p.id = up.permiso_id
WHERE LOWER(r.nombre) = 'operador'
  AND up.concedido = 1
  AND p.clave IN (
      'reportes.ver',
      'reportes.exportar',
      'reportes.mayores.ver',
      'productos.editar',
      'agencias.crear',
      'terceros.crear',
      'terceros.editar',
      'stock.movimientos.eliminar'
  );

-- ------------------------------------------------------------
-- 3) DESPUÉS: deben quedar exactamente estos 13 permisos
-- ------------------------------------------------------------
SELECT p.clave AS permiso_restante
FROM rol_permisos rp
JOIN roles r    ON r.id = rp.rol_id
JOIN permisos p ON p.id = rp.permiso_id
WHERE LOWER(r.nombre) = 'operador'
ORDER BY p.clave;

-- Resultado esperado:
--   agencias.ver
--   clientes.ver
--   productos.ver
--   remitos.crear
--   remitos.etiqueta.ver
--   remitos.ver
--   stock.entrada.crear
--   stock.movimientos.cancelar
--   stock.pendientes.ver
--   stock.revision.operario
--   stock.salida.crear
--   stock.ver
--   terceros.ver

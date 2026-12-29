-- ============================================================
-- WMS — Rollback: restaurar permisos originales del rol Operador
-- Fecha: 2026-11-18
--
-- Revierte 2026-11-18_restringir_permisos_operador.sql.
-- Idempotente. No restaura concesiones individuales por usuario
-- (solo los permisos del rol).
--
-- Después de ejecutarlo, cada operador debe cerrar sesión y
-- volver a entrar para que se apliquen los cambios.
-- ============================================================

INSERT IGNORE INTO rol_permisos (rol_id, permiso_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permisos p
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

-- Verificación: el Operador vuelve a tener 21 permisos
SELECT COUNT(*) AS permisos_operador
FROM rol_permisos rp
JOIN roles r ON r.id = rp.rol_id
WHERE LOWER(r.nombre) = 'operador';

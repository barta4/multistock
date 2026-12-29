-- WMS — Restringir permisos del rol Operador (versión de una línea por consulta)
-- Fecha: 2026-11-18
-- Ejecutar cada línea por separado en phpMyAdmin (pestaña SQL).
-- Idempotente. Después: cerrar sesión y volver a entrar.

-- 1) ANTES: debería devolver 21 filas
SELECT p.clave FROM rol_permisos rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id WHERE LOWER(r.nombre)='operador' ORDER BY p.clave;

-- 2) Quitar permisos fuera del circuito del operador (8 filas la primera vez)
DELETE rp FROM rol_permisos rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id WHERE LOWER(r.nombre)='operador' AND p.clave IN ('reportes.ver','reportes.exportar','reportes.mayores.ver','productos.editar','agencias.crear','terceros.crear','terceros.editar','stock.movimientos.eliminar');

-- 3) Quitar concesiones individuales de esos permisos (normalmente 0 filas)
DELETE up FROM usuario_permisos up JOIN usuarios u ON u.id=up.usuario_id JOIN roles r ON r.id=u.rol_id JOIN permisos p ON p.id=up.permiso_id WHERE LOWER(r.nombre)='operador' AND up.concedido=1 AND p.clave IN ('reportes.ver','reportes.exportar','reportes.mayores.ver','productos.editar','agencias.crear','terceros.crear','terceros.editar','stock.movimientos.eliminar');

-- 4) DESPUÉS: debería devolver 13 filas
SELECT p.clave FROM rol_permisos rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id WHERE LOWER(r.nombre)='operador' ORDER BY p.clave;

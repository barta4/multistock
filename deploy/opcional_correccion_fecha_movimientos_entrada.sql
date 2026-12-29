-- ============================================================================
-- OPCIONAL: alinear la fecha de los movimientos de entrada con fecha_ingreso
-- Fecha: 2026-11-19
--
-- A partir de esta versión, las entradas nuevas guardan en
-- movimientos_stock.fecha la fecha de ingreso (a las 12:00), para que los
-- reportes "stock a una fecha" y "mayores" coincidan con la realidad física.
--
-- Este script corrige solo los movimientos de entrada APROBADOS que quedaron
-- con la fecha de carga. NO toca stock, cantidades ni estados.
--
-- ¡Hacer backup y revisar la vista previa antes de ejecutar el UPDATE!
-- ============================================================================

-- 1) Vista previa: movimientos que se corregirían
SELECT
    m.id,
    m.producto_id,
    m.lote,
    m.fecha            AS fecha_movimiento_actual,
    m.fecha_ingreso    AS fecha_que_deberia_tener,
    m.fecha_aprobacion,
    m.stock_id
FROM movimientos_stock m
WHERE m.tipo = 'entrada'
  AND m.estado = 'aprobado'
  AND m.fecha_ingreso IS NOT NULL
  AND (m.fecha IS NULL OR DATE(m.fecha) <> m.fecha_ingreso)
ORDER BY m.id;

-- 2) Corrección (descomentar y ejecutar solo si la vista previa es correcta)
-- START TRANSACTION;
--
-- UPDATE movimientos_stock
-- SET fecha = CONCAT(fecha_ingreso, ' 12:00:00')
-- WHERE tipo = 'entrada'
--   AND estado = 'aprobado'
--   AND fecha_ingreso IS NOT NULL
--   AND (fecha IS NULL OR DATE(fecha) <> fecha_ingreso);
--
-- COMMIT;

-- 3) Verificación: no deben quedar entradas aprobadas con fecha distinta
SELECT COUNT(*) AS entradas_desalineadas
FROM movimientos_stock
WHERE tipo = 'entrada'
  AND estado = 'aprobado'
  AND fecha_ingreso IS NOT NULL
  AND (fecha IS NULL OR DATE(fecha) <> fecha_ingreso);

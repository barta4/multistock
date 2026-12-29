-- ============================================================================
-- OPCIONAL: corrección de datos históricos de fecha de ingreso en stock
--
-- La migración de esquema NO corrige datos. Este script corrige los lotes que
-- quedaron con la fecha de aprobación en lugar de la fecha cargada en la entrada.
--
-- Criterio (mismo que se usó en desarrollo):
--   - stock.fecha_ingreso es POSTERIOR a la primera entrada del lote
--   - stock.fecha_ingreso coincide con una fecha de aprobación
--   (así se excluyen overrides manuales del supervisor y fechas futuras)
--
-- ¡Revisar el SELECT y hacer backup antes de ejecutar el UPDATE!
-- ============================================================================

-- 1) Vista previa de lo que se corregiría
SELECT
    s.id                AS stock_id,
    s.lote,
    s.cantidad,
    s.fecha_ingreso     AS fecha_stock_actual,
    x.fecha_entrada     AS fecha_que_deberia_tener,
    x.mov_id
FROM stock s
JOIN (
    SELECT stock_id,
           MIN(fecha_ingreso) AS fecha_entrada,
           SUBSTRING_INDEX(GROUP_CONCAT(id ORDER BY id), ',', 1) AS mov_id
    FROM movimientos_stock
    WHERE tipo = 'entrada'
      AND estado = 'aprobado'
      AND fecha_ingreso IS NOT NULL
      AND stock_id IS NOT NULL
    GROUP BY stock_id
) x ON x.stock_id = s.id
WHERE s.fecha_ingreso > x.fecha_entrada
  AND EXISTS (
      SELECT 1
      FROM movimientos_stock mm
      WHERE mm.stock_id = s.id
        AND mm.fecha_aprobacion IS NOT NULL
        AND DATE(mm.fecha_aprobacion) = s.fecha_ingreso
  )
ORDER BY s.id;

-- 2) Corrección (ejecutar solo si la vista previa es correcta)
-- START TRANSACTION;
-- UPDATE stock s
-- JOIN (
--     SELECT stock_id, MIN(fecha_ingreso) AS f
--     FROM movimientos_stock
--     WHERE tipo = 'entrada'
--       AND estado = 'aprobado'
--       AND fecha_ingreso IS NOT NULL
--       AND stock_id IS NOT NULL
--     GROUP BY stock_id
-- ) x ON x.stock_id = s.id
-- SET s.fecha_ingreso = x.f
-- WHERE s.fecha_ingreso > x.f
--   AND EXISTS (
--       SELECT 1
--       FROM movimientos_stock mm
--       WHERE mm.stock_id = s.id
--         AND mm.fecha_aprobacion IS NOT NULL
--         AND DATE(mm.fecha_aprobacion) = s.fecha_ingreso
--   );
-- COMMIT;

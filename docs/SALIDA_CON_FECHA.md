# Salidas con fecha y control de ingreso de lotes

**Sistema:** WMS MultiStock Manager
**Fecha:** 19/11/2026

## Qué cambió

Antes, una salida quedaba registrada con la fecha y hora de carga y podía
consumir cualquier lote con stock, sin importar cuándo había ingresado.

Ahora:

1. La salida tiene una **fecha obligatoria** (hoy o anterior).
2. Solo se usan lotes cuyo **`fecha_ingreso`** sea **anterior o igual** a la
   fecha de salida.
3. Esa fecha se guarda en `movimientos_stock.fecha` (a las 12:00) y en la
   emisión del remito.
4. La regla se aplica en todos los circuitos:
   - Salida general (`stock/salida.php`).
   - Salida del operador (`operador/Salida.php`).
   - API (`retirar_stock`).
   - Importador de pedidos (fecha del pedido).
   - Asignación de backorders (hereda la fecha original).

## Cómo usarlo

### Salida general (Admin / Supervisor)

1. Ir a **Operaciones → Nueva Salida**.
2. Completar **Cliente**, **Fecha de Salida** y **Lugar**.
3. La fecha viene con hoy; se puede cambiar por una anterior.
4. Agregar productos: el stock disponible que muestra la pantalla ya está
   filtrado por esa fecha.
5. Guardar. El remito y los movimientos quedan con la fecha elegida.

### Salida del operador

1. **Panel de Operador → Salida de Stock**.
2. Elegir **Ubicación**, **Fecha de Salida** y destinatario.
3. El stock disponible se recalcula al cambiar la fecha.
4. Registrar. Queda pendiente de aprobación con la fecha indicada.

### API

```json
{
  "tool": "retirar_stock",
  "producto": "ZZTEST Producto Uno",
  "cliente": "ZZTEST Cliente SA",
  "cantidad": 3,
  "fecha": "2026-06-12",
  "crear_remito": true
}
```

`fecha` es opcional (por defecto hoy), formato `YYYY-MM-DD`.

### Importador de pedidos

Se usa la **fecha del pedido** del archivo. Los pedidos se asignan en orden
cronológico y no pueden consumir lotes ingresados después de su fecha.

## Reglas y resultados

| Situación | Resultado |
|---|---|
| Fecha de salida válida y stock disponible | Se crea la salida con esa fecha |
| No hay stock *a esa fecha* (salida general) | Se genera **backorder** por la diferencia |
| No hay stock *a esa fecha* (operador / API) | Error de stock insuficiente |
| Se fuerza un lote que ingresó después | Se rechaza con el detalle de la fecha de ingreso |
| Fecha futura | Se rechaza: “La fecha de salida no puede ser futura.” |
| Fecha vacía o inválida | Se rechaza |
| Backorder asignado después | El nuevo movimiento hereda la fecha del backorder |

## Reportes

- **Movimientos** y **Mayores** usan `movimientos_stock.fecha`, por lo que la
  salida aparece en la fecha elegida.
- **Stock a una fecha** también usa esa fecha.
- Las entradas nuevas guardan su fecha de negocio = `fecha_ingreso` (12:00).

## Datos históricos

Las entradas viejas pueden tener la fecha de carga en lugar de la fecha de
ingreso. Para alinearlas hay un script opcional:

```
deploy/opcional_correccion_fecha_movimientos_entrada.sql
```

Revisar la vista previa y hacer backup antes de ejecutar el `UPDATE`.

## Limitaciones a tener en cuenta

1. **Lotes fusionados:** si dos entradas usan el mismo código de lote, el
   sistema mantiene un solo registro de `stock` con la **primera** fecha de
   ingreso. La validación es por lote, no por partida física. Si se necesita
   trazabilidad por partida, habría que modelar lotes separados por ingreso.
2. **Saldo cronológico:** la regla valida el ingreso del lote, no que la suma
   histórica de salidas con fecha ≤ D no supere las entradas con fecha ≤ D.
   El control actual de disponibilidad (stock actual menos reservas) sigue
   siendo conservador y evita sobreventa.
3. **Fecha futura:** no se permiten salidas futuras. Si en el futuro se
   necesita programar despachos, habría que agregar un estado de “programado”.

## Pruebas

Cubierto por la suite completa:

```
Ran 248 tests
RESULTADO: 248 tests | OK: 248 | fallos: 0
```

Casos nuevos:

- `test_salida_guarda_fecha_elegida`
- `test_salida_antes_del_ingreso_genera_backorder`
- `test_salida_lote_especifico_anterior_al_ingreso_rechazada`
- `test_salida_fecha_futura_rechazada`
- `test_stock_disponible_ajax_filtra_por_fecha`
- `test_backorder_no_usa_lote_ingresado_despues_de_su_fecha`
- `test_salida_operador_respeta_fecha_de_ingreso`
- `test_retirar_stock_respeta_fecha_de_ingreso_del_lote`
- `test_retirar_stock_rechaza_fecha_futura`
- `test_pedido_anterior_al_ingreso_no_asigna_ese_lote`
- `test_dos_pedidos_no_sobresaturan_el_mismo_lote`
- `test_movimiento_de_entrada_usa_fecha_de_ingreso`

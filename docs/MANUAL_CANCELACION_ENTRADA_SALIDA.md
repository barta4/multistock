# Manual: cómo anular (cancelar) una entrada o salida

**Sistema:** WMS MultiStock Manager
**Última revisión:** 19/11/2026
**Alcance:** anulación de operaciones de stock pendientes o revisadas (todavía no aprobadas)

---

## Índice

1. [Qué significa anular](#1-qué-significa-anular)
2. [Estados de una operación](#2-estados-de-una-operación)
3. [Quién puede anular](#3-quién-puede-anular)
4. [Antes de anular: checklist](#4-antes-de-anular-checklist)
5. [Procedimiento A — Operador (operación pendiente)](#5-procedimiento-a--operador-operación-pendiente)
6. [Procedimiento B — Supervisor o Admin (operación ya revisada)](#6-procedimiento-b--supervisor-o-admin-operación-ya-revisada)
7. [Procedimiento C — Desde Gestión de Remitos](#7-procedimiento-c--desde-gestión-de-remitos)
8. [Qué pasa internamente al anular](#8-qué-pasa-internamente-al-anular)
9. [Diferencia entre entrada y salida](#9-diferencia-entre-entrada-y-salida)
10. [Casos especiales y mensajes](#10-casos-especiales-y-mensajes)
11. [Cómo verificar que quedó bien](#11-cómo-verificar-que-quedó-bien)
12. [Anular no es lo mismo que rechazar ni eliminar](#12-anular-no-es-lo-mismo-que-rechazar-ni-eliminar)
13. [Preguntas frecuentes](#13-preguntas-frecuentes)
14. [Hallazgos de la revisión técnica](#14-hallazgos-de-la-revisión-técnica)

---

## 1. Qué significa anular

Anular es **cancelar definitivamente** una operación de stock que todavía no impactó
en el stock físico:

- La operación deja de estar pendiente.
- Se libera el stock que estaba reservado (en las salidas).
- El remito asociado queda **anulado**.
- Queda registrado **quién** anuló, **cuándo** y **por qué** (auditoría + comentarios).
- **No se borra nada**: el movimiento y el remito quedan en el historial.

> Una operación **ya aprobada** no se puede anular. Si el stock físico ya se
> descontó o ingresó, hay que corregirlo con un ajuste de inventario.

---

## 2. Estados de una operación

```
                    (se crea)
                       │
                       ▼
                  ┌───────────┐   el operario revisa   ┌────────────────────┐
                  │ pendiente │ ─────────────────────► │ revisado_operario  │
                  └───────────┘                        └────────────────────┘
                       │                                   │            │
              anular   │                       aprobar     │            │ anular
                       ▼                                   ▼            ▼
                  ┌───────────┐                     ┌───────────┐  ┌───────────┐
                  │ rechazado │                     │ aprobado  │  │ rechazado │
                  └───────────┘                     └───────────┘  └───────────┘
                   (anulada)                        (stock real)     (anulada)
```

| Estado | Significado | ¿Se puede anular? |
|---|---|---|
| `pendiente` | Esperando revisión del operario | **Sí** |
| `revisado_operario` | Revisada, esperando aprobación del supervisor | **Sí** |
| `aprobado` | Ya impactó en el stock físico | **No** |
| `rechazado` | Anulada, o devuelta por el supervisor para corregir | Ya está fuera del circuito |
| `anulado` | Solo se usa en backorders cumplidos | No aplica |

> **Importante:** en la base, una operación anulada queda con estado `rechazado`
> y un comentario que empieza con `[ANULADO dd/mm/aaaa hh:mm por Usuario]: motivo`.

---

## 3. Quién puede anular

| Rol | ¿Puede anular? | Dónde |
|---|---|---|
| **Operador** | Sí, operaciones `pendiente` | Revisión de la operación |
| **Supervisor** | Sí, operaciones `pendiente` y `revisado_operario` | Revisión o Pendientes de Aprobación |
| **Admin** | Sí, cualquier operación no aprobada | Revisión o Pendientes de Aprobación |
| **Consulta** | **No** | — |

Además, para anular desde **Gestión de Remitos** se necesita el permiso
`remitos.crear` (Operador, Supervisor y Admin lo tienen).

Permisos que intervienen en el circuito:

- `stock.revision.operario` → entrar a la pantalla de revisión.
- `stock.revision.supervisor` → entrar a Pendientes de Aprobación.
- `stock.movimientos.cancelar` → habilitar el botón de anulación.
- `stock.movimientos.eliminar` → **eliminar físicamente** (solo Admin).

---

## 4. Antes de anular: checklist

1. Confirmá que la operación **no está aprobada** (si lo está, no se puede anular).
2. Verificá el **ID de grupo** de la operación (`20261119_...`).
3. Tené a mano el **motivo** (obligatorio): cliente canceló, mercadería dañada,
   no ingresó, error de carga, etc.
4. Si hay un remito impreso o entregado, avisá al sector que corresponde:
   el remito quedará anulado en el sistema.
5. Si la operación tenía varias líneas, se anula **toda la operación**, no una línea suelta.

---

## 5. Procedimiento A — Operador (operación pendiente)

1. Ingresá al **Panel de Operador**.
2. Tocá **Revisar Entradas** o **Revisar Salidas** según corresponda.
3. Abrí la operación pendiente (se entra a la pantalla de revisión).
4. Revisá el detalle: producto, lote, cantidad, cliente y remito.
5. Tocá el botón rojo **Anular Operación** (si es un movimiento individual:
   **Anular Movimiento**).
6. En la ventana de confirmación, escribí el **Motivo de la Anulación**
   (mínimo 4 caracteres). Ejemplo:
   `Mercadería rechazada en puerta: embalaje roto`.
7. Tocá **Confirmar Anulación**.
8. Volvés al panel con el mensaje:
   **“¡Operación anulada correctamente! El remito quedó anulado y, si era una
   salida, el stock reservado volvió a estar disponible.”**

> Si la operación ya fue revisada y está esperando al supervisor, el operador
> **no la ve** en su pantalla de revisión: el sistema responde
> *“Movimiento(s) no encontrado(s) o ya han sido revisados.”*
> En ese caso la anulación la hace el supervisor (Procedimiento B).

### Atajo: anular dejando todas las cantidades en 0

En la revisión, si ponés **todas las cantidades revisadas en 0** y confirmás,
el sistema interpreta que no se entregó nada y ofrece anular la operación
completa. Es equivalente a una anulación, pero el motivo se arma con el
comentario que hayas escrito.

---

## 6. Procedimiento B — Supervisor o Admin (operación ya revisada)

1. En el menú superior: **Operaciones → Pendientes de Aprobación**.
2. Ubicá la operación (estado `revisado_operario`).
3. Escribí el **Comentario / Resolución del Supervisor** con el motivo.
   Si lo dejás vacío, el sistema guarda “Anulación definitiva por Supervisor”.
4. Tocá el botón rojo **Anular**.
5. Confirmá el diálogo:
   *“¿Confirma la ANULACIÓN DEFINITIVA de esta operación? Se cancelará el
   remito y se liberará el stock reservado.”*
6. Volvés a la lista con el mensaje:
   **“¡Operación anulada con éxito! La operación fue cancelada y el stock
   reservado ha sido liberado.”**

> En esta pantalla solo aparecen operaciones en estado `revisado_operario`.
> Si la operación está `aprobado`, no se lista y el sistema responde
> *“La operación no existe o ya fue procesada anteriormente.”*

---

## 7. Procedimiento C — Desde Gestión de Remitos

Requiere permiso `remitos.crear`.

1. Menú: **Operaciones → Gestión de Remitos**.
2. Buscá el remito por número, cliente o grupo.
3. En la columna **Estado**, abrí el desplegable y elegí
   **Marcar como Anulado**.
4. El sistema:
   - anula el remito,
   - localiza el grupo de operación asociado,
   - ejecuta la misma anulación de stock (libera reserva),
   - registra la auditoría.
5. Mensaje: **“Remito ... ANULADO correctamente y reserva de stock cancelada.”**

### Remito sin grupo de operación

Si el remito no tiene `grupo_operacion` (remito manual), solo se marca como
anulado; no hay stock ni movimientos que tocar.

### Remito de una operación aprobada

El sistema **no** deja anularlo:

> “No se puede anular una operación que ya contiene movimientos aprobados en el
> stock físico.”

El remito queda como estaba (`emitido` o `entregado`) y el stock no cambia.

---

## 8. Qué pasa internamente al anular

La anulación la ejecuta una única función (`cancelar_operacion_stock`) y es
**atómica** (todo o nada):

1. **Valida** que haya motivo y que la operación exista.
2. **Bloquea** si algún movimiento del grupo está `aprobado`.
3. **Marca los movimientos** del grupo como `rechazado`,
   `cantidad_revisada = 0`, y guarda en los comentarios:
   `[ANULADO 19/11/2026 17:30 por Juan Pérez]: motivo`.
4. **Anula el/los remitos** del grupo (estado `anulado`) y agrega
   `[ANULADO]: motivo` en las condiciones de entrega.
5. **Registra auditoría** con la acción `OPERACION_STOCK_CANCELADA`
   (incluye grupo, IDs de movimientos y motivo).
6. **Libera la reserva**: como el movimiento deja de estar
   `pendiente`/`revisado_operario`, el cálculo de “disponible” deja de
   descontarlo.

### Cómo se calcula el stock disponible

```
disponible = cantidad del lote
           - suma de salidas/ajustes pendientes o revisados (no aprobados)
```

Al anular una salida, esa suma baja y el disponible **vuelve a subir**.
En una entrada no hay reserva: simplemente se descarta la operación.

---

## 9. Diferencia entre entrada y salida

| Aspecto | Entrada anulada | Salida anulada |
|---|---|---|
| ¿Se modifica `stock.cantidad`? | No (nunca se sumó) | No (nunca se restó) |
| ¿Se libera reserva? | No aplica | **Sí**, vuelve el disponible |
| ¿Se anula el remito? | Sí, si existe | Sí, si existe |
| ¿Queda en el historial? | Sí, como `rechazado` | Sí, como `rechazado` |
| ¿Se puede volver a cargar? | Sí, con otro grupo | Sí, con otro grupo |

---

## 10. Casos especiales y mensajes

| Situación | Resultado / mensaje |
|---|---|
| Motivo vacío | El formulario no envía; el servidor responde “Debes ingresar un motivo obligatorio para anular la operación.” |
| CSRF vencido o token inválido | “Error de validación de seguridad (CSRF token inválido). Por favor reintente.” |
| Operación aprobada (desde remitos) | “No se puede anular una operación que ya contiene movimientos aprobados en el stock físico.” |
| Operación aprobada (desde supervisor) | No aparece en la lista: “La operación no existe o ya fue procesada anteriormente.” |
| Operador abre una operación ya revisada | “Movimiento(s) no encontrado(s) o ya han sido revisados.” |
| Otro usuario la procesó primero | “El movimiento #N ya fue procesado por otro operario.” |
| Grupo con líneas en distintos estados | Se anula el grupo completo; si **alguna** línea está aprobada, se bloquea todo. |
| Cantidades en 0 al confirmar revisión | Se ofrece anular la operación completa (con el comentario como motivo). |

---

## 11. Cómo verificar que quedó bien

### En pantalla

1. **Reportes → Movimientos**: buscá el grupo o el producto.
   La operación debe figurar como **Rechazado** y en el comentario debe verse
   `[ANULADO ... por Usuario]: motivo`.
2. **Operaciones → Gestión de Remitos**: el remito debe estar **anulado**.
3. **Stock**: en el listado, el **disponible** del lote debe haber vuelto a la
   cantidad física (si era una salida).
4. **Configuración → Log de Auditoría**: debe existir
   `OPERACION_STOCK_CANCELADA` con el motivo.

### Por SQL (phpMyAdmin)

```sql
-- Movimientos del grupo: estado, cantidad revisada y motivo
SELECT id, tipo, estado, cantidad, cantidad_revisada,
       LEFT(comentario_operario, 120)  AS comentario_operario,
       LEFT(comentario_supervisor,120) AS comentario_supervisor
FROM movimientos_stock
WHERE grupo_operacion = 'PEGAR_GRUPO_AQUI';

-- Remito asociado
SELECT numero_remito, estado, LEFT(condiciones_entrega, 150) AS condiciones
FROM remitos
WHERE grupo_operacion = 'PEGAR_GRUPO_AQUI';

-- Auditoría de las últimas anulaciones
SELECT fecha, usuario_id, accion, LEFT(descripcion, 200) AS descripcion
FROM auditoria
WHERE accion = 'OPERACION_STOCK_CANCELADA'
ORDER BY id DESC
LIMIT 10;
```

Resultado esperado en movimientos: `estado = 'rechazado'` y
`cantidad_revisada = 0.000`.

---

## 12. Anular no es lo mismo que rechazar ni eliminar

| Acción | Quién | Qué hace | ¿Se puede deshacer? |
|---|---|---|---|
| **Anular** | Operador / Supervisor / Admin | Cancela la operación, anula remito, libera reserva | No; se debe cargar de nuevo |
| **Rechazar / Devolver** | Supervisor | Vuelve a `pendiente` para que el operario corrija | Sí, vuelve al circuito |
| **Eliminar** | Solo Admin | Borra físicamente movimientos y remitos en borrador/anulado | **No**, es irreversible |

- **Rechazar** no cancela: la operación sigue viva y sigue reservando stock.
- **Eliminar** solo está disponible para Admin, en Pendientes de Aprobación
  (operaciones `revisado_operario`) y en la pantalla de Rechazados.
- La eliminación física deja igual el registro de auditoría
  `OPERACION_STOCK_ELIMINADA`, pero **desaparecen** los movimientos y sus remitos
  en borrador/anulado.

---

## 13. Preguntas frecuentes

**¿Puedo anular una operación ya aprobada?**
No. Ya impactó en el stock. Corregí con un ajuste de inventario (Conteo de
Inventario) y dejá el motivo.

**¿Puedo anular solo un producto de una operación con varios?**
No desde la anulación. Se anula la operación completa. Si solo una línea está
mal, se revisa con cantidad 0 para esa línea y se confirma el resto (eso queda
como una revisión, no como anulación).

**¿Qué pasa si el remito ya se entregó?**
Si la operación está aprobada, no se puede anular. Si todavía no está aprobada,
el remito no debería estar entregado; si lo está por un error, corregí el estado
del remito y luego anulá la operación.

**¿Se avisa a alguien cuando se anula?**
Hoy no se genera una notificación automática; queda el registro en auditoría y
en los comentarios. Avisá por el canal habitual.

**¿El operador puede anular lo que él mismo revisó?**
No desde su pantalla: una vez revisada, la operación pasa al supervisor. La
anulación la hace el supervisor o un admin.

**¿Se puede recuperar una operación anulada?**
No se “des-anula”. Se carga una operación nueva con el mismo cliente, producto
y cantidades.

---

## 14. Hallazgos de la revisión técnica

Durante la revisión del flujo se encontró y corrigió:

1. **Pantalla “Rechazados y ajustes” sin control de permisos ni CSRF**
   (`stock/rechazados_ajuste.php`). Cualquier usuario logueado, incluso
   Consulta, podía eliminar movimientos rechazados por POST directo.
   *Corregido:* exige `stock.pendientes.ver` y valida CSRF en las tres acciones
   (eliminar, ajuste individual, ajuste múltiple). Tests agregados.
2. **Sin confirmación visual para el operador al anular**
   Después de anular, el operador volvía a su panel sin mensaje.
   *Corregido:* el panel muestra los avisos de “revisión registrada” y
   “operación anulada”.

Observaciones pendientes (no modificadas en esta revisión):

3. **Estado `rechazado` para dos situaciones distintas**: anulación y devolución
   del supervisor. En reportes ambas se ven igual; el motivo permite
   distinguirlas, pero convendría un estado `anulado` propio (el ENUM ya lo
   soporta) o un badge diferente.
4. **Pantalla de Rechazados con ajuste directo de stock**: suma/resta
   `stock.cantidad` y además crea un movimiento pendiente que, al aprobarse,
   volvería a impactar. Riesgo de doble conteo. Recomendación: no usar esa
   pantalla para ajustar y corregir el flujo en una próxima iteración.
5. **Sin notificación automática al creador** de la operación cuando se anula.
6. **Grupos con líneas en estados mixtos**: la anulación toma todo el grupo;
   si alguna línea está aprobada, bloquea la operación completa. Es seguro,
   pero puede sorprender al usuario.

---

*Fin del manual.*

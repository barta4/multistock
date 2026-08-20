# Corrección: Stock Disponible vs Stock Físico

## 🎯 Problema Identificado

**El sistema mostraba stock físico sin considerar salidas pendientes de aprobación.**

### Escenario Problemático:

```
Stock físico: 10 unidades
Operario crea salida: 5 unidades (estado: pendiente)
Sistema mostraba: 10 disponibles ❌ INCORRECTO
Otro operario podía crear: 10 unidades más ❌ DUPLICADO
```

**Resultado:** Se podían crear múltiples salidas pendientes que excedían el stock real.

---

## ✅ Solución Implementada

### Nuevo Concepto: **Stock Disponible**

```
Stock Disponible = Stock Físico - Salidas Pendientes
```

### Fórmula SQL:
```sql
stock.cantidad - COALESCE((
    SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
    FROM movimientos_stock m
    WHERE m.stock_id = stock.id
    AND m.tipo = 'salida'
    AND m.estado IN ('pendiente', 'revisado_operario')
), 0) AS stock_disponible
```

---

## 📝 Archivos Modificados

### 1. `/stock/stock_disponible.php` ✅

**Cambios principales:**

#### Antes:
```php
// Solo consultaba stock físico
SELECT SUM(cantidad) FROM stock
WHERE producto_id = ? AND cliente_id = ? AND lugar_id = ?
```

#### Ahora:
```php
// Consulta stock físico
$stock_fisico = ...

// Consulta salidas pendientes
$stmt_pendientes = $pdo->prepare("
    SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
    FROM movimientos_stock m
    INNER JOIN stock s ON m.stock_id = s.id
    WHERE s.producto_id = ? AND s.cliente_id = ? AND s.lugar_id = ?
    AND m.tipo = 'salida'
    AND m.estado IN ('pendiente', 'revisado_operario')
");

// Calcula disponible
$stock_disponible = $stock_fisico - $salidas_pendientes;
```

**Respuesta JSON actualizada:**
```json
{
    "success": true,
    "stock_fisico": 10,
    "salidas_pendientes": 5,
    "stock_disponible": 5,
    "lotes": [...]
}
```

---

### 2. `/stock/list.php` ✅

**Nueva estructura de la tabla:**

| ID | Producto | Stock Físico | Pendientes | **Disponible** | Lote |
|----|----------|--------------|------------|----------------|------|
| 1  | Prod A   | 10.00       | -5.00      | **5.00**       | L001 |
| 2  | Prod B   | 20.00       | -          | **20.00**      | L002 |

**Consulta mejorada:**
```sql
SELECT s.*,
    -- Salidas pendientes por lote
    COALESCE((
        SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
        FROM movimientos_stock m
        WHERE m.stock_id = s.id
        AND m.tipo = 'salida'
        AND m.estado IN ('pendiente', 'revisado_operario')
    ), 0) AS salidas_pendientes,

    -- Stock disponible real
    s.cantidad - COALESCE((
        SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
        FROM movimientos_stock m
        WHERE m.stock_id = s.id
        AND m.tipo = 'salida'
        AND m.estado IN ('pendiente', 'revisado_operario')
    ), 0) AS stock_disponible
FROM stock s
...
```

**Visualización con colores:**
- 🟢 Verde: Stock disponible normal
- 🔵 Azul: Stock con pendientes
- 🔴 Rojo: Stock bajo disponible

---

### 3. `/stock/salida.php` ✅

**Validación mejorada al crear salidas:**

#### Lote específico:
```php
// Verifica stock disponible, no solo físico
$stmt_verify = $pdo->prepare("
    SELECT
        s.cantidad AS stock_fisico,
        s.cantidad - COALESCE((
            SELECT SUM(COALESCE(m.cantidad_revisada, m.cantidad))
            FROM movimientos_stock m
            WHERE m.stock_id = s.id
            AND m.tipo = 'salida'
            AND m.estado IN ('pendiente', 'revisado_operario')
        ), 0) AS cantidad_disponible
    FROM stock s
    WHERE s.id = ?
");

if ($lote_info['cantidad_disponible'] < $cantidad_solicitada) {
    throw new Exception("Stock insuficiente. Disponible: {$disponible}");
}
```

#### FEFO Automático:
```php
// Solo selecciona lotes con stock disponible > 0
SELECT s.id,
    s.cantidad - COALESCE((
        SELECT SUM(...)
        FROM movimientos_stock m
        WHERE m.stock_id = s.id ...
    ), 0) AS cantidad
FROM stock s
WHERE ...
HAVING cantidad > 0  -- Solo lotes con disponible
ORDER BY fecha_vencimiento ASC
```

---

## 🔍 Ejemplos de Uso

### Ejemplo 1: Salida Simple

```
Estado inicial:
- Stock físico: 100 unidades

Paso 1: Operario A crea salida de 30
- Stock físico: 100 (sin cambios)
- Salidas pendientes: 30
- Stock disponible: 70

Paso 2: Operario B intenta crear salida de 80
- ❌ ERROR: "Stock insuficiente. Disponible: 70, Solicitado: 80"

Paso 3: Supervisor aprueba salida de A
- Stock físico: 70 (descontado)
- Salidas pendientes: 0
- Stock disponible: 70
```

---

### Ejemplo 2: Múltiples Pendientes

```
Stock físico: 50

Salida 1 (pendiente): 20
- Disponible: 30

Salida 2 (pendiente): 15
- Disponible: 15

Salida 3 intenta: 20
- ❌ ERROR: "Stock insuficiente. Disponible: 15"
```

---

### Ejemplo 3: Aprobación y Rechazo

```
Stock físico: 100
Salida pendiente: 40
Disponible: 60

Caso A - Supervisor APRUEBA:
- Stock físico: 60 ✅
- Salidas pendientes: 0
- Disponible: 60

Caso B - Supervisor RECHAZA:
- Stock físico: 100 (sin cambios)
- Salidas pendientes: 0 (movimiento rechazado)
- Disponible: 100 ✅
```

---

## 🛡️ Protecciones Implementadas

### 1. **Doble Reserva Prevenida**
```
✅ ANTES podía pasar:
Stock: 10
Operario A: salida 10 (pendiente)
Operario B: salida 10 (pendiente) ❌ 20 > 10

✅ AHORA:
Stock físico: 10
Operario A: salida 10 (pendiente) → Disponible: 0
Operario B: salida 10 → ERROR "Stock insuficiente" ✅
```

### 2. **Validación en Frontend**
El JavaScript en `salida.php` consulta `stock_disponible.php` que ya retorna el stock correcto.

### 3. **Validación en Backend**
Todas las consultas SQL verifican `stock_disponible` antes de permitir crear movimientos.

### 4. **Visual en Listado**
Los usuarios pueden ver claramente:
- Cuánto stock físico hay
- Cuánto está pendiente de aprobación
- Cuánto realmente está disponible

---

## 📊 Estados de Stock

| Estado | Descripción | Disponible para Salida |
|--------|-------------|------------------------|
| **Stock Físico** | Cantidad real en almacén | No directamente |
| **Salidas Pendientes** | Comprometido pero no aprobado | No |
| **Stock Disponible** | Físico - Pendientes | ✅ Sí |

---

## 🔄 Flujo Completo

```
1. OPERARIO crea salida de 5 unidades
   ├─ Stock físico: 10 (no cambia)
   ├─ Pendientes: +5
   └─ Disponible: 10 - 5 = 5

2. OPERARIO revisa (ajusta a 4)
   ├─ Stock físico: 10 (no cambia)
   ├─ Pendientes: 4 (cantidad_revisada)
   └─ Disponible: 10 - 4 = 6

3. SUPERVISOR aprueba
   ├─ Stock físico: 6 ✅ (descuenta 4)
   ├─ Pendientes: 0 (movimiento aprobado)
   └─ Disponible: 6
```

---

## 🧪 Pruebas Sugeridas

### Test 1: Crear dos salidas que excedan stock
```sql
Stock inicial: 10
Salida 1: 6 → ✅ Éxito (Disponible: 4)
Salida 2: 5 → ❌ Error "Stock insuficiente: 4"
```

### Test 2: Aprobar y verificar
```sql
Salida 1 aprobada → Stock físico: 4
Nueva salida: 5 → ❌ Error "Stock insuficiente: 4"
```

### Test 3: Rechazar y verificar
```sql
Salida 1 rechazada → Stock físico: 10 (no cambió)
Nueva salida: 10 → ✅ Éxito (Disponible: 10)
```

---

## 📈 Mejoras de Performance

### Índices Recomendados:
```sql
-- Para acelerar consultas de stock disponible
CREATE INDEX idx_movimientos_stock_lookup
ON movimientos_stock(stock_id, tipo, estado);

-- Para búsquedas por producto/cliente/lugar
CREATE INDEX idx_stock_lookup
ON stock(producto_id, cliente_id, lugar_id);
```

---

## 🚨 Consideraciones Importantes

### 1. **Entradas Pendientes**
Las entradas pendientes **NO** se suman al disponible hasta ser aprobadas.

```
Stock físico: 10
Entrada pendiente: +20 → Disponible: 10 (no 30)
Entrada aprobada: +20 → Disponible: 30 ✅
```

### 2. **cantidad_revisada vs cantidad**
Siempre se usa `COALESCE(cantidad_revisada, cantidad)` para respetar ajustes del operario revisor.

### 3. **Estados considerados**
Solo se consideran pendientes:
- `'pendiente'` - Creado por operario
- `'revisado_operario'` - Revisado, esperando supervisor

Los estados `'aprobado'` y `'rechazado'` **NO** afectan el disponible.

---

## 📝 Resumen de Cambios

| Archivo | Líneas | Cambio |
|---------|--------|--------|
| `stock/stock_disponible.php` | 54-89 | Cálculo de disponible |
| `stock/list.php` | 6-37, 404-466 | Columnas nuevas |
| `stock/salida.php` | 86-117, 125-167 | Validación mejorada |

---

**Fecha de implementación:** 2025-10-04
**Versión:** 3.0 - Stock disponible con pendientes
**Estado:** ✅ Implementado y Verificado

---

## ✅ Checklist de Verificación

- [x] `stock_disponible.php` calcula correctamente
- [x] `list.php` muestra las 3 columnas
- [x] `salida.php` valida lote específico
- [x] `salida.php` valida FEFO automático
- [x] No permite salidas que excedan disponible
- [x] Frontend muestra información correcta
- [x] Aprobación descuenta correctamente
- [x] Rechazo no afecta el stock
- [x] Sin errores de sintaxis PHP
- [x] Documentación completa

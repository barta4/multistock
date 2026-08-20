# Flujo de Movimientos de Stock - WMS

## 📋 Descripción General

El sistema maneja movimientos de stock con un flujo de aprobación en 3 etapas para garantizar control y trazabilidad.

---

## ✅ Flujo Completo de Movimientos

### **Etapa 1: Creación (Operario)**

#### ENTRADA (`stock/entrada.php`)
1. Operario ingresa datos del producto, lote, cantidad, fechas
2. **NO se crea/actualiza el registro en tabla `stock`**
3. Se crea movimiento en `movimientos_stock` con:
   - `estado = 'pendiente'`
   - `tipo = 'entrada'`
   - Datos: producto_id, cliente_id, lugar_id, lote, cantidad, etc.

```sql
INSERT INTO movimientos_stock (...)
VALUES (..., 'pendiente', ...)
```

#### SALIDA (`stock/salida.php`)
1. Operario selecciona producto, lugar, cantidad a retirar
2. **NO se descuenta del stock** (líneas 101-102, 155-156)
3. Se crea movimiento en `movimientos_stock` con:
   - `estado = 'pendiente'`
   - `tipo = 'salida'`
   - `stock_id` = ID del lote del que se retira

```sql
-- ANTES (INCORRECTO):
UPDATE stock SET cantidad = cantidad - ? WHERE id = ?

-- AHORA (CORRECTO):
-- NO se ejecuta ningún UPDATE
-- Solo se crea el movimiento pendiente
```

**Mensaje al operario:**
> "Se registraron X salidas como PENDIENTES DE APROBACIÓN. El stock se descontará cuando un supervisor apruebe los movimientos."

---

### **Etapa 2: Revisión (Operario Revisor)**

**Archivo:** `stock/revision_operario.php`

1. Operario revisor verifica cantidades, lotes, fechas
2. Puede ajustar la cantidad (`cantidad_revisada`)
3. Agrega comentario si es necesario
4. Cambia estado a `revisado_operario`

```sql
UPDATE movimientos_stock
SET estado = 'revisado_operario',
    cantidad_revisada = ?,
    comentario_operario = ?,
    fecha_revision_operario = NOW()
WHERE grupo_operacion = ? AND estado = 'pendiente'
```

**⚠️ IMPORTANTE:**
- Aún NO se toca la tabla `stock`
- El movimiento espera aprobación del supervisor

---

### **Etapa 3: Aprobación Final (Supervisor)**

**Archivo:** `stock/pendientes_supervisor.php`

**AQUÍ es donde se actualiza el stock físico.**

#### Para ENTRADAS:
```php
if ($mov['tipo'] === 'entrada') {
    // Buscar si existe lote
    $stock_existente = ...

    if ($stock_existente) {
        // Sumar a lote existente
        $nueva_cantidad = $stock_existente['cantidad'] + $cantidad_final;
        UPDATE stock SET cantidad = ? WHERE id = ?
    } else {
        // Crear nuevo lote
        INSERT INTO stock (...) VALUES (...)
    }
}
```

#### Para SALIDAS:
```php
elseif ($mov['tipo'] === 'salida') {
    if ($mov['stock_id']) {
        // Descontar del lote específico
        $nueva_cantidad = $stock_actual - $cantidad_final;
        UPDATE stock SET cantidad = ? WHERE id = ?
    }
}
```

#### Para AJUSTES:
```php
elseif ($mov['tipo'] === 'ajuste') {
    if ($mov['stock_id']) {
        // Establecer cantidad exacta
        UPDATE stock SET cantidad = ? WHERE id = ?
    }
}
```

**Finalmente:**
```sql
UPDATE movimientos_stock
SET estado = 'aprobado',
    comentario_supervisor = ?,
    fecha_aprobacion = NOW()
WHERE grupo_operacion = ? AND estado = 'revisado_operario'
```

---

## 🔄 Estados de Movimientos

| Estado | Descripción | Stock Afectado |
|--------|-------------|----------------|
| **pendiente** | Creado por operario, esperando revisión | ❌ NO |
| **revisado_operario** | Revisado por operario, esperando aprobación de supervisor | ❌ NO |
| **aprobado** | Aprobado por supervisor | ✅ SÍ |
| **rechazado** | Rechazado por supervisor | ❌ NO |

---

## 🛡️ Protecciones Implementadas

### 1. **No se descuenta stock prematuramente**
**Problema anterior:**
```php
// ❌ MAL - Descontaba inmediatamente
UPDATE stock SET cantidad = cantidad - ? WHERE id = ?
INSERT INTO movimientos_stock (..., 'pendiente', ...)
```

**Solución actual:**
```php
// ✅ BIEN - Solo crea movimiento pendiente
INSERT INTO movimientos_stock (..., 'pendiente', ...)
// NO se toca la tabla stock
```

### 2. **Validación de stock disponible**
Antes de crear una salida, se verifica que haya stock suficiente:
```php
$stmt_verify->execute([...]);
$lote_info = $stmt_verify->fetch();

if (!$lote_info) {
    throw new Exception("Lote no válido o cantidad insuficiente");
}
```

### 3. **Trazabilidad completa**
Cada movimiento registra:
- Usuario que lo creó
- Usuario que lo revisó (operario)
- Usuario que lo aprobó/rechazó (supervisor)
- Fecha de cada acción
- Comentarios en cada etapa
- Grupo de operación para movimientos relacionados

---

## 📊 Ejemplo Práctico

### Escenario: Salida de 100 unidades

#### 1. Operario crea salida
```
Stock actual: 500 unidades
Acción: Registrar salida de 100
Resultado: Stock sigue en 500 ❌ (pendiente)
Estado: 'pendiente'
```

#### 2. Operario revisor
```
Stock actual: 500 unidades
Acción: Revisar, ajustar a 95 unidades
Resultado: Stock sigue en 500 ❌ (revisado)
Estado: 'revisado_operario'
cantidad_revisada: 95
```

#### 3. Supervisor aprueba
```
Stock actual: 500 unidades
Acción: Aprobar movimiento
Resultado: Stock pasa a 405 ✅ (500 - 95)
Estado: 'aprobado'
```

---

## 🔍 Consultas Útiles

### Ver movimientos pendientes de revisión:
```sql
SELECT * FROM movimientos_stock
WHERE estado = 'pendiente'
ORDER BY fecha_creacion DESC
```

### Ver movimientos pendientes de aprobación:
```sql
SELECT * FROM movimientos_stock
WHERE estado = 'revisado_operario'
ORDER BY fecha_revision_operario DESC
```

### Ver stock real vs movimientos pendientes:
```sql
SELECT
    s.id,
    s.cantidad AS stock_actual,
    SUM(CASE WHEN m.tipo = 'salida' AND m.estado IN ('pendiente', 'revisado_operario')
        THEN m.cantidad ELSE 0 END) AS salidas_pendientes,
    s.cantidad - SUM(CASE WHEN m.tipo = 'salida' AND m.estado IN ('pendiente', 'revisado_operario')
        THEN m.cantidad ELSE 0 END) AS stock_disponible_real
FROM stock s
LEFT JOIN movimientos_stock m ON m.stock_id = s.id
GROUP BY s.id
```

---

## ⚠️ Casos Especiales

### Rechazo de movimiento
Cuando un supervisor **rechaza** un movimiento:
- Estado cambia a `rechazado`
- **NO se toca el stock** (nunca se tocó)
- El movimiento queda registrado para auditoría

### Movimientos agrupados
Los movimientos con el mismo `grupo_operacion` se procesan juntos:
- Todos deben pasar por revisión de operario
- El supervisor aprueba/rechaza el grupo completo
- Si se rechaza uno, se rechazan todos

---

## 📝 Archivos Modificados

### `/stock/salida.php`
- **Líneas 101-102:** Eliminado UPDATE de stock
- **Líneas 155-156:** Eliminado UPDATE de stock
- **Línea 203-204:** Mensaje actualizado

### `/stock/entrada.php`
- Ya estaba correctamente implementado ✅

### `/stock/pendientes_supervisor.php`
- Ya maneja correctamente la actualización de stock ✅

---

**Última actualización:** 2025-10-04
**Versión:** 2.0 - Flujo de aprobación corregido
**Estado:** ✅ Verificado y Documentado

# Lógica de Cálculo - Reporte de Mayores

## 📊 Descripción General

El reporte de mayores calcula el saldo acumulado de productos por cliente a lo largo del tiempo, registrando cada entrada y salida de mercadería.

---

## ✅ Reglas de Cálculo Verificadas

### 1. **ENTRADA** (entrada)
- **Efecto:** SUMA al saldo (+)
- **Columna:** Se muestra en "Entrada" con signo positivo
- **Ejemplos:**
  - Compra a proveedor
  - Recepción de mercadería
  - Devolución de cliente

```php
case 'entrada':
    $entrada = $cantidad_efectiva;
    $saldos[$key] += $cantidad_efectiva;  // SUMA
    break;
```

---

### 2. **SALIDA** (salida)
- **Efecto:** RESTA del saldo (-)
- **Columna:** Se muestra en "Salida" con signo negativo
- **Ejemplos:**
  - Venta a cliente
  - Entrega de mercadería
  - Retiro de stock

```php
case 'salida':
    $salida = $cantidad_efectiva;
    $saldos[$key] -= $cantidad_efectiva;  // RESTA
    break;
```

---

### 3. **AJUSTE** (ajuste)
- **Efecto:** Depende del signo de la cantidad
  - **Positivo:** SUMA al saldo (+) → Se muestra en "Entrada"
  - **Negativo:** RESTA del saldo (-) → Se muestra en "Salida"
- **Ejemplos positivos:**
  - Corrección de inventario (encontrado stock no registrado)
  - Ajuste por error de conteo
- **Ejemplos negativos:**
  - Merma
  - Rotura
  - Producto vencido

```php
case 'ajuste':
    if ($cantidad_efectiva > 0) {
        $entrada = $cantidad_efectiva;
        $saldos[$key] += $cantidad_efectiva;  // SUMA
    } else if ($cantidad_efectiva < 0) {
        $salida = abs($cantidad_efectiva);
        $saldos[$key] += $cantidad_efectiva;  // RESTA (suma un negativo)
    }
    break;
```

---

### 4. **TRANSFERENCIA** (transferencia)
- **Efecto:** RESTA del saldo del lugar origen (-)
- **Columna:** Se muestra en "Salida" con signo negativo
- **Nota:** En el lugar destino se registra como entrada
- **Ejemplos:**
  - Transferencia entre depósitos
  - Traslado entre ubicaciones

```php
case 'transferencia':
    $salida = $cantidad_efectiva;
    $saldos[$key] -= $cantidad_efectiva;  // RESTA
    break;
```

---

## 🧮 Fórmula de Saldo

```
Saldo = Saldo_Anterior + Entradas - Salidas + Ajustes_Positivos - Ajustes_Negativos - Transferencias
```

O simplificado:

```
Saldo_Final = Stock_Inicial + Σ(Entradas) - Σ(Salidas)
```

Donde:
- **Entradas** incluyen: entradas normales + ajustes positivos
- **Salidas** incluyen: salidas normales + ajustes negativos + transferencias

---

## 📝 Ejemplo Completo

### Movimientos:
| Tipo | Cantidad | Entrada | Salida | Saldo |
|------|----------|---------|--------|-------|
| Entrada | 100 | +100 | - | **100** |
| Salida | 30 | - | -30 | **70** |
| Entrada | 50 | +50 | - | **120** |
| Ajuste | +10 | +10 | - | **130** |
| Ajuste | -5 | - | -5 | **125** |
| Salida | 25 | - | -25 | **100** |
| Transferencia | 20 | - | -20 | **80** |
| Entrada | 40 | +40 | - | **120** |

### Cálculo Manual:
```
100 - 30 + 50 + 10 - 5 - 25 - 20 + 40 = 120 ✅
```

### Totales:
- **Total Entradas:** 100 + 50 + 10 + 40 = 200
- **Total Salidas:** 30 + 5 + 25 + 20 = 80
- **Saldo Final:** 200 - 80 = 120 ✅

---

## 🔍 Consideraciones Especiales

### 1. Cantidad Revisada vs Cantidad Original
```php
$cantidad_efectiva = $mov['cantidad_revisada'] ?? $mov['cantidad'];
```
- Si existe `cantidad_revisada`, se usa esa (aprobada por supervisor)
- Si no, se usa `cantidad` original (operario)

### 2. Estados de Movimiento
El reporte incluye movimientos con estado:
- `aprobado`: Movimientos confirmados
- `pendiente`: Movimientos en espera de aprobación

```php
WHERE m.estado IN ('aprobado', 'pendiente')
```

### 3. Cálculo de Volumen
El volumen se calcula multiplicando la cantidad por el volumen unitario:
```php
$volumen_entrada = $cantidad_efectiva * $volumen_unitario;
$volumen_salida = $cantidad_efectiva * $volumen_unitario;
```

### 4. Cálculo de Costo Total / Valor de la Mercadería
El costo del movimiento respeta el signo algebraico:
- **Entradas:** suman valor (`+ ($entrada * $costo_unitario)`)
- **Salidas:** restan valor (`- ($salida * $costo_unitario)`)
- **Fórmula de fila:** `costo_total = ($entrada - $salida) * $costo_unitario`
- **Subtotales y Totales:** suma algebraica neta (refleja el valor real del saldo de mercadería remanente).

### 5. Agrupación por Cliente y Producto
Los saldos se calculan por combinación única de:
```php
$key = $mov['cliente'] . '|' . $mov['producto_descripcion'];
```

---

## ✅ Tests Realizados

### Test 1: Movimientos Básicos
```bash
php -r "require 'test_mayores.php';"
```
**Resultado:** ✅ CORRECTO - Saldo: 120

### Test 2: Ajustes Positivos y Negativos
- Ajuste +10 → Saldo aumenta en 10 ✅
- Ajuste -5 → Saldo disminuye en 5 ✅

### Test 3: Transferencias
- Transferencia 20 → Saldo disminuye en 20 ✅

---

## 🐛 Correcciones Aplicadas

### Fecha: 2025-10-04

**Problema identificado:** Ninguno. La lógica estaba correcta.

**Mejoras aplicadas:**
1. Comentarios más detallados en el código
2. Manejo explícito de ajustes con cantidad cero
3. Documentación completa de la lógica

---

## 📚 Referencias

- Archivo principal: `/home/urufile/wms/reportes/mayores.php`
- Líneas de cálculo: 108-153
- Exportación Excel: `/home/urufile/wms/exports/export_mayores_excel.php`

---

**Última actualización:** 2025-10-04
**Versión:** 2.0
**Estado:** ✅ Verificado y Documentado

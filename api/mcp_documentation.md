# 📚 API MCP - MultiStock Manager

**Versión:** 2.0  
**Fecha:** Junio 2025  
**Autor:** Sistema MultiStock Manager  

## 📋 Índice

1. [Introducción](#introducción)
2. [Autenticación](#autenticación)
3. [Formato de Respuestas](#formato-de-respuestas)
4. [Endpoints de Stock](#endpoints-de-stock)
5. [Endpoints de Maestros](#endpoints-de-maestros)
6. [Endpoints de Terceros](#endpoints-de-terceros)
7. [Endpoints de Remitos](#endpoints-de-remitos)
8. [Endpoints de Movimientos](#endpoints-de-movimientos)
9. [Endpoints de Reportes](#endpoints-de-reportes)
10. [Códigos de Error](#códigos-de-error)
11. [Ejemplos Completos](#ejemplos-completos)

---

## 🎯 Introducción

La **API MCP (MultiStock Control Protocol)** permite la integración externa con el sistema MultiStock Manager para gestionar inventarios, movimientos de stock, terceros, remitos y generar reportes.

### Características principales:
- ✅ **RESTful API** con formato JSON
- ✅ **Autenticación por token** flexible (Bearer, Header, Body, GET)
- ✅ **Gestión completa de stock** (entradas, salidas, ajustes)
- ✅ **Workflow de aprobación** para movimientos
- ✅ **Integración con terceros** y remitos
- ✅ **Reportes en tiempo real**
- ✅ **Sistema de caché** para consultas frecuentes
- ✅ **Trazabilidad completa** de operaciones

### URL Base:
```
https://tu-dominio.com/api/mcp_stock.php
```

---

## 🔐 Autenticación

Todas las peticiones requieren autenticación mediante token Bearer en el header.

### Headers requeridos:
```http
Content-Type: application/json
Authorization: Bearer TU_TOKEN_SECRETO_123
```

### Tokens válidos:
- `TU_TOKEN_SECRETO_123`
- `MULTISTOCK_API_2025`

### Respuesta de error de autenticación:
```json
{
  "error": "Unauthorized",
  "message": "Token inválido"
}
```

---

## 📊 Formato de Respuestas

### Respuesta exitosa:
```json
{
  "ok": true,
  "data": { ... },
  "mensaje": "Operación exitosa"
}
```

### Respuesta de error:
```json
{
  "error": "Descripción del error",
  "code": 400
}
```

### Códigos HTTP utilizados:
- `200` - Éxito
- `400` - Error en la petición
- `401` - No autorizado
- `404` - No encontrado
- `500` - Error interno del servidor

---

## 📦 Endpoints de Stock

### 1. Listar Stock

**Endpoint:** `POST /api/mcp_stock.php`

Lista el stock disponible con filtros opcionales y cálculos en tiempo real.

**Request:**
```json
{
  "tool": "listar_stock",
  "producto": "tanque",           // Opcional
  "cliente": "pepe",              // Opcional
  "lugar": "S-1",                 // Opcional
  "deposito": "Fondo",            // Opcional
  "proximos_a_vencer": 30         // Opcional: días
}
```

**Response:**
```json
{
  "ok": true,
  "stock": [
    {
      "id": 27,
      "producto_codigo": "PRD-00001",
      "producto": "tanque",
      "precio_unitario": 5000.00,
      "volumen_unitario": 200.000,
      "cliente": "pepe",
      "nombre_fantasia": "pepesas",
      "lugar": "S-1",
      "deposito": "Las Marias",
      "lote": "11111",
      "fecha_vencimiento": "2025-06-20",
      "fecha_ingreso": "2025-06-05",
      "cantidad": 11.000,
      "volumen_total": 2200.000,
      "precio_total": 55000.00,
      "stock_real": 8.000
    }
  ],
  "totales": {
    "total_volumen": 2200.000,
    "total_precio": 55000.00,
    "total_items": 1,
    "registros_encontrados": 1
  }
}
```

---

### 2. Retirar Stock

**Endpoint:** `POST /api/mcp_stock.php`

Registra una salida de stock con tercero opcional y generación de remito.

**Request:**
```json
{
  "tool": "retirar_stock",
  "producto": "tanque",
  "cliente": "pepe",
  "cantidad": 5.0,
  "lugar": "S-1",                     // Opcional
  "tercero_id": "12345678",           // Opcional
  "motivo": "Entrega a cliente",
  "usuario_id": 1,                    // Opcional (default: 1)
  "crear_remito": true,               // Opcional
  "condiciones_entrega": "Retira a las 15:00"
}
```

**Response:**
```json
{
  "ok": true,
  "grupo_operacion": "20250607_143052_1_a1b2c3d4",
  "detalle_retiro": [
    {
      "lote_id": 27,
      "lote_original": "11111",
      "fecha_vencimiento_lote": "2025-06-20",
      "cantidad_retirada_de_lote": 5.0
    }
  ],
  "estado": "pendiente",
  "mensaje": "Salida registrada. Requiere aprobación.",
  "remito": "R000003"
}
```

---

### 3. Entrada Stock

**Endpoint:** `POST /api/mcp_stock.php`

Registra una entrada de stock al inventario.

**Request:**
```json
{
  "tool": "entrada_stock",
  "producto": "tanque",
  "cliente": "pepe",
  "cantidad": 10.0,
  "lugar": "S-1",                     // Opcional
  "tercero_id": "12345678",           // Opcional
  "lote": "LOTE2025001",              // Opcional
  "fecha_vencimiento": "2025-12-31",  // Opcional (YYYY-MM-DD)
  "observaciones": "Entrada por compra",
  "usuario_id": 1                     // Opcional
}
```

**Response:**
```json
{
  "ok": true,
  "stock_id": 45,
  "grupo_operacion": "20250607_143125_1_b2c3d4e5",
  "estado": "pendiente",
  "mensaje": "Entrada registrada. Requiere aprobación."
}
```

---

## 👥 Endpoints de Maestros

### 1. Listar Clientes

**Request:**
```json
{
  "tool": "listar_clientes"
}
```

**Response:**
```json
{
  "ok": true,
  "clientes": [
    {
      "id": 2,
      "razon_social": "MultiserviciosUY SAS",
      "nombre_fantasia": "deleden",
      "contacto_nombre": "alfredo",
      "contacto_telefono": "097479450",
      "email": "alfredobartaburu@gmail.com"
    }
  ]
}
```

---

### 2. Listar Productos

**Request:**
```json
{
  "tool": "listar_productos"
}
```

**Response:**
```json
{
  "ok": true,
  "productos": [
    {
      "id": 5,
      "descripcion": "tanque",
      "codigo": "PRD-00001",
      "precio": 5000.00,
      "volumen": 200.000
    }
  ]
}
```

---

## 🧑‍🤝‍🧑 Endpoints de Terceros

### 1. Listar Terceros

**Request:**
```json
{
  "tool": "listar_terceros",
  "cliente": "pepe"    // Opcional: filtrar por cliente
}
```

**Response:**
```json
{
  "ok": true,
  "terceros": [
    {
      "id": "223333",
      "nombre": "Enrique",
      "apellido": "bartaburu",
      "email": "alfredobartaburu@gmail.com",
      "celular": "096223614",
      "cliente_id": 3,
      "cliente": "pepe",
      "created_at": "2025-06-06 00:24:33"
    }
  ]
}
```

---

### 2. Crear Tercero

**Request:**
```json
{
  "tool": "crear_tercero",
  "id": "12345678",
  "nombre": "Juan",
  "apellido": "Pérez",
  "email": "juan@email.com",        // Opcional
  "celular": "099123456",           // Opcional
  "cliente": "pepe"
}
```

**Response:**
```json
{
  "ok": true,
  "mensaje": "Tercero creado exitosamente"
}
```

---

## 📄 Endpoints de Remitos

### 1. Listar Remitos

**Request:**
```json
{
  "tool": "listar_remitos",
  "estado": "borrador",      // Opcional: borrador|emitido|entregado
  "tercero_id": "223333"     // Opcional
}
```

**Response:**
```json
{
  "ok": true,
  "remitos": [
    {
      "id": 1,
      "numero_remito": "R000001",
      "movimiento_id": 59,
      "tercero_id": "223333",
      "fecha_emision": "2025-06-05 21:25:13",
      "condiciones_entrega": "Retira a las 17",
      "estado": "borrador",
      "tercero_nombre": "Enrique",
      "tercero_apellido": "bartaburu",
      "tipo_movimiento": "salida",
      "cantidad_movimiento": 4.000
    }
  ]
}
```

---

### 2. Crear Remito

**Request:**
```json
{
  "tool": "crear_remito",
  "movimiento_id": 59,
  "tercero_id": "223333",              // Opcional
  "condiciones_entrega": "Retira mañana a las 10:00"
}
```

**Response:**
```json
{
  "ok": true,
  "numero_remito": "R000004",
  "mensaje": "Remito creado exitosamente"
}
```

---

## 🔄 Endpoints de Movimientos

### 1. Listar Movimientos

**Request:**
```json
{
  "tool": "listar_movimientos",
  "estado": "pendiente",     // Opcional: pendiente|aprobado|rechazado
  "tipo": "salida",          // Opcional: entrada|salida|ajuste|transferencia
  "cliente": "pepe"          // Opcional
}
```

**Response:**
```json
{
  "ok": true,
  "movimientos": [
    {
      "id": 59,
      "stock_id": 28,
      "tipo": "salida",
      "cantidad": 4.000,
      "fecha_creacion": "2025-06-05 21:25:13",
      "usuario_id": 1,
      "tercero_id": "223333",
      "fecha": "2025-06-06 00:25:13",
      "observaciones": "Remito: Retira a las 17",
      "estado": "pendiente",
      "cantidad_revisada": null,
      "grupo_operacion": "20250606_002513_1_6842356909f74",
      "producto": "prueba",
      "cliente": "pepe",
      "tercero_nombre": "Enrique",
      "tercero_apellido": "bartaburu",
      "usuario_nombre": "Administrador",
      "numero_remito": "R000001"
    }
  ]
}
```

---

### 2. Aprobar Movimiento

**Request:**
```json
{
  "tool": "aprobar_movimiento",
  "movimiento_id": 59,
  "comentario": "Stock verificado correctamente"
}
```

**Response:**
```json
{
  "ok": true,
  "mensaje": "Movimiento aprobado"
}
```

---

### 3. Rechazar Movimiento

**Request:**
```json
{
  "tool": "rechazar_movimiento",
  "movimiento_id": 59,
  "motivo": "Stock insuficiente verificado físicamente"
}
```

**Response:**
```json
{
  "ok": true,
  "mensaje": "Movimiento rechazado"
}
```

---

## 📈 Endpoints de Reportes

### 1. Reporte de Mayores

**Request:**
```json
{
  "tool": "reporte_mayores",
  "fecha_desde": "2025-06-01",   // Opcional (default: primer día del mes)
  "fecha_hasta": "2025-06-07",   // Opcional (default: hoy)
  "cliente": "pepe"              // Opcional
}
```

**Response:**
```json
{
  "ok": true,
  "periodo": {
    "desde": "2025-06-01",
    "hasta": "2025-06-07"
  },
  "movimientos": [
    {
      "id": 56,
      "tipo": "entrada",
      "cantidad": 11.000,
      "fecha": "2025-06-05 18:37:26",
      "estado": "aprobado",
      "cantidad_revisada": 11.000,
      "producto": "prueba",
      "cliente": "pepe",
      "tercero_nombre": null,
      "numero_remito": null
    }
  ],
  "total_movimientos": 5
}
```

---

## ⚠️ Códigos de Error

### Errores de Autenticación (401)
```json
{
  "error": "Unauthorized",
  "message": "Token inválido"
}
```

### Errores de Validación (400)
```json
{
  "error": "Faltan datos obligatorios: producto, cliente y cantidad."
}
```

### Errores de Datos No Encontrados (400)
```json
{
  "error": "Producto no encontrado"
}
```

### Errores de Stock Insuficiente (500)
```json
{
  "error": "No fue posible retirar: No hay suficiente stock disponible. Faltan: 2.5"
}
```

### Errores del Sistema (500)
```json
{
  "error": "Error al registrar entrada: Duplicate entry..."
}
```

---

## 💡 Ejemplos Completos

### Ejemplo 1: Workflow Completo de Salida

#### 1. Listar terceros disponibles
```bash
curl -X POST https://tu-dominio.com/api/mcp_stock.php \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer TU_TOKEN_SECRETO_123" \
  -d '{
    "tool": "listar_terceros",
    "cliente": "pepe"
  }'
```

#### 2. Crear salida con tercero y remito
```bash
curl -X POST https://tu-dominio.com/api/mcp_stock.php \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer TU_TOKEN_SECRETO_123" \
  -d '{
    "tool": "retirar_stock",
    "producto": "tanque",
    "cliente": "pepe", 
    "cantidad": 3.0,
    "tercero_id": "223333",
    "motivo": "Entrega programada",
    "crear_remito": true,
    "condiciones_entrega": "Retira el viernes a las 14:00"
  }'
```

#### 3. Aprobar el movimiento
```bash
curl -X POST https://tu-dominio.com/api/mcp_stock.php \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer TU_TOKEN_SECRETO_123" \
  -d '{
    "tool": "aprobar_movimiento",
    "movimiento_id": 60,
    "comentario": "Verificado stock físico, OK para entrega"
  }'
```

---

### Ejemplo 2: Entrada de Stock con Validación

#### 1. Verificar producto existe
```bash
curl -X POST https://tu-dominio.com/api/mcp_stock.php \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer TU_TOKEN_SECRETO_123" \
  -d '{
    "tool": "listar_productos"
  }'
```

#### 2. Registrar entrada
```bash
curl -X POST https://tu-dominio.com/api/mcp_stock.php \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer TU_TOKEN_SECRETO_123" \
  -d '{
    "tool": "entrada_stock",
    "producto": "tanque",
    "cliente": "pepe",
    "cantidad": 20.0,
    "lugar": "S-1",
    "lote": "LOTE2025002",
    "fecha_vencimiento": "2026-01-15",
    "observaciones": "Compra factura 001-2025"
  }'
```

---

### Ejemplo 3: Generar Reporte por JavaScript

```javascript
async function generarReporteMayores(cliente, fechaDesde, fechaHasta) {
  const response = await fetch('https://tu-dominio.com/api/mcp_stock.php', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Authorization': 'Bearer TU_TOKEN_SECRETO_123'
    },
    body: JSON.stringify({
      tool: 'reporte_mayores',
      cliente: cliente,
      fecha_desde: fechaDesde,
      fecha_hasta: fechaHasta
    })
  });
  
  const data = await response.json();
  
  if (data.ok) {
    console.log(`Reporte generado: ${data.total_movimientos} movimientos`);
    return data.movimientos;
  } else {
    console.error('Error:', data.error);
    return null;
  }
}

// Uso
generarReporteMayores('pepe', '2025-06-01', '2025-06-07')
  .then(movimientos => {
    console.log('Movimientos:', movimientos);
  });
```

---

## 📝 Notas Importantes

### Flujo de Estados:
1. **Movimiento creado** → Estado: `pendiente`
2. **Revisión** → Aprobar o rechazar
3. **Aprobado** → Stock actualizado automáticamente
4. **Rechazado** → Sin cambios en stock

### Grupos de Operación:
- Formato: `YYYYMMDD_HHMMSS_USERID_RANDOM`
- Permite agrupar movimientos relacionados
- Útil para auditoría y trazabilidad

### Terceros:
- ID único en el sistema (ej: "12345678")
- Asociados a un cliente específico
- Opcionales en movimientos

### Remitos:
- Numeración automática secuencial
- Estados: `borrador`, `emitido`, `entregado`
- Vinculados a movimientos de salida

---

## 🔧 Información Técnica

**Versión API:** 2.0  
**Formato:** JSON  
**Método:** POST únicamente  
**Charset:** UTF-8  
**Timeout recomendado:** 30 segundos  

**Contacto técnico:** Sistema MultiStock Manager  
**Fecha documentación:** Junio 2025
# API de pedidos

Crea **salidas pendientes** (una por pedido) y **un remito borrador** por pedido,
asignando lotes por **FEFO** y, a igual vencimiento, **FIFO**.

- **URL**: `POST /api/pedidos.php`
- **Autenticación**: `Authorization: Bearer <token>` o `X-API-Key: <token>`
  (los tokens son `api_token_1` / `api_token_2` de la tabla `configuracion`).
- **Idempotencia**: por `orderid` (no se duplica) y por hash del archivo XLSX.

## JSON

```bash
curl -X POST http://localhost:8090/api/pedidos.php \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "cliente": "FUXION URUGUAY S.A.S.",
    "lugar": "23445",
    "dry_run": false,
    "pedidos": [
      {
        "orderid": "19554187",
        "fecha": "17/11/2026",
        "destinatario": "Maria Leticia Castro Acosta",
        "telefono": "099834182",
        "email": "letcas1976@gmail.com",
        "direccion": "Blas Coronel 1597. Esquina Angel Muniz.",
        "instrucciones": "Casa verde clara con rejas negras.",
        "departamento": "Cerro Largo",
        "lineas": [
          {"codigo": "149289", "cantidad": 1},
          {"codigo": "149290", "cantidad": 2}
        ]
      }
    ]
  }'
```

También acepta un pedido único en la raíz (sin `pedidos: []`).

## XLSX (multipart)

```bash
curl -X POST http://localhost:8090/api/pedidos.php \
  -H "X-API-Key: $TOKEN" \
  -F "cliente=FUXION URUGUAY S.A.S." \
  -F "lugar=23445" \
  -F "dry_run=false" \
  -F "archivo=@CORTE181126.xlsx"
```

Columnas esperadas (se toleran alias y mayúsculas):
`orderid`, `FechaOrden`, `CodigoProducto`, `Cantidad`, `Direccion`, `Nombre`,
`MobilePhone_Customer`, `Email_Customer`. `Producto` y `FechaImpresion` son opcionales.

## Respuesta

```json
{
  "ok": true,
  "importacion_id": 14,
  "resumen": {
    "pedidos_ok": 18,
    "pedidos_omitidos": 0,
    "lineas_ok": 34,
    "unidades": 39,
    "faltantes": 0
  },
  "pedidos": [
    {
      "orderid": "19554187",
      "pedido_id": 120,
      "grupo_operacion": "20261118_140000_1_abc",
      "remito": "R000140",
      "unidades": 3,
      "faltantes": 0
    }
  ],
  "avisos": [],
  "errores": []
}
```

Con `"dry_run": true` no escribe nada y devuelve el plan (incluye faltantes y
pedidos omitidos).

## Errores

| HTTP | Caso |
|---|---|
| 400 | cliente/lugar no encontrado, sin pedidos, campos obligatorios |
| 401 | token inválido o ausente |
| 405 | método distinto de POST |
| 422 | errores de validación (código inexistente, cantidad inválida, etc.) |

## Reglas de asignación

1. Se valida que el código exista en el catálogo **del cliente**.
2. Se calcula el disponible real descontando reservas pendientes.
3. Los lotes se ordenan por:
   `fecha_vencimiento ASC NULLS LAST`, luego `fecha_ingreso ASC`, luego `id ASC`.
4. Si no alcanza el stock, el remanente se registra como **backorder**.
5. Cada pedido genera un `grupo_operacion` propio y un remito `borrador`.

> El stock físico **no se descuenta** al importar: queda pendiente de la revisión
> del operario y la aprobación del supervisor, igual que una salida manual.

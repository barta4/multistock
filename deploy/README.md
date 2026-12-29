# Despliegue en producción — 18/11/2026

Cambios de base de datos de esta sesión, listos para aplicar sobre la base actual
(sin borrar datos).

## Archivos

| Archivo | Qué hace |
|---|---|
| `2026-11-18_produccion.sql` | **Migración principal**: enum de estados, tablas del importador, índices |
| `opcional_correccion_fechas_stock.sql` | **Opcional / datos**: corrige fechas de ingreso históricas (revisar el SELECT primero) |
| `opcional_correccion_fecha_movimientos_entrada.sql` | **Opcional / datos**: alinea la fecha de los movimientos de entrada con `fecha_ingreso` |
| `rollback_2026-11-18.sql` | Revierte la migración (¡borra pedidos importados!) |
| `2026-11-18_restringir_permisos_operador.sql` | Deja al rol Operador solo su circuito (quita reportes y edición de maestros) |
| `rollback_2026-11-18_permisos_operador.sql` | Restaura los permisos originales del rol Operador |
| `.env.produccion` | Configuración de producción lista para subir como `.env` |

## Configuración de la aplicación (producción)

Subir `deploy/.env.produccion` como:

```
/home/c2161936/public_html/.env
```

Contiene las credenciales de producción (`DB_HOST=localhost`, base y usuario
`c2161936_stock`). **No subir el `.env` de desarrollo** (tiene `DB_HOST=db` y
usuarios de Docker).

Si `localhost` no conecta por socket, cambiar a `DB_HOST=127.0.0.1`.
Completar además `APP_URL=https://tu-dominio.com` y `MAIL_FROM` con el dominio real.

## Fecha de salida y control de ingreso de lotes

Desde esta versión, las salidas permiten elegir una **fecha de salida** (hoy o
anterior) y solo usan lotes cuyo `stock.fecha_ingreso` sea anterior o igual a
esa fecha. Aplica a la salida web, al área de operador, a la API y al
importador de pedidos.

Para que los reportes históricos también cierren, ejecutar (opcional, con
backup y revisando la vista previa) el script:

```
deploy/opcional_correccion_fecha_movimientos_entrada.sql
```

Los movimientos nuevos ya se guardan alineados automáticamente.

## Restringir permisos del rol Operador (opcional pero recomendado)

El rol **Operador** viene con permisos de reportes y edición de maestros que no
usa en su circuito diario. Ejecutar en phpMyAdmin:

```
deploy/2026-11-18_restringir_permisos_operador.sql
```

Deja 13 permisos: stock (ver, entrada, salida, pendientes, revisión, cancelar),
remitos (ver, crear, etiquetas), y lectura de clientes/productos/terceros/agencias.

Es idempotente. **Después del cambio, cada operador debe cerrar sesión y volver
a entrar** (los permisos se cachean en la sesión).

Para revertirlo:

```
deploy/rollback_2026-11-18_permisos_operador.sql
```

## Antes de empezar

1. **Backup completo**:

```bash
mysqldump -u USUARIO -p --single-transaction --routines --triggers \
  NOMBRE_BASE > backup_$(date +%F_%H%M).sql
```

2. Verificá el usuario de base: la migración necesita `CREATE`, `ALTER` e `INDEX`.
   Si el usuario de la app no los tiene, ejecutala como `root` o un usuario administrador.

3. Ideal: ventana de mantenimiento. Crear los índices sobre una tabla grande puede
   tardar y bloquear escrituras.

## Aplicar

```bash
mysql -u USUARIO -p NOMBRE_BASE < deploy/2026-11-18_produccion.sql
```

En phpMyAdmin: pestaña **Importar** → elegir el archivo → Continuar.
El archivo usa `DELIMITER`, que phpMyAdmin y el cliente `mysql` soportan.

## Cambios que aplica

1. **`movimientos_stock.estado`**: agrega el valor `anulado`
   (necesario para asignar/cerrar backorders). Es idempotente: si ya existe, no toca nada.
2. **Tablas nuevas**:
   - `importaciones` (control de archivos importados, hash único)
   - `pedidos` (`orderid` único, destinatario, dirección, grupo, remito)
   - `pedido_lineas` (detalle por producto)
3. **Índices** en `movimientos_stock`: `fecha`, `(cliente_id, fecha)`,
   `(producto_id, fecha)`, `(tipo, fecha)`.
4. **Índice** en `password_resets(token)`.

No se modifica ninguna columna existente más allá del ENUM. No se borran datos.

## Verificación posterior

```sql
SHOW COLUMNS FROM movimientos_stock LIKE 'estado';
-- debe incluir 'anulado'

SHOW TABLES LIKE 'pedidos';
SHOW TABLES LIKE 'importaciones';
SHOW TABLES LIKE 'pedido_lineas';

SHOW INDEX FROM movimientos_stock WHERE Key_name LIKE 'idx_mov_%fecha%';
SHOW INDEX FROM password_resets WHERE Key_name = 'idx_pr_token';
```

Smoke test de la app:
- Login y dashboard.
- `/importar/fuxion.php` abre y permite previsualizar.
- Un backorder se puede asignar (estado `anulado`).
- Reportes: movimientos, stock y mayores cargan y paginan.

## Orden de despliegue recomendado

1. Backup.
2. Ejecutar la migración.
3. Desplegar el código nuevo.
4. Smoke test.

La app tiene migraciones idempotentes propias (`pedidos_asegurar_tablas()` e
`asegurar_permisos_movimientos()`): si algo faltara, se crea en el primer request.
La ventaja de correr este SQL aparte es hacerlo de forma controlada y con un
usuario que tenga permisos DDL.

## Notas importantes

- **Contraseñas**: el flujo de recuperación ahora guarda el token hasheado. Los
  enlaces de reset pendientes que existan al desplegar quedarán inválidos (duran 1 h);
  el usuario puede pedir uno nuevo.
- **Importador**: las tablas `pedidos`/`importaciones` deben existir antes de usar
  `/importar/fuxion.php`, la API `/api/pedidos.php` o el servicio `importador`.
- **Datos históricos de fechas**: la migración no los corrige. Si la producción
  tiene el mismo bug, revisar y ejecutar `opcional_correccion_fechas_stock.sql`.
- **Cliente duplicado Fuxion**: si en producción existe `FUXION URUGUAY SAS` (mismo
  RUC que `FUXION URUGUAY S.A.S.`), conviene consolidarlo antes de importar:
  ```sql
  SELECT id, razon_social, ruc FROM clientes WHERE ruc = '219175550011';
  ```
  No se incluye un borrado automático para no eliminar datos por error.

## Rollback

```bash
mysql -u USUARIO -p NOMBRE_BASE < deploy/rollback_2026-11-18.sql
```

Advertencia: elimina las tablas `pedidos`, `pedido_lineas` e `importaciones`
(con los pedidos importados). El ENUM solo vuelve atrás si no hay movimientos
`anulado`.

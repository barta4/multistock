# Suite de pruebas reales — WMS MultiStock Manager

Pruebas de integración **end-to-end** contra la aplicación corriendo de verdad
(Apache + PHP + MariaDB). No hay mocks: cada test hace peticiones HTTP reales y,
cuando hace falta, verifica el estado exacto en la base de datos.

- **248 tests** en 11 suites.
- Datos de prueba aislados con prefijo `ZZTEST` (se crean y eliminan en cada corrida).
- No toca los datos reales del sistema.

## Requisitos

```bash
pip install -r tests/requirements.txt   # requests, pymysql, bcrypt, openpyxl
docker compose up -d                    # la app debe estar levantada
```

Python 3.10+.

## Ejecutar

```bash
python3 tests/run_tests.py                 # todo
python3 tests/run_tests.py -v              # detalle test por test
python3 tests/run_tests.py -k stock        # solo suites/tests con "stock"
python3 tests/run_tests.py --list          # listar sin ejecutar
python3 tests/run_tests.py --keep          # conservar datos ZZTEST al terminar
```

### Desde otra máquina / contenedor

```bash
WMS_BASE_URL=http://localhost:8090 \
WMS_DB_HOST=127.0.0.1 WMS_DB_PORT=3310 \
python3 tests/run_tests.py
```

Dentro del contenedor web:

```bash
docker compose exec web python3 tests/run_tests.py   # requiere python3 en la imagen
```

> El runner lee `DB_NAME`, `DB_USER` y `DB_PASS` desde `.env`.

## Qué cubre

| Suite | Contenido |
|---|---|
| `test_00_infra` | Estáticos, login, archivos sensibles bloqueados, listado de directorios, 404, CORS, páginas protegidas |
| `test_01_auth` | Login válido/ inválido, usuario inactivo, bloqueo tras 5 intentos, regeneración de sesión, cookie HttpOnly/SameSite, logout, matriz de permisos por rol |
| `test_02_maestros` | CRUD de marcas, categorías, depósitos, lugares, clientes, productos, agencias, terceros y usuarios; validaciones, CSRF, duplicados, borrado bloqueado por dependencias |
| `test_03_stock_entrada` | Entrada mono/multi producto, validaciones, remito borrador, revisión, aprobación, rechazo, fusión de lotes, cantidad 0, doble aprobación, **regresión de fecha de ingreso**, fecha de negocio del movimiento |
| `test_04_stock_salida` | Salida pendiente sin descuento, aprobación, lote específico, FEFO multi-lote, reservas y sobreventa, backorders totales/parciales, asignación de backorder, stock insuficiente al aprobar, **fecha de salida y control de ingreso de lote** |
| `test_05_remitos_reportes` | PDF de remito (grupo/ID/número), listado y filtros, reportes con filtros, **paginación y totales globales de los reportes (movimientos, stock y mayores)**, exportación XLSX completa, etiqueta PDF, historial |
| `test_06_api_mcp` | Autenticación (Bearer / X-API-Key / body), todas las tools de lectura y escritura, aprobación/rechazo por API, ajustes, transferencias, remitos, fecha de salida, errores e inyección SQL |
| `test_07_ajax_operador` | Notificaciones (leer/marcar), keepalive, buscador de clientes, chatbot sin API key, área operador completa, verificación de admin, salida del operador con fecha y edición de movimientos con auditoría |
| `test_08_integridad` | Cuadre stock vs movimientos, ausencia de stock negativo, estados de remitos, cancelación y liberación de reservas, auditoría, escapado XSS y regresiones de permisos/CSRF |
| `test_09_password_reset` | Token válido/expirado/usado, usuario inactivo, contraseñas inválidas, reutilización, hash del token, cooldown, envío real del email (Mailpit) y cambio de contraseña end-to-end |
| `test_10_importacion` | Importación XLSX (preview/commit), idempotencia (orderid y archivo), FEFO/FIFO, backorders, **pedidos anteriores al ingreso de stock y no sobreventa entre pedidos**, normalización de datos, API JSON y XLSX, permisos y CSRF |

Todos los hallazgos de la campaña quedaron corregidos y cubiertos por tests de
regresión. Ver [`FINDINGS.md`](FINDINGS.md).

## Cómo funciona

```
tests/
├── config.py          # URL, conexión MariaDB, credenciales de prueba
├── support.py         # cliente HTTP (sesión+CSRF), wrapper DB, fixtures y flujos
├── base.py            # BaseTest: sesiones por rol, limpieza, aserciones
├── run_tests.py       # runner (unittest + filtros + reporte)
├── requirements.txt
├── FINDINGS.md
└── suites/
    └── test_XX_*.py
```

- `support.App` mantiene cookies y extrae el token CSRF de la sesión.
- `support.Fixtures` crea un depósito, 2 lugares, 2 clientes, 2 productos, categoría,
  marca, agencia, tercero y 5 usuarios (admin, supervisor, operador, consulta, inactivo).
- Cada test limpia movimientos/stock/remitos del cliente de prueba antes y después.
- `support.entrada/salida/revisar/aprobar` reproducen el flujo real de la UI,
  incluyendo el orden de filas que muestra cada pantalla.

## Correo y recuperación de contraseña

Los tests de envío real usan **Mailpit** (`docker compose up -d`, UI en
<http://localhost:8025>). Si Mailpit no está disponible, esos 3 tests se marcan
como *skip*; el resto de la suite de reset corre igual contra la base.

También se puede capturar el email en un archivo:

```bash
WMS_MAIL_CAPTURE_FILE=/tmp/email.eml python3 tests/run_tests.py -k password_reset
```

## Nota sobre la protección de `tests/`

Apache debe bloquear el directorio `tests/` (contiene configuración de la suite).
La regla ya está en `docker/apache.conf`, pero requiere reconstruir la imagen:

```bash
docker compose up -d --build
```

Hasta entonces, `test_directorio_tests_no_expuesto` se marca como *skip* con un aviso.

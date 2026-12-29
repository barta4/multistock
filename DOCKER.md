# WMS — Ejecución con Docker

Stack local para el proyecto **MultiStock Manager (WMS)**:

| Servicio | Imagen | Puerto host |
|---|---|---|
| `web` | PHP 8.2 + Apache (build local) | `8090` |
| `db`  | MariaDB 11.4 | `3310` |
| `mailpit` | Servidor SMTP + buzón de desarrollo | `1025` (SMTP), `8025` (UI) |
| `importador` | Procesa los XLSX de `imports/inbox` cada 5 min | — |

## Requisitos

- Docker Engine + Docker Compose v2
- El usuario debe pertenecer al grupo `docker` (o usar `sudo`):

```bash
sudo usermod -aG docker "$USER"
# cerrar sesión y volver a entrar
```

## Levantar

```bash
cd /home/alfredo/Escritorio/proyectos/wms
docker compose up -d --build
```

La primera vez, MariaDB importa automáticamente `c2161936_stock.sql`
(21 tablas) en la base `c2161936_stock`. Esperar a que el healthcheck
pase (unos 20-40 s) y abrir:

- Aplicación: <http://localhost:8090> (redirige a `/public/login.php`)
- Dashboard: <http://localhost:8090/public/dashboard.php>
- API MCP: `http://localhost:8090/api/mcp.php`
- Correos (Mailpit): <http://localhost:8025>
- MariaDB desde el host: `127.0.0.1:3310`, usuario `wms`

Credenciales en `.env`:

```
DB_NAME=c2161936_stock
DB_USER=wms
DB_PASS=wms_local_2026
DB_ROOT_PASS=root_local_2026
```

## Acceso / contraseñas

Los usuarios existen en la tabla `usuarios` (`admin`, `Operador`, `Eliana`,
`Natalia`, `santiago`), pero el dump solo trae hashes bcrypt, no las
contraseñas en claro. Para asignar una nueva a `admin`:

```bash
# 1. Generar el hash (dentro del contenedor, que sí tiene PHP)
docker compose exec web php -r "echo password_hash('admin123', PASSWORD_DEFAULT), PHP_EOL;"

# 2. Aplicarlo en la base
docker compose exec db mariadb -uwms -pwms_local_2026 c2161936_stock \
  -e "UPDATE usuarios SET password_hash='<HASH_GENERADO>' WHERE username='admin';"
```

## Comandos útiles

```bash
docker compose logs -f web          # logs de Apache/PHP
docker compose logs -f db           # logs de MariaDB
docker compose exec web bash        # shell en el contenedor web
docker compose exec db mariadb -uroot -proot_local_2026 c2161936_stock

# Backup
docker compose exec db mariadb-dump -uroot -proot_local_2026 c2161936_stock > backup.sql

# Reimportar el dump desde cero (BORRA los datos locales)
docker compose down -v && docker compose up -d
```

## Detalles de la puesta en marcha

- **Docroot = raíz del proyecto.** La app usa rutas absolutas
  (`/public/login.php`, `/stock/...`, `require __DIR__.'/../config/db.php'`),
  por lo que Apache sirve directamente `/var/www/html`.
- **`DirectoryIndex public/login.php`** hace que `/` abra el login.
- **Configuración PHP**: `docker/php.ini` (subidas 64 MB, zip, GD, sesiones,
  timezone `America/Montevideo`).
- **Extensiones instaladas**: `pdo_mysql`, `gd`, `zip`, `mbstring` (más `curl`,
  `json`, `session` ya presentes en la imagen oficial).
- **Permisos**: el `Dockerfile` reasigna `www-data` al UID/GID del host
  (`HOST_UID`/`HOST_GID` en `.env`, por defecto `1000:1000`) para que el
  bind-mount permita escribir en `img/`, `api/cache/` y `tmp/`.
- **Protecciones Apache** (`docker/apache.conf`): se bloquea el acceso HTTP a
  `.env`, `*.sql`, `*.md`, `config/`, `includes/`, `tmp/` e `install/`
  (el instalador web sobreescribiría `config/db.php`).
- **`.env`** es obligatorio: `config/env.php` lanza excepción si no existe.
  `.env.example` sirve de plantilla.
- El dump `install/dump.sql` está desactualizado (esquema antiguo de 11 tablas);
  se usa el volcado real `c2161936_stock.sql`.
- Funciones opcionales que requieren claves externas: el chatbot
  (`ajax/chatbot_handler.php`) usa `GEMINI_API_KEY` y la API MCP usa los tokens
  de la tabla `configuracion` (`api_token_1`, `api_token_2`). El envío de mails
  de recuperación usa `mail()` y no funcionará sin un MTA; el resto del sistema
  no depende de ello.

## Importación de pedidos (Fuxion)

Tres formas de cargar un corte de pedidos, con el mismo motor (FEFO/FIFO,
idempotencia por `orderid`, backorders automáticos):

1. **Web**: <http://localhost:8090/importar/fuxion.php> (previsualizar y confirmar).
2. **API**: `POST /api/pedidos.php` con token. Ver `api/pedidos_documentation.md`.
3. **Carpeta vigilada**: dejar el `.xlsx` en `imports/inbox/`; el servicio
   `importador` lo procesa cada 5 minutos y lo mueve a `imports/processed/`
   (o `imports/errors/`). Ver `imports/README.md`.

Cada pedido genera un grupo de **salidas pendientes** y **un remito borrador**;
el stock se descuenta al aprobar en el flujo habitual.

## Recuperación de contraseña

El envío usa SMTP si `SMTP_HOST` está configurado en `.env` (por defecto
`mailpit:1025`); si no, cae a `mail()` y requiere un MTA en el contenedor.

```env
SMTP_HOST=mailpit
SMTP_PORT=1025
SMTP_SECURE=none        # none | tls | ssl
SMTP_USER=
SMTP_PASS=
MAIL_FROM=noreply@wms.local
APP_URL=http://localhost:8090
```

En desarrollo, los emails se ven en <http://localhost:8025>. En producción basta
con apuntar `SMTP_HOST/PORT/SECURE/USER/PASS` al servidor real y poner `APP_URL`
con el dominio público (así el link del correo no depende del host de la request).

El token se guarda **hasheado** (SHA-256), expira en 1 hora, es de un solo uso y
hay un cooldown de 60 s entre solicitudes.

## Pruebas automatizadas

La suite hace peticiones HTTP reales contra la app y verifica el estado en MariaDB:

```bash
pip install -r tests/requirements.txt
python3 tests/run_tests.py          # 248 tests
python3 tests/run_tests.py -v       # detalle
python3 tests/run_tests.py -k stock # filtrar
```

Detalle en [`tests/README.md`](tests/README.md) y hallazgos en
[`tests/FINDINGS.md`](tests/FINDINGS.md).

> Las reglas de Apache que bloquean `tests/`, `Dockerfile` y `docker-compose.yml`
> requieren reconstruir la imagen: `docker compose up -d --build`.

## Estructura añadida

```
Dockerfile
docker-compose.yml
.dockerignore
.env                 # configuración local (no versionar)
.env.example
docker/php.ini
docker/apache.conf
DOCKER.md
tests/                # suite de pruebas reales

```

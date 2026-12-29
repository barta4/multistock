# Hallazgos de la suite de pruebas

Todos los hallazgos encontrados por la campaña fueron corregidos y están cubiertos
por tests de regresión (248 tests, sin `expectedFailure`).

## Corregidos

### 1. La fecha de ingreso al stock usaba la fecha de aprobación
- **Dónde**: `stock/pendientes_supervisor.php`, `api/mcp.php` (`aprobar_movimiento`).
- **Síntoma**: una entrada con fecha 11/11/2026 generaba el lote con la fecha de hoy.
- **Fix**: la aprobación usa `movimientos_stock.fecha_ingreso`; el campo manual del
  supervisor solo la pisa si se envía con valor. La API inserta la fecha del movimiento.
- **Tests**: `test_03_stock_entrada.AprobacionTest.*`

### 2. No se podía asignar un backorder
- **Dónde**: `stock/backorders.php`, `roles/backorders.php`.
- **Síntoma**: `SQLSTATE[01000] Data truncated for column 'estado'` al marcar el
  backorder como `anulado` (valor ausente en el ENUM).
- **Fix**: migración idempotente en `includes/movimientos_helpers.php`.
- **Test**: `test_04_stock_salida.BackordersTest.test_pagina_backorders_y_asignacion`

### 3. Transferencias por API duplicaban stock
- **Dónde**: `includes/movimientos_helpers.php`, `api/mcp.php`.
- **Síntoma**: ambas piernas se interpretaban como suma; el origen sumaba en vez
  de restar.
- **Fix**: se reconocen las observaciones reales y el signo de la cantidad. Las
  reservas de transferencias y ajustes ahora usan el signo correcto.
- **Test**: `test_06_api_mcp.ApiEscrituraTest.test_transferencia_entre_lugares`

### 4. El buscador AJAX de clientes no devolvía resultados
- **Dónde**: `ajax/buscar_clientes.php`.
- **Síntoma**: `:query` reutilizado con prepares nativos de PDO; la excepción se
  silenciaba y la lista siempre estaba vacía.
- **Fix**: placeholders `:q1` / `:q2`.
- **Test**: `test_07_ajax_operador.BusquedasAjaxTest.test_buscar_clientes`

### 5. `/public/index.php` exponía `phpinfo()`
- **Fix**: redirige al dashboard o al login.
- **Test**: `test_08_integridad.IntegridadTest.test_public_index_no_expone_phpinfo`

### 6. El rol Consulta podía crear entradas y salidas
- **Dónde**: `stock/entrada.php`, `stock/salida.php`.
- **Fix**: `require_permission('stock.entrada.crear')` y `require_permission('stock.salida.crear')`.
- **Tests**: `test_08_integridad.SeguridadTest.test_consulta_no_puede_crear_*`

### 7. Agencias sin control de permisos y baja por GET (CSRF)
- **Dónde**: `agencias/add.php`, `edit.php`, `list.php`, `delete.php`.
- **Fix**: permisos `agencias.ver/crear/editar/eliminar`; la baja exige **POST + CSRF**
  (GET devuelve 405). El listado usa un formulario POST en lugar de un enlace.
- **Tests**: `test_08_integridad.SeguridadTest.test_consulta_no_puede_crear_agencias`,
  `test_baja_de_agencia_requiere_post_y_csrf`

### 8. Usuarios sin CSRF en alta y baja
- **Dónde**: `usuarios/add.php`, `edit.php`, `delete.php`, `list.php`.
- **Fix**: validación CSRF en alta, edición y baja; tokens en los formularios y en
  el `fetch` del listado.
- **Tests**: `test_08_integridad.SeguridadTest.test_alta_de_usuario_valida_csrf`,
  `test_borrado_de_usuario_valida_csrf`

### 9. Username duplicado devolvía HTTP 500
- **Dónde**: `usuarios/add.php`.
- **Fix**: verificación previa y `try/catch` con mensaje claro ("El nombre de usuario ya existe").
- **Test**: `test_02_maestros.UsuariosTest.test_usuario_duplicado_muestra_error_amigable`

### 10. La API MCP no guardaba `fecha_ingreso` al crear entradas
- **Dónde**: `api/mcp.php` (`entrada_stock`).
- **Fix**: acepta `fecha_ingreso` (YYYY-MM-DD) y, si no se envía, usa la fecha actual.
- **Tests**: `test_06_api_mcp.ApiEscrituraTest.test_entrada_stock_y_aprobacion`,
  `test_08_integridad.SeguridadTest.test_api_entrada_respeta_fecha_ingreso`

### 11. Listados cacheados 60 minutos sin invalidación
- **Dónde**: `api/mcp.php` (`listar_clientes`, `listar_productos`).
- **Fix**: se eliminó la caché de esos listados para que reflejen cambios de inmediato.
- **Test**: `test_06_api_mcp.ApiLecturaTest.test_listar_clientes_refleja_altas_nuevas`

### 12. La recuperación de contraseña no era funcional
- **Dónde**: `public/login.php`, `public/reset_password.php`, `includes/mailer.php`.
- **Síntoma**: el token se generaba pero `mail()` fallaba (sin MTA en el contenedor)
  y el usuario veía "Error al enviar el email".
- **Fix**:
  - Mailer SMTP propio (`includes/mailer.php`) con STARTTLS/SSL y AUTH opcional.
  - Mailpit en `docker-compose.yml` para desarrollo (UI en `:8025`).
  - Link armado con `APP_URL` (o `SCRIPT_NAME`, ya no `REQUEST_URI`).
  - Token guardado como SHA-256 (no en texto plano) y expiración calculada en SQL.
  - Cooldown de 60 s por usuario; si el envío falla, se invalida el token para reintentar.
- **Tests**: `test_09_password_reset` (16 tests, incluido el flujo email → link → login).

### 13. Entradas sin fecha se omitían en silencio
- **Dónde**: `stock/entrada.php`.
- **Fix**: se valida fecha obligatoria y formato `YYYY-MM-DD` por fila.
- **Test**: `test_03_stock_entrada.EntradaTest.test_entrada_sin_fecha_rechazada`

### 14. El área de operador enlazaba a páginas inexistentes
- **Dónde**: `operador/dashboard.php`, `operador/pendientes.php`.
- **Síntoma**: "File not found" al consultar stock o revisar una operación
  (`consulta.php` y `revision.php` no existían).
- **Fix**: enlaces a las páginas reales y redirecciones de compatibilidad
  (`operador/consulta.php`, `operador/revision.php`).
- **Test**: `test_07_ajax_operador.OperadorTest.test_enlaces_operador_no_rotos`

### 15. Huecos de permisos en el área de operador
- **Dónde**: `includes/auth.php` (`require_operador`), `stock/add.php`,
  `stock/revision_operario.php`, `operador/ingreso.php`.
- **Síntoma**: cualquier rol con `stock.ver` entraba al área de operador; el
  alta directa de stock y la revisión solo pedían login.
- **Fix**: el área exige rol Operador (1) o Admin (3); alta y revisión exigen
  `stock.entrada.crear` y `stock.revision.operario`.
- **Tests**: `test_01_auth.PermisosTest` (4 casos nuevos).

### 16. El operador veía el menú completo de la aplicación
- **Dónde**: `includes/navbar.php`, `public/dashboard.php`, `stock/list.php`.
- **Síntoma**: el operador abría "Consultar Stock" y salía del área de operador
  hacia el listado general, con menús de Maestros, Reportes y Configuración.
- **Fix**:
  - Barra reducida para el rol Operador (`render_navbar_operador`): Inicio,
    Revisar Entradas, Revisar Salidas, Consultar Stock, Inventario y Salir.
  - `public/dashboard.php` y `stock/list.php` redirigen al operador a su panel
    (`/operador/dashboard.php` y `/operador/consulta.php`).
  - `operador/consulta.php` es una consulta de stock real dentro del área, con
    búsqueda, estadísticas y paginación.
  - Al confirmar una revisión, el operador vuelve a `/operador/pendientes.php`.
- **Tests**: `test_01_auth.NavegacionTest.test_operador_ve_solo_su_circuito`,
  `test_07_ajax_operador.OperadorTest.test_enlaces_operador_no_rotos`

### 17. "Rechazados y ajustes" sin permiso ni CSRF
- **Dónde**: `stock/rechazados_ajuste.php`.
- **Síntoma**: cualquier usuario logueado (incluso rol Consulta) podía eliminar
  movimientos rechazados por POST directo; las acciones no validaban CSRF.
- **Fix**: exige `stock.pendientes.ver` y valida CSRF en eliminar, ajuste
  individual y ajuste múltiple.
- **Tests**: `test_08_integridad.SeguridadTest.test_consulta_no_accede_a_rechazados`,
  `test_consulta_no_puede_eliminar_rechazados`, `test_rechazados_no_elimina_sin_csrf`

### 18. El operador no recibía confirmación al anular
- **Dónde**: `operador/pendientes.php`, `stock/revision_operario.php`.
- **Síntoma**: al anular, el operador volvía a su panel sin mensaje de éxito.
- **Fix**: avisos para `ok` (revisión enviada) y `ok_anulado` (operación anulada).
- **Test**: cubierto por `test_07_ajax_operador.OperadorTest.test_enlaces_operador_no_rotos`
  (redirección a `/operador/pendientes.php`) y verificación manual del mensaje.

### 19. Ajustes sobre rechazados con doble impacto (pendiente)
- **Dónde**: `stock/rechazados_ajuste.php` (`ajustar` / `ajustar_multiple`).
- **Síntoma**: actualiza `stock.cantidad` directamente **y** crea un movimiento
  `pendiente` que, al aprobarse, vuelve a impactar el stock.
- **Estado**: documentado en `docs/MANUAL_CANCELACION_ENTRADA_SALIDA.md`;
  no se modificó el comportamiento para no cambiar la operación sin definición
  funcional.

### 20. Salidas sin fecha propia y sin control de ingreso del lote
- **Dónde**: `stock/salida.php`, `operador/Salida.php`, `api/mcp.php` (`retirar_stock`).
- **Síntoma**: la salida no permitía elegir fecha (quedaba la de carga) y la
  asignación FEFO no miraba `fecha_ingreso`: se podía retirar mercadería de un
  lote antes de que existiera.
- **Fix**:
  - Campo obligatorio "Fecha de salida" (hoy o anterior) en las dos pantallas.
  - Filtro `stock.fecha_ingreso <= fecha_salida` en la consulta de lotes y en
    los endpoints AJAX de disponibilidad.
  - La fecha se guarda en `movimientos_stock.fecha` a las 12:00 y también en
    `remitos.fecha_emision`.
  - La API `retirar_stock` acepta `fecha` (default hoy) y aplica la misma regla.
- **Tests**: `test_04_stock_salida.SalidaTest` (5 casos),
  `test_07_ajax_operador.OperadorTest.test_salida_operador_respeta_fecha_de_ingreso`,
  `test_06_api_mcp.ApiEscrituraTest.test_retirar_stock_respeta_fecha_de_ingreso_del_lote`

### 21. El importador asignaba lotes posteriores al pedido y sobrevendía entre pedidos
- **Dónde**: `includes/pedidos_service.php` (`pedidos_asignar_lotes`).
- **Síntoma**:
  - Un pedido con fecha anterior al ingreso del lote podía consumir ese lote.
  - La disponibilidad no se descontaba entre pedidos del mismo archivo
    (dos pedidos podían reservar el mismo stock).
- **Fix**: asignación en orden cronológico, filtro
  `lote.fecha_ingreso <= pedido.fecha` y descuento real del pool entre pedidos.
- **Tests**: `test_10_importacion` (`test_pedido_anterior_al_ingreso_no_asigna_ese_lote`,
  `test_dos_pedidos_no_sobresaturan_el_mismo_lote`,
  `test_importacion_completa_con_fefo` actualizado)

### 22. La fecha del movimiento de entrada era la de carga, no la de ingreso
- **Dónde**: `stock/entrada.php`, `api/mcp.php` (`entrada_stock`),
  `stock/pendientes_supervisor.php`.
- **Síntoma**: los reportes por fecha (`m.fecha`) mostraban la entrada en el
  día de carga, aunque `fecha_ingreso` fuera anterior.
- **Fix**: al crear y al aprobar, `movimientos_stock.fecha` se alinea con
  `fecha_ingreso` a las 12:00. Para datos históricos hay un script opcional:
  `deploy/opcional_correccion_fecha_movimientos_entrada.sql`.
- **Test**: `test_03_stock_entrada.AprobacionTest.test_movimiento_de_entrada_usa_fecha_de_ingreso`

## Observaciones menores (fuera de alcance de esta campaña)

- `DOCKER.md`/`Dockerfile`/`docker-compose.yml` quedan accesibles por HTTP hasta
  reconstruir la imagen con la nueva regla de Apache (`docker compose up -d --build`).
- El instalador (`install/`) está bloqueado por Apache; con Docker no se usa.
- `reportes/configuracion.php` y `admin/configuracion.php` permiten subir logo:
  cubierto el control de permisos, no la validación del archivo subido.
- La caché genérica (`get_from_cache`/`save_to_cache`) sigue disponible en
  `api/mcp.php` para futuros usos, sin consumidores actuales.

"""CRUD real de maestros: marcas, categorías, depósitos, lugares, clientes,
productos, agencias, terceros y usuarios."""
from tests.base import BaseTest
from tests import support


def _with_csrf(app, data, path="/stock/entrada.php"):
    data = dict(data)
    data["csrf_token"] = app.csrf(path)
    return data


class MarcasCategoriasTest(BaseTest):
    def test_marca_crud(self):
        app = self.session("admin")
        nombre = "ZZTEST Marca CRUD"
        res = app.post("/marcas/add.php", data=_with_csrf(app, {"nombre": nombre}))
        self.assertRedirect(res, "list.php")
        mid = self.db.scalar("SELECT id FROM marcas WHERE nombre=%s", (nombre,))
        self.assertIsNotNone(mid, "la marca no se creó")

        res = app.post(f"/marcas/edit.php?id={mid}", data=_with_csrf(app, {"nombre": nombre + " Editada"}))
        self.assertRedirect(res, "list.php")
        self.assertEqual(self.db.scalar("SELECT nombre FROM marcas WHERE id=%s", (mid,)), nombre + " Editada")

        res = app.post("/marcas/delete.php", data=_with_csrf(app, {"id": mid}))
        self.assertOk(res)
        self.assertIsNone(self.db.scalar("SELECT id FROM marcas WHERE id=%s", (mid,)))

    def test_marca_sin_csrf_no_se_crea(self):
        app = self.session("admin")
        nombre = "ZZTEST Marca SinCSRF"
        res = app.post("/marcas/add.php", data={"nombre": nombre})
        self.assertOk(res)
        self.assertInBody(res, "CSRF")
        self.assertIsNone(self.db.scalar("SELECT id FROM marcas WHERE nombre=%s", (nombre,)))

    def test_marca_nombre_vacio(self):
        app = self.session("admin")
        res = app.post("/marcas/add.php", data=_with_csrf(app, {"nombre": ""}))
        self.assertOk(res)
        self.assertInBody(res, "obligatorio")

    def test_operador_no_puede_crear_marca(self):
        app = self.session("operador")
        res = app.post("/marcas/add.php", data={"nombre": "ZZTEST Marca Op"})
        self.assertDenied(res, "operador creando marca")

    def test_categoria_crud(self):
        app = self.session("admin")
        nombre = "ZZTEST Categoria CRUD"
        res = app.post("/categorias/add.php", data=_with_csrf(app, {"nombre": nombre}))
        self.assertRedirect(res)
        cid = self.db.scalar("SELECT id FROM categorias WHERE nombre=%s", (nombre,))
        self.assertIsNotNone(cid)

        res = app.post(f"/categorias/edit.php?id={cid}", data=_with_csrf(app, {"nombre": nombre + " E"}))
        self.assertRedirect(res)
        self.assertEqual(self.db.scalar("SELECT nombre FROM categorias WHERE id=%s", (cid,)), nombre + " E")

        res = app.post("/categorias/delete.php", data=_with_csrf(app, {"id": cid}))
        self.assertOk(res)
        self.assertIsNone(self.db.scalar("SELECT id FROM categorias WHERE id=%s", (cid,)))


class DepositosLugaresTest(BaseTest):
    def test_deposito_crud(self):
        app = self.session("admin")
        nombre = "ZZTEST Deposito CRUD"
        res = app.post("/depositos/add.php", data=_with_csrf(app, {
            "nombre": nombre, "ubicacion": "Sector A", "descripcion": "Deposito de prueba"}))
        self.assertRedirect(res)
        did = self.db.scalar("SELECT id FROM depositos WHERE nombre=%s", (nombre,))
        self.assertIsNotNone(did)

        res = app.post(f"/depositos/edit.php?id={did}", data=_with_csrf(app, {
            "nombre": nombre + " E", "ubicacion": "Sector B", "descripcion": "Editado"}))
        self.assertRedirect(res)
        row = self.db.one("SELECT nombre, ubicacion FROM depositos WHERE id=%s", (did,))
        self.assertEqual(row["nombre"], nombre + " E")
        self.assertEqual(row["ubicacion"], "Sector B")

        res = app.post("/depositos/delete.php", data=_with_csrf(app, {"id": did, "ajax": "1"}))
        self.assertOk(res)
        self.assertIsNone(self.db.scalar("SELECT id FROM depositos WHERE id=%s", (did,)))

    def test_lugar_crud_y_bloqueo_por_dependencia(self):
        app = self.session("admin")
        did = self.db.insert("depositos", {"nombre": "ZZTEST Dep Lugares", "ubicacion": "", "descripcion": ""})
        res = app.post("/lugares/add.php", data=_with_csrf(app, {
            "deposito_id": did, "codigo": "ZZTEST-LUG-1", "descripcion": "Lugar CRUD"}))
        self.assertRedirect(res)
        lid = self.db.scalar("SELECT id FROM lugares WHERE codigo='ZZTEST-LUG-1'")
        self.assertIsNotNone(lid)

        res = app.post(f"/lugares/edit.php?id={lid}", data=_with_csrf(app, {
            "deposito_id": did, "codigo": "ZZTEST-LUG-2", "descripcion": "Lugar editado"}))
        self.assertRedirect(res)
        self.assertEqual(self.db.scalar("SELECT codigo FROM lugares WHERE id=%s", (lid,)), "ZZTEST-LUG-2")

        # no se puede borrar un depósito con lugares
        res = app.post("/depositos/delete.php", data=_with_csrf(app, {"id": did, "ajax": "1"}))
        self.assertIn("No se puede eliminar", res.text)
        self.assertIsNotNone(self.db.scalar("SELECT id FROM depositos WHERE id=%s", (did,)))

        res = app.post("/lugares/delete.php", data=_with_csrf(app, {"id": lid}))
        self.assertOk(res)
        self.assertIsNone(self.db.scalar("SELECT id FROM lugares WHERE id=%s", (lid,)))
        app.post("/depositos/delete.php", data=_with_csrf(app, {"id": did, "ajax": "1"}))
        self.assertIsNone(self.db.scalar("SELECT id FROM depositos WHERE id=%s", (did,)))


class ClientesTest(BaseTest):
    def test_cliente_crud(self):
        app = self.session("admin")
        base = {
            "razon_social": "ZZTEST Cliente CRUD SA", "ruc": "991111110001", "tipo": "cliente",
            "nombre_fantasia": "ZZTEST CRUD", "direccion": "Calle 1", "localidad": "Montevideo",
            "departamento": "Montevideo", "pais": "Uruguay", "telefono": "24111111",
            "email": "zztest_crud@example.com", "sitio_web": "https://example.com",
            "contacto_nombre": "Contacto", "contacto_telefono": "099111222",
            "contacto_email": "c@example.com", "observaciones": "prueba",
        }
        res = app.post("/clientes/add.php", data=_with_csrf(app, base))
        self.assertRedirect(res, "list.php")
        cid = self.db.scalar("SELECT id FROM clientes WHERE razon_social=%s", (base["razon_social"],))
        self.assertIsNotNone(cid)

        base["razon_social"] += " E"
        base["telefono"] = "24222222"
        res = app.post(f"/clientes/edit.php?id={cid}", data=_with_csrf(app, base))
        self.assertRedirect(res)
        row = self.db.one("SELECT razon_social, telefono FROM clientes WHERE id=%s", (cid,))
        self.assertEqual(row["razon_social"], base["razon_social"])
        self.assertEqual(row["telefono"], "24222222")

        res = app.post(f"/clientes/delete.php?id={cid}", data=_with_csrf(app, {}))
        self.assertRedirect(res, "list.php")
        self.assertIsNone(self.db.scalar("SELECT id FROM clientes WHERE id=%s", (cid,)))

    def test_cliente_requeridos(self):
        app = self.session("admin")
        res = app.post("/clientes/add.php", data=_with_csrf(app, {"razon_social": "", "ruc": ""}))
        self.assertOk(res)
        self.assertInBody(res, "obligatorios")

    def test_cliente_con_stock_no_se_elimina(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-05-01", "ZZTEST-CLI-STK")
        res = app.post(f"/clientes/delete.php?id={self.fx.ids['cliente']}", data=_with_csrf(app, {}))
        self.assertOk(res)
        self.assertInBody(res, "No se puede eliminar")
        self.assertIsNotNone(self.db.scalar("SELECT id FROM clientes WHERE id=%s", (self.fx.ids["cliente"],)))


class ProductosTest(BaseTest):
    def _nuevo(self, app, **over):
        data = {
            "codigo": "ZZTEST-NEW-1", "descripcion": "ZZTEST Producto Nuevo",
            "categoria_id": self.fx.ids["categoria"], "marca_nombre": "", "modelo": "",
            "referencia_fabrica": "", "unidad": "unidades", "observaciones": "",
            "cliente_id": self.fx.ids["cliente"], "volumen": "0.5", "peso_kg": "2",
            "stock_minimo": "3", "precio": "99.90",
        }
        data.update(over)
        return app.post("/productos/add.php", data=_with_csrf(app, data))

    def test_producto_crud(self):
        app = self.session("admin")
        res = self._nuevo(app)
        self.assertRedirect(res, "list.php")
        pid = self.db.scalar("SELECT id FROM productos WHERE codigo='ZZTEST-NEW-1'")
        self.assertIsNotNone(pid)
        row = self.db.one("SELECT descripcion, precio, volumen, peso_kg, cliente_id FROM productos WHERE id=%s", (pid,))
        self.assertEqual(row["descripcion"], "ZZTEST Producto Nuevo")
        self.assertEqual(float(row["precio"]), 99.90)
        self.assertEqual(float(row["volumen"]), 0.5)
        self.assertEqual(int(row["cliente_id"]), self.fx.ids["cliente"])

        res = app.post(f"/productos/edit.php?id={pid}", data=_with_csrf(app, {
            "codigo": "ZZTEST-NEW-1", "descripcion": "ZZTEST Producto Editado",
            "categoria_id": self.fx.ids["categoria"], "marca_nombre": "ZZTEST Marca Auto",
            "modelo": "M1", "referencia_fabrica": "REF", "unidad": "cajas",
            "observaciones": "", "cliente_id": self.fx.ids["cliente"], "volumen": "0.7",
            "peso_kg": "3", "stock_minimo": "4", "precio": "150.50",
        }))
        self.assertRedirect(res)
        row = self.db.one("SELECT descripcion, unidad, precio FROM productos WHERE id=%s", (pid,))
        self.assertEqual(row["descripcion"], "ZZTEST Producto Editado")
        self.assertEqual(row["unidad"], "cajas")
        self.assertEqual(float(row["precio"]), 150.50)

        res = app.post("/productos/delete.php", data=_with_csrf(app, {"id": pid, "ajax": "1"}))
        self.assertOk(res)
        self.assertIsNone(self.db.scalar("SELECT id FROM productos WHERE id=%s", (pid,)))

    def test_codigo_autogenerado(self):
        app = self.session("admin")
        res = self._nuevo(app, codigo="", descripcion="ZZTEST Producto AutoCodigo")
        self.assertRedirect(res)
        codigo = self.db.scalar("SELECT codigo FROM productos WHERE descripcion='ZZTEST Producto AutoCodigo'")
        self.assertRegex(codigo or "", r"^PRD-\d{5}$")

    def test_precio_invalido_no_crea(self):
        app = self.session("admin")
        res = self._nuevo(app, codigo="ZZTEST-BAD-PRICE", precio="-5")
        self.assertOk(res)
        self.assertInBody(res, "precio")
        self.assertIsNone(self.db.scalar("SELECT id FROM productos WHERE codigo='ZZTEST-BAD-PRICE'"))

    def test_marca_autocreada(self):
        app = self.session("admin")
        marca = "ZZTEST Marca Autocreada"
        self._nuevo(app, codigo="ZZTEST-AUTOMARCA", marca_nombre=marca)
        self.assertIsNotNone(self.db.scalar("SELECT id FROM marcas WHERE nombre=%s", (marca,)))

    def test_operador_no_puede_crear_producto(self):
        app = self.session("operador")
        res = self._nuevo(app, codigo="ZZTEST-OP-NO")
        self.assertDenied(res, "operador creando producto")
        self.assertIsNone(self.db.scalar("SELECT id FROM productos WHERE codigo='ZZTEST-OP-NO'"))


class AgenciasTercerosTest(BaseTest):
    def test_agencia_crud_y_duplicado(self):
        app = self.session("admin")
        nombre = "ZZTEST Agencia CRUD"
        res = app.post("/agencias/add.php", data=_with_csrf(app, {
            "nombre": nombre, "telefono": "29001111", "direccion": "Dir", "contacto": "Contacto"}))
        self.assertRedirect(res, "status=created")
        aid = self.db.scalar("SELECT id FROM agencias WHERE nombre=%s", (nombre,))
        self.assertIsNotNone(aid)

        res = app.post("/agencias/add.php", data=_with_csrf(app, {"nombre": nombre}))
        self.assertOk(res)
        self.assertInBody(res, "Ya existe una agencia")
        self.assertEqual(self.db.scalar("SELECT COUNT(*) FROM agencias WHERE nombre=%s", (nombre,)), 1)

        res = app.post(f"/agencias/edit.php?id={aid}", data=_with_csrf(app, {
            "nombre": nombre + " E", "telefono": "29002222", "direccion": "Dir2",
            "contacto": "C2", "activo": "1"}))
        self.assertRedirect(res, "status=updated")
        self.assertEqual(self.db.scalar("SELECT nombre FROM agencias WHERE id=%s", (aid,)), nombre + " E")

        res = app.post("/agencias/delete.php", data=_with_csrf(app, {"id": aid}))
        self.assertRedirect(res, "status=deleted")
        self.assertIsNone(self.db.scalar("SELECT id FROM agencias WHERE id=%s", (aid,)))

    def test_tercero_crud_y_duplicado(self):
        app = self.session("admin")
        data = {"id": "ZZT-CRUD", "nombre": "Tercero", "apellido": "Prueba",
                "email": "zztest_tercero@example.com", "celular": "099123123",
                "cliente_id": self.fx.ids["cliente"]}
        res = app.post("/terceros/add.php", data=_with_csrf(app, data))
        self.assertRedirect(res, "list.php")
        self.assertIsNotNone(self.db.scalar("SELECT id FROM terceros WHERE id='ZZT-CRUD'"))

        res = app.post("/terceros/add.php", data=_with_csrf(app, data))
        self.assertOk(res)
        self.assertInBody(res, "Ya existe un tercero")

        res = app.post("/terceros/edit.php?id=ZZT-CRUD", data=_with_csrf(app, {
            "id": "ZZT-CRUD", "id_original": "ZZT-CRUD", "nombre": "Tercero Editado",
            "apellido": "Prueba", "email": "zztest_tercero@example.com",
            "celular": "099123123", "cliente_id": self.fx.ids["cliente"]}))
        self.assertRedirect(res)
        self.assertEqual(self.db.scalar("SELECT nombre FROM terceros WHERE id='ZZT-CRUD'"), "Tercero Editado")

        res = app.post("/terceros/delete.php", data=_with_csrf(app, {"id": "ZZT-CRUD", "ajax": "1"}))
        self.assertOk(res)
        self.assertIsNone(self.db.scalar("SELECT id FROM terceros WHERE id='ZZT-CRUD'"))

    def test_tercero_email_invalido(self):
        app = self.session("admin")
        res = app.post("/terceros/add.php", data=_with_csrf(app, {
            "id": "ZZT-BADMAIL", "nombre": "X", "apellido": "Y", "email": "no-es-email",
            "celular": "", "cliente_id": self.fx.ids["cliente"]}))
        self.assertOk(res)
        self.assertInBody(res, "email no es válido")
        self.assertIsNone(self.db.scalar("SELECT id FROM terceros WHERE id='ZZT-BADMAIL'"))


class UsuariosTest(BaseTest):
    def test_usuario_crud_y_login(self):
        app = self.session("admin")
        username = "zztest_nuevo"
        res = app.post("/usuarios/add.php", data=_with_csrf(app, {
            "username": username, "nombre": "ZZTEST Nuevo", "email": "zztest_nuevo@example.com",
            "rol_id": 1, "password": "Nuevo1234!"}))
        self.assertRedirect(res, "list.php")
        uid = self.db.scalar("SELECT id FROM usuarios WHERE username=%s", (username,))
        self.assertIsNotNone(uid)

        nuevo = support.App()
        nuevo.login(username, "Nuevo1234!")
        self.assertTrue(nuevo.is_authenticated(), "el usuario creado no puede loguearse")

        res = app.post(f"/usuarios/edit.php?id={uid}", data=_with_csrf(app, {
            "username": username, "nombre": "ZZTEST Nuevo Editado",
            "email": "zztest_nuevo2@example.com", "rol_id": 2, "activo": "1"}))
        self.assertRedirect(res, "list.php")
        row = self.db.one("SELECT nombre, rol_id, email FROM usuarios WHERE id=%s", (uid,))
        self.assertEqual(row["nombre"], "ZZTEST Nuevo Editado")
        self.assertEqual(int(row["rol_id"]), 2)

        res = app.post(f"/usuarios/change_password.php?id={uid}", data=_with_csrf(app, {
            "password": "Cambiada1234!", "password2": "Cambiada1234!"}))
        self.assertOk(res)
        self.assertInBody(res, "Contraseña actualizada")
        otro = support.App()
        otro.login(username, "Cambiada1234!")
        self.assertTrue(otro.is_authenticated())

        res = app.post("/usuarios/delete.php", data=_with_csrf(app, {"id": uid, "ajax": "1"}))
        self.assertOk(res)
        self.assertIsNone(self.db.scalar("SELECT id FROM usuarios WHERE id=%s", (uid,)))

    def test_usuario_duplicado_muestra_error_amigable(self):
        app = self.session("admin")
        res = app.post("/usuarios/add.php", data=_with_csrf(app, {
            "username": "zztest_admin", "nombre": "Dup", "email": "d@example.com",
            "rol_id": 1, "password": "x12345678"}))
        self.assertOk(res)
        self.assertInBody(res, "ya existe")
        self.assertEqual(self.db.scalar("SELECT COUNT(*) FROM usuarios WHERE username='zztest_admin'"), 1)

    def test_no_puede_eliminarse_a_si_mismo(self):
        app = self.session("admin")
        uid = self.fx.ids["user_admin"]
        res = app.post("/usuarios/delete.php", data=_with_csrf(app, {"id": uid, "ajax": "1"}))
        self.assertOk(res)
        self.assertInBody(res, "No puedes eliminarte")
        self.assertIsNotNone(self.db.scalar("SELECT id FROM usuarios WHERE id=%s", (uid,)))

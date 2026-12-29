"""Autenticación, sesión, bloqueo por intentos y control de permisos."""
from tests.base import BaseTest
from tests import support


class LoginTest(BaseTest):
    def test_password_incorrecta(self):
        app = self.anonymous()
        res = app.post("/public/login.php", data={"username": self.username("admin"), "password": "mala"})
        self.assertOk(res, "login con password incorrecta")
        self.assertInBody(res, "incorrectos")
        self.assertFalse(app.is_authenticated())

    def test_usuario_inexistente(self):
        app = self.anonymous()
        res = app.post("/public/login.php", data={"username": "zztest_noexiste", "password": "x"})
        self.assertInBody(res, "incorrectos")

    def test_usuario_inactivo_no_puede_entrar(self):
        app = self.anonymous()
        res = app.post("/public/login.php", data={"username": "zztest_inactivo", "password": support.config.PASSWORD})
        self.assertInBody(res, "incorrectos")
        self.assertFalse(app.is_authenticated())

    def test_campos_vacios(self):
        app = self.anonymous()
        res = app.post("/public/login.php", data={"username": "", "password": ""})
        self.assertOk(res)
        self.assertFalse(app.is_authenticated())

    def test_login_admin_redirige_dashboard(self):
        app = support.App()
        res = app.login(self.username("admin"))
        self.assertRedirect(res, "/public/dashboard.php")
        self.assertTrue(app.is_authenticated())

    def test_login_operador(self):
        app = support.App()
        res = app.login(self.username("operador"))
        self.assertRedirect(res, "/operador/dashboard.php")
        self.assertTrue(app.is_authenticated())

    def test_session_id_cambia_al_loguearse(self):
        app = self.anonymous()
        app.get("/public/login.php")
        before = app.s.cookies.get("PHPSESSID")
        app.login(self.username("admin"))
        after = app.s.cookies.get("PHPSESSID")
        self.assertTrue(before and after)
        self.assertNotEqual(before, after, "session_regenerate_id no cambió el ID de sesión")

    def test_cookie_de_sesion_httponly_y_samesite(self):
        app = self.anonymous()
        res = app.get("/public/login.php")
        cookie = res.headers.get("Set-Cookie", "")
        self.assertIn("HttpOnly", cookie)
        self.assertIn("SameSite=Lax", cookie)

    def test_logout(self):
        app = self.session("admin")
        self.assertTrue(app.is_authenticated())
        res = app.logout()
        self.assertIn(res.status, (301, 302))
        self.assertFalse(app.is_authenticated())

    def test_bloqueo_tras_cinco_intentos(self):
        app = self.anonymous()
        for _ in range(5):
            app.post("/public/login.php", data={"username": self.username("admin"), "password": "mala"})
        res = app.post("/public/login.php", data={"username": self.username("admin"),
                                                  "password": support.config.PASSWORD})
        self.assertOk(res, "login bloqueado")
        self.assertInBody(res, "Demasiados intentos")
        # Una sesión nueva no está bloqueada
        app2 = support.App()
        app2.login(self.username("admin"))
        self.assertTrue(app2.is_authenticated())


class PermisosTest(BaseTest):
    def test_admin_accede_a_modulos_de_administracion(self):
        app = self.session("admin")
        for path in ("/public/dashboard.php", "/usuarios/list.php", "/admin/configuracion.php",
                     "/admin/permisos.php", "/admin/auditoria.php", "/roles/list.php",
                     "/stock/pendientes_supervisor.php", "/reportes/mayores.php",
                     "/reportes/reportestock.php", "/remitos/list.php", "/agencias/list.php"):
            self.assertOk(app.get(path), f"admin {path}")

    def test_operador_no_accede_a_administracion(self):
        app = self.session("operador")
        denegadas = ["/usuarios/list.php", "/admin/configuracion.php", "/admin/auditoria.php",
                     "/stock/pendientes_supervisor.php", "/reportes/historial_revisiones.php",
                     "/reportes/configuracion.php"]
        for path in denegadas:
            self.assertDenied(app.get(path), f"operador {path}")

    def test_operador_accede_a_su_area(self):
        app = self.session("operador")
        # El operador queda contenido en su circuito
        self.assertRedirect(app.get("/public/dashboard.php"), "/operador/dashboard.php")
        self.assertRedirect(app.get("/stock/list.php"), "/operador/consulta.php")
        for path in ("/operador/dashboard.php", "/operador/consulta.php",
                     "/stock/pendientes_operario.php",
                     "/stock/entrada.php", "/stock/salida.php"):
            self.assertOk(app.get(path), f"operador {path}")
        ajax = app.get("/stock/stock_disponible.php?producto_id=1&cliente_id=1&lugar_id=1",
                       headers={"X-Requested-With": "XMLHttpRequest"})
        self.assertOk(ajax, "operador stock_disponible (ajax)")
        # El rol Operador tiene reportes.ver, reportes.exportar y reportes.mayores.ver
        self.assertOk(app.get("/reportes/mayores.php"), "operador mayores")
        self.assertOk(app.get(f"/reportes/exportar_stock.php?cliente_id={self.fx.ids['cliente']}"),
                      "operador exportar")

    def test_supervisor_aprueba_pero_no_administra(self):
        app = self.session("supervisor")
        self.assertOk(app.get("/stock/pendientes_supervisor.php"), "supervisor pendientes")
        self.assertDenied(app.get("/admin/configuracion.php"), "supervisor configuracion")
        self.assertDenied(app.get("/usuarios/list.php"), "supervisor usuarios")

    def test_consulta_solo_lectura(self):
        app = self.session("consulta")
        self.assertOk(app.get("/stock/list.php"), "consulta stock")
        self.assertDenied(app.get("/reportes/exportar_stock.php"), "consulta exportar")
        self.assertDenied(app.get("/reportes/mayores.php"), "consulta mayores")
        self.assertDenied(app.get("/stock/pendientes_supervisor.php"), "consulta supervisor")
        self.assertDenied(app.get("/admin/configuracion.php"), "consulta configuracion")

    def test_operador_no_puede_crear_roles(self):
        app = self.session("operador")
        self.assertOk(app.get("/roles/list.php"), "operador ve listado de roles")
        nombre = "ZZTEST Rol Hack"
        app.post("/roles/list.php", data={"crear_rol": "1", "nombre_rol": nombre,
                                          "csrf_token": app.csrf()})
        self.assertIsNone(self.db.scalar("SELECT id FROM roles WHERE nombre=%s", (nombre,)),
                          "operador pudo crear un rol sin permiso")

    def test_consulta_no_accede_area_operador(self):
        app = self.session("consulta")
        for path in ("/operador/dashboard.php", "/operador/ingreso.php",
                     "/operador/Salida.php", "/operador/inventario.php",
                     "/operador/consulta.php",
                     "/operador/api.php?action=get_product&codigo=ZZTEST-P1"):
            self.assertDenied(app.get(path), path)

    def test_supervisor_no_accede_area_operador(self):
        app = self.session("supervisor")
        self.assertDenied(app.get("/operador/dashboard.php"), "supervisor área operador")

    def test_consulta_no_puede_alta_directa_stock(self):
        app = self.session("consulta")
        self.assertDenied(app.get("/stock/add.php"), "consulta alta directa")

    def test_consulta_no_accede_revision_operario(self):
        admin = self.session("admin")
        _, grupo = support.entrada(admin, self.fx, self.fx.ids["producto"], 1,
                                   "2026-11-18", "PERM-REV")
        self.assertIsNotNone(grupo, "no se creó la entrada de prueba")
        consulta = self.session("consulta")
        self.assertDenied(
            consulta.get(f"/stock/revision_operario.php?grupo={grupo}"),
            "consulta revisión operario")

    def test_no_se_puede_aprovechar_permiso_por_querystring(self):
        app = self.session("consulta")
        res = app.post("/usuarios/add.php", data={"username": "zztest_hack", "password": "x"})
        self.assertDenied(res, "consulta creando usuario")
        self.assertIsNone(self.db.scalar("SELECT id FROM usuarios WHERE username='zztest_hack'"))


def _nav_html(html):
    import re
    m = re.search(r'<nav class="msm-nav[^"]*".*?</nav>', html, re.S)
    return m.group(0) if m else ""


class NavegacionTest(BaseTest):
    def test_login_consulta_redirige_al_dashboard(self):
        app = self.anonymous()
        res = app.post("/public/login.php", data={"username": self.username("consulta"),
                                                  "password": support.config.PASSWORD})
        self.assertRedirect(res, "/public/dashboard.php")
        self.assertEqual(app.get("/public/dashboard.php").status, 200)

    def test_login_operador_va_al_area_operador(self):
        app = self.anonymous()
        res = app.post("/public/login.php", data={"username": self.username("operador"),
                                                  "password": support.config.PASSWORD})
        self.assertRedirect(res, "/operador/dashboard.php")
        self.assertEqual(app.get("/operador/dashboard.php").status, 200)

    def test_admin_ve_todos_los_menus(self):
        app = self.session("admin")
        nav = _nav_html(app.get("/public/dashboard.php").text)
        self.assertIn("msm-nav", nav)
        for txt in ("Operaciones", "Maestros", "Almacén", "Reportes", "Configuración"):
            self.assertIn(txt, nav, txt)

    def test_consulta_ve_menu_de_lectura(self):
        app = self.session("consulta")
        nav = _nav_html(app.get("/public/dashboard.php").text)
        for txt in ("Maestros", "Clientes", "Consulta de Stock", "Reportes"):
            self.assertIn(txt, nav, txt)
        self.assertNotIn("Nueva Entrada", nav)
        self.assertNotIn("Configuración General", nav)

    def test_operador_ve_solo_su_circuito(self):
        app = self.session("operador")
        dash = app.get("/operador/dashboard.php")
        self.assertOk(dash)
        for txt in ("Revisar Entradas", "Revisar Salidas", "Consultar Stock", "Conteo de Inventario"):
            self.assertIn(txt, dash.text, txt)

        nav = _nav_html(app.get("/stock/pendientes_operario.php").text)
        self.assertIn("msm-nav", nav)
        for txt in ("Revisar Entradas", "Revisar Salidas", "Consultar Stock", "Inventario"):
            self.assertIn(txt, nav, txt)
        for txt in ("Maestros", "Reportes", "Configuración", "Operaciones"):
            self.assertNotIn(txt, nav, txt)

        # El dashboard general queda reservado para los demás roles
        self.assertRedirect(app.get("/public/dashboard.php"), "/operador/dashboard.php")

    def test_navbar_en_paginas_internas(self):
        app = self.session("admin")
        for path in ("/stock/list.php", "/clientes/list.php", "/reportes/reportemov.php",
                     "/usuarios/list.php"):
            res = app.get(path)
            self.assertOk(res, path)
            self.assertIn("msm-nav", res.text, path)

    def test_pendientes_operario_tiene_navegacion(self):
        app = self.session("operador")
        res = app.get("/stock/pendientes_operario.php")
        self.assertOk(res)
        self.assertIn("msm-nav", res.text)

    def test_sin_botones_redundantes_de_dashboard(self):
        """El navbar reemplaza los botones inferiores de Volver/Ir al Dashboard."""
        app = self.session("admin")
        paginas = [
            "/reportes/reportemov.php",
            "/reportes/reportestock.php",
            "/reportes/reportevencimiento.php",
            "/reportes/mayores.php",
            "/categorias/list.php",
            "/stock/list.php",
            "/admin/auditoria.php",
            "/stock/backorders.php",
        ]
        for path in paginas:
            res = app.get(path)
            self.assertOk(res, path)
            self.assertIn("msm-nav", res.text, path)
            self.assertNotIn("Volver al Dashboard", res.text, f"{path} todavía tiene el botón inferior")
            self.assertNotIn("Ir al Dashboard", res.text, f"{path} todavía tiene el botón inferior")

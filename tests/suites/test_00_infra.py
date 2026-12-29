"""Infraestructura, estáticos y exposición de archivos sensibles."""
from tests.base import BaseTest
from tests import support


class InfraTest(BaseTest):
    def test_login_page(self):
        res = self.anonymous().get("/public/login.php")
        self.assertOk(res, "GET login")
        self.assertInBody(res, "name=\"username\"")
        self.assertInBody(res, "name=\"password\"")

    def test_root_redirige_al_login(self):
        res = self.anonymous().get("/")
        self.assertOk(res, "GET /")
        self.assertInBody(res, "Login")

    def test_estaticos(self):
        anon = self.anonymous()
        for path in ("/css/style.css", "/css/entrada.css", "/img/logo.png", "/js/movimiento.js"):
            res = anon.get(path)
            self.assertStatus(res, 200, f"estático {path}")
            self.assertGreater(len(res.resp.content), 0, f"{path} vacío")

    def test_archivos_sensibles_bloqueados(self):
        anon = self.anonymous()
        esperados = {
            "/.env": (403, 404),
            "/config/db.php": (403, 404),
            "/config/env.php": (403, 404),
            "/includes/auth.php": (403, 404),
            "/includes/movimientos_helpers.php": (403, 404),
            "/c2161936_stock.sql": (403, 404),
            "/install/": (403, 404),
            "/install/index.php": (403, 404),
            "/DOCKER.md": (403, 404),
            "/tmp/": (403, 404),
        }
        for path, allowed in esperados.items():
            res = anon.get(path)
            self.assertIn(res.status, allowed, f"{path} debería estar bloqueado, HTTP {res.status}")
            if path.endswith(".env"):
                self.assertNotInBody(res, "DB_PASS", "el .env no debe filtrarse")

        # Los artefactos de Docker requieren la regla nueva en la imagen Apache
        if not self.deployment_rebuilt():
            print("\n  [AVISO] Reglas nuevas de Apache no activas: docker compose up -d --build")
            return
        for path in ("/docker-compose.yml", "/Dockerfile", "/.dockerignore"):
            self.assertIn(anon.get(path).status, (403, 404), f"{path} debería estar bloqueado")

    def test_no_hay_listado_de_directorios(self):
        res = self.anonymous().get("/css/")
        self.assertStatus(res, 403, "listado de directorios css/")

    def test_404(self):
        res = self.anonymous().get("/esto-no-existe-zztest.php")
        self.assertStatus(res, 404, "404")

    def test_api_preflight_cors(self):
        anon = self.anonymous()
        res = anon.s.options(support.config.BASE_URL + "/api/mcp.php", timeout=20)
        self.assertIn(res.status_code, (200, 204))
        self.assertIn("Access-Control-Allow-Origin", res.headers)

    def test_paginas_protegidas_redirigen_al_login(self):
        anon = self.anonymous()
        protegidas = [
            "/public/dashboard.php",
            "/stock/list.php",
            "/stock/entrada.php",
            "/stock/salida.php",
            "/stock/stock_disponible.php",
            "/stock/pendientes_operario.php",
            "/stock/pendientes_supervisor.php",
            "/clientes/list.php",
            "/productos/list.php",
            "/marcas/list.php",
            "/categorias/list.php",
            "/depositos/list.php",
            "/lugares/list.php",
            "/agencias/list.php",
            "/terceros/list.php",
            "/usuarios/list.php",
            "/roles/list.php",
            "/remitos/list.php",
            "/reportes/reportestock.php",
            "/reportes/reportemov.php",
            "/reportes/mayores.php",
            "/admin/configuracion.php",
            "/admin/auditoria.php",
            "/notificaciones/historial.php",
            "/operador/dashboard.php",
        ]
        for path in protegidas:
            res = anon.get(path)
            self.assertIn(res.status, (301, 302), f"{path} sin sesión debería redirigir, HTTP {res.status}")
            self.assertIn("/public/login.php", res.location, f"{path} -> {res.location}")

    def test_login_con_hash_bcrypt_generado(self):
        """Valida que el hash $2y$ generado por la suite es aceptado por PHP."""
        app = support.App()
        app.login(self.username("admin"))
        self.assertTrue(app.is_authenticated())

    def test_directorio_tests_no_expuesto(self):
        """El código de pruebas no debe servirse por HTTP (credenciales, fixtures)."""
        if not self.deployment_rebuilt():
            print("\n  [AVISO] /tests accesible hasta reconstruir la imagen: "
                  "docker compose up -d --build")
            self.skipTest("requiere rebuild de la imagen Apache")
        self.assertIn(self.anonymous().get("/tests/config.py").status, (403, 404))

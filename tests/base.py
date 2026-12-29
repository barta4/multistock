"""Clase base de las pruebas: sesiones por rol, limpieza y aserciones."""
import unittest

from . import support

FIXTURES = None


class BaseTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.fx = FIXTURES
        cls.db = FIXTURES.db

    def setUp(self):
        self.fx.cleanup_flows()

    def tearDown(self):
        self.fx.cleanup_flows()

    # ------------------------------------------------------------------
    def username(self, role):
        return self.fx.db.scalar("SELECT username FROM usuarios WHERE id=%s",
                                 (self.fx.ids["user_" + role],))

    def session(self, role="admin"):
        app = support.App()
        app.login(self.username(role))
        return app

    def anonymous(self):
        return support.App()

    def api_token(self):
        return self.db.scalar("SELECT valor FROM configuracion WHERE clave='api_token_1'")

    def deployment_rebuilt(self):
        """True si la imagen Apache incluye las reglas nuevas (tests/ y Dockerfile bloqueados)."""
        return self.anonymous().get("/tests/config.py").status in (403, 404)

    # ------------------------------------------------------------------
    def assertStatus(self, res, expected, msg=""):
        self.assertEqual(res.status, expected, f"{msg} -> HTTP {res.status}: {res.text[:500]!r}")

    def assertRedirect(self, res, contains="", msg=""):
        self.assertIn(res.status, (301, 302, 303), f"{msg} -> esperaba redirección, HTTP {res.status}")
        if contains:
            self.assertIn(contains, res.location, f"{msg} -> Location={res.location!r}")

    def assertOk(self, res, msg=""):
        self.assertStatus(res, 200, msg)

    def assertDenied(self, res, msg=""):
        self.assertIn(res.status, (401, 403), f"{msg} -> esperaba 401/403, HTTP {res.status}")

    def assertInBody(self, res, text, msg=""):
        self.assertIn(text, res.text, f"{msg} -> no se encontró {text!r} en la respuesta: {res.text[:400]!r}")

    def assertNotInBody(self, res, text, msg=""):
        self.assertNotIn(text, res.text, f"{msg} -> texto inesperado {text!r}: {res.text[:400]!r}")

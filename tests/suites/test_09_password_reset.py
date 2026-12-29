"""Recuperación de contraseña: tokens, expiración, reutilización y envío real."""
import hashlib
import os
import re
import secrets
import time
import uuid

import requests

from tests.base import BaseTest
from tests import support


MAILPIT_URL = os.environ.get("WMS_MAILPIT_URL", "http://localhost:8025")
CAPTURE_FILE = os.environ.get("WMS_MAIL_CAPTURE_FILE", "")


class PasswordResetBase(BaseTest):
    def _crear_usuario(self, activo=1, password="OldPass123!"):
        suffix = uuid.uuid4().hex[:8]
        username = f"zztest_reset_{suffix}"
        email = f"{username}@example.com"
        uid = self.db.insert("usuarios", {
            "username": username, "password_hash": support.php_hash(password),
            "nombre": "Reset Test", "email": email, "rol_id": 1, "activo": activo})
        self.addCleanup(lambda: self.db.exec("DELETE FROM usuarios WHERE id=%s", (uid,)))
        self.addCleanup(lambda: self.db.exec("DELETE FROM password_resets WHERE user_id=%s", (uid,)))
        return uid, username, email

    def _crear_token(self, uid, raw=None, minutes=60, used=0):
        raw = raw or secrets.token_hex(32)
        self.db.exec("DELETE FROM password_resets WHERE user_id=%s", (uid,))
        self.db.exec(
            "INSERT INTO password_resets (user_id, token, expires_at, created_at, used) "
            "VALUES (%s, %s, DATE_ADD(NOW(), INTERVAL %s MINUTE), NOW(), %s)",
            (uid, hashlib.sha256(raw.encode()).hexdigest(), minutes, used))
        return raw

    def _solicitar(self, email):
        app = self.anonymous()
        return app.post("/public/login.php", data={"reset_password": "1", "email": email})

    # --- transporte de correo (Mailpit o archivo de captura) -----------------
    def _mailpit_limpiar(self):
        try:
            requests.delete(MAILPIT_URL + "/api/v1/messages", timeout=3)
        except Exception:
            pass

    def _mailpit_mensajes(self):
        try:
            r = requests.get(MAILPIT_URL + "/api/v1/messages", timeout=3)
            if r.ok:
                return r.json().get("messages", [])
        except Exception:
            pass
        return None

    def _mailpit_html(self, msg_id):
        r = requests.get(f"{MAILPIT_URL}/api/v1/message/{msg_id}", timeout=5)
        r.raise_for_status()
        data = r.json()
        return data.get("HTML") or data.get("Text") or ""

    def _transporte_disponible(self):
        return bool(CAPTURE_FILE) or self._mailpit_mensajes() is not None

    def _limpiar_correo(self):
        if CAPTURE_FILE:
            try:
                os.remove(CAPTURE_FILE)
            except FileNotFoundError:
                pass
        else:
            self._mailpit_limpiar()

    def _esperar_email(self, email, timeout=8):
        """Devuelve el HTML del email dirigido a `email` o None."""
        if CAPTURE_FILE:
            for _ in range(timeout * 5):
                if os.path.exists(CAPTURE_FILE):
                    return open(CAPTURE_FILE, encoding="utf-8", errors="replace").read()
                time.sleep(0.2)
            return None

        if self._mailpit_mensajes() is None:
            return None
        for _ in range(timeout * 2):
            for msg in self._mailpit_mensajes() or []:
                destinatarios = [t.get("Address", "") for t in msg.get("To", [])]
                if email in destinatarios:
                    return self._mailpit_html(msg["ID"])
            time.sleep(0.5)
        return None

    def _token_del_email(self, html):
        m = re.search(r"reset_password\.php\?token=([a-f0-9]{64})", html or "")
        return m.group(1) if m else None


class ResetPaginaTest(PasswordResetBase):
    def test_sin_token(self):
        res = self.anonymous().get("/public/reset_password.php")
        self.assertOk(res)
        self.assertInBody(res, "no proporcionado")

    def test_token_invalido(self):
        res = self.anonymous().get("/public/reset_password.php?token=" + "a" * 64)
        self.assertOk(res)
        self.assertInBody(res, "inválido o ha expirado")

    def test_token_valido_muestra_formulario(self):
        uid, username, _ = self._crear_usuario()
        raw = self._crear_token(uid)
        res = self.anonymous().get(f"/public/reset_password.php?token={raw}")
        self.assertOk(res)
        self.assertInBody(res, username)
        self.assertInBody(res, 'name="new_password"')

    def test_token_expirado(self):
        uid, _, _ = self._crear_usuario()
        raw = self._crear_token(uid, minutes=-5)
        res = self.anonymous().get(f"/public/reset_password.php?token={raw}")
        self.assertOk(res)
        self.assertInBody(res, "inválido o ha expirado")
        self.assertNotInBody(res, 'name="new_password"')

    def test_token_ya_usado(self):
        uid, _, _ = self._crear_usuario()
        raw = self._crear_token(uid, used=1)
        res = self.anonymous().get(f"/public/reset_password.php?token={raw}")
        self.assertOk(res)
        self.assertInBody(res, "inválido o ha expirado")

    def test_usuario_inactivo(self):
        uid, _, _ = self._crear_usuario(activo=0)
        raw = self._crear_token(uid)
        res = self.anonymous().get(f"/public/reset_password.php?token={raw}")
        self.assertOk(res)
        self.assertInBody(res, "inválido o ha expirado")


class ResetProcesoTest(PasswordResetBase):
    def test_cambio_exitoso_y_login(self):
        uid, username, _ = self._crear_usuario(password="OldPass123!")
        raw = self._crear_token(uid)
        app = self.anonymous()
        res = app.post("/public/reset_password.php?token=" + raw, data={
            "token": raw, "new_password": "NuevaPass123!", "confirm_password": "NuevaPass123!"})
        self.assertOk(res)
        self.assertInBody(res, "actualizada exitosamente")

        row = self.db.one("SELECT used FROM password_resets WHERE user_id=%s", (uid,))
        self.assertEqual(int(row["used"]), 1)

        nuevo = support.App()
        nuevo.login(username, "NuevaPass123!")
        self.assertTrue(nuevo.is_authenticated())

        viejo = support.App()
        res_viejo = viejo.post("/public/login.php", data={"username": username, "password": "OldPass123!"})
        self.assertInBody(res_viejo, "incorrectos")

    def test_reutilizacion_del_token(self):
        uid, _, _ = self._crear_usuario()
        raw = self._crear_token(uid)
        app = self.anonymous()
        app.post("/public/reset_password.php?token=" + raw, data={
            "token": raw, "new_password": "NuevaPass123!", "confirm_password": "NuevaPass123!"})
        res = app.post("/public/reset_password.php?token=" + raw, data={
            "token": raw, "new_password": "OtraPass123!", "confirm_password": "OtraPass123!"})
        self.assertOk(res)
        self.assertInBody(res, "expirado o ya fue utilizado")

    def test_password_corta(self):
        uid, _, _ = self._crear_usuario()
        raw = self._crear_token(uid)
        before = self.db.scalar("SELECT password_hash FROM usuarios WHERE id=%s", (uid,))
        res = self.anonymous().post("/public/reset_password.php?token=" + raw, data={
            "token": raw, "new_password": "corta", "confirm_password": "corta"})
        self.assertOk(res)
        self.assertInBody(res, "8 caracteres")
        self.assertEqual(self.db.scalar("SELECT password_hash FROM usuarios WHERE id=%s", (uid,)), before)

    def test_password_no_coinciden(self):
        uid, _, _ = self._crear_usuario()
        raw = self._crear_token(uid)
        before = self.db.scalar("SELECT password_hash FROM usuarios WHERE id=%s", (uid,))
        res = self.anonymous().post("/public/reset_password.php?token=" + raw, data={
            "token": raw, "new_password": "NuevaPass123!", "confirm_password": "OtraPass123!"})
        self.assertOk(res)
        self.assertInBody(res, "no coinciden")
        self.assertEqual(self.db.scalar("SELECT password_hash FROM usuarios WHERE id=%s", (uid,)), before)

    def test_token_se_guarda_hasheado(self):
        uid, _, email = self._crear_usuario()
        if not self._transporte_disponible():
            self.skipTest("Sin transporte de correo configurado (Mailpit/SMTP)")
        self.db.exec("DELETE FROM password_resets WHERE user_id=%s", (uid,))
        self._limpiar_correo()
        res = self._solicitar(email)
        self.assertInBody(res, "Se ha enviado")

        html = self._esperar_email(email)
        raw = self._token_del_email(html)
        self.assertIsNotNone(raw, "no se pudo extraer el token del email")

        row = self.db.one("SELECT token FROM password_resets WHERE user_id=%s", (uid,))
        self.assertIsNotNone(row)
        self.assertRegex(row["token"], r"^[a-f0-9]{64}$")
        self.assertNotEqual(row["token"], raw, "el token guardado no debe ser el original")
        self.assertEqual(row["token"], hashlib.sha256(raw.encode()).hexdigest(),
                         "el token guardado debe ser el SHA-256 del enviado")
        expira = self.db.scalar(
            "SELECT TIMESTAMPDIFF(MINUTE, NOW(), expires_at) FROM password_resets WHERE user_id=%s", (uid,))
        self.assertTrue(55 <= int(expira) <= 61, f"expiración inesperada: {expira} min")


class ResetSolicitudTest(PasswordResetBase):
    def test_email_vacio(self):
        res = self._solicitar("")
        self.assertOk(res)
        self.assertInBody(res, "ingresa tu email")

    def test_email_invalido(self):
        res = self._solicitar("no-es-email")
        self.assertOk(res)
        self.assertInBody(res, "Email inválido")

    def test_email_inexistente_no_revela(self):
        res = self._solicitar("zztest_noexiste_reset@example.com")
        self.assertOk(res)
        self.assertInBody(res, "Si el email existe")
        self.assertIsNone(self.db.scalar(
            "SELECT pr.id FROM password_resets pr JOIN usuarios u ON u.id=pr.user_id "
            "WHERE u.email='zztest_noexiste_reset@example.com'"))

    def test_cooldown_no_regenera_token(self):
        uid, _, email = self._crear_usuario()
        if not self._transporte_disponible():
            self.skipTest("Sin transporte de correo configurado (Mailpit/SMTP)")
        self.db.exec("DELETE FROM password_resets WHERE user_id=%s", (uid,))
        self._limpiar_correo()
        r1 = self._solicitar(email)
        if "Se ha enviado" not in r1.text:
            self.skipTest("Sin transporte de correo configurado (Mailpit/SMTP)")
        h1 = self.db.scalar("SELECT token FROM password_resets WHERE user_id=%s", (uid,))
        r2 = self._solicitar(email)
        self.assertOk(r2)
        self.assertInBody(r2, "Si el email existe")
        h2 = self.db.scalar("SELECT token FROM password_resets WHERE user_id=%s", (uid,))
        self.assertEqual(h1, h2, "el cooldown de 60s debería conservar el token")


class ResetEmailE2ETest(PasswordResetBase):
    def test_email_real_link_y_cambio(self):
        uid, username, email = self._crear_usuario()
        if not self._transporte_disponible():
            self.skipTest("Mailpit no disponible: docker compose up -d")
        self.db.exec("DELETE FROM password_resets WHERE user_id=%s", (uid,))
        self._limpiar_correo()

        res = self._solicitar(email)
        if "Se ha enviado" not in res.text:
            self.skipTest("Sin transporte de correo (Mailpit/SMTP): docker compose up -d")

        html = self._esperar_email(email)
        self.assertIsNotNone(html, "no llegó el email de recuperación")
        token = self._token_del_email(html)
        self.assertIsNotNone(token, "el email no contiene el link con token")

        link = f"/public/reset_password.php?token={token}"
        form = self.anonymous().get(link)
        self.assertOk(form)
        self.assertInBody(form, username)

        cambio = self.anonymous().post(link, data={
            "token": token, "new_password": "EmailPass123!", "confirm_password": "EmailPass123!"})
        self.assertOk(cambio)
        self.assertInBody(cambio, "actualizada exitosamente")

        login = support.App()
        login.login(username, "EmailPass123!")
        self.assertTrue(login.is_authenticated())

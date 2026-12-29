"""Integridad de datos, cancelaciones, auditoría y hallazgos de seguridad conocidos."""
import unittest

from tests.base import BaseTest
from tests import support


class IntegridadTest(BaseTest):
    def test_stock_neto_igual_a_movimientos_aprobados(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 10, "2026-01-01", "ZZ-INT-1")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-01-02", "ZZ-INT-1")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 4, observaciones="ZZTEST integridad")
        support.revisar(app, self.fx, grupo, [4])
        support.aprobar(app, grupo)

        row = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-INT-1")
        self.assertEqual(float(row["cantidad"]), 11.0)

        impacto = self.db.scalar(
            "SELECT SUM(CASE WHEN m.tipo='entrada' THEN COALESCE(m.cantidad_revisada, m.cantidad) "
            "WHEN m.tipo='salida' THEN -COALESCE(m.cantidad_revisada, m.cantidad) ELSE 0 END) "
            "FROM movimientos_stock m WHERE m.stock_id=%s AND m.estado='aprobado'", (row["id"],))
        self.assertEqual(float(impacto or 0), float(row["cantidad"]))

    def test_movimientos_aprobados_tienen_stock(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 3, "2026-02-01", "ZZ-INT-2")
        huerfanos = self.db.q(
            "SELECT id, tipo FROM movimientos_stock WHERE cliente_id=%s AND estado='aprobado' "
            "AND tipo IN ('entrada','ajuste') AND stock_id IS NULL", (self.fx.ids["cliente"],))
        self.assertEqual(len(huerfanos), 0, "movimientos de suma aprobados sin stock_id")

    def test_no_hay_stock_negativo(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 3, "2026-02-01", "ZZ-INT-3")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 2, observaciones="ZZTEST integridad 2")
        support.revisar(app, self.fx, grupo, [2])
        support.aprobar(app, grupo)
        negativos = self.db.q("SELECT id, cantidad FROM stock WHERE cliente_id=%s AND cantidad < 0",
                              (self.fx.ids["cliente"],))
        self.assertEqual(len(negativos), 0)

    def test_remito_de_operacion_aprobada_queda_emitido(self):
        app = self.session("admin")
        grupo = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 1, "2026-02-02", "ZZ-INT-4")
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grupo,)), "emitido")

    def test_cancelar_libera_reserva_y_audita(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 10, "2026-03-01", "ZZ-CANCEL")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 4, observaciones="ZZTEST cancelar")

        cancel = app.post("/stock/revision_operario.php?grupo=" + grupo, data={
            "csrf_token": app.csrf(), "accion": "anular_operacion",
            "motivo_anulacion": "ZZTEST anulación de prueba"})
        self.assertRedirect(cancel, "ok_anulado=1")
        self.assertEqual(self.db.scalar(
            "SELECT estado FROM movimientos_stock WHERE grupo_operacion=%s", (grupo,)), "rechazado")

        audit = self.db.q("SELECT accion FROM auditoria WHERE usuario_id=%s",
                          (self.fx.ids["user_admin"],))
        self.assertTrue(any("cancel" in (a["accion"] or "").lower() for a in audit),
                        "no se registró la auditoría de cancelación")

        # La reserva liberada permite una nueva salida completa
        res2, grupo2 = support.salida(app, self.fx, self.fx.ids["producto"], 10, observaciones="ZZTEST cancelar 2")
        movs2 = support.movimientos(self.fx, grupo2)
        self.assertEqual(len(movs2), 1)
        self.assertEqual(movs2[0]["estado"], "pendiente")

    def test_anulacion_sin_motivo_rechazada(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 1, "2026-03-01", "ZZ-CANCEL2")
        cancel = app.post("/stock/revision_operario.php?grupo=" + grupo, data={
            "csrf_token": app.csrf(), "accion": "anular_operacion", "motivo_anulacion": ""})
        self.assertOk(cancel)
        self.assertInBody(cancel, "motivo")
        self.assertEqual(self.db.scalar("SELECT estado FROM movimientos_stock WHERE grupo_operacion=%s", (grupo,)),
                         "pendiente")

    def test_escapado_xss_en_listados(self):
        app = self.session("admin")
        nombre = 'AAA-ZZTEST <script>alert("xss")</script>'
        cid = self.db.insert("clientes", {"razon_social": nombre, "ruc": "998877660011", "tipo": "cliente"})
        res = app.get("/clientes/list.php")
        self.assertOk(res)
        self.assertNotInBody(res, '<script>alert("xss")</script>')
        self.assertInBody(res, "&lt;script&gt;", "el nombre debería mostrarse escapado")
        self.db.exec("DELETE FROM clientes WHERE id=%s", (cid,))

    def test_login_no_filtra_errores_de_base(self):
        res = self.anonymous().get("/public/login.php")
        self.assertNotInBody(res, "SQLSTATE")
        self.assertNotInBody(res, "PDOException")

    def test_public_index_no_expone_phpinfo(self):
        anon = self.anonymous()
        res = anon.get("/public/index.php")
        self.assertIn(res.status, (301, 302), "index debería redirigir")
        self.assertNotInBody(res, "phpinfo")
        self.assertNotInBody(res, "PHP Version")


class SeguridadTest(BaseTest):
    """Regresiones de los hallazgos corregidos (permisos y CSRF)."""

    def test_consulta_no_puede_crear_entradas(self):
        app = self.session("consulta")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 1, "2026-04-01", "ZZ-PERM-1")
        self.assertDenied(res, "consulta creando entrada")
        self.assertIsNone(grupo, "el rol Consulta pudo crear una entrada de stock")

    def test_consulta_no_puede_crear_salidas(self):
        app = self.session("consulta")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 1, observaciones="ZZTEST permiso salida")
        self.assertDenied(res, "consulta creando salida")
        self.assertIsNone(grupo, "el rol Consulta pudo crear una salida de stock")

    def test_consulta_no_puede_crear_agencias(self):
        app = self.session("consulta")
        nombre = "ZZTEST Agencia Permiso"
        res = app.post("/agencias/add.php", data={"csrf_token": app.csrf(),
                                                  "nombre": nombre, "telefono": "", "direccion": "", "contacto": ""})
        self.assertDenied(res, "consulta creando agencia")
        self.assertIsNone(self.db.scalar("SELECT id FROM agencias WHERE nombre=%s", (nombre,)))

    def test_consulta_no_accede_a_rechazados(self):
        app = self.session("consulta")
        self.assertDenied(app.get("/stock/rechazados_ajuste.php"), "consulta rechazados")

    def test_consulta_no_puede_eliminar_rechazados(self):
        admin = self.session("admin")
        res, grupo = support.entrada(admin, self.fx, self.fx.ids["producto"], 1,
                                     "2026-11-03", "ZZ-RECH-PERM")
        admin.post(f"/stock/revision_operario.php?grupo={grupo}", data={
            "csrf_token": admin.csrf(), "accion": "anular_operacion",
            "motivo_anulacion": "ZZTEST anulación"})
        mov = support.movimientos(self.fx, grupo)[0]
        consulta = self.session("consulta")
        res = consulta.post("/stock/rechazados_ajuste.php", data={
            "csrf_token": consulta.csrf(), "eliminar_movimiento": "1",
            "movimiento_id": mov["id"]})
        self.assertDenied(res, "consulta eliminando rechazado")
        self.assertIsNotNone(
            self.db.scalar("SELECT id FROM movimientos_stock WHERE id=%s", (mov["id"],)),
            "el movimiento rechazado fue eliminado por un rol sin permiso")

    def test_rechazados_no_elimina_sin_csrf(self):
        admin = self.session("admin")
        res, grupo = support.entrada(admin, self.fx, self.fx.ids["producto"], 1,
                                     "2026-11-04", "ZZ-RECH-CSRF")
        admin.post(f"/stock/revision_operario.php?grupo={grupo}", data={
            "csrf_token": admin.csrf(), "accion": "anular_operacion",
            "motivo_anulacion": "ZZTEST anulación"})
        mov = support.movimientos(self.fx, grupo)[0]
        res = admin.post("/stock/rechazados_ajuste.php", data={
            "eliminar_movimiento": "1", "movimiento_id": mov["id"]})
        self.assertOk(res)
        self.assertInBody(res, "CSRF")
        self.assertIsNotNone(
            self.db.scalar("SELECT id FROM movimientos_stock WHERE id=%s", (mov["id"],)),
            "el movimiento rechazado se eliminó sin token CSRF")

    def test_rechazados_ajuste_no_duplica_impacto_en_stock(self):
        admin = self.session("admin")
        support.aprobar_entrada(admin, self.fx, self.fx.ids["producto"], 10, "2026-05-01", "ZZ-RECH-NO-DUP")
        stk = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-RECH-NO-DUP")

        # Crear una salida y anularla para tener un movimiento rechazado asociado a ese stock
        _, g_sal = support.salida(admin, self.fx, self.fx.ids["producto"], 2, lote_stock_id=stk["id"])
        admin.post(f"/stock/revision_operario.php?grupo={g_sal}", data={
            "csrf_token": admin.csrf(), "accion": "anular_operacion",
            "motivo_anulacion": "ZZTEST rechazo para ajuste"
        })

        # Registrar ajuste de +3 desde rechazados_ajuste.php: NO debe tocar stock hasta aprobarse
        res = admin.post("/stock/rechazados_ajuste.php", data={
            "csrf_token": admin.csrf(), "ajustar": "1",
            "stock_id": stk["id"], "cantidad_ajuste": "3", "observaciones": "ZZTEST ajuste rechazados"
        })
        self.assertOk(res)
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-RECH-NO-DUP")["cantidad"]), 10.0,
                         "el ajuste pendiente no debe impactar stock antes de aprobarse")

        mov_aj = self.db.one(
            "SELECT * FROM movimientos_stock WHERE stock_id=%s AND tipo='ajuste' AND estado='pendiente' ORDER BY id DESC LIMIT 1",
            (stk["id"],)
        )
        self.assertIsNotNone(mov_aj)
        support.revisar(admin, self.fx, mov_aj["grupo_operacion"], [3])
        support.aprobar(admin, mov_aj["grupo_operacion"])
        # Al aprobarse impacta UNA sola vez: 10 + 3 = 13 (no 16)
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-RECH-NO-DUP")["cantidad"]), 13.0)

    def test_alta_de_usuario_valida_csrf(self):
        app = self.session("admin")
        username = "zztest_sin_csrf"
        res = app.post("/usuarios/add.php", data={"username": username, "nombre": "Sin CSRF",
                                                  "email": "x@example.com", "rol_id": 1, "password": "Abc12345!"})
        self.assertOk(res)
        self.assertInBody(res, "CSRF")
        self.assertIsNone(self.db.scalar("SELECT id FROM usuarios WHERE username=%s", (username,)))

    def test_borrado_de_usuario_valida_csrf(self):
        uid = self.db.insert("usuarios", {
            "username": "zztest_borrado", "password_hash": support.php_hash("X12345678!"),
            "nombre": "Borrado", "email": "b@example.com", "rol_id": 1, "activo": 1})
        app = self.session("admin")
        res = app.post("/usuarios/delete.php", data={"id": uid, "ajax": "1"})
        self.assertOk(res)
        self.assertFalse(res.json["ok"])
        self.assertIsNotNone(self.db.scalar("SELECT id FROM usuarios WHERE id=%s", (uid,)))

    def test_baja_de_agencia_requiere_post_y_csrf(self):
        app = self.session("admin")
        nombre = "ZZTEST Agencia GET"
        aid = self.db.insert("agencias", {"nombre": nombre, "activo": 1})
        res = app.get(f"/agencias/delete.php?id={aid}")
        self.assertStatus(res, 405)
        self.assertIsNotNone(self.db.scalar("SELECT id FROM agencias WHERE id=%s", (aid,)))
        sin_csrf = app.post("/agencias/delete.php", data={"id": aid})
        self.assertStatus(sin_csrf, 403)
        self.assertIsNotNone(self.db.scalar("SELECT id FROM agencias WHERE id=%s", (aid,)))
        ok = app.post("/agencias/delete.php", data={"id": aid, "csrf_token": app.csrf()})
        self.assertRedirect(ok, "status=deleted")
        self.assertIsNone(self.db.scalar("SELECT id FROM agencias WHERE id=%s", (aid,)))

    def test_api_entrada_respeta_fecha_ingreso(self):
        res = support.api(self.anonymous(), "entrada_stock", self.api_token(),
                          producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                          cantidad=1, lote="ZZ-API-FECHA", lugar="ZZTEST-L1",
                          fecha_ingreso="2026-09-09")
        self.assertTrue(res.json["ok"], res.json)
        mov = support.movimientos(self.fx, res.json["grupo_operacion"])[0]
        self.assertEqual(mov["fecha_ingreso"], "2026-09-09")

    def test_csrf_y_whitelist_en_configuracion_roles_y_cliente(self):
        app = self.session("admin")

        # 1. admin/configuracion.php sin CSRF -> bloqueado y no inserta clave arbitraria
        r_cfg = app.post("/admin/configuracion.php", data={"clave_arbitraria": "hacked"})
        self.assertOk(r_cfg)
        self.assertInBody(r_cfg, "CSRF")
        self.assertIsNone(self.db.scalar("SELECT valor FROM configuracion WHERE clave='clave_arbitraria'"))

        # Con CSRF válido tampoco debe insertar claves fuera de whitelist
        r_cfg_ok = app.post("/admin/configuracion.php", data={
            "csrf_token": app.csrf(),
            "clave_arbitraria": "hacked",
        })
        self.assertOk(r_cfg_ok)
        self.assertIsNone(self.db.scalar("SELECT valor FROM configuracion WHERE clave='clave_arbitraria'"))

        # 2. roles/list.php sin CSRF -> no crea el rol
        r_rol = app.post("/roles/list.php", data={"crear_rol": "1", "nombre_rol": "ZZTEST_ROL_SIN_CSRF"})
        self.assertOk(r_rol)
        self.assertInBody(r_rol, "CSRF")
        self.assertIsNone(self.db.scalar("SELECT id FROM roles WHERE nombre='ZZTEST_ROL_SIN_CSRF'"))

        # 3. clientes/cliente.php sin CSRF -> no crea lote
        cid = self.fx.ids["cliente"]
        r_lote = app.post(f"/clientes/cliente.php?cliente_id={cid}", data={
            "accion_lote": "crear",
            "lote": "ZZ-CSRF-LOTE",
            "producto_id": self.fx.ids["producto"],
            "lugar_id": self.fx.ids["lugar"],
        })
        self.assertRedirect(r_lote, "cliente.php")
        self.assertIsNone(self.db.scalar("SELECT id FROM stock WHERE lote='ZZ-CSRF-LOTE'"))

        # 4. notificaciones/historial.php sin CSRF -> HTTP 403
        r_not = app.post("/notificaciones/historial.php", data={"ajax": "1", "accion": "marcar_todo_leido"})
        self.assertStatus(r_not, 403)

    def test_invalidacion_global_de_cache_de_permisos(self):
        admin = self.session("admin")
        consulta = self.session("consulta")

        # Consulta inicialmente no tiene acceso a stock.entrada.crear (403)
        self.assertStatus(consulta.get("/stock/entrada.php"), 403)

        perm_id = int(self.db.scalar("SELECT id FROM permisos WHERE clave='stock.entrada.crear'"))
        uid_consulta = int(self.fx.ids["user_consulta"])

        # Admin concede el permiso directo -> la sesión YA ABIERTA de consulta debe verlo de inmediato
        r_grant = admin.post("/admin/permisos.php", data={
            "csrf_token": admin.csrf(),
            "accion": "guardar_usuario",
            "usuario_id": uid_consulta,
            "grants[]": perm_id,
        })
        self.assertOk(r_grant)
        self.assertOk(consulta.get("/stock/entrada.php"),
                      "la sesión activa debe refrescar su caché al cambiar permisos_version")

        # Admin revoca el override -> la sesión activa de consulta vuelve a recibir 403
        r_revoke = admin.post("/admin/permisos.php", data={
            "csrf_token": admin.csrf(),
            "accion": "guardar_usuario",
            "usuario_id": uid_consulta,
        })
        self.assertOk(r_revoke)
        self.assertStatus(consulta.get("/stock/entrada.php"), 403)

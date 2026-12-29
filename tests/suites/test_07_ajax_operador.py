"""AJAX, notificaciones, área operador y APIs internas (edición/auditoría)."""
from tests.base import BaseTest
from tests import support


class NotificacionesTest(BaseTest):
    def _crear(self, mensaje="ZZTEST notificación"):
        return self.db.insert("notificaciones", {
            "usuario_id": self.fx.ids["user_admin"], "mensaje": mensaje,
            "url": "/public/dashboard.php", "leido": 0, "tipo": "info"})

    def test_keepalive_anonimo(self):
        res = self.anonymous().get("/ajax/keepalive.php")
        self.assertOk(res)
        self.assertFalse(res.json["logged_in"])

    def test_keepalive_logueado(self):
        app = self.session("admin")
        res = app.get("/ajax/keepalive.php")
        self.assertOk(res)
        self.assertTrue(res.json["success"])
        self.assertTrue(res.json["logged_in"])
        self.assertEqual(res.json["username"], "zztest_admin")

    def test_get_notificaciones(self):
        app = self.session("admin")
        self._crear("ZZTEST notif 1")
        self._crear("ZZTEST notif 2")
        res = app.get("/ajax/get_notificaciones.php")
        self.assertOk(res)
        data = res.json
        self.assertTrue(data["success"])
        self.assertGreaterEqual(data["unread_count"], 2)
        self.assertTrue(any("ZZTEST notif" in n.get("mensaje", "") for n in data["notifications"]))

    def test_marcar_todas_leidas(self):
        app = self.session("admin")
        self._crear()
        res = app.s.post(support.config.BASE_URL + "/ajax/marcar_leido.php",
                         json={"id": "all", "csrf_token": app.csrf()}, timeout=30)
        self.assertEqual(res.status_code, 200)
        self.assertTrue(res.json()["success"])
        pendientes = self.db.scalar(
            "SELECT COUNT(*) FROM notificaciones WHERE usuario_id=%s AND leido=0",
            (self.fx.ids["user_admin"],))
        self.assertEqual(int(pendientes), 0)

    def test_marcar_una_notificacion(self):
        app = self.session("admin")
        nid = self._crear("ZZTEST notif individual")
        res = app.s.post(support.config.BASE_URL + "/ajax/marcar_notificacion.php",
                         json={"id": nid, "csrf_token": app.csrf()}, timeout=30)
        self.assertEqual(res.status_code, 200)
        self.assertTrue(res.json()["success"])
        self.assertEqual(int(self.db.scalar("SELECT leido FROM notificaciones WHERE id=%s", (nid,))), 1)

    def test_historial_notificaciones(self):
        app = self.session("admin")
        self._crear("ZZTEST historial")
        res = app.get("/notificaciones/historial.php")
        self.assertOk(res)
        self.assertInBody(res, "ZZTEST historial")

    def test_get_notificaciones_sin_sesion(self):
        res = self.anonymous().get("/ajax/get_notificaciones.php")
        self.assertRedirect(res, "/public/login.php")


class ChatbotTest(BaseTest):
    def test_sin_historial(self):
        app = self.session("admin")
        res = app.s.post(support.config.BASE_URL + "/ajax/chatbot_handler.php", json={}, timeout=30)
        self.assertEqual(res.status_code, 200)
        self.assertIn("respuesta", res.json())

    def test_sin_api_key_responde_sin_romper(self):
        app = self.session("admin")
        res = app.s.post(support.config.BASE_URL + "/ajax/chatbot_handler.php",
                         json={"history": [{"role": "user", "parts": [{"text": "hola"}]}]},
                         timeout=30)
        self.assertEqual(res.status_code, 200)
        self.assertIn("respuesta", res.json())

    def test_sin_sesion(self):
        res = self.anonymous().s.post(support.config.BASE_URL + "/ajax/chatbot_handler.php",
                                      json={"history": []}, timeout=30, allow_redirects=False)
        self.assertEqual(res.status_code, 302)


class BusquedasAjaxTest(BaseTest):
    def test_buscar_clientes(self):
        app = self.session("admin")
        res = app.get("/ajax/buscar_clientes.php?q=ZZTEST")
        self.assertOk(res)
        data = res.json
        self.assertTrue(any("ZZTEST" in c.get("razon_social", "") for c in data))

    def test_buscar_clientes_sin_sesion(self):
        res = self.anonymous().get("/ajax/buscar_clientes.php?q=ZZTEST")
        self.assertRedirect(res, "/public/login.php")

    def test_lote_info(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 3, "2026-06-01", "ZZ-LOTE-INFO",
                                vencimiento="2027-06-01")
        res = app.get(f"/api/lote_info.php?producto_id={self.fx.ids['producto']}&lote=ZZ-LOTE-INFO")
        self.assertOk(res)
        self.assertTrue(res.json["success"], res.json)

    def test_lote_info_sin_sesion(self):
        res = self.anonymous().get("/api/lote_info.php?producto_id=1&lote=X")
        self.assertStatus(res, 401)
        self.assertFalse(res.json["success"])

    def test_buscar_movimiento(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-06-01", "ZZ-BUSCAR")
        mov = support.movimientos(self.fx, grupo)[0]
        res = app.get(f"/api/buscar_movimiento.php?movimiento_id={mov['id']}&cliente_id={self.fx.ids['cliente']}")
        self.assertOk(res)
        self.assertTrue(res.json["ok"], res.json)
        self.assertEqual(int(res.json["movimiento"]["id"]), int(mov["id"]))

    def test_buscar_movimiento_de_otro_cliente(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 1, "2026-06-01", "ZZ-BUSCAR2")
        mov = support.movimientos(self.fx, grupo)[0]
        res = app.get(f"/api/buscar_movimiento.php?movimiento_id={mov['id']}&cliente_id={self.fx.ids['cliente2']}")
        self.assertOk(res)
        self.assertFalse(res.json["ok"])

    def test_buscar_movimiento_sin_sesion(self):
        res = self.anonymous().get("/api/buscar_movimiento.php?movimiento_id=1")
        self.assertOk(res)
        self.assertFalse(res.json["ok"])


class OperadorTest(BaseTest):
    def test_login_operador_roles(self):
        for rol in ("operador", "admin"):
            app = support.App()
            res = app.login_operador(self.username(rol))
            self.assertRedirect(res, "dashboard.php")
            self.assertTrue(app.is_authenticated(), rol)
        app = support.App()
        res = app.post("/operador/login.php", data={"username": self.username("supervisor"),
                                                    "password": support.config.PASSWORD})
        self.assertOk(res)
        self.assertInBody(res, "No tiene permisos")

    def test_paginas_operador(self):
        app = support.App()
        app.login_operador(self.username("operador"))
        for path in ("/operador/dashboard.php", "/operador/inventario.php",
                     "/operador/pendientes.php", "/operador/Salida.php",
                     "/operador/consulta.php"):
            self.assertOk(app.get(path), path)
        # ingreso.php es un placeholder que redirige al dashboard
        self.assertIn(app.get("/operador/ingreso.php").status, (200, 302))

    def test_enlaces_operador_no_rotos(self):
        op = support.App()
        op.login_operador(self.username("operador"))

        dash = op.get("/operador/dashboard.php")
        self.assertOk(dash, "dashboard operador")
        self.assertIn('href="consulta.php"', dash.text)
        self.assertNotIn("../stock/list.php", dash.text)

        # Consulta de stock propia del operador, sin menús de administración
        consulta = op.get("/operador/consulta.php")
        self.assertOk(consulta, "consulta de stock del operador")
        self.assertInBody(consulta, "Consulta de Stock")
        self.assertNotIn("Reportes", consulta.text)
        self.assertNotIn("Configuración", consulta.text)

        # El operador no puede entrar al listado general ni al dashboard general
        self.assertRedirect(op.get("/stock/list.php"), "/operador/consulta.php")
        self.assertRedirect(op.get("/public/dashboard.php"), "/operador/dashboard.php")

        # Búsqueda dentro de la consulta del operador
        self.assertOk(op.get("/operador/consulta.php?q=ZZTEST"), "búsqueda de stock del operador")

        admin = self.session("admin")
        _, grupo = support.entrada(admin, self.fx, self.fx.ids["producto"], 1,
                                   "2026-11-18", "OP-LINK")
        self.assertIsNotNone(grupo, "no se creó la entrada para la prueba")
        pend = op.get("/operador/pendientes.php")
        self.assertOk(pend)
        self.assertIn(f"../stock/revision_operario.php?grupo={grupo}", pend.text)
        self.assertNotIn("revision.php?grupo=", pend.text)
        self.assertOk(op.get(f"/stock/revision_operario.php?grupo={grupo}"),
                      "revisión desde el área de operador")
        self.assertRedirect(op.get(f"/operador/revision.php?grupo={grupo}"),
                            "stock/revision_operario.php")

        # Al confirmar la revisión, el operador vuelve a su propio panel
        mov = support.movimientos(self.fx, grupo)[0]
        rev = op.post(f"/stock/revision_operario.php?grupo={grupo}", data={
            "accion": "confirmar_revision",
            "cantidad_revisada[0]": str(int(float(mov["cantidad"]))),
            "csrf_token": op.csrf(),
        })
        self.assertRedirect(rev, "/operador/pendientes.php")

    def test_salida_operador_respeta_fecha_de_ingreso(self):
        admin = self.session("admin")
        support.aprobar_entrada(admin, self.fx, self.fx.ids["producto"], 5,
                                "2026-06-10", "ZZ-OP-FECHA")
        op = support.App()
        op.login_operador(self.username("operador"))
        base = {
            "csrf_token": op.csrf(),
            "lugar_id": self.fx.ids["lugar"],
            "producto_id[]": self.fx.ids["producto"],
            "cantidad[]": "1",
        }
        antes = dict(base); antes["fecha_salida"] = "2026-06-05"
        res = op.post("/operador/Salida.php", data=antes)
        self.assertOk(res)
        self.assertInBody(res, "Stock insuficiente")
        self.assertEqual(self.db.scalar(
            "SELECT COUNT(*) FROM movimientos_stock WHERE cliente_id=%s AND tipo='salida'",
            (self.fx.ids["cliente"],)), 0)

        despues = dict(base); despues["fecha_salida"] = "2026-06-12"
        res = op.post("/operador/Salida.php", data=despues)
        self.assertOk(res)
        mov = self.db.one(
            "SELECT * FROM movimientos_stock WHERE cliente_id=%s AND tipo='salida' ORDER BY id DESC LIMIT 1",
            (self.fx.ids["cliente"],))
        self.assertIsNotNone(mov)
        self.assertTrue(str(mov["fecha"]).startswith("2026-06-12"))

    def test_api_operador_producto(self):
        app = support.App()
        app.login_operador(self.username("operador"))
        res = app.get("/operador/api.php?action=get_product&codigo=ZZTEST-P1")
        self.assertOk(res)
        self.assertTrue(res.json["success"], res.json)
        self.assertIn("ZZTEST Producto Uno", res.json["product"]["descripcion"])

        # Producto existente pero sin cliente válido -> mensaje explícito (no "Producto no encontrado")
        pid_huerfano = self.db.insert("productos", {
            "codigo": "ZZTEST-NO-CLI",
            "descripcion": "ZZTEST Sin Cliente",
            "cliente_id": 9999999,
            "unidad": "unidades",
            "precio": 1.0,
        })
        res_h = app.get("/operador/api.php?action=get_product&codigo=ZZTEST-NO-CLI")
        self.assertOk(res_h)
        self.assertFalse(res_h.json["success"])
        self.assertIn("cliente válido", res_h.json["error"])
        self.db.exec("DELETE FROM productos WHERE id=%s", (pid_huerfano,))

    def test_api_operador_accion_invalida(self):
        app = support.App()
        app.login_operador(self.username("operador"))
        res = app.get("/operador/api.php?action=lo_que_sea")
        self.assertOk(res)
        self.assertFalse(res.json["success"])

    def test_api_operador_sin_sesion(self):
        res = self.anonymous().get("/operador/api.php?action=get_product&codigo=X")
        self.assertRedirect(res, "/public/login.php")


class EdicionMovimientoTest(BaseTest):
    def _mov(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 4, "2026-06-01", "ZZ-EDIT")
        return app, support.movimientos(self.fx, grupo)[0]

    def test_verificar_admin(self):
        app = self.session("admin")
        ok = app.post("/api/verificar_admin.php", data={"password": support.config.PASSWORD})
        self.assertOk(ok)
        self.assertTrue(ok.json["ok"])
        mal = app.post("/api/verificar_admin.php", data={"password": "incorrecta"})
        self.assertOk(mal)
        self.assertFalse(mal.json["ok"])

    def test_verificar_admin_metodo_get(self):
        app = self.session("admin")
        res = app.get("/api/verificar_admin.php")
        self.assertStatus(res, 403)

    def test_editar_movimiento_con_auditoria(self):
        app, mov = self._mov()
        res = app.post("/api/editar_movimiento.php", data={
            "csrf_token": app.csrf(), "movimiento_id": mov["id"],
            "admin_password": support.config.PASSWORD,
            "nota_edicion": "ZZTEST corrección de cantidad",
            "cantidad": "9"})
        self.assertOk(res)
        self.assertTrue(res.json["ok"], res.json)
        self.assertEqual(float(self.db.scalar("SELECT cantidad FROM movimientos_stock WHERE id=%s", (mov["id"],))), 9.0)
        ediciones = self.db.q("SELECT * FROM ediciones_movimiento WHERE movimiento_id=%s", (mov["id"],))
        self.assertGreaterEqual(len(ediciones), 1, "no se registró la edición en auditoría")
        self.assertTrue(any(e["campo_editado"] == "cantidad" for e in ediciones))

    def test_editar_movimiento_password_incorrecta(self):
        app, mov = self._mov()
        res = app.post("/api/editar_movimiento.php", data={
            "csrf_token": app.csrf(), "movimiento_id": mov["id"],
            "admin_password": "mala", "nota_edicion": "ZZTEST intento inválido", "cantidad": "1"})
        self.assertOk(res)
        self.assertFalse(res.json["ok"])
        self.assertEqual(float(self.db.scalar("SELECT cantidad FROM movimientos_stock WHERE id=%s", (mov["id"],))), 4.0)

    def test_editar_movimiento_nota_corta(self):
        app, mov = self._mov()
        res = app.post("/api/editar_movimiento.php", data={
            "csrf_token": app.csrf(), "movimiento_id": mov["id"],
            "admin_password": support.config.PASSWORD, "nota_edicion": "corta", "cantidad": "1"})
        self.assertOk(res)
        self.assertFalse(res.json["ok"])
        self.assertIn("10 caracteres", res.json["error"])

    def test_editar_movimiento_sin_csrf(self):
        app, mov = self._mov()
        res = app.post("/api/editar_movimiento.php", data={
            "movimiento_id": mov["id"], "admin_password": support.config.PASSWORD,
            "nota_edicion": "ZZTEST sin csrf", "cantidad": "1"})
        self.assertOk(res)
        self.assertFalse(res.json["ok"])
        self.assertIn("CSRF", res.json["error"])

    def test_editar_movimiento_a_rechazado_recalcula_stock_y_anula_remito(self):
        app = self.session("admin")
        grp_ent = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-06-01", "ZZ-EDIT-REJ")
        mov_ent = support.movimientos(self.fx, grp_ent)[0]

        _, grp_sal = support.salida(app, self.fx, self.fx.ids["producto"], 2,
                                    observaciones="ZZTEST sal edit", fecha="2026-06-02")
        support.revisar(app, self.fx, grp_sal)
        support.aprobar(app, grp_sal)
        mov_sal = support.movimientos(self.fx, grp_sal)[0]
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-EDIT-REJ")["cantidad"]), 3.0)
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grp_sal,)), "emitido")

        # 1. Pasar la salida aprobada a rechazado por Admin -> devuelve las 2 u. al stock y anula el remito
        r_sal_rej = app.post("/api/editar_movimiento.php", data={
            "csrf_token": app.csrf(),
            "movimiento_id": mov_sal["id"],
            "admin_password": support.config.PASSWORD,
            "nota_edicion": "ZZTEST reversión administrativa de salida",
            "estado": "rechazado",
        })
        self.assertOk(r_sal_rej)
        self.assertTrue(r_sal_rej.json["ok"], r_sal_rej.json)
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-EDIT-REJ")["cantidad"]), 5.0)
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grp_sal,)), "anulado")

        # 2. Si ahora se despachan y aprueban 4 u., rechazar la entrada original de 5 u. dejaría stock -4 -> bloqueado
        _, grp_sal2 = support.salida(app, self.fx, self.fx.ids["producto"], 4,
                                     observaciones="ZZTEST sal2 edit", fecha="2026-06-03")
        support.revisar(app, self.fx, grp_sal2)
        support.aprobar(app, grp_sal2)
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-EDIT-REJ")["cantidad"]), 1.0)

        r_ent_rej = app.post("/api/editar_movimiento.php", data={
            "csrf_token": app.csrf(),
            "movimiento_id": mov_ent["id"],
            "admin_password": support.config.PASSWORD,
            "nota_edicion": "ZZTEST intento de rechazar entrada ya consumida",
            "estado": "rechazado",
        })
        self.assertOk(r_ent_rej)
        self.assertFalse(r_ent_rej.json["ok"])
        self.assertIn("negativo", r_ent_rej.json["error"])
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-EDIT-REJ")["cantidad"]), 1.0)
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grp_ent,)), "emitido")


class PasswordUsuarioTest(BaseTest):
    def test_change_password_no_coinciden(self):
        app = self.session("admin")
        uid = self.fx.ids["user_operador"]
        res = app.post(f"/usuarios/change_password.php?id={uid}", data={
            "csrf_token": app.csrf(), "password": "Nueva12345!", "password2": "Otra12345!"})
        self.assertOk(res)
        self.assertInBody(res, "no coinciden")
        otro = support.App()
        otro.login(self.username("operador"), support.config.PASSWORD)
        self.assertTrue(otro.is_authenticated(), "no debió cambiar la contraseña")

    def test_change_password_corta(self):
        app = self.session("admin")
        res = app.post(f"/usuarios/change_password.php?id={self.fx.ids['user_operador']}", data={
            "csrf_token": app.csrf(), "password": "corta", "password2": "corta"})
        self.assertOk(res)
        self.assertInBody(res, "8 caracteres")


class PaginasExtraTest(BaseTest):
    def test_rechazados_ajuste(self):
        app = self.session("admin")
        self.assertOk(app.get("/stock/rechazados_ajuste.php"))

        # 1. Una operación anulada formalmente queda archivada (no colgada), pero visible con ?ver_archivados=1
        _, grp_anul = support.entrada(app, self.fx, self.fx.ids["producto"], 4, "2026-06-01", "ZZ-RECH-ANUL")
        app.post(f"/stock/revision_operario.php?grupo={grp_anul}", data={
            "accion": "anular_operacion",
            "motivo_anulacion": "ZZTEST anulado limpio",
            "csrf_token": app.csrf(),
        })
        vista_activa = app.get("/stock/rechazados_ajuste.php")
        self.assertOk(vista_activa)
        self.assertNotInBody(vista_activa, "ZZ-RECH-ANUL")

        vista_arch = app.get("/stock/rechazados_ajuste.php?ver_archivados=1")
        self.assertOk(vista_arch)
        self.assertInBody(vista_arch, "ZZ-RECH-ANUL")
        self.assertInBody(vista_arch, "ZZTEST Producto Uno")

        # 2. Discrepancia aprobada en 0 por supervisor sí aparece activa y puede devolverse a Pendiente de Revisión
        _, grp_disc = support.entrada(app, self.fx, self.fx.ids["producto"], 3, "2026-06-02", "ZZ-RECH-DISC")
        support.revisar(app, self.fx, grp_disc)
        mov_disc = support.movimientos(self.fx, grp_disc)[0]
        app.post("/stock/pendientes_supervisor.php", data={
            "accion": "aprobar",
            "grupo_operacion": grp_disc,
            f"cantidad_revisada[{mov_disc['id']}]": "0",
            "comentario_supervisor": "ZZTEST diferencia física",
            "csrf_token": app.csrf(),
        })
        vista_disc = app.get("/stock/rechazados_ajuste.php")
        self.assertInBody(vista_disc, "ZZ-RECH-DISC")

        react = app.post("/stock/rechazados_ajuste.php", data={
            "csrf_token": app.csrf(),
            "movimiento_id": mov_disc["id"],
            "reactivar_movimiento": "1",
        })
        self.assertRedirect(react, "reactivado=1")
        self.assertEqual(self.db.scalar("SELECT estado FROM movimientos_stock WHERE id=%s", (mov_disc["id"],)),
                         "pendiente")

    def test_roles_backorders(self):
        app = self.session("admin")
        self.assertOk(app.get("/roles/backorders.php"))

    def test_ingreso_legacy(self):
        app = self.session("admin")
        res = app.get("/stock/ingreso.php")
        self.assertIn(res.status, (200, 302, 404))

"""Entrada de stock, revisión, aprobación y regresión de la fecha de ingreso."""
from tests.base import BaseTest
from tests import support


class EntradaTest(BaseTest):
    def test_entrada_crea_pendiente_y_remito_sin_tocar_stock(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-03-10", "ZZ-LOTE-A")
        self.assertOk(res)
        self.assertInBody(res, "Se registraron 1 entradas")
        self.assertIsNotNone(grupo)

        movs = support.movimientos(self.fx, grupo)
        self.assertEqual(len(movs), 1)
        m = movs[0]
        self.assertEqual(m["estado"], "pendiente")
        self.assertEqual(float(m["cantidad"]), 5.0)
        self.assertEqual(m["fecha_ingreso"], "2026-03-10")
        self.assertEqual(m["lote"], "ZZ-LOTE-A")
        self.assertEqual(int(m["producto_id"]), self.fx.ids["producto"])
        self.assertEqual(int(m["cliente_id"]), self.fx.ids["cliente"])
        self.assertIsNone(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-LOTE-A"),
                          "la entrada pendiente no debe crear stock")

        remito = self.db.one("SELECT * FROM remitos WHERE grupo_operacion=%s", (grupo,))
        self.assertIsNotNone(remito, "no se generó el remito")
        self.assertEqual(remito["estado"], "borrador")
        self.assertRegex(remito["numero_remito"] or "", r"^R\d+$")

    def test_entrada_multiples_lineas_mismo_grupo(self):
        app = self.session("admin")
        items = [(self.fx.ids["producto"], 4, "ZZ-M1"), (self.fx.ids["producto2"], 6, "ZZ-M2")]
        res, grupo = support.entrada_multi(app, self.fx, items, "2026-03-11")
        self.assertOk(res)
        self.assertInBody(res, "Se registraron 2 entradas")
        movs = support.movimientos(self.fx, grupo)
        self.assertEqual(len(movs), 2)
        self.assertEqual({m["grupo_operacion"] for m in movs}, {grupo})
        self.assertEqual(sorted(int(m["cantidad"]) for m in movs), [4, 6])
        self.assertTrue(all(m["fecha_ingreso"] == "2026-03-11" for m in movs))

    def test_entrada_cantidad_decimal_rechazada(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], "1.5", "2026-03-10", "ZZ-DEC")
        self.assertOk(res)
        self.assertInBody(res, "número entero")
        self.assertIsNone(grupo)
        self.assertEqual(self.db.scalar("SELECT COUNT(*) FROM movimientos_stock WHERE cliente_id=%s",
                                        (self.fx.ids["cliente"],)), 0)

    def test_entrada_cantidad_cero_rechazada(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], "0", "2026-03-10", "ZZ-ZERO")
        self.assertInBody(res, "número entero mayor a cero")
        self.assertIsNone(grupo)

    def test_entrada_producto_de_otro_cliente_rechazada(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto_ajeno"], 1, "2026-03-10", "ZZ-AJENO")
        self.assertInBody(res, "no existe o no pertenece al cliente")
        self.assertIsNone(grupo)

    def test_entrada_sin_csrf_rechazada(self):
        app = self.session("admin")
        res = app.post("/stock/entrada.php", data={
            "guardar": "1", "cliente_id": self.fx.ids["cliente"], "lugar_id": self.fx.ids["lugar"],
            "tipo_transporte": "directo", "producto_id[]": self.fx.ids["producto"],
            "lote[]": "ZZ-NOCSRF", "cantidad[]": "2", "fecha_ingreso[]": "2026-03-10",
        })
        self.assertInBody(res, "CSRF")
        self.assertEqual(self.db.scalar("SELECT COUNT(*) FROM movimientos_stock WHERE cliente_id=%s",
                                        (self.fx.ids["cliente"],)), 0)

    def test_entrada_sin_fecha_rechazada(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 2, "", "ZZ-NOFECHA")
        self.assertInBody(res, "fecha de ingreso es obligatoria")
        self.assertIsNone(grupo)

    def test_stock_add_directo_crea_pendiente(self):
        app = self.session("admin")
        res = app.post("/stock/add.php", data={
            "csrf_token": app.csrf(), "producto_id": self.fx.ids["producto"],
            "cliente_id": self.fx.ids["cliente"], "lugar_id": self.fx.ids["lugar"],
            "cantidad": "7", "fecha_ingreso": "2026-04-01", "fecha_vencimiento": "",
            "lote": "ZZ-ADD-DIRECTO"})
        self.assertRedirect(res, "pendientes_operario.php")
        mov = self.db.one("SELECT * FROM movimientos_stock WHERE cliente_id=%s AND lote='ZZ-ADD-DIRECTO'",
                          (self.fx.ids["cliente"],))
        self.assertIsNotNone(mov)
        self.assertEqual(mov["estado"], "pendiente")
        self.assertEqual(mov["fecha_ingreso"], "2026-04-01")
        self.assertIsNone(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-ADD-DIRECTO"))


class AprobacionTest(BaseTest):
    def test_flujo_completo_respeta_fecha_de_entrada(self):
        """Regresión: la fecha del stock debe ser la ingresada, no la de aprobación."""
        app = self.session("admin")
        fecha = "2026-11-11"
        grupo = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, fecha, "ZZ-FECHA-OK")

        mov = support.movimientos(self.fx, grupo)[0]
        self.assertEqual(mov["estado"], "aprobado")
        self.assertIsNotNone(mov["fecha_aprobacion"])

        row = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-FECHA-OK")
        self.assertIsNotNone(row, "no se creó el stock al aprobar")
        self.assertEqual(float(row["cantidad"]), 5.0)
        self.assertEqual(row["fecha_ingreso"], fecha,
                         f"stock.fecha_ingreso={row['fecha_ingreso']} no coincide con la entrada {fecha}")
        self.assertEqual(int(mov["stock_id"]), int(row["id"]))

        remito = self.db.one("SELECT * FROM remitos WHERE grupo_operacion=%s", (grupo,))
        self.assertEqual(remito["estado"], "emitido")

    def test_movimiento_de_entrada_usa_fecha_de_ingreso(self):
        """La fecha de negocio del movimiento debe ser la fecha de ingreso cargada."""
        app = self.session("admin")
        grupo = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 3,
                                        "2026-09-15", "ZZ-FECHA-MOV")
        mov = support.movimientos(self.fx, grupo)[0]
        self.assertTrue(str(mov["fecha"]).startswith("2026-09-15"),
                        f"fecha del movimiento: {mov['fecha']}")

    def test_aprobacion_con_fecha_manual_override(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-05-05", "ZZ-OVERRIDE")
        self.assertIsNotNone(grupo)
        support.revisar(app, self.fx, grupo)
        res = support.aprobar(app, grupo, fecha_manual="2026-05-20")
        self.assertRedirect(res)
        row = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-OVERRIDE")
        self.assertEqual(row["fecha_ingreso"], "2026-05-20")

    def test_aprobacion_respeta_cantidad_revisada(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-06-01", "ZZ-CANT-REV")
        mov = support.movimientos(self.fx, grupo)[0]
        rev = support.revisar(app, self.fx, grupo, {mov["id"]: 3})
        self.assertRedirect(rev)
        mov = support.movimientos(self.fx, grupo)[0]
        self.assertEqual(mov["estado"], "revisado_operario")
        self.assertEqual(int(mov["cantidad_revisada"]), 3)
        self.assertIsNotNone(mov["revisor_operario_id"])

        support.aprobar(app, grupo)
        row = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-CANT-REV")
        self.assertEqual(float(row["cantidad"]), 3.0)

    def test_rechazo_devuelve_a_pendiente_sin_stock(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 3, "2026-07-01", "ZZ-RECHAZO")
        support.revisar(app, self.fx, grupo)
        res = support.rechazar(app, grupo, "faltan datos")
        self.assertRedirect(res, "ok=1")
        mov = support.movimientos(self.fx, grupo)[0]
        self.assertEqual(mov["estado"], "pendiente")
        self.assertIn("faltan datos", mov["comentario_supervisor"])
        self.assertIsNone(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-RECHAZO"))

    def test_segunda_entrada_mismo_lote_fusiona_y_conserva_fecha(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-01-10", "ZZ-FUSION")
        row1 = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-FUSION")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 3, "2026-02-15", "ZZ-FUSION")
        row2 = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-FUSION")
        self.assertEqual(int(row1["id"]), int(row2["id"]), "debería ser el mismo lote")
        self.assertEqual(float(row2["cantidad"]), 8.0)
        self.assertEqual(row2["fecha_ingreso"], "2026-01-10",
                         "el lote existente debe conservar su fecha original (FIFO)")
        movs = self.db.q("SELECT id, stock_id, estado FROM movimientos_stock WHERE cliente_id=%s AND lote='ZZ-FUSION' "
                         "ORDER BY id", (self.fx.ids["cliente"],))
        self.assertEqual(len(movs), 2)
        self.assertEqual({m["estado"] for m in movs}, {"aprobado"})
        self.assertEqual({int(m["stock_id"]) for m in movs}, {int(row2["id"])})

    def test_aprobacion_cantidad_cero_anula(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 4, "2026-08-01", "ZZ-CERO")
        mov = support.movimientos(self.fx, grupo)[0]
        rev = support.revisar(app, self.fx, grupo, {mov["id"]: 0})
        self.assertRedirect(rev, "ok_anulado=1")
        mov = support.movimientos(self.fx, grupo)[0]
        self.assertEqual(mov["estado"], "rechazado")
        self.assertIsNone(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-CERO"))
        remito = self.db.one("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grupo,))
        self.assertEqual(remito["estado"], "anulado")

    def test_no_se_puede_aprobar_dos_veces(self):
        app = self.session("admin")
        grupo = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-09-01", "ZZ-DOBLE")
        row = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-DOBLE")
        res = support.aprobar(app, grupo)
        self.assertRedirect(res, "error=1")
        self.assertIn("ya fue procesada", res.location.replace("+", " "))
        row2 = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-DOBLE")
        self.assertEqual(float(row["cantidad"]), float(row2["cantidad"]))

    def test_anular_operacion_aprobada_prohibido(self):
        app = self.session("admin")
        grupo = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 6, "2026-10-01", "ZZ-ANULAR")
        res = app.post("/stock/pendientes_supervisor.php", data={
            "csrf_token": app.csrf(), "grupo_operacion": grupo,
            "comentario_supervisor": "intento", "accion": "anular"})
        self.assertRedirect(res, "error=1")
        mov = support.movimientos(self.fx, grupo)[0]
        self.assertEqual(mov["estado"], "aprobado")
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-ANULAR")["cantidad"]), 6.0)

    def test_eliminar_operacion_aprobada_prohibido(self):
        app = self.session("admin")
        grupo = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-10-02", "ZZ-ELIMINAR")
        res = app.post("/stock/pendientes_supervisor.php", data={
            "csrf_token": app.csrf(), "grupo_operacion": grupo,
            "comentario_supervisor": "intento", "accion": "eliminar"})
        self.assertRedirect(res, "error=1")
        self.assertIsNotNone(support.movimientos(self.fx, grupo))
        self.assertIsNotNone(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-ELIMINAR"))

    def test_aprobacion_sin_csrf_no_hace_nada(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-10-03", "ZZ-NOCSRF-AP")
        support.revisar(app, self.fx, grupo)
        res = app.post("/stock/pendientes_supervisor.php", data={
            "grupo_operacion": grupo, "accion": "aprobar", "fecha_ingreso_manual": "2026-10-03"})
        self.assertRedirect(res, "error=1")
        self.assertIsNone(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-NOCSRF-AP"))

    def test_revision_sin_csrf_no_cambia_estado(self):
        app = self.session("admin")
        res, grupo = support.entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-10-04", "ZZ-NOCSRF-REV")
        mov = support.movimientos(self.fx, grupo)[0]
        res = app.post(f"/stock/revision_operario.php?grupo={grupo}", data={
            "accion": "confirmar_revision", "cantidad_revisada[0]": "2"})
        self.assertOk(res)
        self.assertInBody(res, "CSRF")
        self.assertEqual(support.movimientos(self.fx, grupo)[0]["estado"], "pendiente")

    def test_operador_revisa_y_supervisor_aprueba(self):
        """Flujo con roles separados: operario revisa, supervisor aprueba."""
        op = self.session("operador")
        sup = self.session("supervisor")
        res, grupo = support.entrada(op, self.fx, self.fx.ids["producto"], 3, "2026-10-05", "ZZ-ROLES")
        rev = support.revisar(op, self.fx, grupo)
        self.assertRedirect(rev)
        self.assertEqual(support.movimientos(self.fx, grupo)[0]["estado"], "revisado_operario")
        apr = support.aprobar(sup, grupo)
        self.assertRedirect(apr, "ok=1")
        row = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-ROLES")
        self.assertEqual(row["fecha_ingreso"], "2026-10-05")


class ReglasLotesWMSTest(BaseTest):
    """Reglas WMS: inmutabilidad de vencimiento/fabricación y separación de fecha de entrada."""

    def test_bloquea_vencimiento_distinto_en_entrada_lote_existente(self):
        app = self.session("admin")
        support.aprobar_entrada(
            app, self.fx, self.fx.ids["producto"], 5, "2026-03-01", "ZZ-LOTE-INM",
            vencimiento="2027-06-30", fabricacion="2026-01-15"
        )
        # Intentar ingresar el mismo lote con otro vencimiento -> rechazado
        res, grupo = support.entrada(
            app, self.fx, self.fx.ids["producto"], 3, "2026-03-05", "ZZ-LOTE-INM",
            vencimiento="2027-08-31", fabricacion="2026-01-15"
        )
        self.assertOk(res)
        self.assertInBody(res, "Conflicto de lote")
        self.assertIsNone(grupo)

        # Intentar ingresar sin vencimiento cuando el maestro sí tiene -> rechazado
        res2, grupo2 = support.entrada(
            app, self.fx, self.fx.ids["producto"], 3, "2026-03-05", "ZZ-LOTE-INM",
            vencimiento="", fabricacion="2026-01-15"
        )
        self.assertInBody(res2, "Conflicto de lote")
        self.assertIsNone(grupo2)

        # Intentar ingresar con distinta fecha de fabricación -> rechazado
        res3, grupo3 = support.entrada(
            app, self.fx, self.fx.ids["producto"], 3, "2026-03-05", "ZZ-LOTE-INM",
            vencimiento="2027-06-30", fabricacion="2026-02-01"
        )
        self.assertInBody(res3, "Conflicto de lote")
        self.assertIsNone(grupo3)

        # También bloquea si se intenta ingresar en OTRA ubicación con vencimiento distinto
        res4, grupo4 = support.entrada(
            app, self.fx, self.fx.ids["producto"], 2, "2026-03-05", "ZZ-LOTE-INM",
            lugar_id=self.fx.ids["lugar2"], vencimiento="2027-09-01", fabricacion="2026-01-15"
        )
        self.assertInBody(res4, "Conflicto de lote")
        self.assertIsNone(grupo4)

        # El maestro y el stock permanecen intactos
        lote_m = self.db.one("SELECT * FROM lotes WHERE producto_id=%s AND codigo='ZZ-LOTE-INM'",
                             (self.fx.ids["producto"],))
        self.assertIsNotNone(lote_m)
        self.assertEqual(lote_m["fecha_vencimiento"], "2027-06-30")
        self.assertEqual(lote_m["fecha_fabricacion"], "2026-01-15")
        stk = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-LOTE-INM")
        self.assertEqual(float(stk["cantidad"]), 5.0)
        self.assertEqual(stk["fecha_vencimiento"], "2027-06-30")

    def test_bloquea_conflicto_con_entrada_pendiente_y_mismo_formulario(self):
        app = self.session("admin")
        # 1. Entrada pendiente crea referencia pendiente (aún no aprobada)
        res1, g1 = support.entrada(
            app, self.fx, self.fx.ids["producto"], 4, "2026-04-01", "ZZ-PEND-CONF",
            vencimiento="2027-05-01"
        )
        self.assertIsNotNone(g1)

        # 2. Segunda entrada con mismo lote y distinto vencimiento mientras la 1ra está pendiente -> rechazada
        res2, g2 = support.entrada(
            app, self.fx, self.fx.ids["producto"], 2, "2026-04-02", "ZZ-PEND-CONF",
            vencimiento="2027-06-01"
        )
        self.assertInBody(res2, "Conflicto de lote")
        self.assertIsNone(g2)

        # 3. Dos filas del mismo formulario con igual lote y vencimientos distintos -> rechazadas
        pairs = [
            ("csrf_token", app.csrf()), ("guardar", "1"),
            ("cliente_id", self.fx.ids["cliente"]), ("lugar_id", self.fx.ids["lugar"]),
            ("tipo_transporte", "directo"), ("observaciones", "ZZTEST batch"),
            ("producto_id[]", self.fx.ids["producto"]), ("producto_id[]", self.fx.ids["producto"]),
            ("lote[]", "ZZ-BATCH-CONF"), ("lote[]", "ZZ-BATCH-CONF"),
            ("cantidad[]", "2"), ("cantidad[]", "3"),
            ("fecha_ingreso[]", "2026-04-01"), ("fecha_ingreso[]", "2026-04-01"),
            ("fecha_vencimiento[]", "2027-01-01"), ("fecha_vencimiento[]", "2027-02-01"),
            ("fecha_fabricacion[]", ""), ("fecha_fabricacion[]", ""),
            ("fecha_proxima_llegada[]", ""), ("fecha_proxima_llegada[]", ""),
            ("numero_documento_cliente[]", ""), ("numero_documento_cliente[]", ""),
        ]
        res3 = app.post("/stock/entrada.php", data=pairs)
        self.assertInBody(res3, "Conflicto en la misma operación")
        self.assertEqual(
            self.db.scalar("SELECT COUNT(*) FROM movimientos_stock WHERE lote='ZZ-BATCH-CONF'"), 0
        )

    def test_bloquea_cambio_vencimiento_en_revision_y_aprobacion_lote_existente(self):
        app = self.session("admin")
        support.aprobar_entrada(
            app, self.fx, self.fx.ids["producto"], 5, "2026-03-01", "ZZ-INM-REV",
            vencimiento="2027-10-10", fabricacion="2026-01-10"
        )
        # Segunda entrada válida con las mismas fechas
        res, grupo = support.entrada(
            app, self.fx, self.fx.ids["producto"], 4, "2026-03-10", "ZZ-INM-REV",
            vencimiento="2027-10-10", fabricacion="2026-01-10"
        )
        self.assertIsNotNone(grupo)
        mov = support.movimientos(self.fx, grupo)[0]

        # Operario intenta alterar la fecha de vencimiento en revisión -> rechazado
        rev_bad = app.post(f"/stock/revision_operario.php?grupo={grupo}", data={
            "csrf_token": app.csrf(), "accion": "confirmar_revision",
            "cantidad_revisada[0]": "4", "fecha_vencimiento[0]": "2028-01-01",
            "fecha_fabricacion[0]": "2026-01-10", "comentario_operario[0]": "",
        })
        self.assertOk(rev_bad)
        self.assertInBody(rev_bad, "Conflicto de lote")
        self.assertEqual(support.movimientos(self.fx, grupo)[0]["estado"], "pendiente")

        # Revisión válida con fechas intactas
        rev_ok = support.revisar(app, self.fx, grupo, [4])
        self.assertRedirect(rev_ok, "ok=1")

        # Supervisor intenta sobrescribir el vencimiento al aprobar -> rechazado y NO pisa stock ni maestro
        apr_bad = app.post("/stock/pendientes_supervisor.php", data={
            "csrf_token": app.csrf(), "grupo_operacion": grupo, "accion": "aprobar",
            f"fecha_vencimiento[{mov['id']}]": "2028-12-31",
            f"fecha_fabricacion[{mov['id']}]": "2026-01-10",
            "comentario_supervisor": "intento override",
        })
        self.assertRedirect(apr_bad, "error=1")
        self.assertIn("Conflicto", apr_bad.location)
        stk = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-INM-REV")
        self.assertEqual(stk["fecha_vencimiento"], "2027-10-10")
        self.assertEqual(float(stk["cantidad"]), 5.0)

        # Aprobación válida -> fusiona cantidad sin tocar fechas del maestro ni fecha_ingreso original
        apr_ok = support.aprobar(app, grupo)
        self.assertRedirect(apr_ok, "ok=1")
        stk2 = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-INM-REV")
        self.assertEqual(float(stk2["cantidad"]), 9.0)
        self.assertEqual(stk2["fecha_ingreso"], "2026-03-01")
        self.assertEqual(stk2["fecha_vencimiento"], "2027-10-10")
        self.assertEqual(stk2["fecha_fabricacion"], "2026-01-10")

    def test_entregas_parciales_separan_fecha_entrada_y_reutilizan_maestro_unico(self):
        app = self.session("admin")
        # Entrega parcial 1: día 1 (5 unidades)
        g1 = support.aprobar_entrada(
            app, self.fx, self.fx.ids["producto"], 5, "2026-02-01", "ZZ-PARCIAL-L",
            vencimiento="2027-08-15", fabricacion="2026-01-01"
        )
        # Entrega parcial 2: día 15 (7 unidades, mismo lote y mismas fechas)
        g2 = support.aprobar_entrada(
            app, self.fx, self.fx.ids["producto"], 7, "2026-02-15", "ZZ-PARCIAL-L",
            vencimiento="2027-08-15", fabricacion="2026-01-01"
        )
        # Entrega parcial 3 en OTRA ubicación: día 20 (3 unidades, mismo lote)
        g3 = support.aprobar_entrada(
            app, self.fx, self.fx.ids["producto"], 3, "2026-02-20", "ZZ-PARCIAL-L",
            lugar_id=self.fx.ids["lugar2"], vencimiento="2027-08-15", fabricacion="2026-01-01"
        )

        # Un único registro en el maestro `lotes` (inmutable, sin fecha_ingreso)
        lotes = self.db.q("SELECT * FROM lotes WHERE producto_id=%s AND codigo='ZZ-PARCIAL-L'",
                          (self.fx.ids["producto"],))
        self.assertEqual(len(lotes), 1)
        lote_id = int(lotes[0]["id"])
        self.assertEqual(lotes[0]["fecha_vencimiento"], "2027-08-15")
        self.assertEqual(lotes[0]["fecha_fabricacion"], "2026-01-01")

        # En lugar 1: una sola fila de stock con fecha_ingreso ORIGINAL (01/02) y cantidad 12
        stk1 = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-PARCIAL-L", lugar_id=self.fx.ids["lugar"])
        self.assertEqual(int(stk1["lote_id"]), lote_id)
        self.assertEqual(float(stk1["cantidad"]), 12.0)
        self.assertEqual(stk1["fecha_ingreso"], "2026-02-01")

        # En lugar 2: fila de stock vinculada al MISMO lote_id con su fecha_ingreso (20/02)
        stk2 = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-PARCIAL-L", lugar_id=self.fx.ids["lugar2"])
        self.assertEqual(int(stk2["lote_id"]), lote_id)
        self.assertEqual(float(stk2["cantidad"]), 3.0)
        self.assertEqual(stk2["fecha_ingreso"], "2026-02-20")

        # Cada movimiento de recepción conserva su propia fecha_ingreso y fecha de negocio
        m1 = support.movimientos(self.fx, g1)[0]
        m2 = support.movimientos(self.fx, g2)[0]
        m3 = support.movimientos(self.fx, g3)[0]
        self.assertEqual(m1["fecha_ingreso"], "2026-02-01")
        self.assertTrue(str(m1["fecha"]).startswith("2026-02-01"))
        self.assertEqual(int(m1["lote_id"]), lote_id)
        self.assertEqual(m2["fecha_ingreso"], "2026-02-15")
        self.assertTrue(str(m2["fecha"]).startswith("2026-02-15"))
        self.assertEqual(int(m2["lote_id"]), lote_id)
        self.assertEqual(m3["fecha_ingreso"], "2026-02-20")
        self.assertTrue(str(m3["fecha"]).startswith("2026-02-20"))
        self.assertEqual(int(m3["lote_id"]), lote_id)

        # Endpoint lote_info devuelve ambas fechas y marca inmutable
        info = app.get(f"/api/lote_info.php?producto_id={self.fx.ids['producto']}&lote=ZZ-PARCIAL-L")
        self.assertOk(info)
        self.assertTrue(info.json["lote_existente"])
        self.assertTrue(info.json["inmutable"])
        self.assertEqual(info.json["fecha_vencimiento"], "2027-08-15")
        self.assertEqual(info.json["fecha_fabricacion"], "2026-01-01")

    def test_stock_add_bloquea_conflicto_y_alinea_fecha(self):
        app = self.session("admin")
        support.aprobar_entrada(
            app, self.fx, self.fx.ids["producto"], 5, "2026-03-01", "ZZ-ADD-LOTE",
            vencimiento="2027-07-01"
        )
        bad = app.post("/stock/add.php", data={
            "csrf_token": app.csrf(), "producto_id": self.fx.ids["producto"],
            "cliente_id": self.fx.ids["cliente"], "lugar_id": self.fx.ids["lugar"],
            "cantidad": "2", "fecha_ingreso": "2026-03-05", "fecha_vencimiento": "2027-09-01",
            "lote": "ZZ-ADD-LOTE"
        })
        self.assertOk(bad)
        self.assertInBody(bad, "Conflicto de lote")

        ok = app.post("/stock/add.php", data={
            "csrf_token": app.csrf(), "producto_id": self.fx.ids["producto"],
            "cliente_id": self.fx.ids["cliente"], "lugar_id": self.fx.ids["lugar"],
            "cantidad": "2", "fecha_ingreso": "2026-03-05", "fecha_vencimiento": "2027-07-01",
            "lote": "ZZ-ADD-LOTE"
        })
        self.assertRedirect(ok, "pendientes_operario.php")
        mov = self.db.one(
            "SELECT * FROM movimientos_stock WHERE cliente_id=%s AND lote='ZZ-ADD-LOTE' AND estado='pendiente'",
            (self.fx.ids["cliente"],)
        )
        self.assertIsNotNone(mov)
        self.assertTrue(str(mov["fecha"]).startswith("2026-03-05"))

    def test_fecha_fabricacion_posterior_a_vencimiento_rechazada(self):
        app = self.session("admin")
        res, grupo = support.entrada(
            app, self.fx, self.fx.ids["producto"], 2, "2026-03-01", "ZZ-FAB-MAL",
            vencimiento="2026-05-01", fabricacion="2026-06-01"
        )
        self.assertOk(res)
        self.assertInBody(res, "no puede ser posterior")
        self.assertIsNone(grupo)

    def test_crud_lote_cliente_y_editar_movimiento_respetan_maestro(self):
        app = self.session("admin")
        support.aprobar_entrada(
            app, self.fx, self.fx.ids["producto"], 5, "2026-03-01", "ZZ-CRUD-LOTE",
            vencimiento="2027-07-15", fabricacion="2026-01-15"
        )
        # 1. Crear lote en otra ubicación vía clientes/cliente.php con vencimiento distinto -> rechazado
        res_bad = app.post(f"/clientes/cliente.php?cliente_id={self.fx.ids['cliente']}", data={
            "accion_lote": "crear", "lote": "ZZ-CRUD-LOTE",
            "producto_id": self.fx.ids["producto"], "lugar_id": self.fx.ids["lugar2"],
            "fecha_ingreso": "2026-03-05", "fecha_vencimiento": "2027-09-01",
            "fecha_fabricacion": "2026-01-15",
        })
        self.assertRedirect(res_bad)
        self.assertIsNone(
            support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-CRUD-LOTE", lugar_id=self.fx.ids["lugar2"])
        )

        # 2. Crear una entrada pendiente válida y tratar de mutar vencimiento vía api/editar_movimiento.php -> rechazado
        _, g2 = support.entrada(
            app, self.fx, self.fx.ids["producto"], 2, "2026-03-05", "ZZ-CRUD-LOTE",
            vencimiento="2027-07-15", fabricacion="2026-01-15"
        )
        mov2 = support.movimientos(self.fx, g2)[0]
        res_edit = app.post("/api/editar_movimiento.php", data={
            "csrf_token": app.csrf(), "movimiento_id": mov2["id"],
            "admin_password": support.config.PASSWORD,
            "nota_edicion": "ZZTEST intento cambio vencimiento lote existente",
            "fecha_vencimiento": "2028-01-01",
        })
        self.assertOk(res_edit)
        self.assertFalse(res_edit.json["ok"])
        self.assertIn("Conflicto de lote", res_edit.json["error"])

    def test_movimiento_pendiente_solo_con_stock_id_se_muestra_revisa_y_aprueba(self):
        """Regresión: movimientos creados solo con stock_id (producto_id NULL) no deben fallar en revisión."""
        app = self.session("admin")
        support.aprobar_entrada(
            app, self.fx, self.fx.ids["producto"], 5, "2026-03-01", "ZZ-SOLO-STK",
            vencimiento="2027-06-01"
        )
        stk = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-SOLO-STK")

        # Simula movimiento legacy (como los creados antes por rechazados_ajuste.php) sin producto_id ni grupo_operacion
        mov_id = self.db.insert("movimientos_stock", {
            "stock_id": stk["id"], "tipo": "entrada", "cantidad": 2,
            "usuario_id": self.fx.ids["user_admin"], "observaciones": "ZZTEST legacy solo stock_id",
            "estado": "pendiente",
        })

        # 1. En pendientes_operario.php muestra cliente y producto (no en blanco)
        pend = app.get("/stock/pendientes_operario.php")
        self.assertOk(pend)
        self.assertInBody(pend, "ZZTEST Cliente SA")
        self.assertInBody(pend, "ZZTEST Producto Uno")
        self.assertInBody(pend, f"mov_id={mov_id}")

        # 2. En operador/pendientes.php enlaza correctamente por mov_id (no grupo vacío)
        op = support.App()
        op.login_operador(self.username("operador"))
        op_pend = op.get("/operador/pendientes.php?tipo=entrada")
        self.assertOk(op_pend)
        self.assertInBody(op_pend, f"revision_operario.php?mov_id={mov_id}")

        # 3. revision_operario.php?mov_id=... abre correctamente (no dice "no encontrado")
        rev_page = app.get(f"/stock/revision_operario.php?mov_id={mov_id}")
        self.assertOk(rev_page)
        self.assertNotInBody(rev_page, "no encontrado")
        self.assertInBody(rev_page, "ZZTEST Producto Uno")

        # 4. Operario confirma revisión -> completa metadatos y pasa a revisado_operario
        rev_post = app.post(f"/stock/revision_operario.php?mov_id={mov_id}", data={
            "csrf_token": app.csrf(), "accion": "confirmar_revision",
            "cantidad_revisada": "2", "fecha_vencimiento": "2027-06-01",
            "comentario_operario": "ZZTEST ok",
        })
        self.assertRedirect(rev_post, "ok=1")
        mov_rev = self.db.one("SELECT * FROM movimientos_stock WHERE id=%s", (mov_id,))
        self.assertEqual(mov_rev["estado"], "revisado_operario")
        self.assertEqual(int(mov_rev["producto_id"]), int(self.fx.ids["producto"]))

        # 5. Supervisor aprueba sin errores
        apr = app.post("/stock/pendientes_supervisor.php", data={
            "csrf_token": app.csrf(), "movimiento_id": mov_id,
            "comentario_supervisor": "ZZTEST ok", "accion": "aprobar",
        })
        self.assertRedirect(apr, "ok=1")
        stk_after = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-SOLO-STK")
        self.assertEqual(float(stk_after["cantidad"]), 7.0)

    def test_producto_exige_lote_y_vencimiento_y_endpoint_lista_lotes(self):
        app = self.session("admin")
        r_prod = app.post("/productos/add.php", data={
            "csrf_token": app.csrf(),
            "codigo": "ZZTEST-CTRL",
            "descripcion": "ZZTEST Suplemento Regulado",
            "cliente_id": self.fx.ids["cliente"],
            "unidad": "unidades",
            "precio": "15.00",
            "controla_lote": "1",
            "controla_vencimiento": "1",
            "marca_nombre": "",
            "modelo": "",
            "referencia_fabrica": "",
            "observaciones": "",
        })
        self.assertRedirect(r_prod, "list.php")
        pid_ctrl = int(self.db.scalar("SELECT id FROM productos WHERE codigo='ZZTEST-CTRL'"))

        # 1. Sin lote -> bloqueado
        res_sin_lote, grp1 = support.entrada(app, self.fx, pid_ctrl, 3, "2026-06-01", lote="")
        self.assertIsNone(grp1)
        self.assertInBody(res_sin_lote, "exige ingresar un código de lote")

        # 2. Con lote pero sin vencimiento -> bloqueado
        res_sin_vto, grp2 = support.entrada(app, self.fx, pid_ctrl, 3, "2026-06-01", lote="ZZ-CTRL-L1", vencimiento="")
        self.assertIsNone(grp2)
        self.assertInBody(res_sin_vto, "exige ingresar fecha de vencimiento")

        # 3. Con lote y vencimiento -> OK
        res_ok, grp3 = support.entrada(app, self.fx, pid_ctrl, 3, "2026-06-01", lote="ZZ-CTRL-L1",
                                       vencimiento="2027-11-30")
        self.assertIsNotNone(grp3, res_ok.text)

        # 4. El endpoint /api/lote_info.php?action=listar devuelve el lote para desplegarlo en siguientes recepciones
        lista = app.get(f"/api/lote_info.php?action=listar&producto_id={pid_ctrl}")
        self.assertOk(lista)
        self.assertTrue(lista.json["success"], lista.json)
        codigos = [x["codigo"] for x in lista.json["lotes"]]
        self.assertIn("ZZ-CTRL-L1", codigos)

"""Salidas de stock, reservas, FEFO, backorders y validaciones de aprobación."""
from tests.base import BaseTest
from tests import support


class SalidaTest(BaseTest):
    def _stock(self, app, cantidad, fecha, lote, vencimiento=""):
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], cantidad, fecha, lote,
                                vencimiento=vencimiento)
        return support.stock_row(self.fx, self.fx.ids["producto"], lote)

    def test_salida_crea_pendiente_sin_descontar(self):
        app = self.session("admin")
        row = self._stock(app, 10, "2026-03-01", "ZZ-SAL-1")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 4, observaciones="ZZTEST salida 1")
        self.assertOk(res)
        self.assertInBody(res, "PENDIENTES DE APROBACIÓN")
        movs = support.movimientos(self.fx, grupo)
        self.assertEqual(len(movs), 1)
        self.assertEqual(movs[0]["estado"], "pendiente")
        self.assertEqual(float(movs[0]["cantidad"]), 4.0)
        self.assertEqual(int(movs[0]["stock_id"]), int(row["id"]))
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-SAL-1")["cantidad"]), 10.0,
                         "la salida pendiente no debe descontar stock")

    def test_aprobacion_descuenta_stock(self):
        app = self.session("admin")
        self._stock(app, 10, "2026-03-01", "ZZ-SAL-2")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 4, observaciones="ZZTEST salida 2")
        support.revisar(app, self.fx, grupo, [4])
        res = support.aprobar(app, grupo)
        self.assertRedirect(res, "ok=1")
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-SAL-2")["cantidad"]), 6.0)

    def test_salida_lote_especifico(self):
        app = self.session("admin")
        row = self._stock(app, 8, "2026-03-01", "ZZ-SAL-LOTE")
        self._stock(app, 8, "2026-03-02", "ZZ-SAL-OTRO")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 3,
                                    lote_stock_id=row["id"], observaciones="ZZTEST salida lote")
        mov = support.movimientos(self.fx, grupo)[0]
        self.assertEqual(int(mov["stock_id"]), int(row["id"]))
        support.revisar(app, self.fx, grupo, [3])
        support.aprobar(app, grupo)
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-SAL-LOTE")["cantidad"]), 5.0)
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-SAL-OTRO")["cantidad"]), 8.0)

    def test_salida_lote_especifico_insuficiente(self):
        app = self.session("admin")
        row = self._stock(app, 2, "2026-03-01", "ZZ-SAL-POCO")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 5,
                                    lote_stock_id=row["id"], observaciones="ZZTEST salida exceso")
        self.assertInBody(res, "stock insuficiente")
        self.assertIsNone(grupo)

    def test_salida_sin_stock_genera_backorder(self):
        app = self.session("admin")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 5, observaciones="ZZTEST salida backorder")
        self.assertInBody(res, "BACKORDER")
        movs = support.movimientos(self.fx, grupo)
        self.assertEqual(len(movs), 1)
        self.assertEqual(movs[0]["estado"], "backorder")
        self.assertEqual(float(movs[0]["cantidad"]), 5.0)
        self.assertIsNone(movs[0]["stock_id"])

    def test_salida_parcial_genera_pendiente_y_backorder(self):
        app = self.session("admin")
        self._stock(app, 3, "2026-03-01", "ZZ-SAL-PARCIAL")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 5, observaciones="ZZTEST salida parcial")
        movs = support.movimientos(self.fx, grupo)
        self.assertEqual(len(movs), 2)
        pend = [m for m in movs if m["estado"] == "pendiente"]
        back = [m for m in movs if m["estado"] == "backorder"]
        self.assertEqual(float(pend[0]["cantidad"]), 3.0)
        self.assertEqual(float(back[0]["cantidad"]), 2.0)
        support.revisar(app, self.fx, grupo, {pend[0]["id"]: 3})
        support.aprobar(app, grupo)
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-SAL-PARCIAL")["cantidad"]), 0.0)

    def test_fefo_consume_primero_el_vencimiento_mas_cercano(self):
        app = self.session("admin")
        lote_viejo = self._stock(app, 4, "2026-01-01", "ZZ-FEFO-A", vencimiento="2026-06-01")
        lote_nuevo = self._stock(app, 10, "2026-01-02", "ZZ-FEFO-B", vencimiento="2027-01-01")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 6, observaciones="ZZTEST salida FEFO")
        movs = support.movimientos(self.fx, grupo)
        self.assertEqual(len(movs), 2)
        por_lote = {int(m["stock_id"]): float(m["cantidad"]) for m in movs}
        self.assertEqual(por_lote[int(lote_viejo["id"])], 4.0)
        self.assertEqual(por_lote[int(lote_nuevo["id"])], 2.0)

        support.revisar(app, self.fx, grupo)
        support.aprobar(app, grupo)
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-FEFO-A")["cantidad"]), 0.0)
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-FEFO-B")["cantidad"]), 8.0)

    def test_reserva_impide_sobreventa(self):
        app = self.session("admin")
        self._stock(app, 5, "2026-03-01", "ZZ-RESERVA")
        res1, grupo1 = support.salida(app, self.fx, self.fx.ids["producto"], 5, observaciones="ZZTEST reserva 1")
        self.assertEqual(support.movimientos(self.fx, grupo1)[0]["estado"], "pendiente")
        res2, grupo2 = support.salida(app, self.fx, self.fx.ids["producto"], 5, observaciones="ZZTEST reserva 2")
        movs2 = support.movimientos(self.fx, grupo2)
        self.assertEqual(len(movs2), 1)
        self.assertEqual(movs2[0]["estado"], "backorder",
                         "el stock reservado por otra salida pendiente no debe reutilizarse")

    def test_revision_salida_mayor_a_original_rechazada(self):
        app = self.session("admin")
        self._stock(app, 10, "2026-03-01", "ZZ-SAL-REV")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 3, observaciones="ZZTEST salida rev")
        mov = support.movimientos(self.fx, grupo)[0]
        rev = support.revisar(app, self.fx, grupo, {mov["id"]: 5})
        self.assertOk(rev)
        self.assertInBody(rev, "no puede ser mayor")
        self.assertEqual(support.movimientos(self.fx, grupo)[0]["estado"], "pendiente")

    def test_revision_salida_menor_descuenta_lo_revisado(self):
        app = self.session("admin")
        self._stock(app, 10, "2026-03-01", "ZZ-SAL-REV2")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 6, observaciones="ZZTEST salida rev2")
        mov = support.movimientos(self.fx, grupo)[0]
        support.revisar(app, self.fx, grupo, {mov["id"]: 2})
        support.aprobar(app, grupo)
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-SAL-REV2")["cantidad"]), 8.0)

    def test_aprobacion_con_stock_insuficiente_falla(self):
        app = self.session("admin")
        row = self._stock(app, 10, "2026-03-01", "ZZ-SAL-INSUF")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 8, observaciones="ZZTEST salida insuf")
        support.revisar(app, self.fx, grupo)
        # Simula un ajuste/consumo externo del stock antes de aprobar
        self.db.exec("UPDATE stock SET cantidad=2 WHERE id=%s", (row["id"],))
        res = support.aprobar(app, grupo)
        self.assertRedirect(res, "error=1")
        self.assertIn("Stock insuficiente", res.location.replace("+", " "))
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-SAL-INSUF")["cantidad"]), 2.0)
        self.assertEqual(support.movimientos(self.fx, grupo)[0]["estado"], "revisado_operario")

    def test_salida_producto_de_otro_cliente(self):
        app = self.session("admin")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto_ajeno"], 1, observaciones="ZZTEST salida ajena")
        self.assertInBody(res, "no existe o no pertenece al cliente")
        self.assertIsNone(grupo)

    def test_salida_sin_csrf(self):
        app = self.session("admin")
        res = app.post("/stock/salida.php", data={
            "guardar": "1", "cliente_id": self.fx.ids["cliente"], "lugar_id": self.fx.ids["lugar"],
            "tipo_transporte": "directo", "producto_id[]": self.fx.ids["producto"],
            "cantidad[]": "1", "stock_id[]": ""})
        self.assertInBody(res, "CSRF")
        self.assertEqual(self.db.scalar("SELECT COUNT(*) FROM movimientos_stock WHERE cliente_id=%s",
                                        (self.fx.ids["cliente"],)), 0)

    def test_stock_disponible_ajax(self):
        app = self.session("admin")
        self._stock(app, 7, "2026-03-01", "ZZ-DISP")
        res = app.get(
            f"/stock/stock_disponible.php?producto_id={self.fx.ids['producto']}"
            f"&cliente_id={self.fx.ids['cliente']}&lugar_id={self.fx.ids['lugar']}",
            headers={"X-Requested-With": "XMLHttpRequest"})
        self.assertOk(res)
        data = res.json
        self.assertIsNotNone(data)
        self.assertTrue(data.get("success"), f"respuesta inesperada: {data}")


    def test_salida_guarda_fecha_elegida(self):
        app = self.session("admin")
        self._stock(app, 10, "2026-03-01", "ZZ-FECHA-SAL")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 4,
                                    observaciones="ZZTEST fecha salida", fecha="2026-03-05")
        self.assertOk(res)
        mov = support.movimientos(self.fx, grupo)[0]
        self.assertTrue(str(mov["fecha"]).startswith("2026-03-05"),
                        f"fecha guardada: {mov['fecha']}")
        remito = self.db.one("SELECT fecha_emision FROM remitos WHERE grupo_operacion=%s", (grupo,))
        self.assertTrue(str(remito["fecha_emision"]).startswith("2026-03-05"))

    def test_salida_antes_del_ingreso_genera_backorder(self):
        app = self.session("admin")
        self._stock(app, 5, "2026-03-10", "ZZ-SAL-FUTURA")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 3,
                                    observaciones="ZZTEST antes del ingreso", fecha="2026-03-05")
        self.assertOk(res)
        self.assertInBody(res, "BACKORDER")
        movs = support.movimientos(self.fx, grupo)
        self.assertEqual(len(movs), 1)
        self.assertEqual(movs[0]["estado"], "backorder")
        self.assertIsNone(movs[0]["stock_id"],
                          "no debe asignarse un lote que ingresó después de la fecha de salida")

    def test_salida_lote_especifico_anterior_al_ingreso_rechazada(self):
        app = self.session("admin")
        row = self._stock(app, 5, "2026-03-10", "ZZ-SAL-LOTE-FUT")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 2,
                                    lote_stock_id=row["id"], observaciones="ZZTEST lote futuro",
                                    fecha="2026-03-05")
        self.assertInBody(res, "no puede retirarse con fecha de salida")
        self.assertIsNone(grupo)

    def test_salida_fecha_futura_rechazada(self):
        import datetime
        app = self.session("admin")
        self._stock(app, 5, "2026-03-01", "ZZ-SAL-FECHA-FUT")
        manana = (datetime.date.today() + datetime.timedelta(days=1)).isoformat()
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 1,
                                    observaciones="ZZTEST fecha futura", fecha=manana)
        self.assertInBody(res, "no puede ser futura")
        self.assertIsNone(grupo)

    def test_stock_disponible_ajax_filtra_por_fecha(self):
        app = self.session("admin")
        self._stock(app, 7, "2026-06-10", "ZZ-DISP-FECHA")
        base = (f"/stock/stock_disponible.php?producto_id={self.fx.ids['producto']}"
                f"&cliente_id={self.fx.ids['cliente']}&lugar_id={self.fx.ids['lugar']}")
        headers = {"X-Requested-With": "XMLHttpRequest"}
        antes = app.get(base + "&fecha_salida=2026-06-05", headers=headers)
        self.assertOk(antes)
        self.assertEqual(float(antes.json["stock_disponible"]), 0.0)
        self.assertEqual(len(antes.json.get("lotes") or []), 0)
        despues = app.get(base + "&fecha_salida=2026-06-12", headers=headers)
        self.assertOk(despues)
        self.assertGreaterEqual(float(despues.json["stock_disponible"]), 7.0)

    def test_salida_con_entregas_parciales_respeta_disponibilidad_por_fecha(self):
        """Entregas parciales del mismo lote (5 el 01/03 y 5 el 10/03): al 05/03 solo hay 5 disponibles."""
        app = self.session("admin")
        self._stock(app, 5, "2026-03-01", "ZZ-SAL-PARC", vencimiento="2027-06-01")
        self._stock(app, 5, "2026-03-10", "ZZ-SAL-PARC", vencimiento="2027-06-01")

        # AJAX stock_disponible al 05/03 muestra solo 5; al 12/03 muestra 10
        base = (f"/stock/stock_disponible.php?producto_id={self.fx.ids['producto']}"
                f"&cliente_id={self.fx.ids['cliente']}&lugar_id={self.fx.ids['lugar']}")
        headers = {"X-Requested-With": "XMLHttpRequest"}
        d5 = app.get(base + "&fecha_salida=2026-03-05", headers=headers)
        self.assertOk(d5)
        self.assertEqual(float(d5.json["stock_disponible"]), 5.0)
        d12 = app.get(base + "&fecha_salida=2026-03-12", headers=headers)
        self.assertOk(d12)
        self.assertEqual(float(d12.json["stock_disponible"]), 10.0)

        # Salida de 8 unidades con fecha 05/03: despacha 5 y manda 3 a backorder
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 8,
                                    observaciones="ZZTEST salida parcial fecha", fecha="2026-03-05")
        self.assertOk(res)
        movs = support.movimientos(self.fx, grupo)
        pend = [m for m in movs if m["estado"] == "pendiente"]
        back = [m for m in movs if m["estado"] == "backorder"]
        self.assertEqual(len(pend), 1)
        self.assertEqual(len(back), 1)
        self.assertEqual(float(pend[0]["cantidad"]), 5.0)
        self.assertEqual(float(back[0]["cantidad"]), 3.0)

    def test_salida_dos_filas_mismo_producto_no_sobrereserva_lote(self):
        """Dos filas del mismo producto en un único POST deben descontar en memoria del pool disponible."""
        app = self.session("admin")
        row = self._stock(app, 6, "2026-03-01", "ZZ-DOS-FILAS")

        before = int(self.db.scalar("SELECT COALESCE(MAX(id),0) FROM movimientos_stock WHERE cliente_id=%s",
                                    (self.fx.ids["cliente"],)) or 0)
        pairs = [
            ("csrf_token", app.csrf()), ("guardar", "1"),
            ("cliente_id", self.fx.ids["cliente"]), ("lugar_id", self.fx.ids["lugar"]),
            ("fecha_salida", "2026-03-10"), ("tipo_transporte", "directo"),
            ("observaciones", "ZZTEST dos filas mismo producto"),
            ("producto_id[]", self.fx.ids["producto"]), ("producto_id[]", self.fx.ids["producto"]),
            ("cantidad[]", "4"), ("cantidad[]", "4"),
            ("stock_id[]", ""), ("stock_id[]", ""),
        ]
        res = app.post("/stock/salida.php", data=pairs)
        self.assertOk(res)
        grupo = self.db.scalar(
            "SELECT grupo_operacion FROM movimientos_stock WHERE cliente_id=%s AND id > %s ORDER BY id LIMIT 1",
            (self.fx.ids["cliente"], before)
        )
        self.assertIsNotNone(grupo)
        movs = support.movimientos(self.fx, grupo)
        pend = [m for m in movs if m["estado"] == "pendiente"]
        back = [m for m in movs if m["estado"] == "backorder"]
        # De las 8 pedidas (4 + 4) con solo 6 en stock: exactamente 6 pendientes y 2 en backorder
        self.assertEqual(sum(float(m["cantidad"]) for m in pend), 6.0)
        self.assertEqual(sum(float(m["cantidad"]) for m in back), 2.0)

        # Y toda la operación se puede revisar y aprobar sin fallar por sobre-reserva
        support.revisar(app, self.fx, grupo)
        apr = support.aprobar(app, grupo)
        self.assertRedirect(apr, "ok=1")
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-DOS-FILAS")["cantidad"]), 0.0)

        # También bloquea si dos filas manuales apuntan al mismo stock_id superando el disponible
        row2 = self._stock(app, 5, "2026-03-02", "ZZ-DOS-MANUAL")
        pairs_man = [
            ("csrf_token", app.csrf()), ("guardar", "1"),
            ("cliente_id", self.fx.ids["cliente"]), ("lugar_id", self.fx.ids["lugar"]),
            ("fecha_salida", "2026-03-10"), ("tipo_transporte", "directo"),
            ("observaciones", "ZZTEST dos filas manual"),
            ("producto_id[]", self.fx.ids["producto"]), ("producto_id[]", self.fx.ids["producto"]),
            ("cantidad[]", "3"), ("cantidad[]", "3"),
            ("stock_id[]", row2["id"]), ("stock_id[]", row2["id"]),
        ]
        res_man = app.post("/stock/salida.php", data=pairs_man)
        self.assertInBody(res_man, "stock insuficiente")

    def test_salidaold_bloqueado_para_consulta_y_redirige_a_salida(self):
        consulta = self.session("consulta")
        self.assertDenied(consulta.get("/stock/salidaold.php"), "consulta no puede entrar a salidaold")
        self.assertDenied(consulta.post("/stock/salidaold.php", data={"guardar": "1"}), "consulta POST salidaold")

        admin = self.session("admin")
        self.assertRedirect(admin.get("/stock/salidaold.php"), "salida.php")

class BackordersTest(BaseTest):
    def test_pagina_backorders_y_asignacion(self):
        app = self.session("admin")
        # 1. Genera un backorder de 5 unidades
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 5, observaciones="ZZTEST bo asignar")
        bo = support.movimientos(self.fx, grupo)[0]
        self.assertEqual(bo["estado"], "backorder")

        page = app.get("/stock/backorders.php")
        self.assertOk(page, "pagina backorders")
        self.assertInBody(page, "ZZTEST Producto Uno")

        # 2. Llega stock al mismo lugar
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 10, "2026-04-01", "ZZ-BO-STOCK")

        # 3. Asigna stock al backorder
        res = app.post("/stock/backorders.php", data={
            "asignar_stock": "1", "producto_id": self.fx.ids["producto"],
            "cliente_id": self.fx.ids["cliente"], "cantidad_a_asignar": "5",
            "csrf_token": app.csrf()})
        self.assertOk(res)
        self.assertInBody(res, "Se asignaron 5 unidades")
        bo = self.db.one("SELECT estado, cantidad FROM movimientos_stock WHERE id=%s", (bo["id"],))
        self.assertEqual(bo["estado"], "anulado")

        nuevos = self.db.q(
            "SELECT * FROM movimientos_stock WHERE cliente_id=%s AND estado='pendiente' AND observaciones LIKE %s",
            (self.fx.ids["cliente"], "%Asignado desde Backorder%"))
        self.assertEqual(len(nuevos), 1)
        self.assertEqual(float(nuevos[0]["cantidad"]), 5.0)

        support.revisar(app, self.fx, nuevos[0]["grupo_operacion"])
        support.aprobar(app, nuevos[0]["grupo_operacion"])
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-BO-STOCK")["cantidad"]), 5.0)

    def test_backorder_sin_stock_en_el_lugar_falla(self):
        app = self.session("admin")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 2, observaciones="ZZTEST bo sin stock")
        res = app.post("/stock/backorders.php", data={
            "asignar_stock": "1", "producto_id": self.fx.ids["producto"],
            "cliente_id": self.fx.ids["cliente"], "cantidad_a_asignar": "2",
            "csrf_token": app.csrf()})
        self.assertOk(res)
        self.assertInBody(res, "excede el stock disponible")

    def test_backorder_no_usa_lote_ingresado_despues_de_su_fecha(self):
        app = self.session("admin")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 2,
                                    observaciones="ZZTEST bo fecha", fecha="2026-06-01")
        bo = support.movimientos(self.fx, grupo)[0]
        self.assertEqual(bo["estado"], "backorder")

        # Llega stock con fecha posterior al backorder: no debe usarse
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-06-10", "ZZ-BO-TARDE")
        res = app.post("/stock/backorders.php", data={
            "asignar_stock": "1", "producto_id": self.fx.ids["producto"],
            "cliente_id": self.fx.ids["cliente"], "cantidad_a_asignar": "2",
            "csrf_token": app.csrf()})
        self.assertOk(res)
        self.assertInBody(res, "No hay stock suficiente en el lugar del Backorder")

        # Llega stock anterior a la fecha del backorder: se usa y hereda la fecha
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-05-01", "ZZ-BO-BUENO")
        res = app.post("/stock/backorders.php", data={
            "asignar_stock": "1", "producto_id": self.fx.ids["producto"],
            "cliente_id": self.fx.ids["cliente"], "cantidad_a_asignar": "2",
            "csrf_token": app.csrf()})
        self.assertOk(res)
        self.assertInBody(res, "Se asignaron 2 unidades")
        nuevo = self.db.one(
            "SELECT * FROM movimientos_stock WHERE cliente_id=%s AND estado='pendiente' "
            "AND observaciones LIKE %s ORDER BY id DESC LIMIT 1",
            (self.fx.ids["cliente"], "%Asignado desde Backorder%"))
        self.assertTrue(str(nuevo["fecha"]).startswith("2026-06-01"),
                        f"el movimiento asignado perdió la fecha del backorder: {nuevo['fecha']}")

    def test_salida_mixta_con_backorder_saldo_cero_preserva_remito_hasta_anular_todo(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 4, "2026-05-01", "ZZ-BO-MIX")
        res, grupo = support.salida(app, self.fx, self.fx.ids["producto"], 6,
                                    observaciones="ZZTEST mixta bo", fecha="2026-05-10")
        movs = support.movimientos(self.fx, grupo)
        self.assertEqual(sorted(m["estado"] for m in movs), ["backorder", "pendiente"])
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grupo,)), "borrador")

        # El operario revisa con 2 unidades, pero el supervisor aprueba en 0 la línea revisada:
        # como sigue vivo el renglón en backorder, el remito debe permanecer en borrador.
        mov_pend = [m for m in movs if m["estado"] == "pendiente"][0]
        support.revisar(app, self.fx, grupo, cantidades={mov_pend["id"]: 2})
        apr0 = app.post("/stock/pendientes_supervisor.php", data={
            "accion": "aprobar",
            "grupo_operacion": grupo,
            f"cantidad_revisada[{mov_pend['id']}]": "0",
            "comentario_supervisor": "ZZTEST sin entrega parcial",
            "csrf_token": app.csrf(),
        })
        self.assertRedirect(apr0, "ok=1")
        self.assertEqual(self.db.scalar("SELECT estado FROM movimientos_stock WHERE id=%s", (mov_pend["id"],)),
                         "rechazado")
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grupo,)),
                         "borrador", "el remito no debe anularse mientras quede un backorder activo en el grupo")

        # Al anular la operación completa (ej. vía API MCP por grupo_operacion), se cancela el backorder y se anula el remito
        res_anul = support.api(support.App(), "rechazar_movimiento", self.api_token(),
                               grupo_operacion=grupo, motivo="ZZTEST cancelar orden completa")
        self.assertTrue(res_anul.json["ok"], res_anul.json)
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grupo,)), "anulado")
        estados_fin = {m["estado"] for m in support.movimientos(self.fx, grupo)}
        self.assertEqual(estados_fin, {"rechazado"})

    def test_salida_agencia_con_tercero_destino_orden_y_sin_duplicar_observaciones(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-05-01", "ZZ-SAL-DEST")

        # Actualizar tercero con dirección y localidad
        r_ed = app.post("/terceros/edit.php?id=ZZT-001", data={
            "csrf_token": app.csrf(),
            "id": "ZZT-001",
            "nombre": "Transporte",
            "apellido": "Test",
            "email": "t@example.com",
            "celular": "099111222",
            "direccion": "Av. Artigas 550",
            "localidad": "Salto",
            "cliente_id": self.fx.ids["cliente"],
        })
        self.assertRedirect(r_ed, "list.php")

        res_sal = app.post("/stock/salida.php", data={
            "csrf_token": app.csrf(),
            "guardar": "1",
            "cliente_id": self.fx.ids["cliente"],
            "lugar_id": self.fx.ids["lugar"],
            "fecha_salida": "2026-05-10",
            "numero_documento_cliente": "OC-7788",
            "observaciones": "ZZTEST nota interna picking",
            "tipo_transporte": "agencia",
            "agencia_id": self.fx.ids["agencia"],
            "numero_guia": "GUIA-999",
            "tercero_agencia_id": "ZZT-001",
            "observaciones_remito_agencia": "Entregar en porton lateral",
            "producto_id[]": self.fx.ids["producto"],
            "cantidad[]": "2",
            "stock_id[]": "",
        })
        self.assertOk(res_sal)
        mov = self.db.one(
            "SELECT * FROM movimientos_stock WHERE cliente_id=%s AND numero_documento_cliente='OC-7788' ORDER BY id DESC LIMIT 1",
            (self.fx.ids["cliente"],))
        self.assertIsNotNone(mov)
        self.assertEqual(mov["observaciones"], "ZZTEST nota interna picking",
                         "no debe concatenar las condiciones del remito dentro de observaciones del movimiento")

        rem = self.db.one("SELECT * FROM remitos WHERE grupo_operacion=%s", (mov["grupo_operacion"],))
        self.assertIsNotNone(rem)
        self.assertEqual(int(rem["agencia_id"]), int(self.fx.ids["agencia"]))
        self.assertEqual(rem["tercero_id"], "ZZT-001")
        self.assertEqual(rem["numero_guia"], "GUIA-999")
        self.assertEqual(rem["direccion_entrega"], "Av. Artigas 550")
        self.assertEqual(rem["localidad_entrega"], "Salto")
        self.assertEqual(rem["condiciones_entrega"], "Entregar en porton lateral")

        pdf = app.get(f"/remitos/genera_remito.php?grupo_operacion={mov['grupo_operacion']}")
        self.assertOk(pdf)
        self.assertTrue(pdf.resp.content.startswith(b"%PDF"))

        # Verificar también Entrega Directa con dirección y localidad explícitas
        res_dir = app.post("/stock/salida.php", data={
            "csrf_token": app.csrf(),
            "guardar": "1",
            "cliente_id": self.fx.ids["cliente"],
            "lugar_id": self.fx.ids["lugar"],
            "fecha_salida": "2026-05-10",
            "tipo_transporte": "directo",
            "receptor_nombre_directo": "Juan Retira",
            "cedula_directo": "41234567",
            "celular_directo": "099888777",
            "direccion_entrega_directo": "Bvar. Artigas 1234",
            "localidad_entrega_directo": "Montevideo",
            "producto_id[]": self.fx.ids["producto"],
            "cantidad[]": "1",
            "stock_id[]": "",
        })
        self.assertOk(res_dir)
        rem_dir = self.db.one("SELECT * FROM remitos WHERE receptor_nombre='Juan Retira' ORDER BY id DESC LIMIT 1")
        self.assertIsNotNone(rem_dir)
        self.assertEqual(rem_dir["direccion_entrega"], "Bvar. Artigas 1234")
        self.assertEqual(rem_dir["localidad_entrega"], "Montevideo")

"""API MCP: autenticación, lectura, escritura, aprobaciones y errores."""
from tests.base import BaseTest
from tests import support


class ApiBase(BaseTest):
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.annon = support.App()

    def api(self, tool, token=None, **payload):
        token = self.api_token() if token is None else token
        return support.api(self.annon, tool, token, **payload)


class ApiAuthTest(ApiBase):
    def test_sin_token(self):
        res = self.api("listar_stock", token="")
        self.assertStatus(res, 401, "API sin token")
        self.assertFalse(res.json["ok"])

    def test_token_invalido(self):
        res = self.api("listar_stock", token="token-falso")
        self.assertStatus(res, 401)

    def test_bearer_valido(self):
        res = self.api("listar_stock")
        self.assertOk(res, "API bearer")
        self.assertTrue(res.json["ok"])

    def test_header_x_api_key(self):
        res = self.annon.s.post(support.config.BASE_URL + "/api/mcp.php",
                                json={"tool": "listar_stock"},
                                headers={"X-API-Key": self.api_token()}, timeout=30)
        self.assertEqual(res.status_code, 200)
        self.assertTrue(res.json()["ok"])

    def test_api_key_en_el_body(self):
        res = self.annon.s.post(support.config.BASE_URL + "/api/mcp.php",
                                json={"tool": "listar_stock", "api_key": self.api_token()}, timeout=30)
        self.assertEqual(res.status_code, 200)

    def test_sin_tool_lista_herramientas(self):
        res = self.annon.s.post(support.config.BASE_URL + "/api/mcp.php",
                                json={"foo": "bar"},
                                headers={"Authorization": f"Bearer {self.api_token()}"}, timeout=30)
        self.assertEqual(res.status_code, 200)
        data = res.json()
        self.assertFalse(data["ok"])
        self.assertIn("listar_stock", data["herramientas_disponibles"])

    def test_herramienta_no_soportada(self):
        res = self.api("herramienta_inexistente")
        self.assertStatus(res, 400)
        self.assertIn("no soportada", res.json["error"])


class ApiLecturaTest(ApiBase):
    def setUp(self):
        super().setUp()
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-06-01", "ZZ-API-READ")

    def test_listar_stock(self):
        res = self.api("listar_stock")
        self.assertOk(res)
        data = res.json
        self.assertTrue(data["ok"])
        self.assertIsInstance(data.get("stock"), list)
        lotes = [r.get("lote") for r in data["stock"]]
        self.assertIn("ZZ-API-READ", lotes)

    def test_listar_clientes_refleja_altas_nuevas(self):
        primer = self.api("listar_clientes")
        self.assertTrue(primer.json["ok"])
        self.db.insert("clientes", {"razon_social": "ZZTEST Cliente Cache", "ruc": "997711220033"})
        segundo = self.api("listar_clientes")
        nombres = [c["razon_social"] for c in segundo.json["clientes"]]
        self.assertIn("ZZTEST Cliente Cache", nombres, "el listado quedó cacheado y desactualizado")

    def test_listar_clientes(self):
        res = self.api("listar_clientes")
        self.assertTrue(res.json["ok"])
        nombres = [c["razon_social"] for c in res.json["clientes"]]
        self.assertIn("ZZTEST Cliente SA", nombres)

    def test_listar_productos(self):
        res = self.api("listar_productos")
        self.assertTrue(res.json["ok"])
        descripciones = [p["descripcion"] for p in res.json["productos"]]
        self.assertIn("ZZTEST Producto Uno", descripciones)

    def test_listar_terceros(self):
        res = self.api("listar_terceros")
        self.assertTrue(res.json["ok"])
        ids = [t["id"] for t in res.json["terceros"]]
        self.assertIn("ZZT-001", ids)

    def test_listar_movimientos(self):
        res = self.api("listar_movimientos", cliente="ZZTEST Cliente SA")
        self.assertTrue(res.json["ok"])
        self.assertGreaterEqual(len(res.json["movimientos"]), 1)

    def test_listar_remitos(self):
        app = self.session("admin")
        grupo = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 1, "2026-06-02", "ZZ-API-REM-L")
        numero = self.db.scalar("SELECT numero_remito FROM remitos WHERE grupo_operacion=%s", (grupo,))
        res = self.api("listar_remitos")
        self.assertTrue(res.json["ok"])
        numeros = [r.get("numero_remito") for r in res.json["remitos"]]
        self.assertIn(numero, numeros)

    def test_reportes_mayores(self):
        res = self.api("reporte_mayores", fecha_desde="2020-01-01", fecha_hasta="2030-12-31",
                       cliente="ZZTEST Cliente SA")
        self.assertTrue(res.json["ok"])
        self.assertGreaterEqual(res.json["total_movimientos"], 1)


class ApiEscrituraTest(ApiBase):
    def test_entrada_stock_y_aprobacion(self):
        res = self.api("entrada_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                       cantidad=4, lote="ZZ-API-ENT", lugar="ZZTEST-L1")
        self.assertOk(res, "entrada_stock")
        data = res.json
        self.assertTrue(data["ok"])
        grupo = data["grupo_operacion"]
        movs = support.movimientos(self.fx, grupo)
        self.assertEqual(len(movs), 1)
        self.assertEqual(movs[0]["estado"], "pendiente")
        self.assertEqual(float(movs[0]["cantidad"]), 4.0)
        self.assertEqual(movs[0]["fecha_ingreso"], support.fecha_hoy(),
                         "sin fecha explícita la API debe usar la fecha actual")

        estado = self.api("obtener_estado_movimiento", grupo_operacion=grupo)
        self.assertTrue(estado.json["ok"])
        self.assertEqual(estado.json["estado_general"], "pendiente")

        apr = self.api("aprobar_movimiento", movimiento_id=movs[0]["id"])
        self.assertTrue(apr.json["ok"])
        row = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-API-ENT")
        self.assertIsNotNone(row, "la aprobación vía API no creó el stock")
        self.assertEqual(float(row["cantidad"]), 4.0)

    def test_retirar_stock_sin_existencias(self):
        res = self.api("retirar_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                       cantidad=2)
        self.assertStatus(res, 500)
        self.assertIn("No hay stock disponible", res.json["error"])

    def test_retirar_stock_respeta_fecha_de_ingreso_del_lote(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5,
                                "2026-06-10", "ZZ-API-FECHA-SAL")
        antes = self.api("retirar_stock", producto="ZZTEST Producto Uno",
                         cliente="ZZTEST Cliente SA", cantidad=2, fecha="2026-06-05")
        self.assertIn("No hay stock disponible", antes.json["error"])

        despues = self.api("retirar_stock", producto="ZZTEST Producto Uno",
                           cliente="ZZTEST Cliente SA", cantidad=2, fecha="2026-06-12")
        self.assertTrue(despues.json["ok"], despues.json)
        mov = support.movimientos(self.fx, despues.json["grupo_operacion"])[0]
        self.assertTrue(str(mov["fecha"]).startswith("2026-06-12"))

    def test_retirar_stock_rechaza_fecha_futura(self):
        import datetime
        manana = (datetime.date.today() + datetime.timedelta(days=1)).isoformat()
        res = self.api("retirar_stock", producto="ZZTEST Producto Uno",
                       cliente="ZZTEST Cliente SA", cantidad=1, fecha=manana)
        self.assertStatus(res, 400)
        self.assertIn("futura", res.json["error"])

    def test_retirar_stock_y_aprobar(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 10, "2026-06-01", "ZZ-API-RET")
        res = self.api("retirar_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                       cantidad=3, lugar="ZZTEST-L1", motivo="ZZTEST retiro API")
        self.assertOk(res, "retirar_stock")
        self.assertTrue(res.json["ok"])
        movs = support.movimientos(self.fx, res.json["grupo_operacion"])
        self.assertEqual(len(movs), 1)
        self.assertEqual(movs[0]["estado"], "pendiente")

        apr = self.api("aprobar_movimiento", movimiento_id=movs[0]["id"])
        self.assertTrue(apr.json["ok"])
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-API-RET")["cantidad"]), 7.0)

    def test_ajuste_positivo_y_negativo(self):
        app = self.session("admin")
        # Positivo: crea stock al aprobar
        pos = self.api("ajustar_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                       lugar="ZZTEST-L1", cantidad=5, motivo="ZZTEST ajuste positivo")
        self.assertTrue(pos.json["ok"])
        movs = support.movimientos(self.fx, pos.json["grupo_operacion"])
        self.assertEqual(movs[0]["tipo"], "ajuste")
        self.assertIsNone(movs[0]["stock_id"])
        self.api("aprobar_movimiento", movimiento_id=movs[0]["id"])
        row = self.db.one("SELECT * FROM stock WHERE cliente_id=%s AND producto_id=%s AND cantidad=5",
                          (self.fx.ids["cliente"], self.fx.ids["producto"]))
        self.assertIsNotNone(row, "el ajuste positivo no creó stock")

        # Negativo: descuenta del lote
        neg = self.api("ajustar_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                       lugar="ZZTEST-L1", cantidad=-2, motivo="ZZTEST ajuste negativo")
        self.assertTrue(neg.json["ok"])
        movs = support.movimientos(self.fx, neg.json["grupo_operacion"])
        self.assertLess(float(movs[0]["cantidad"]), 0)
        self.api("aprobar_movimiento", movimiento_id=movs[0]["id"])
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], row["lote"])["cantidad"]), 3.0)

    def test_ajuste_negativo_insuficiente(self):
        res = self.api("ajustar_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                       lugar="ZZTEST-L1", cantidad=-99)
        self.assertStatus(res, 500)
        self.assertIn("Stock insuficiente", res.json["error"])

    def test_transferencia_entre_lugares(self):
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 10, "2026-06-01", "ZZ-API-TRANS")
        res = self.api("transferir_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                       cantidad=4, lugar_origen="ZZTEST-L1", lugar_destino="ZZTEST-L2")
        self.assertTrue(res.json["ok"], res.json)
        movs = support.movimientos(self.fx, res.json["grupo_operacion"])
        self.assertEqual(len(movs), 2)
        self.assertEqual({m["tipo"] for m in movs}, {"transferencia"})
        for m in movs:
            self.api("aprobar_movimiento", movimiento_id=m["id"])
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-API-TRANS",
                                                lugar_id=self.fx.ids["lugar"])["cantidad"]), 6.0)
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-API-TRANS",
                                                lugar_id=self.fx.ids["lugar2"])["cantidad"]), 4.0)

    def test_crear_tercero(self):
        res = self.api("crear_tercero", id="ZZT-API", nombre="Api", apellido="Test",
                       cliente="ZZTEST Cliente SA", email="zztest_api@example.com", celular="099000111")
        self.assertTrue(res.json["ok"], res.json)
        self.assertIsNotNone(self.db.scalar("SELECT id FROM terceros WHERE id='ZZT-API'"))

        dup = self.api("crear_tercero", id="ZZT-API", nombre="Api", apellido="Test",
                       cliente="ZZTEST Cliente SA")
        self.assertStatus(dup, 500)
        self.assertIn("Error al crear tercero", dup.json["error"])

    def test_crear_remito(self):
        res = self.api("entrada_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                       cantidad=2, lote="ZZ-API-REM", lugar="ZZTEST-L1", crear_remito=True)
        self.assertTrue(res.json["ok"])
        self.assertIn("remito", res.json)
        remito = self.db.one("SELECT * FROM remitos WHERE grupo_operacion=%s", (res.json["grupo_operacion"],))
        self.assertIsNotNone(remito)
        self.assertEqual(remito["estado"], "borrador")

        solo = self.api("crear_remito", grupo_operacion=res.json["grupo_operacion"],
                        condiciones_entrega="ZZTEST")
        self.assertTrue(solo.json["ok"], solo.json)

    def test_crear_remito_sin_grupo(self):
        res = self.api("crear_remito")
        self.assertStatus(res, 400)
        self.assertIn("grupo_operacion", res.json["error"])

    def test_rechazar_movimiento(self):
        res = self.api("entrada_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                       cantidad=1, lote="ZZ-API-RECH", lugar="ZZTEST-L1")
        movs = support.movimientos(self.fx, res.json["grupo_operacion"])
        rec = self.api("rechazar_movimiento", movimiento_id=movs[0]["id"], motivo="ZZTEST rechazo API")
        self.assertTrue(rec.json["ok"])
        self.assertEqual(self.db.scalar("SELECT estado FROM movimientos_stock WHERE id=%s", (movs[0]["id"],)),
                         "rechazado")
        otra = self.api("rechazar_movimiento", movimiento_id=movs[0]["id"])
        self.assertStatus(otra, 404)

    def test_rechazar_movimiento_anula_remito_y_respeta_grupo_parcial(self):
        app = self.session("admin")
        # 1. Entrada con remito en estado revisado_operario -> rechazo por API anula remito
        r_ent = self.api("entrada_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                         cantidad=3, lote="ZZ-API-RECH-REM", lugar="ZZTEST-L1", crear_remito=True)
        self.assertTrue(r_ent.json["ok"])
        grp_ent = r_ent.json["grupo_operacion"]
        support.revisar(app, self.fx, grp_ent)
        mov_ent = support.movimientos(self.fx, grp_ent)[0]
        self.assertEqual(mov_ent["estado"], "revisado_operario")

        rec_ent = self.api("rechazar_movimiento", movimiento_id=mov_ent["id"], motivo="ZZTEST rechazo tras rev")
        self.assertTrue(rec_ent.json["ok"], rec_ent.json)
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grp_ent,)), "anulado")
        self.assertEqual(float(self.db.scalar("SELECT cantidad_revisada FROM movimientos_stock WHERE id=%s",
                                              (mov_ent["id"],))), 0.0)

        # 2. Retiro multi-lote (2 movimientos en el mismo grupo): rechazar 1 deja borrador; rechazar el 2do anula
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-05-01", "ZZ-API-ML1",
                                vencimiento="2026-12-01")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 3, "2026-05-02", "ZZ-API-ML2",
                                vencimiento="2027-01-01")
        r_sal = self.api("retirar_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                         cantidad=4, lugar="ZZTEST-L1", crear_remito=True)
        self.assertTrue(r_sal.json["ok"], r_sal.json)
        grp_sal = r_sal.json["grupo_operacion"]
        movs_sal = support.movimientos(self.fx, grp_sal)
        self.assertEqual(len(movs_sal), 2)

        self.assertTrue(self.api("rechazar_movimiento", movimiento_id=movs_sal[0]["id"]).json["ok"])
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grp_sal,)),
                         "borrador", "quedan renglones pendientes: no debe anular el remito aún")

        self.assertTrue(self.api("rechazar_movimiento", movimiento_id=movs_sal[1]["id"]).json["ok"])
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grp_sal,)),
                         "anulado", "todos los renglones rechazados: el remito debe quedar anulado")

    def test_estado_movimiento_inexistente(self):
        res = self.api("obtener_estado_movimiento", grupo_operacion="NO-EXISTE-ZZ")
        self.assertStatus(res, 404)

    def test_inyeccion_sql_en_parametros(self):
        res = self.api("entrada_stock", producto="' OR 1=1 --", cliente="ZZTEST Cliente SA", cantidad=1)
        self.assertStatus(res, 400)
        self.assertIn("Producto no encontrado", res.json["error"])

    def test_entrada_stock_cantidad_invalida(self):
        res = self.api("entrada_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                       cantidad=-5)
        self.assertStatus(res, 400)
        self.assertIn("número positivo", res.json["error"])

    def test_campos_faltantes(self):
        res = self.api("retirar_stock", producto="ZZTEST Producto Uno")
        self.assertStatus(res, 400)
        self.assertIn("Faltan datos", res.json["error"])

    def test_api_entrada_bloquea_vencimiento_y_fabricacion_distintos(self):
        # 1. Primera entrada y aprobación -> crea maestro de lote
        r1 = self.api("entrada_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                      cantidad=5, lote="ZZ-API-INM", lugar="ZZTEST-L1",
                      fecha_ingreso="2026-04-01", fecha_vencimiento="2027-08-01",
                      fecha_fabricacion="2026-01-01")
        self.assertOk(r1, r1.text)
        m1 = support.movimientos(self.fx, r1.json["grupo_operacion"])[0]
        self.assertTrue(self.api("aprobar_movimiento", movimiento_id=m1["id"]).json["ok"])

        # 2. Vencimiento distinto -> HTTP 400
        r_bad_v = self.api("entrada_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                           cantidad=3, lote="ZZ-API-INM", lugar="ZZTEST-L1",
                           fecha_ingreso="2026-04-10", fecha_vencimiento="2027-09-01",
                           fecha_fabricacion="2026-01-01")
        self.assertStatus(r_bad_v, 400)
        self.assertIn("Conflicto de lote", r_bad_v.json["error"])

        # 3. Fabricación distinta -> HTTP 400
        r_bad_f = self.api("entrada_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                           cantidad=3, lote="ZZ-API-INM", lugar="ZZTEST-L1",
                           fecha_ingreso="2026-04-10", fecha_vencimiento="2027-08-01",
                           fecha_fabricacion="2026-02-01")
        self.assertStatus(r_bad_f, 400)
        self.assertIn("Conflicto de lote", r_bad_f.json["error"])

        # 4. Entrega parcial con mismas fechas en otro día -> OK y conserva fecha_ingreso original
        r2 = self.api("entrada_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                      cantidad=4, lote="ZZ-API-INM", lugar="ZZTEST-L1",
                      fecha_ingreso="2026-04-10", fecha_vencimiento="2027-08-01",
                      fecha_fabricacion="2026-01-01")
        self.assertOk(r2, r2.text)
        m2 = support.movimientos(self.fx, r2.json["grupo_operacion"])[0]
        self.assertTrue(self.api("aprobar_movimiento", movimiento_id=m2["id"]).json["ok"])

        stk = support.stock_row(self.fx, self.fx.ids["producto"], "ZZ-API-INM")
        self.assertEqual(float(stk["cantidad"]), 9.0)
        self.assertEqual(stk["fecha_ingreso"], "2026-04-01")
        self.assertEqual(stk["fecha_vencimiento"], "2027-08-01")
        self.assertEqual(stk["fecha_fabricacion"], "2026-01-01")

        # 5. Retiro vía API con fecha intermedia (05/04) no puede superar las 5 unidades del 01/04
        ret_exceso = self.api("retirar_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                              cantidad=6, lugar="ZZTEST-L1", fecha="2026-04-05")
        self.assertStatus(ret_exceso, 500)
        self.assertIn("suficiente stock", ret_exceso.json["error"])

        ret_ok = self.api("retirar_stock", producto="ZZTEST Producto Uno", cliente="ZZTEST Cliente SA",
                          cantidad=5, lugar="ZZTEST-L1", fecha="2026-04-05", crear_remito=True)
        self.assertTrue(ret_ok.json["ok"], ret_ok.json)
        grp_ret = ret_ok.json["grupo_operacion"]
        rem_ret = self.db.one("SELECT estado, fecha_emision FROM remitos WHERE grupo_operacion=%s", (grp_ret,))
        self.assertEqual(rem_ret["estado"], "borrador")
        self.assertTrue(str(rem_ret["fecha_emision"]).startswith("2026-04-05"))

        mov_ret = support.movimientos(self.fx, grp_ret)[0]
        self.assertTrue(self.api("aprobar_movimiento", movimiento_id=mov_ret["id"]).json["ok"])
        rem_emit = self.db.one("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grp_ret,))
        self.assertEqual(rem_emit["estado"], "emitido")

"""Importación automática de pedidos: XLSX web, API y reglas FEFO/FIFO."""
import os
import re
import tempfile
import time
import uuid

import openpyxl

from tests.base import BaseTest
from tests import support

HEADERS = ['orderid', 'FechaOrden', 'FechaImpresion', 'CodigoProducto', 'Producto',
           'Cantidad', 'Direccion', 'Nombre', 'MobilePhone_Customer', 'Email_Customer']


class ImportacionBase(BaseTest):
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        # La primera visita crea las tablas de pedidos/importaciones
        app = support.App()
        app.login(cls.fx.db.scalar("SELECT username FROM usuarios WHERE id=%s", (cls.fx.ids['user_admin'],)))
        app.get("/importar/fuxion.php")
        cls._app_admin = app

    def setUp(self):
        super().setUp()
        try:
            self._imp_base = int(self.db.scalar("SELECT COALESCE(MAX(id),0) FROM importaciones") or 0)
        except Exception:
            self._imp_base = 0
        self.addCleanup(self._limpiar_importaciones, self._imp_base)

    def _limpiar_importaciones(self, base):
        try:
            self.db.exec("DELETE FROM importaciones WHERE id > %s", (base,))
        except Exception:
            pass

    # ------------------------------------------------------------------
    def _crear_xlsx(self, filas, nombre=None):
        nombre = nombre or f"zztest_{uuid.uuid4().hex[:8]}.xlsx"
        path = os.path.join(tempfile.gettempdir(), nombre)
        wb = openpyxl.Workbook()
        ws = wb.active
        ws.title = "Datos"
        ws.append(HEADERS)
        for f in filas:
            ws.append([
                f.get("orderid", ""), f.get("fecha", "17/11/2026"), "17/11/2026",
                f.get("codigo", ""), f.get("producto", ""), f.get("cantidad", ""),
                f.get("direccion", ""), f.get("nombre", ""), f.get("telefono", ""), f.get("email", ""),
            ])
        wb.save(path)
        self.addCleanup(lambda: os.path.exists(path) and os.remove(path))
        return path

    def _preview(self, app, path, cliente_id=None, lugar_id=None):
        cliente_id = cliente_id or self.fx.ids["cliente"]
        lugar_id = lugar_id or self.fx.ids["lugar"]
        with open(path, "rb") as fh:
            res = app.s.post(
                support.config.BASE_URL + "/importar/fuxion.php",
                data={
                    "csrf_token": app.csrf(),
                    "accion": "preview",
                    "cliente_id": cliente_id,
                    "lugar_id": lugar_id,
                },
                files={"archivo": (os.path.basename(path), fh,
                                   "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet")},
                timeout=30,
                allow_redirects=False,
            )
        m = re.search(r'name="token_archivo" value="([a-f0-9]{32})"', res.text)
        token = m.group(1) if m else ""
        nombre = re.search(r'name="archivo_nombre" value="([^"]+)"', res.text)
        return support.HttpResult(res), token, (nombre.group(1) if nombre else os.path.basename(path))

    def _commit(self, app, token, nombre, cliente_id=None, lugar_id=None):
        cliente_id = cliente_id or self.fx.ids["cliente"]
        lugar_id = lugar_id or self.fx.ids["lugar"]
        return support.HttpResult(app.s.post(
            support.config.BASE_URL + "/importar/fuxion.php",
            data={
                "csrf_token": app.csrf(),
                "accion": "commit",
                "token_archivo": token,
                "archivo_nombre": nombre,
                "cliente_id": cliente_id,
                "lugar_id": lugar_id,
            },
            timeout=30,
            allow_redirects=False,
        ))

    def _importar(self, app, filas):
        path = self._crear_xlsx(filas)
        _, token, nombre = self._preview(app, path)
        self.assertTrue(token, "la previsualización no devolvió token")
        return self._commit(app, token, nombre)

    def _pedidos(self):
        return self.db.q("SELECT * FROM pedidos WHERE cliente_id=%s ORDER BY orderid", (self.fx.ids["cliente"],))

    def _movs(self):
        return self.db.q(
            "SELECT m.id, m.stock_id, m.cantidad, m.estado, m.grupo_operacion, "
            "p.orderid, s.lote AS lote_stock FROM movimientos_stock m "
            "JOIN pedidos p ON p.grupo_operacion = m.grupo_operacion "
            "LEFT JOIN stock s ON s.id = m.stock_id "
            "WHERE p.cliente_id=%s ORDER BY p.orderid, m.id", (self.fx.ids["cliente"],))


class ImportacionWebTest(ImportacionBase):
    def test_preview_no_escribe_en_la_base(self):
        path = self._crear_xlsx([
            {"orderid": "ZZ-PREV-1", "codigo": "ZZTEST-P1", "cantidad": 1,
             "direccion": "Calle 1 / Montevideo", "nombre": "Preview", "telefono": "099111222"},
        ])
        res, token, _ = self._preview(self._app_admin, path)
        self.assertEqual(res.status, 200)
        self.assertTrue(token, "debería poder confirmarse")
        self.assertEqual(len(self._pedidos()), 0, "la previsualización no debe escribir")
        self.assertEqual(len(self._movs()), 0)

    def test_importacion_completa_con_fefo(self):
        app = self._app_admin
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-01-01", "A-VENCE", vencimiento="2026-12-01")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 10, "2026-02-01", "B-VENCE", vencimiento="2027-01-01")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto2"], 5, "2026-03-01", "C-P2", vencimiento="2027-02-01")

        res = self._importar(app, [
            {"orderid": "ZZ-IMP-1", "codigo": "ZZTEST-P1", "cantidad": 2,
             "direccion": "Blas 123|Casa azul / Montevideo", "nombre": "Juan Test",
             "telefono": "099123456", "email": "juan@example.com"},
            {"orderid": "ZZ-IMP-1", "codigo": "ZZTEST-P2", "cantidad": 1,
             "direccion": "Blas 123|Casa azul / Montevideo", "nombre": "Juan Test",
             "telefono": "099123456", "email": "juan@example.com"},
            {"orderid": "ZZ-IMP-2", "codigo": "ZZTEST-P1", "cantidad": 3,
             "direccion": "Av. Siempre 456 / Canelones", "nombre": "Ana Test",
             "telefono": "+598 99 654 321", "email": "ana@example.com"},
        ])
        self.assertEqual(res.status, 200)
        self.assertIn("Importación completada", res.text)

        pedidos = self._pedidos()
        self.assertEqual(len(pedidos), 2)
        self.assertEqual({p["orderid"] for p in pedidos}, {"ZZ-IMP-1", "ZZ-IMP-2"})
        ana = [p for p in pedidos if p["orderid"] == "ZZ-IMP-2"][0]
        self.assertEqual(ana["departamento"], "Canelones")
        self.assertEqual(ana["telefono"], "099654321")
        self.assertEqual(ana["grupo_operacion"] is not None, True)

        movs = [m for m in self._movs() if m["estado"] == "pendiente"]
        # A-VENCE tiene 2 unidades y las consume el primer pedido: el segundo
        # no puede volver a usar ese lote (no se puede vender dos veces).
        self.assertEqual(len(movs), 3)
        por_orden = {}
        for m in movs:
            por_orden.setdefault(m["orderid"], []).append((m["lote_stock"], float(m["cantidad"])))
        self.assertEqual(por_orden["ZZ-IMP-1"], [("A-VENCE", 2.0), ("C-P2", 1.0)])
        # A-VENCE quedó agotado por ZZ-IMP-1; ZZ-IMP-2 sale completo de B-VENCE
        self.assertEqual(por_orden["ZZ-IMP-2"], [("B-VENCE", 3.0)])
        self.assertEqual(float(self._movs()[0]["cantidad"]), 2.0)

        remitos = self.db.q(
            "SELECT r.* FROM remitos r JOIN pedidos p ON p.grupo_operacion = r.grupo_operacion "
            "WHERE p.cliente_id=%s", (self.fx.ids["cliente"],))
        self.assertEqual(len(remitos), 2)
        self.assertTrue(all(r["estado"] == "borrador" for r in remitos))
        self.assertTrue(all(str(r["fecha_emision"]).startswith("2026-11-17") for r in remitos))

    def test_fifo_a_igual_vencimiento(self):
        app = self._app_admin
        # Mismo vencimiento, distinta fecha de ingreso: debe salir el más antiguo
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 1, "2026-01-01", "FIFO-VIEJO", vencimiento="2027-01-01")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-06-01", "FIFO-NUEVO", vencimiento="2027-01-01")
        res = self._importar(app, [
            {"orderid": "ZZ-FIFO-1", "codigo": "ZZTEST-P1", "cantidad": 2,
             "direccion": "Calle 1 / Montevideo", "nombre": "FIFO", "telefono": "099000111"},
        ])
        self.assertIn("Importación completada", res.text)
        movs = self._movs()
        self.assertEqual([(m["lote_stock"], float(m["cantidad"])) for m in movs],
                         [("FIFO-VIEJO", 1.0), ("FIFO-NUEVO", 1.0)])

    def test_aprobacion_de_pedido_importado(self):
        app = self._app_admin
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-01-01", "APR-IMP")
        res = self._importar(app, [
            {"orderid": "ZZ-APR-1", "codigo": "ZZTEST-P1", "cantidad": 3,
             "direccion": "Calle 1 / Montevideo", "nombre": "Aprobar", "telefono": "099000119"},
        ])
        self.assertIn("Importación completada", res.text)
        grupo = self._pedidos()[0]["grupo_operacion"]
        rev = support.revisar(app, self.fx, grupo)
        self.assertRedirect(rev)
        apr = support.aprobar(app, grupo)
        self.assertRedirect(apr, "ok=1")
        self.assertEqual(float(support.stock_row(self.fx, self.fx.ids["producto"], "APR-IMP")["cantidad"]), 2.0)
        movs = self._movs()
        self.assertEqual(movs[0]["estado"], "aprobado")
        remito = self.db.one("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grupo,))
        self.assertEqual(remito["estado"], "emitido")

    def test_backorder_por_falta_de_stock(self):
        res = self._importar(self._app_admin, [
            {"orderid": "ZZ-BO-1", "codigo": "ZZTEST-P1", "cantidad": 3,
             "direccion": "Calle 1 / Montevideo", "nombre": "Sin stock", "telefono": "099000112"},
        ])
        self.assertIn("backorder", res.text)
        movs = self._movs()
        self.assertEqual(len(movs), 1)
        self.assertEqual(movs[0]["estado"], "backorder")
        self.assertEqual(float(movs[0]["cantidad"]), 3.0)
        self.assertIsNone(movs[0]["stock_id"])

    def test_pedido_anterior_al_ingreso_no_asigna_ese_lote(self):
        app = self._app_admin
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5,
                                "2026-06-10", "INGRESA-DESPUES")
        res = self._importar(app, [
            {"orderid": "ZZ-FECHA-IMP-1", "fecha": "01/06/2026", "codigo": "ZZTEST-P1",
             "cantidad": 2, "direccion": "Calle 1 / Montevideo",
             "nombre": "Antes", "telefono": "099000121"},
        ])
        self.assertIn("Importación completada", res.text)
        movs = self._movs()
        self.assertEqual(len(movs), 1)
        self.assertEqual(movs[0]["estado"], "backorder",
                         "no debe asignar un lote ingresado después de la fecha del pedido")
        self.assertIsNone(movs[0]["stock_id"])

    def test_dos_pedidos_no_sobresaturan_el_mismo_lote(self):
        app = self._app_admin
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 2,
                                "2026-01-01", "POCO-STOCK")
        res = self._importar(app, [
            {"orderid": "ZZ-OVER-1", "codigo": "ZZTEST-P1", "cantidad": 2,
             "direccion": "Calle 1 / Montevideo", "nombre": "Uno", "telefono": "099000122"},
            {"orderid": "ZZ-OVER-2", "codigo": "ZZTEST-P1", "cantidad": 2,
             "direccion": "Calle 2 / Montevideo", "nombre": "Dos", "telefono": "099000123"},
        ])
        self.assertIn("Importación completada", res.text)
        movs = self._movs()
        self.assertEqual(len(movs), 2)
        self.assertEqual(sorted(m["estado"] for m in movs), ["backorder", "pendiente"])

    def test_idempotencia_por_orderid(self):
        app = self._app_admin
        filas = [{"orderid": "ZZ-IDEM-1", "codigo": "ZZTEST-P1", "cantidad": 1,
                  "direccion": "Calle 1 / Montevideo", "nombre": "Idem", "telefono": "099000113"}]
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-01-01", "IDEM")
        self._importar(app, filas)
        self.assertEqual(len(self._pedidos()), 1)

        path = self._crear_xlsx(filas)
        res, token, _ = self._preview(app, path)
        self.assertIn("Omitido", res.text)
        self.assertIn("ya importado", res.text)
        self.assertFalse(token, "no debería ofrecer confirmar un pedido ya importado")
        self.assertEqual(len(self._pedidos()), 1)

    def test_idempotencia_con_orderid_numerico(self):
        app = self._app_admin
        filas = [{"orderid": "990001", "codigo": "ZZTEST-P1", "cantidad": 1,
                  "direccion": "Calle 1 / Montevideo", "nombre": "Num", "telefono": "099000118"}]
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 3, "2026-01-01", "NUM")
        self._importar(app, filas)
        self.assertEqual(len(self._pedidos()), 1)
        path = self._crear_xlsx(filas)
        res, token, _ = self._preview(app, path)
        self.assertIn("ya importado", res.text)
        self.assertFalse(token)
        self.assertEqual(len(self._pedidos()), 1)

    def test_anular_pedido_importado_anula_remito_y_permite_reimportar(self):
        app = self._app_admin
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-01-01", "REIMP-LOTE")
        filas = [{"orderid": "ZZ-REIMP-1", "codigo": "ZZTEST-P1", "cantidad": 2,
                  "direccion": "Calle 1 / Montevideo", "nombre": "Reimp", "telefono": "099000199"}]
        res1 = self._importar(app, filas)
        self.assertIn("Importación completada", res1.text)
        ped1 = self._pedidos()[0]
        grp1 = ped1["grupo_operacion"]
        self.assertEqual(ped1["estado"], "procesado")
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grp1,)), "borrador")

        # Anular la salida desde revisión de operario -> anula remito, marca pedido 'anulado' y libera hash
        anul = app.post(f"/stock/revision_operario.php?grupo={grp1}", data={
            "accion": "anular_operacion",
            "motivo_anulacion": "ZZTEST cliente pidió corregir pedido",
            "csrf_token": app.csrf(),
        })
        self.assertRedirect(anul, "ok_anulado=1")
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grp1,)), "anulado")
        self.assertEqual(self.db.scalar("SELECT estado FROM pedidos WHERE orderid=%s", ("ZZ-REIMP-1",)), "anulado")

        # Reimportar el mismo pedido/archivo ahora debe permitirse y crear un nuevo grupo + remito borrador
        res2 = self._importar(app, filas)
        self.assertIn("Importación completada: 1 pedidos", res2.text)
        ped2 = self._pedidos()[0]
        self.assertEqual(ped2["estado"], "procesado")
        self.assertNotEqual(ped2["grupo_operacion"], grp1)
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s",
                                        (ped2["grupo_operacion"],)), "borrador")
        # El remito anterior sigue conservado como 'anulado' en el historial
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE grupo_operacion=%s", (grp1,)), "anulado")

    def test_codigo_inexistente_no_importa(self):
        path = self._crear_xlsx([
            {"orderid": "ZZ-BAD-1", "codigo": "NO-EXISTE", "cantidad": 1,
             "direccion": "Calle 1 / Montevideo", "nombre": "Bad", "telefono": "099000114"},
        ])
        res, token, _ = self._preview(self._app_admin, path)
        self.assertIn("Errores de validación", res.text)
        self.assertIn("inexistente", res.text)
        self.assertFalse(token)
        self.assertEqual(len(self._pedidos()), 0)

    def test_cantidad_invalida(self):
        path = self._crear_xlsx([
            {"orderid": "ZZ-BAD-2", "codigo": "ZZTEST-P1", "cantidad": 0,
             "direccion": "Calle 1 / Montevideo", "nombre": "Bad", "telefono": "099000115"},
        ])
        res, token, _ = self._preview(self._app_admin, path)
        self.assertIn("cantidad inválida", res.text)
        self.assertFalse(token)
        self.assertEqual(len(self._pedidos()), 0)

    def test_preview_sin_csrf(self):
        app = self._app_admin
        path = self._crear_xlsx([{"orderid": "ZZ-CSRF", "codigo": "ZZTEST-P1", "cantidad": 1,
                                  "direccion": "Calle 1 / Montevideo", "nombre": "X", "telefono": "099"}])
        with open(path, "rb") as fh:
            res = app.s.post(support.config.BASE_URL + "/importar/fuxion.php",
                             data={"accion": "preview", "cliente_id": self.fx.ids["cliente"],
                                   "lugar_id": self.fx.ids["lugar"]},
                             files={"archivo": ("x.xlsx", fh, "application/octet-stream")}, timeout=30)
        self.assertIn("CSRF", res.text)
        self.assertEqual(len(self._pedidos()), 0)

    def test_rol_consulta_no_accede(self):
        app = self.session("consulta")
        self.assertStatus(app.get("/importar/fuxion.php"), 403)

    def test_archivo_invalido(self):
        app = self._app_admin
        res = app.s.post(support.config.BASE_URL + "/importar/fuxion.php",
                         data={"csrf_token": app.csrf(), "accion": "preview",
                               "cliente_id": self.fx.ids["cliente"], "lugar_id": self.fx.ids["lugar"]},
                         files={"archivo": ("x.txt", b"no soy excel", "text/plain")}, timeout=30)
        self.assertIn("debe ser .xlsx", res.text)


class ImportacionApiTest(ImportacionBase):
    def setUp(self):
        super().setUp()
        self.token = self.api_token()

    def _api(self, payload, token=None, **kw):
        headers = {"Authorization": f"Bearer {token if token is not None else self.token}"}
        return support.HttpResult(support.App().s.post(
            support.config.BASE_URL + "/api/pedidos.php", json=payload, headers=headers, timeout=30, **kw))

    def test_auth_requerida(self):
        res = self._api({"pedidos": []}, token="invalido")
        self.assertStatus(res, 401)

    def test_dry_run_no_escribe(self):
        res = self._api({
            "cliente_id": self.fx.ids["cliente"],
            "lugar": self.db.scalar("SELECT codigo FROM lugares WHERE id=%s", (self.fx.ids["lugar"],)),
            "dry_run": True,
            "pedidos": [{"orderid": "ZZ-API-DRY", "fecha": "17/11/2026", "destinatario": "Dry",
                         "telefono": "099000116", "direccion": "Calle 1", "departamento": "Montevideo",
                         "lineas": [{"codigo": "ZZTEST-P1", "cantidad": 1}]}],
        })
        self.assertOk(res, "dry run")
        self.assertTrue(res.json["dry_run"])
        self.assertEqual(len(self._pedidos()), 0)

    def test_importacion_json(self):
        support.aprobar_entrada(self._app_admin, self.fx, self.fx.ids["producto"], 5, "2026-01-01", "API-LOTE")
        res = self._api({
            "cliente_id": self.fx.ids["cliente"],
            "lugar": self.db.scalar("SELECT codigo FROM lugares WHERE id=%s", (self.fx.ids["lugar"],)),
            "pedidos": [{"orderid": "ZZ-API-1", "fecha": "2026-11-17", "destinatario": "Api Test",
                         "telefono": "+598 99 777 888", "email": "api@example.com",
                         "direccion": "Rivera 123", "departamento": "Montevideo",
                         "lineas": [{"codigo": "ZZTEST-P1", "cantidad": 2}]}],
        })
        self.assertOk(res, "api json")
        self.assertTrue(res.json["ok"], res.json)
        pedidos = self._pedidos()
        self.assertEqual(len(pedidos), 1)
        self.assertEqual(pedidos[0]["telefono"], "099777888")
        movs = self._movs()
        self.assertEqual(len(movs), 1)
        self.assertEqual(movs[0]["lote_stock"], "API-LOTE")

        # Repetir el mismo orderid: se omite
        res2 = self._api({
            "cliente_id": self.fx.ids["cliente"],
            "pedidos": [{"orderid": "ZZ-API-1", "fecha": "2026-11-17", "destinatario": "Api Test",
                         "direccion": "Rivera 123", "lineas": [{"codigo": "ZZTEST-P1", "cantidad": 1}]}],
        })
        self.assertTrue(res2.json["ok"])
        self.assertEqual(res2.json["resumen"]["pedidos_ok"], 0)
        self.assertEqual(len(self._pedidos()), 1)

    def test_importacion_xlsx_por_api(self):
        support.aprobar_entrada(self._app_admin, self.fx, self.fx.ids["producto"], 5, "2026-01-01", "API-XLSX")
        path = self._crear_xlsx([{"orderid": "ZZ-API-XLSX", "codigo": "ZZTEST-P1", "cantidad": 1,
                                  "direccion": "Calle 1 / Montevideo", "nombre": "Api XLSX",
                                  "telefono": "099000117"}])
        with open(path, "rb") as fh:
            res = support.HttpResult(support.App().s.post(
                support.config.BASE_URL + "/api/pedidos.php",
                data={"cliente_id": self.fx.ids["cliente"]},
                files={"archivo": (os.path.basename(path), fh, "application/octet-stream")},
                headers={"X-API-Key": self.token}, timeout=30))
        self.assertOk(res, "api xlsx")
        self.assertTrue(res.json["ok"], res.json)
        self.assertEqual(len(self._pedidos()), 1)

    def test_cliente_inexistente(self):
        res = self._api({"cliente": "NO EXISTE ZZ", "pedidos": [{"orderid": "X"}]})
        self.assertStatus(res, 400)

    def test_sin_pedidos(self):
        res = self._api({"cliente_id": self.fx.ids["cliente"]})
        self.assertStatus(res, 400)

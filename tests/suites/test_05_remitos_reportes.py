"""Remitos (PDF), reportes y exportaciones XLSX."""
import io
import re
import warnings

import openpyxl

warnings.filterwarnings("ignore", message="Workbook contains no default style")

from tests.base import BaseTest
from tests import support


class RemitosTest(BaseTest):
    def test_pdf_remito_por_grupo(self):
        app = self.session("admin")
        grupo = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 3, "2026-04-10", "ZZ-REM-PDF")
        res = app.get(f"/remitos/genera_remito.php?grupo_operacion={grupo}")
        self.assertOk(res, "genera_remito por grupo")
        self.assertIn("application/pdf", res.headers.get("Content-Type", ""))
        self.assertTrue(res.resp.content.startswith(b"%PDF"), "el cuerpo no es un PDF")

    def test_pdf_remito_por_numero_e_id(self):
        app = self.session("admin")
        grupo = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-04-11", "ZZ-REM-NUM")
        remito = self.db.one("SELECT id, numero_remito FROM remitos WHERE grupo_operacion=%s", (grupo,))
        for query in (f"id={remito['id']}", f"numero={remito['numero_remito']}"):
            res = app.get(f"/remitos/genera_remito.php?{query}")
            self.assertOk(res, query)
            self.assertTrue(res.resp.content.startswith(b"%PDF"), f"{query} no devolvió PDF")

    def test_listado_remitos_muestra_numero_y_estado(self):
        app = self.session("admin")
        grupo = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 1, "2026-04-12", "ZZ-REM-LIST")
        remito = self.db.one("SELECT numero_remito FROM remitos WHERE grupo_operacion=%s", (grupo,))
        res = app.get("/remitos/list.php")
        self.assertOk(res)
        self.assertInBody(res, remito["numero_remito"])
        filtrado = app.get(f"/remitos/list.php?estado=emitido&cliente_id={self.fx.ids['cliente']}")
        self.assertOk(filtrado, "filtro de remitos")

    def test_remito_inexistente_no_rompe(self):
        app = self.session("admin")
        res = app.get("/remitos/genera_remito.php?grupo_operacion=NOEXISTE-ZZ")
        self.assertIn(res.status, (200, 302, 404), "grupo inexistente")
        self.assertNotIn(res.status, (500,))

    def test_transiciones_manuales_remitos_validan_movimientos_y_anulacion(self):
        app = self.session("admin")
        # El listado de remitos no expone exportación a Excel ni permite anular operaciones desde el remito
        listado = app.get("/remitos/list.php")
        self.assertOk(listado)
        self.assertNotIn("exportar=excel", listado.text)

        # 1. Entrada pendiente -> remito en borrador: no permite forzar a emitido ni anular desde el remito
        _, grp_pend = support.entrada(app, self.fx, self.fx.ids["producto"], 3, "2026-04-15", "ZZ-REM-MAN1")
        rem_pend = self.db.one("SELECT id, estado FROM remitos WHERE grupo_operacion=%s", (grp_pend,))
        self.assertEqual(rem_pend["estado"], "borrador")

        r_forzar = app.post("/remitos/list.php", data={
            "cambiar_estado": "1", "remito_id": rem_pend["id"],
            "nuevo_estado": "emitido", "csrf_token": app.csrf(),
        })
        self.assertOk(r_forzar)
        self.assertInBody(r_forzar, "sin aprobar")
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE id=%s", (rem_pend["id"],)), "borrador")

        r_anul = app.post("/remitos/list.php", data={
            "cambiar_estado": "1", "remito_id": rem_pend["id"],
            "nuevo_estado": "anulado", "csrf_token": app.csrf(),
        })
        self.assertOk(r_anul)
        self.assertInBody(r_anul, "no puede anular operaciones")
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE id=%s", (rem_pend["id"],)), "borrador")
        self.assertEqual(support.movimientos(self.fx, grp_pend)[0]["estado"], "pendiente")

        # Al cancelar la operación desde Revisión, sí se anula el remito automáticamente
        r_op_anul = app.post(f"/stock/revision_operario.php?grupo={grp_pend}", data={
            "accion": "anular_operacion",
            "motivo_anulacion": "ZZTEST cancelada desde operacion",
            "csrf_token": app.csrf(),
        })
        self.assertRedirect(r_op_anul, "ok_anulado=1")
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE id=%s", (rem_pend["id"],)), "anulado")

        # 2. Entrada aprobada -> remito emitido: permite marcar entregado, pero no regresar a borrador
        grp_apr = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-04-16", "ZZ-REM-MAN2")
        rem_apr = self.db.one("SELECT id, estado FROM remitos WHERE grupo_operacion=%s", (grp_apr,))
        self.assertEqual(rem_apr["estado"], "emitido")

        r_borr = app.post("/remitos/list.php", data={
            "cambiar_estado": "1", "remito_id": rem_apr["id"],
            "nuevo_estado": "borrador", "csrf_token": app.csrf(),
        })
        self.assertOk(r_borr)
        self.assertInBody(r_borr, "aprobados")
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE id=%s", (rem_apr["id"],)), "emitido")

        r_ent = app.post("/remitos/list.php", data={
            "cambiar_estado": "1", "remito_id": rem_apr["id"],
            "nuevo_estado": "entregado", "csrf_token": app.csrf(),
        })
        self.assertOk(r_ent)
        self.assertEqual(self.db.scalar("SELECT estado FROM remitos WHERE id=%s", (rem_apr["id"],)), "entregado")

    def test_remito_agrupado_mismo_cliente_y_validaciones(self):
        app = self.session("admin")
        # Stock inicial para cliente 1 y cliente 2
        grp_ent1 = support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 10, "2026-04-10", "ZZ-AGR-L1")
        rem_ent1 = self.db.one("SELECT id FROM remitos WHERE grupo_operacion=%s", (grp_ent1,))
        support.aprobar_entrada(
            app, self.fx, self.fx.ids["producto_ajeno"], 5, "2026-04-10", "ZZ-AGR-L2",
            cliente_id=self.fx.ids["cliente2"],
        )

        # Dos salidas aprobadas (emitidas) del cliente 1
        _, grp_s1 = support.salida(app, self.fx, self.fx.ids["producto"], 2, fecha="2026-04-11")
        support.revisar(app, self.fx, grp_s1)
        support.aprobar(app, grp_s1)
        rem_s1 = self.db.one("SELECT id FROM remitos WHERE grupo_operacion=%s", (grp_s1,))

        _, grp_s2 = support.salida(app, self.fx, self.fx.ids["producto"], 3, fecha="2026-04-12")
        support.revisar(app, self.fx, grp_s2)
        support.aprobar(app, grp_s2)
        rem_s2 = self.db.one("SELECT id FROM remitos WHERE grupo_operacion=%s", (grp_s2,))

        # Una salida aprobada del cliente 2
        _, grp_s_c2 = support.salida(
            app, self.fx, self.fx.ids["producto_ajeno"], 1,
            cliente_id=self.fx.ids["cliente2"], fecha="2026-04-12",
        )
        support.revisar(app, self.fx, grp_s_c2)
        support.aprobar(app, grp_s_c2)
        rem_s_c2 = self.db.one("SELECT id FROM remitos WHERE grupo_operacion=%s", (grp_s_c2,))

        # 1. Remitos individuales en formato preimpreso (Recepción, Salida y Despacho) -> PDF válido
        for label, url in (
            ("recepcion preimpreso", f"/remitos/genera_remito.php?grupo_operacion={grp_ent1}&formato=preimpreso"),
            ("salida preimpreso", f"/remitos/genera_remito.php?grupo_operacion={grp_s1}&formato=preimpreso"),
            ("despacho preimpreso", f"/remitos/genera_remito.php?grupo_operacion={grp_s1}&formato=preimpreso_despacho"),
        ):
            res_ind_pre = app.get(url)
            self.assertOk(res_ind_pre, label)
            self.assertIn("application/pdf", res_ind_pre.headers.get("Content-Type", ""))
            self.assertTrue(res_ind_pre.resp.content.startswith(b"%PDF"), f"{label} no devolvió PDF")

        # 2. Agrupar 2 salidas del mismo cliente en modo detallado y consolidado (completo, preimpreso y preimpreso_despacho) -> PDF válido
        for formato in ("completo", "preimpreso", "preimpreso_despacho"):
            for modo in ("detallado", "consolidado"):
                res_ok = app.get(f"/remitos/genera_remito_agrupado.php?ids={rem_s1['id']},{rem_s2['id']}&modo={modo}&formato={formato}")
                self.assertOk(res_ok, f"remito agrupado {modo}/{formato}")
                self.assertIn("application/pdf", res_ok.headers.get("Content-Type", ""))
                self.assertTrue(res_ok.resp.content.startswith(b"%PDF"), f"remito agrupado {modo}/{formato} no devolvió PDF")

        # 2. Mezclar salidas de clientes distintos -> HTTP 400 con error explícito
        res_mix = app.get(f"/remitos/genera_remito_agrupado.php?ids={rem_s1['id']},{rem_s_c2['id']}")
        self.assertEqual(res_mix.status, 400, "mezclar clientes debe devolver 400")
        self.assertInBody(res_mix, "mismo cliente")

        # 3. Menos de 2 remitos -> HTTP 400
        res_uno = app.get(f"/remitos/genera_remito_agrupado.php?ids={rem_s1['id']}")
        self.assertEqual(res_uno.status, 400, "un solo remito debe devolver 400")

        # 4. Incluir un remito de entrada -> HTTP 400
        res_ent = app.get(f"/remitos/genera_remito_agrupado.php?ids={rem_s1['id']},{rem_ent1['id']}")
        self.assertEqual(res_ent.status, 400, "incluir entrada debe devolver 400")
        self.assertInBody(res_ent, "SALIDA")


class ReportesTest(BaseTest):
    def setUp(self):
        super().setUp()
        app = self.session("admin")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 5, "2026-05-01", "ZZ-REP-1")
        support.aprobar_entrada(app, self.fx, self.fx.ids["producto"], 2, "2026-05-02", "ZZ-REP-2",
                                vencimiento="2027-05-02")

    def test_paginas_de_reportes(self):
        app = self.session("admin")
        paginas = [
            "/reportes/reportemov.php",
            "/reportes/reportestock.php",
            "/reportes/reportevencimiento.php",
            "/reportes/mayores.php",
            "/reportes/historial_revisiones.php",
            "/reportes/configuracion.php",
            "/reportes/movimiento.php",
        ]
        for path in paginas:
            self.assertOk(app.get(path), path)

    def test_reportes_con_filtros(self):
        app = self.session("admin")
        cid = self.fx.ids["cliente"]
        pid = self.fx.ids["producto"]
        urls = [
            f"/reportes/reportemov.php?cliente_id={cid}&producto_id={pid}&fecha_desde=2026-01-01&fecha_hasta=2026-12-31",
            f"/reportes/reportestock.php?cliente_id={cid}",
            f"/reportes/reportevencimiento.php?cliente_id={cid}",
            f"/reportes/mayores.php?cliente_id={cid}&desde=2026-01-01&hasta=2026-12-31",
            "/reportes/historial_revisiones.php?fecha_desde=2026-01-01&fecha_hasta=2026-12-31",
        ]
        for url in urls:
            self.assertOk(app.get(url), url)

    def test_exportar_stock_xlsx(self):
        app = self.session("admin")
        res = app.get(f"/reportes/exportar_stock.php?cliente_id={self.fx.ids['cliente']}&fecha=2026-12-31")
        self.assertOk(res, "exportar_stock")
        ctype = res.headers.get("Content-Type", "")
        self.assertTrue("spreadsheet" in ctype or "octet-stream" in ctype or "zip" in ctype, f"Content-Type={ctype}")
        self.assertTrue(res.resp.content.startswith(b"PK"), "el XLSX debería ser un ZIP")

    def test_exportar_stock_consolidado(self):
        app = self.session("admin")
        res = app.get("/reportes/exportar_stock.php?fecha=2026-12-31")
        self.assertOk(res, "exportar_stock consolidado")
        self.assertTrue(res.resp.content.startswith(b"PK"))

    def test_exportar_movimientos_xlsx(self):
        app = self.session("admin")
        cid = self.fx.ids["cliente"]
        res = app.get(f"/reportes/exportar_movimientos.php?cliente_id={cid}&desde=2026-01-01&hasta=2026-12-31")
        self.assertOk(res, "exportar_movimientos")
        self.assertTrue(res.resp.content.startswith(b"PK"), "el XLSX debería ser un ZIP")

    def test_exportar_movimientos_sin_cliente_falla(self):
        app = self.session("admin")
        res = app.get("/reportes/exportar_movimientos.php")
        self.assertOk(res)
        self.assertInBody(res, "Se requiere seleccionar un cliente")

    def test_etiqueta_pdf(self):
        app = self.session("admin")
        res = app.get(f"/reportes/etiqueta_pdf.php?tipo=producto&ids={self.fx.ids['producto']}")
        self.assertOk(res, "etiqueta_pdf")
        self.assertIn("application/pdf", res.headers.get("Content-Type", ""))
        self.assertTrue(res.resp.content.startswith(b"%PDF"))

    def _total_movimientos(self, filtro="", params=()):
        sql = ("SELECT COUNT(*) FROM movimientos_stock m "
               "LEFT JOIN stock s ON m.stock_id=s.id "
               "LEFT JOIN productos p ON COALESCE(s.producto_id,m.producto_id)=p.id "
               "WHERE (m.estado NOT IN ('pendiente','revisado_operario','rechazado') OR m.estado IS NULL) " + filtro)
        return int(self.db.scalar(sql, params))

    def _totales_pagina(self, html):
        m = re.search(r'TOTALES NETOS:.*?</tr>', html, re.S)
        self.assertIsNotNone(m, "no se encontró la fila de totales")
        return re.findall(r'<strong class="[^"]*">\s*([\-\d\.,]+)\s*</strong>', m.group(0))

    def test_paginacion_reporte_movimientos(self):
        app = self.session("admin")
        total = self._total_movimientos()
        self.assertGreater(total := max(total, 2), 0)

        r1 = app.get("/reportes/reportemov.php")
        self.assertOk(r1, "reporte movimientos")
        self.assertIn(f"Mostrando 1–{min(50, total)} de {total}", r1.text)
        t1 = self._totales_pagina(r1.text)

        if total > 50:
            r2 = app.get("/reportes/reportemov.php?pag=2")
            self.assertOk(r2)
            self.assertIn(f"Mostrando 51–{min(100, total)} de {total}", r2.text)
            t2 = self._totales_pagina(r2.text)
            self.assertEqual(t1, t2, "los totales deben ser globales, no por página")

        r25 = app.get("/reportes/reportemov.php?por_pagina=25")
        self.assertIn(f"Mostrando 1–{min(25, total)} de {total}", r25.text)

    def test_paginacion_preserva_filtros(self):
        app = self.session("admin")
        salidas = self._total_movimientos("AND m.tipo = 'salida'")
        self.assertGreater(salidas, 0)
        r = app.get("/reportes/reportemov.php?tipo=salida")
        self.assertOk(r)
        self.assertIn(f"de {salidas} registros", r.text)
        self.assertIn('value="salida" selected', r.text)
        if salidas > 50:
            r2 = app.get("/reportes/reportemov.php?tipo=salida&pag=2")
            self.assertIn("Mostrando 51–", r2.text)
            self.assertIn("tipo=salida", r2.text)

    def test_exportar_excel_todos_los_registros(self):
        app = self.session("admin")
        total = self._total_movimientos("AND m.tipo = 'salida'")
        r = app.get("/reportes/reportemov.php?exportar=1&tipo=salida")
        self.assertOk(r, "exportar movimientos")
        self.assertTrue(r.resp.content.startswith(b"PK"), "el export no es XLSX")
        wb = openpyxl.load_workbook(io.BytesIO(r.resp.content), data_only=True)
        filas = list(wb.active.iter_rows(values_only=True))
        # encabezado + filas + fila de totales
        self.assertEqual(len(filas) - 2, total, "el Excel debe incluir todos los registros del filtro, no solo la página")

    def _texto_plano(self, html):
        return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', html)).strip()

    def test_paginacion_reporte_stock(self):
        app = self.session("admin")
        r = app.get("/reportes/reportestock.php")
        self.assertOk(r, "reporte stock")
        m = re.search(r'Mostrando 1–(\d+) de (\d+) registros', r.text)
        self.assertIsNotNone(m, "no aparece la paginación del stock")
        total = int(m.group(2))
        tfoot1 = re.search(r'<tfoot>.*?</tfoot>', r.text, re.S)
        self.assertIsNotNone(tfoot1)
        totales1 = self._texto_plano(tfoot1.group(0))
        self.assertIn("TOTAL SALDO", totales1)

        if total > 50:
            r2 = app.get("/reportes/reportestock.php?pag=2")
            self.assertIn("Mostrando 51–", r2.text)
            tfoot2 = re.search(r'<tfoot>.*?</tfoot>', r2.text, re.S)
            self.assertEqual(totales1, self._texto_plano(tfoot2.group(0)),
                             "los totales del stock deben ser globales")

        r25 = app.get("/reportes/reportestock.php?por_pagina=25")
        self.assertIn(f"Mostrando 1–{min(25, total)} de {total} registros", r25.text)

    def test_paginacion_mayores_por_cliente(self):
        app = self.session("admin")
        base = "/reportes/mayores.php?fecha_desde=2020-01-01&fecha_hasta=2030-12-31&por_pagina=5"
        r = app.get(base)
        self.assertOk(r, "reporte mayores")
        m = re.search(r'Mostrando 1–(\d+) de (\d+) clientes', r.text)
        self.assertIsNotNone(m, "la paginación de mayores debe paginar clientes")
        total = int(m.group(2))
        tot1 = re.search(r'<tr[^>]*>(?:(?!</tr>).)*?TOTAL GENERAL(?:(?!</tr>).)*?</tr>', r.text, re.S)
        self.assertIsNotNone(tot1, "no aparece el TOTAL GENERAL")
        totales1 = self._texto_plano(tot1.group(0))
        cards1 = re.findall(r'<div class="stats-number">([^<]+)</div>', r.text)[:4]

        if total > 5:
            r2 = app.get(base + "&pag=2")
            self.assertOk(r2)
            self.assertIn("Mostrando 6–", r2.text)
            tot2 = re.search(r'<tr[^>]*>(?:(?!</tr>).)*?TOTAL GENERAL(?:(?!</tr>).)*?</tr>', r2.text, re.S)
            self.assertEqual(totales1, self._texto_plano(tot2.group(0)),
                             "el TOTAL GENERAL debe ser global")
            cards2 = re.findall(r'<div class="stats-number">([^<]+)</div>', r2.text)[:4]
            self.assertEqual(cards1, cards2, "las tarjetas deben ser globales")

    def test_mayores_completo_para_imprimir(self):
        app = self.session("admin")
        base = "/reportes/mayores.php?fecha_desde=2020-01-01&fecha_hasta=2030-12-31"
        r = app.get(base)
        self.assertOk(r)
        self.assertIn("completo=1", r.text, "falta el enlace a la vista completa")
        self.assertIn("Histórico completo", r.text)

        rc = app.get(base + "&completo=1")
        self.assertOk(rc, "vista completa de mayores")
        self.assertIn("Reporte completo", rc.text)
        self.assertIn("print-only", rc.text)
        self.assertNotIn("page-item", rc.text, "la vista completa no debe paginar")
        self.assertNotIn("Mostrando 1–", rc.text)

        def total_general(html):
            m = re.search(r'<tr[^>]*>(?:(?!</tr>).)*?TOTAL GENERAL(?:(?!</tr>).)*?</tr>', html, re.S)
            self.assertIsNotNone(m)
            return self._texto_plano(m.group(0))

        self.assertEqual(total_general(r.text), total_general(rc.text),
                         "los totales del reporte completo deben coincidir con el paginado")

    def test_exportar_mayores_excel(self):
        app = self.session("admin")
        r = app.get("/exports/export_mayores_excel.php?export=excel&fecha_desde=2020-01-01&fecha_hasta=2030-12-31")
        self.assertOk(r, "export mayores")
        self.assertTrue(r.resp.content.startswith(b"PK"), "el export de mayores no es XLSX")

    def test_cliente_detalle_muestra_lotes(self):
        app = self.session("admin")
        res = app.get(f"/clientes/cliente.php?cliente_id={self.fx.ids['cliente']}")
        self.assertOk(res, "detalle de cliente")
        self.assertInBody(res, "ZZTEST Cliente SA")
        self.assertInBody(res, "ZZ-REP-1")

    def test_stock_list_con_filtro(self):
        app = self.session("admin")
        res = app.get("/stock/list.php?q=ZZTEST")
        self.assertOk(res)
        self.assertInBody(res, "ZZTEST Producto Uno")

        # Filtros combinados por cliente, depósito, lugar y estado de vencimiento
        cid = self.fx.ids["cliente"]
        did = self.fx.ids["deposito"]
        lid = self.fx.ids["lugar"]
        res_f = app.get(f"/stock/list.php?cliente_id={cid}&deposito_id={did}&lugar_id={lid}&estado_venc=vigente")
        self.assertOk(res_f)
        self.assertInBody(res_f, "ZZ-REP-2")
        self.assertNotInBody(res_f, "ZZ-REP-1")

        res_sv = app.get(f"/stock/list.php?cliente_id={cid}&estado_venc=sin_venc")
        self.assertOk(res_sv)
        self.assertInBody(res_sv, "ZZ-REP-1")

    def test_exportar_stock_cliente_inexistente(self):
        app = self.session("admin")
        res = app.get("/reportes/exportar_stock.php?cliente_id=99999999")
        self.assertOk(res)
        self.assertInBody(res, "Cliente no encontrado")

    def test_etiqueta_por_lugar(self):
        app = self.session("admin")
        res = app.get(f"/reportes/etiqueta_pdf.php?tipo=lugar&ids={self.fx.ids['lugar']}")
        self.assertOk(res, "etiqueta por lugar")
        self.assertTrue(res.resp.content.startswith(b"%PDF"))

    def test_reporte_movimiento_individual(self):
        app = self.session("admin")
        mov = self.db.one("SELECT id FROM movimientos_stock WHERE cliente_id=%s ORDER BY id DESC LIMIT 1",
                          (self.fx.ids["cliente"],))
        res = app.get(f"/reportes/movimiento.php?id={mov['id']}")
        self.assertOk(res, "reporte movimiento")

    def test_historial_revisiones_refleja_operaciones(self):
        app = self.session("admin")
        res = self.anonymous().get("/reportes/historial_revisiones.php")
        self.assertRedirect(res)
        res = app.get("/reportes/historial_revisiones.php?fecha_desde=2026-01-01&fecha_hasta=2026-12-31")
        self.assertOk(res)
        self.assertInBody(res, "Historial")

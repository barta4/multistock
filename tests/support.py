"""Utilidades compartidas: cliente HTTP, acceso a MariaDB y fixtures aislados."""
import re
import time

import bcrypt
import pymysql
import pymysql.converters
from pymysql.constants import FIELD_TYPE
import requests

from . import config

# Fechas como texto ISO para comparar directo contra los valores de la app
_CONV = pymysql.converters.conversions.copy()
for _t in (FIELD_TYPE.DATE, FIELD_TYPE.DATETIME, FIELD_TYPE.TIMESTAMP):
    _CONV[_t] = lambda v: v.decode() if isinstance(v, (bytes, bytearray)) else str(v)


# ---------------------------------------------------------------------------
# Base de datos
# ---------------------------------------------------------------------------
def php_hash(password: str) -> str:
    """Genera un hash bcrypt compatible con password_verify() de PHP ($2y$)."""
    raw = bcrypt.hashpw(password.encode("utf-8"), bcrypt.gensalt(rounds=10)).decode("ascii")
    return "$2y$" + raw[4:]


class DB:
    def __init__(self):
        self.conn = pymysql.connect(**config.DB, cursorclass=pymysql.cursors.DictCursor, conv=_CONV)

    def close(self):
        try:
            self.conn.close()
        except Exception:
            pass

    def q(self, sql, params=None):
        with self.conn.cursor() as cur:
            if params:
                cur.execute(sql, params)
            else:
                cur.execute(sql)
            return cur.fetchall()

    def one(self, sql, params=None):
        rows = self.q(sql, params)
        return rows[0] if rows else None

    def scalar(self, sql, params=None):
        row = self.one(sql, params)
        if not row:
            return None
        return next(iter(row.values()))

    def exec(self, sql, params=None):
        with self.conn.cursor() as cur:
            if params:
                cur.execute(sql, params)
            else:
                cur.execute(sql)
            return cur.rowcount

    def insert(self, table, data):
        cols = ", ".join(f"`{k}`" for k in data)
        marks = ", ".join(["%s"] * len(data))
        with self.conn.cursor() as cur:
            cur.execute(f"INSERT INTO `{table}` ({cols}) VALUES ({marks})", list(data.values()))
            return cur.lastrowid

    def wait_until(self, predicate, timeout=10.0, interval=0.15):
        end = time.time() + timeout
        while time.time() < end:
            if predicate():
                return True
            time.sleep(interval)
        return False


# ---------------------------------------------------------------------------
# Cliente HTTP
# ---------------------------------------------------------------------------
class HttpResult:
    def __init__(self, resp):
        self.resp = resp
        self.status = resp.status_code
        self.text = resp.text
        self.headers = resp.headers
        self.location = resp.headers.get("Location", "")
        self.url = resp.url

    @property
    def json(self):
        try:
            return self.resp.json()
        except Exception:
            return None

    def __repr__(self):
        return f"<HTTP {self.status} {self.url}>"


class App:
    """Sesión HTTP contra la aplicación, con login y CSRF automáticos."""

    def __init__(self):
        self.s = requests.Session()
        self.s.headers.update({
            "User-Agent": "WMS-TestSuite/1.0",
            "Accept-Language": "es-UY,es;q=0.9",
        })
        self._csrf = None
        self.username = None

    # -- navegación ---------------------------------------------------------
    def get(self, path, **kw):
        kw.setdefault("timeout", 30)
        kw.setdefault("allow_redirects", False)
        return HttpResult(self.s.get(config.BASE_URL + path, **kw))

    def post(self, path, data=None, **kw):
        kw.setdefault("timeout", 30)
        kw.setdefault("allow_redirects", False)
        return HttpResult(self.s.post(config.BASE_URL + path, data=data, **kw))

    def csrf(self, path="/stock/entrada.php"):
        """Devuelve el token CSRF de la sesión (es único por sesión).

        Prueba la página indicada y, si el rol no tiene acceso, otras páginas
        con formularios CSRF que sí pueda ver.
        """
        if self._csrf:
            return self._csrf
        candidatos = [path, "/remitos/list.php", "/stock/add.php",
                      "/reportes/movimiento.php", "/public/dashboard.php"]
        visto = []
        for p in candidatos:
            res = self.get(p)
            visto.append(f"{p}={res.status}")
            if res.status != 200:
                continue
            m = re.search(r'name="csrf_token"\s+value="([^"]+)"', res.text)
            if not m:
                m = re.search(r'name="csrf_token" value="([^"]+)"', res.text)
            if not m:
                m = re.search(r'<meta\s+name="csrf-token"\s+content="([^"]+)"', res.text)
            if m:
                self._csrf = m.group(1)
                return self._csrf
        raise AssertionError(f"No se pudo obtener el CSRF token ({', '.join(visto)})")

    # -- autenticación ------------------------------------------------------
    def login(self, username, password=config.PASSWORD):
        res = self.post("/public/login.php", data={"username": username, "password": password})
        if res.status != 302:
            raise AssertionError(f"Login falló para {username}: HTTP {res.status}\n{res.text[:300]}")
        self.username = username
        self._csrf = None
        return res

    def login_operador(self, username, password=config.PASSWORD):
        res = self.post("/operador/login.php", data={"username": username, "password": password})
        if res.status != 302:
            raise AssertionError(f"Login operador falló para {username}: HTTP {res.status}")
        self.username = username
        self._csrf = None
        return res

    def logout(self):
        res = self.get("/public/logout.php")
        self._csrf = None
        return res

    def is_authenticated(self):
        res = self.get("/public/dashboard.php")
        if res.status == 200:
            return True
        # El operador es redirigido a su propio panel
        return (res.status in (301, 302, 303)
                and "/operador/dashboard.php" in res.location)


# ---------------------------------------------------------------------------
# Fixtures
# ---------------------------------------------------------------------------
class Fixtures:
    """Datos de prueba aislados, identificados por el prefijo ZZTEST."""

    def __init__(self, db):
        self.db = db
        self.ids = {}

    # -- creación -----------------------------------------------------------
    def setup(self):
        db = self.db
        self.cleanup()
        # La API MCP cachea respuestas 60 min; se limpia para pruebas deterministas
        cache_dir = config.ROOT / "api" / "cache"
        if cache_dir.is_dir():
            for f in cache_dir.glob("*.json"):
                try:
                    f.unlink()
                except OSError:
                    pass
        p = config.PREFIX

        self.ids["deposito"] = db.insert("depositos", {
            "nombre": f"{p} Deposito", "ubicacion": "Test", "descripcion": "Deposito de pruebas"})
        self.ids["lugar"] = db.insert("lugares", {
            "deposito_id": self.ids["deposito"], "codigo": f"{p}-L1", "descripcion": "Lugar de pruebas"})
        self.ids["lugar2"] = db.insert("lugares", {
            "deposito_id": self.ids["deposito"], "codigo": f"{p}-L2", "descripcion": "Lugar de pruebas 2"})
        self.ids["cliente"] = db.insert("clientes", {
            "razon_social": f"{p} Cliente SA", "ruc": "990000000001", "tipo": "cliente",
            "nombre_fantasia": f"{p} Fantasia", "direccion": "Calle Test 123", "localidad": "Montevideo",
            "departamento": "Montevideo", "pais": "Uruguay", "telefono": "24000000",
            "email": "zztest@example.com"})
        self.ids["categoria"] = db.insert("categorias", {"nombre": f"{p} Categoria"})
        self.ids["marca"] = db.insert("marcas", {"nombre": f"{p} Marca"})
        self.ids["producto"] = db.insert("productos", {
            "codigo": f"{p}-P1", "descripcion": f"{p} Producto Uno", "cliente_id": self.ids["cliente"],
            "categoria_id": self.ids["categoria"], "marca_id": self.ids["marca"],
            "unidad": "unidades", "precio": 10.00, "volumen": 0.01, "peso_kg": 1.0, "stock_minimo": 5})
        self.ids["producto2"] = db.insert("productos", {
            "codigo": f"{p}-P2", "descripcion": f"{p} Producto Dos", "cliente_id": self.ids["cliente"],
            "categoria_id": self.ids["categoria"], "marca_id": self.ids["marca"],
            "unidad": "unidades", "precio": 20.00, "volumen": 0.02, "peso_kg": 2.0, "stock_minimo": 5})
        # Producto de otro cliente (para validaciones de pertenencia)
        self.ids["cliente2"] = db.insert("clientes", {
            "razon_social": f"{p} Otro Cliente SA", "ruc": "990000000002", "tipo": "cliente"})
        self.ids["producto_ajeno"] = db.insert("productos", {
            "codigo": f"{p}-P3", "descripcion": f"{p} Producto Ajeno", "cliente_id": self.ids["cliente2"],
            "unidad": "unidades", "precio": 30.00})
        self.ids["agencia"] = db.insert("agencias", {
            "nombre": f"{p} Agencia", "telefono": "29000000", "direccion": "Test", "contacto": "Test", "activo": 1})
        self.ids["tercero"] = db.insert("terceros", {
            "id": "ZZT-001", "nombre": "Transporte", "apellido": "Test", "email": "t@example.com",
            "celular": "099000000", "cliente_id": self.ids["cliente"]})

        # Usuarios con distintos roles
        users = {
            "admin": ("zztest_admin", 3),
            "supervisor": ("zztest_sup", 4),
            "operador": ("zztest_op", 1),
            "consulta": ("zztest_consulta", 2),
        }
        for key, (username, rol) in users.items():
            self.ids[f"user_{key}"] = db.insert("usuarios", {
                "username": username, "password_hash": php_hash(config.PASSWORD),
                "nombre": f"{p} {key}", "email": f"{username}@example.com", "rol_id": rol, "activo": 1})
        self.ids["user_inactivo"] = db.insert("usuarios", {
            "username": "zztest_inactivo", "password_hash": php_hash(config.PASSWORD),
            "nombre": f"{p} inactivo", "email": "zztest_inactivo@example.com", "rol_id": 1, "activo": 0})
        return self.ids

    # -- limpieza de flujos (stock/movimientos/remitos del cliente de prueba) --
    def cleanup_flows(self):
        db = self.db
        cid = self.ids.get("cliente")
        if not cid:
            return
        grupos = [r["grupo_operacion"] for r in db.q(
            "SELECT DISTINCT grupo_operacion FROM movimientos_stock WHERE cliente_id=%s AND grupo_operacion IS NOT NULL", (cid,))]
        if grupos:
            marks = ",".join(["%s"] * len(grupos))
            db.exec(f"DELETE FROM remitos WHERE grupo_operacion IN ({marks})", grupos)
        db.exec("DELETE FROM ediciones_movimiento WHERE movimiento_id IN "
                "(SELECT id FROM movimientos_stock WHERE cliente_id=%s)", (cid,))
        db.exec("DELETE FROM movimientos_stock WHERE cliente_id=%s", (cid,))
        db.exec("DELETE FROM stock WHERE cliente_id=%s", (cid,))
        try:
            db.exec("DELETE FROM lotes WHERE cliente_id=%s", (cid,))
        except Exception:
            pass
        db.exec("DELETE FROM pedidos WHERE cliente_id=%s", (cid,))
        db.exec("DELETE FROM notificaciones WHERE usuario_id IN (SELECT id FROM usuarios WHERE username LIKE 'zztest%%')")

    # -- limpieza total -----------------------------------------------------
    def cleanup(self):
        db = self.db
        p = config.PREFIX
        # flujos de los clientes de prueba
        cids = [r["id"] for r in db.q("SELECT id FROM clientes WHERE razon_social LIKE %s", (p + "%",))]
        for cid in cids:
            grupos = [r["grupo_operacion"] for r in db.q(
                "SELECT DISTINCT grupo_operacion FROM movimientos_stock WHERE cliente_id=%s AND grupo_operacion IS NOT NULL", (cid,))]
            if grupos:
                marks = ",".join(["%s"] * len(grupos))
                db.exec(f"DELETE FROM remitos WHERE grupo_operacion IN ({marks})", grupos)
            db.exec("DELETE FROM ediciones_movimiento WHERE movimiento_id IN "
                    "(SELECT id FROM movimientos_stock WHERE cliente_id=%s)", (cid,))
            db.exec("DELETE FROM movimientos_stock WHERE cliente_id=%s", (cid,))
            db.exec("DELETE FROM stock WHERE cliente_id=%s", (cid,))
            try:
                db.exec("DELETE FROM lotes WHERE cliente_id=%s", (cid,))
            except Exception:
                pass
            db.exec("DELETE FROM pedidos WHERE cliente_id=%s", (cid,))
        uids = [r["id"] for r in db.q("SELECT id FROM usuarios WHERE username LIKE 'zztest%%'")]
        if uids:
            marks = ",".join(["%s"] * len(uids))
            db.exec(f"DELETE FROM notificaciones WHERE usuario_id IN ({marks})", uids)
            db.exec(f"DELETE FROM auditoria WHERE usuario_id IN ({marks})", uids)
            db.exec(f"DELETE FROM password_resets WHERE user_id IN ({marks})", uids)
            db.exec(f"DELETE FROM usuario_permisos WHERE usuario_id IN ({marks})", uids)
            db.exec(f"DELETE FROM usuarios WHERE id IN ({marks})", uids)
        # remitos huérfanos de pruebas
        db.exec("DELETE FROM remitos WHERE tercero_id IN (SELECT id FROM terceros WHERE id LIKE 'ZZT-%')")
        db.exec("DELETE FROM terceros WHERE id LIKE 'ZZT-%'")
        db.exec("DELETE FROM pedidos WHERE orderid LIKE 'ZZ-%'")
        db.exec("DELETE FROM productos WHERE codigo LIKE %s OR descripcion LIKE %s", (p + "%", p + "%"))
        db.exec("DELETE FROM clientes WHERE razon_social LIKE %s", (p + "%",))
        db.exec("DELETE FROM lugares WHERE codigo LIKE %s", (p + "%",))
        db.exec("DELETE FROM depositos WHERE nombre LIKE %s", (p + "%",))
        db.exec("DELETE FROM agencias WHERE nombre LIKE %s", (p + "%",))
        db.exec("DELETE FROM marcas WHERE nombre LIKE %s", (p + "%",))
        db.exec("DELETE FROM categorias WHERE nombre LIKE %s", (p + "%",))


# ---------------------------------------------------------------------------
# Helpers de flujos de stock
# ---------------------------------------------------------------------------
def fecha_hoy():
    return time.strftime("%Y-%m-%d")


def _post(app, path, pairs, **kw):
    return app.post(path, data=pairs, **kw)


def _max_mov_id(fx, cliente_id):
    return int(fx.db.scalar("SELECT COALESCE(MAX(id),0) FROM movimientos_stock WHERE cliente_id=%s",
                            (cliente_id,)) or 0)


def _grupo_desde(fx, cliente_id, after_id):
    return fx.db.scalar(
        "SELECT grupo_operacion FROM movimientos_stock WHERE cliente_id=%s AND id > %s "
        "ORDER BY id LIMIT 1", (cliente_id, after_id))


def entrada(app, fx, producto_id, cantidad, fecha, lote, lugar_id=None, cliente_id=None,
            vencimiento="", fabricacion="", proxima_llegada="", doc="", observaciones="ZZTEST entrada"):
    """Registra una entrada multi-producto. Devuelve (resultado, grupo)."""
    cliente_id = cliente_id or fx.ids["cliente"]
    lugar_id = lugar_id or fx.ids["lugar"]
    before = _max_mov_id(fx, cliente_id)
    pairs = [
        ("csrf_token", app.csrf()),
        ("guardar", "1"),
        ("cliente_id", cliente_id),
        ("lugar_id", lugar_id),
        ("tipo_transporte", "directo"),
        ("observaciones", observaciones),
        ("producto_id[]", producto_id),
        ("lote[]", lote),
        ("cantidad[]", cantidad),
        ("fecha_ingreso[]", fecha),
        ("fecha_vencimiento[]", vencimiento),
        ("fecha_fabricacion[]", fabricacion),
        ("fecha_proxima_llegada[]", proxima_llegada),
        ("numero_documento_cliente[]", doc),
    ]
    res = _post(app, "/stock/entrada.php", pairs)
    return res, _grupo_desde(fx, cliente_id, before)


def salida(app, fx, producto_id, cantidad, lote_stock_id=None, lugar_id=None, cliente_id=None,
           observaciones="ZZTEST salida", tipo_transporte="directo", agencia_id=None, numero_guia=None,
           fecha=None):
    cliente_id = cliente_id or fx.ids["cliente"]
    lugar_id = lugar_id or fx.ids["lugar"]
    before = _max_mov_id(fx, cliente_id)
    pairs = [
        ("csrf_token", app.csrf()),
        ("guardar", "1"),
        ("cliente_id", cliente_id),
        ("lugar_id", lugar_id),
        # Fecha de salida: por defecto hoy (los tests crean entradas en el pasado)
        ("fecha_salida", fecha or time.strftime("%Y-%m-%d")),
        ("tipo_transporte", tipo_transporte),
        ("observaciones", observaciones),
        ("producto_id[]", producto_id),
        ("cantidad[]", cantidad),
        ("stock_id[]", lote_stock_id or ""),
    ]
    if agencia_id:
        pairs.append(("agencia_id", agencia_id))
    if numero_guia:
        pairs.append(("numero_guia", numero_guia))
    res = _post(app, "/stock/salida.php", pairs)
    return res, _grupo_desde(fx, cliente_id, before)


def revisar(app, fx, grupo, cantidades=None, comentario="ZZTEST revision"):
    """Revisión del operario.

    Lee el formulario real para respetar el orden de filas que muestra la
    pantalla. cantidades puede ser None (sin cambios), una lista en el orden
    de la pantalla, o un dict {movimiento_id: cantidad} para grupos de una fila.
    """
    page = app.get(f"/stock/revision_operario.php?grupo={grupo}")
    tags = re.findall(r'<input[^>]*name="cantidad_revisada\[\]"[^>]*>', page.text, re.S)
    originales = []
    for tag in tags:
        m = re.search(r'data-original="([0-9.]+)"', tag)
        originales.append(int(float(m.group(1))) if m else 1)
    ftags = re.findall(r'<input[^>]*name="fecha_vencimiento\[\]"[^>]*>', page.text, re.S)
    fechas = []
    for tag in ftags:
        m = re.search(r'value="([^"]*)"', tag)
        fechas.append(m.group(1) if m else "")

    if isinstance(cantidades, dict):
        if len(originales) != 1:
            raise AssertionError("Para grupos de varias filas usar una lista en el orden de la pantalla")
        valor = list(cantidades.values())[0]
        valores = [int(float(valor))]
    elif isinstance(cantidades, (list, tuple)):
        valores = [int(float(v)) for v in cantidades]
    else:
        valores = originales

    pairs = [("csrf_token", app.csrf()), ("accion", "confirmar_revision"),
             ("comentario_general", comentario)]
    for i, v in enumerate(valores):
        pairs.append((f"cantidad_revisada[{i}]", v))
        pairs.append((f"fecha_vencimiento[{i}]", fechas[i] if i < len(fechas) else ""))
        pairs.append((f"comentario_operario[{i}]", ""))
    return app.post(f"/stock/revision_operario.php?grupo={grupo}", data=pairs)


def aprobar(app, grupo, fecha_manual="", comentario="ZZTEST aprobacion"):
    pairs = [("csrf_token", app.csrf()), ("grupo_operacion", grupo),
             ("comentario_supervisor", comentario), ("accion", "aprobar")]
    if fecha_manual:
        pairs.append(("fecha_ingreso_manual", fecha_manual))
    return app.post("/stock/pendientes_supervisor.php", data=pairs)


def rechazar(app, grupo, comentario="ZZTEST rechazo"):
    pairs = [("csrf_token", app.csrf()), ("grupo_operacion", grupo),
             ("comentario_supervisor", comentario), ("accion", "rechazar")]
    return app.post("/stock/pendientes_supervisor.php", data=pairs)


def aprobar_entrada(app, fx, producto_id, cantidad, fecha, lote, **kw):
    """Crea una entrada, la revisa y la aprueba. Devuelve el grupo."""
    res, grupo = entrada(app, fx, producto_id, cantidad, fecha, lote, **kw)
    assert grupo, f"No se creó la entrada: {res.status} {res.text[:300]}"
    rev = revisar(app, fx, grupo, [cantidad])
    assert rev.status == 302, f"Revisión falló: {rev.status} {rev.text[:300]}"
    apr = aprobar(app, grupo)
    assert apr.status == 302, f"Aprobación falló: {apr.status} {apr.text[:300]}"
    return grupo


def entrada_multi(app, fx, items, fecha, observaciones="ZZTEST entrada multi"):
    """items: lista de (producto_id, cantidad, lote). Devuelve (res, grupo)."""
    cliente_id = fx.ids["cliente"]
    lugar_id = fx.ids["lugar"]
    before = _max_mov_id(fx, cliente_id)
    pairs = [
        ("csrf_token", app.csrf()), ("guardar", "1"), ("cliente_id", cliente_id),
        ("lugar_id", lugar_id), ("tipo_transporte", "directo"), ("observaciones", observaciones),
    ]
    for pid, _c, lote in items:
        pairs.append(("producto_id[]", pid)); pairs.append(("lote[]", lote))
    for _pid, c, _l in items:
        pairs.append(("cantidad[]", c))
    for _pid, _c, _l in items:
        pairs.append(("fecha_ingreso[]", fecha))
    for _pid, _c, _l in items:
        pairs.append(("fecha_vencimiento[]", ""))
    for _pid, _c, _l in items:
        pairs.append(("fecha_proxima_llegada[]", ""))
    for _pid, _c, _l in items:
        pairs.append(("numero_documento_cliente[]", ""))
    res = _post(app, "/stock/entrada.php", pairs)
    return res, _grupo_desde(fx, cliente_id, before)


def stock_row(fx, producto_id, lote="", cliente_id=None, lugar_id=None):
    cliente_id = cliente_id or fx.ids["cliente"]
    lugar_id = lugar_id or fx.ids["lugar"]
    return fx.db.one(
        "SELECT * FROM stock WHERE producto_id=%s AND cliente_id=%s AND lugar_id=%s AND lote=%s",
        (producto_id, cliente_id, lugar_id, lote))


def movimientos(fx, grupo):
    return fx.db.q("SELECT * FROM movimientos_stock WHERE grupo_operacion=%s ORDER BY id", (grupo,))


def api(app, tool, token, **payload):
    body = {"tool": tool}
    body.update(payload)
    headers = {}
    if token:
        headers["Authorization"] = f"Bearer {token}"
    return HttpResult(app.s.post(config.BASE_URL + "/api/mcp.php", json=body, headers=headers, timeout=30))

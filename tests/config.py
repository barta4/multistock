"""Configuración de la suite de pruebas del WMS.

Los valores se pueden sobreescribir con variables de entorno:
  WMS_BASE_URL   (por defecto http://localhost:8090)
  WMS_DB_HOST    (por defecto 127.0.0.1)
  WMS_DB_PORT    (por defecto 3310)
"""
import os
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


def _read_env():
    data = {}
    env_file = ROOT / ".env"
    if not env_file.exists():
        return data
    for raw in env_file.read_text(encoding="utf-8", errors="replace").splitlines():
        line = raw.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, value = line.split("=", 1)
        data[key.strip()] = value.strip().strip("\"'")
    return data


_ENV = _read_env()

BASE_URL = os.environ.get("WMS_BASE_URL", "http://localhost:8090").rstrip("/")

DB = {
    "host": os.environ.get("WMS_DB_HOST", "127.0.0.1"),
    "port": int(os.environ.get("WMS_DB_PORT", "3310")),
    "user": os.environ.get("WMS_DB_USER", _ENV.get("DB_USER", "wms")),
    "password": os.environ.get("WMS_DB_PASS", _ENV.get("DB_PASS", "")),
    "database": os.environ.get("WMS_DB_NAME", _ENV.get("DB_NAME", "c2161936_stock")),
    "charset": "utf8mb4",
    "autocommit": True,
}

# Credenciales y prefijos de los datos de prueba (se crean y borran en cada corrida)
PASSWORD = "ZzTest123!"
PREFIX = "ZZTEST"

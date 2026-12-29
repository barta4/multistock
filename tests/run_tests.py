#!/usr/bin/env python3
"""Runner de la suite de pruebas reales del WMS.

Uso (desde la raíz del proyecto, con el stack Docker levantado):

    python3 tests/run_tests.py                # corre todo
    python3 tests/run_tests.py -k stock       # solo suites cuyo nombre contenga "stock"
    python3 tests/run_tests.py --list         # lista suites y tests
    python3 tests/run_tests.py --keep         # no borra los datos de prueba al terminar
    python3 tests/run_tests.py -v             # detalle de cada test

Requiere: pip install -r tests/requirements.txt
"""
import argparse
import sys
import time
import traceback
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

from tests import base, support  # noqa: E402


class TeeResult(unittest.TextTestResult):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.suite_start = None

    def startTest(self, test):
        self.suite_start = time.time()
        super().startTest(test)

    def addSuccess(self, test):
        super().addSuccess(test)
        if self.showAll:
            self.stream.write(f"  ({time.time() - self.suite_start:.2f}s)\n")


def main():
    parser = argparse.ArgumentParser(description="Suite de pruebas reales del WMS")
    parser.add_argument("-k", "--only", default="", help="filtrar suites/tests por texto")
    parser.add_argument("--list", action="store_true", help="listar sin ejecutar")
    parser.add_argument("--keep", action="store_true", help="conservar datos de prueba")
    parser.add_argument("-v", "--verbose", action="store_true", help="salida detallada")
    args = parser.parse_args()

    print("=" * 72)
    print(" WMS · Suite de pruebas reales")
    print(f" App:  {support.config.BASE_URL}")
    print(f" DB:   {support.config.DB['host']}:{support.config.DB['port']}/{support.config.DB['database']}")
    print("=" * 72)

    db = support.DB()
    fx = support.Fixtures(db)
    base.FIXTURES = fx

    try:
        print("Creando fixtures aislados (ZZTEST)...", end=" ", flush=True)
        fx.setup()
        print(f"OK ({len(fx.ids)} entidades)")

        loader = unittest.TestLoader()
        suite = loader.discover(
            start_dir=str(Path(__file__).resolve().parent / "suites"),
            pattern="test_*.py",
            top_level_dir=str(Path(__file__).resolve().parent.parent),
        )

        if args.only:
            def keep(test):
                if isinstance(test, unittest.TestSuite):
                    tests = [t for t in test if keep(t)]
                    if tests:
                        new = unittest.TestSuite()
                        new.addTests(tests)
                        return new
                    return None
                return args.only.lower() in test.id().lower()

            filtered = keep(suite)
            suite = filtered or unittest.TestSuite()

        if args.list:
            def walk(node):
                if isinstance(node, unittest.TestSuite):
                    for child in node:
                        yield from walk(child)
                else:
                    yield node
            tests = list(walk(suite))
            print(f"\n{len(tests)} tests:")
            for t in tests:
                print("  -", t.id())
            return 0

        if suite.countTestCases() == 0:
            print("No se encontraron tests.")
            return 2

        runner = unittest.TextTestRunner(
            verbosity=2 if args.verbose else 1,
            resultclass=TeeResult,
            stream=sys.stdout,
        )
        result = runner.run(suite)

        print("\n" + "=" * 72)
        print(f" RESULTADO: {result.testsRun} tests | "
              f"OK: {result.testsRun - len(result.failures) - len(result.errors) - len(result.skipped)} | "
              f"fallos: {len(result.failures)} | errores: {len(result.errors)} | "
              f"saltados: {len(result.skipped)}")
        print("=" * 72)

        if result.failures or result.errors:
            print("\nDETALLE DE FALLOS")
            for test, tb in result.failures + result.errors:
                print("-" * 72)
                print("TEST:", test.id())
                print(tb.strip().splitlines()[-1] if tb.strip() else "(sin detalle)")
            return 1
        return 0
    except Exception:
        traceback.print_exc()
        return 3
    finally:
        if not args.keep:
            try:
                fx.cleanup()
                print("Datos de prueba eliminados.")
            except Exception as exc:  # noqa: BLE001
                print(f"ADVERTENCIA: no se pudieron limpiar los datos: {exc}")
        else:
            print("Datos de prueba conservados (--keep).")
        db.close()


if __name__ == "__main__":
    sys.exit(main())

<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/pedidos_service.php';

require_login();
require_permission('stock.salida.crear', $pdo);
pedidos_asegurar_tablas($pdo);

$error = '';
$mensaje = '';
$preview = null;
$tokenArchivo = '';
$clienteId = (int) ($_POST['cliente_id'] ?? 0);
$lugarId = (int) ($_POST['lugar_id'] ?? 0);
$importacion = null;
$nombreOriginal = '';

$clientes = $pdo->query("SELECT id, razon_social FROM clientes ORDER BY razon_social")->fetchAll(PDO::FETCH_ASSOC);
$lugares = $pdo->query("
    SELECT l.id, l.codigo, d.nombre AS deposito
    FROM lugares l LEFT JOIN depositos d ON d.id = l.deposito_id
    ORDER BY d.nombre, l.codigo
")->fetchAll(PDO::FETCH_ASSOC);

$fuxion = pedidos_cliente_fuxion($pdo);
if ($clienteId <= 0) {
    $clienteId = (int) ($fuxion['id'] ?? ($clientes[0]['id'] ?? 0));
}
if ($lugarId <= 0) {
    $sug = pedidos_lugar_sugerido($pdo, $clienteId);
    $lugarId = (int) ($sug['lugar_id'] ?? ($lugares[0]['id'] ?? 0));
}

$dirImports = __DIR__ . '/../tmp/imports';
if (!is_dir($dirImports)) {
    @mkdir($dirImports, 0775, true);
}
// Limpieza de archivos temporales viejos
foreach (glob($dirImports . '/*.xlsx') ?: [] as $viejo) {
    if (filemtime($viejo) < time() - 7200) {
        @unlink($viejo);
    }
}

$accion = trim($_POST['accion'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = 'Token CSRF inválido. Recargá la página e intentá nuevamente.';
    } else {
        $tokenArchivo = (string) ($_POST['token_archivo'] ?? '');
        $rutaArchivo = '';

        if ($accion === 'preview') {
            if (!isset($_FILES['archivo']) || ($_FILES['archivo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $error = 'Seleccioná un archivo XLSX válido.';
            } elseif (($_FILES['archivo']['size'] ?? 0) > 10 * 1024 * 1024) {
                $error = 'El archivo supera el máximo de 10 MB.';
            } elseif (strtolower(pathinfo($_FILES['archivo']['name'] ?? '', PATHINFO_EXTENSION)) !== 'xlsx') {
                $error = 'El archivo debe ser .xlsx.';
            } else {
                $tokenArchivo = bin2hex(random_bytes(16));
                $rutaArchivo = $dirImports . '/' . $tokenArchivo . '.xlsx';
                if (!move_uploaded_file($_FILES['archivo']['tmp_name'], $rutaArchivo)) {
                    $error = 'No se pudo guardar el archivo temporal.';
                } else {
                    $nombreOriginal = basename($_FILES['archivo']['name'] ?? 'pedidos.xlsx');
                    try {
                        $lectura = pedidos_leer_archivo($rutaArchivo);
                        if ($lectura['errores'] && !$lectura['pedidos']) {
                            $error = 'No se pudo interpretar el archivo: ' . $lectura['errores'][0]['mensaje'];
                        } else {
                            $preview = pedidos_previsualizar($pdo, $lectura['pedidos'], $clienteId, $lugarId);
                            $preview['errores'] = array_merge($lectura['errores'], $preview['errores']);
                            $preview['avisos'] = array_merge($lectura['avisos'] ?? [], $preview['avisos']);
                        }
                    } catch (Throwable $e) {
                        $error = 'Error al leer el archivo: ' . $e->getMessage();
                        @unlink($rutaArchivo);
                        $tokenArchivo = '';
                    }
                }
            }
        } elseif ($accion === 'commit') {
            if (!preg_match('/^[a-f0-9]{32}$/', $tokenArchivo)) {
                $error = 'Referencia de archivo inválida.';
            } else {
                $rutaArchivo = $dirImports . '/' . $tokenArchivo . '.xlsx';
                if (!is_file($rutaArchivo)) {
                    $error = 'El archivo temporal expiró. Volvé a subirlo.';
                } else {
                    try {
                        $lectura = pedidos_leer_archivo($rutaArchivo);
                        $hash = hash_file('sha256', $rutaArchivo);
                        $nombreOriginal = basename((string) ($_POST['archivo_nombre'] ?? 'pedidos.xlsx'));
                        if ($nombreOriginal === '' || strlen($nombreOriginal) > 200) {
                            $nombreOriginal = 'pedidos.xlsx';
                        }
                        $importacion = pedidos_importar($pdo, $lectura['pedidos'], $clienteId, $lugarId,
                            (int) $_SESSION['user_id'], $nombreOriginal, $hash,
                            count($lectura['pedidos']));
                        if (empty($importacion['ok'])) {
                            $error = $importacion['error'] ?? 'No se pudo importar.';
                            $preview = $importacion['plan'] ?? null;
                        } else {
                            @unlink($rutaArchivo);
                            $r = $importacion['resumen'];
                            $mensaje = "Importación completada: {$r['pedidos_ok']} pedidos, {$r['lineas_ok']} líneas, "
                                . "{$r['unidades']} unidades"
                                . ($r['pedidos_omitidos'] ? ", {$r['pedidos_omitidos']} omitidos" : '')
                                . ($r['faltantes'] ? ", {$r['faltantes']} unidades en backorder" : '') . '.';
                        }
                    } catch (Throwable $e) {
                        $error = 'Error al importar: ' . $e->getMessage();
                    }
                }
            }
        } elseif ($accion === 'cancel') {
            if (preg_match('/^[a-f0-9]{32}$/', $tokenArchivo) && is_file($dirImports . '/' . $tokenArchivo . '.xlsx')) {
                @unlink($dirImports . '/' . $tokenArchivo . '.xlsx');
            }
            $tokenArchivo = '';
        }
    }
}

$recientes = pedidos_importaciones_recientes($pdo, 8);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Importar pedidos - WMS</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<style>
body { background:#f4f6fb; }
.card { border:0; border-radius:16px; box-shadow:0 8px 30px rgba(30,50,90,.08); }
.stat { border-radius:12px; background:#fff; }
.table-sm td, .table-sm th { vertical-align:middle; }
.badge-faltante { background:#dc3545; }
.badge-ok { background:#198754; }
.badge-omitido { background:#6c757d; }
</style>
</head>
<body class="p-4">
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'operaciones'); ?>

<div class="container-fluid" style="max-width:1400px">

  <div class="d-flex justify-content-between align-items-center mb-4">
    <div>
      <h3 class="mb-1"><i class="bi bi-box-arrow-in-down text-primary"></i> Importar pedidos</h3>
      <div class="text-muted">Corte de pedidos XLSX → salidas pendientes + remitos (FEFO/FIFO)</div>
    </div>
    <a href="../public/dashboard.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Volver</a>
  </div>

  <?php if ($error): ?>
    <div class="alert alert-danger"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>
  <?php if ($mensaje): ?>
    <div class="alert alert-success"><i class="bi bi-check-circle-fill me-2"></i><?= $mensaje ?></div>
    <?php if ($importacion && !empty($importacion['pedidos'])): ?>
      <div class="card p-3 mb-4">
        <h6 class="mb-2">Pedidos importados</h6>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead><tr><th>Order ID</th><th>Remito</th><th>Unidades</th><th>Faltantes</th><th>Grupo</th></tr></thead>
            <tbody>
            <?php foreach ($importacion['pedidos'] as $p): ?>
              <tr>
                <td><?= htmlspecialchars($p['orderid']) ?></td>
                <td><?= htmlspecialchars($p['remito']) ?></td>
                <td><?= (int) $p['unidades'] ?></td>
                <td><?= (int) $p['faltantes'] ?></td>
                <td><small class="text-muted"><?= htmlspecialchars($p['grupo_operacion']) ?></small></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="mt-2 d-flex flex-wrap gap-2">
          <a href="../stock/pendientes_supervisor.php" class="btn btn-sm btn-primary">
            <i class="bi bi-shield-check me-1"></i> Ir a Pendientes de Aprobación
          </a>
          <a href="../remitos/list.php" class="btn btn-sm btn-outline-primary">
            <i class="bi bi-receipt me-1"></i> Remitos
          </a>
          <a href="../stock/list.php" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-table me-1"></i> Consulta de Stock
          </a>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>

  <div class="card p-4 mb-4">
    <form method="post" enctype="multipart/form-data" class="row g-3 align-items-end">
      <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
      <input type="hidden" name="accion" value="preview">
      <div class="col-md-4">
        <label class="form-label">Cliente</label>
        <select name="cliente_id" class="form-select" required>
          <?php foreach ($clientes as $c): ?>
            <option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === $clienteId ? 'selected' : '' ?>>
              <?= htmlspecialchars($c['razon_social']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label">Lugar de picking</label>
        <select name="lugar_id" class="form-select" required>
          <?php foreach ($lugares as $l): ?>
            <option value="<?= (int) $l['id'] ?>" <?= (int) $l['id'] === $lugarId ? 'selected' : '' ?>>
              <?= htmlspecialchars(($l['deposito'] ? $l['deposito'] . ' - ' : '') . $l['codigo']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label">Archivo XLSX (máx. 10 MB)</label>
        <input type="file" name="archivo" class="form-control" accept=".xlsx" required>
      </div>
      <div class="col-12">
        <button class="btn btn-primary"><i class="bi bi-search me-1"></i> Previsualizar</button>
      </div>
    </form>
  </div>

  <?php if ($preview): ?>
    <?php $r = $preview['resumen']; ?>
    <div class="row g-3 mb-3">
      <div class="col-6 col-md-2"><div class="stat p-3"><div class="text-muted small">Pedidos</div><div class="h4 mb-0"><?= (int) $r['pedidos'] ?></div></div></div>
      <div class="col-6 col-md-2"><div class="stat p-3"><div class="text-muted small">A importar</div><div class="h4 mb-0 text-success"><?= (int) $r['pedidos_ok'] ?></div></div></div>
      <div class="col-6 col-md-2"><div class="stat p-3"><div class="text-muted small">Omitidos</div><div class="h4 mb-0 text-secondary"><?= (int) $r['omitidos'] ?></div></div></div>
      <div class="col-6 col-md-2"><div class="stat p-3"><div class="text-muted small">Líneas</div><div class="h4 mb-0"><?= (int) $r['lineas'] ?></div></div></div>
      <div class="col-6 col-md-2"><div class="stat p-3"><div class="text-muted small">Unidades</div><div class="h4 mb-0"><?= (int) $r['unidades'] ?></div></div></div>
      <div class="col-6 col-md-2"><div class="stat p-3"><div class="text-muted small">Faltantes</div><div class="h4 mb-0 <?= $r['faltantes'] ? 'text-danger' : 'text-success' ?>"><?= (int) $r['faltantes'] ?></div></div></div>
    </div>

    <?php if ($preview['errores']): ?>
      <div class="alert alert-danger">
        <strong>Errores de validación:</strong>
        <ul class="mb-0 mt-1">
          <?php foreach ($preview['errores'] as $e): ?>
            <li><?= htmlspecialchars(($e['orderid'] ?? '') ? 'Pedido ' . $e['orderid'] . ': ' : '') . htmlspecialchars($e['mensaje'] ?? '') ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
    <?php if ($preview['avisos']): ?>
      <div class="alert alert-warning">
        <strong>Avisos:</strong>
        <ul class="mb-0 mt-1">
          <?php foreach ($preview['avisos'] as $a): ?>
            <li><?= htmlspecialchars(($a['orderid'] ?? '') ? 'Pedido ' . $a['orderid'] . ': ' : '') . htmlspecialchars($a['mensaje'] ?? '') ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <div class="card p-3 mb-4">
      <div class="table-responsive">
        <table class="table table-sm table-hover align-middle">
          <thead class="table-light">
            <tr><th>Order ID</th><th>Fecha</th><th>Destinatario</th><th>Depto</th><th>Productos</th><th class="text-end">Unid.</th><th>Estado</th></tr>
          </thead>
          <tbody>
          <?php foreach ($preview['pedidos'] as $p): ?>
            <tr>
              <td class="fw-semibold"><?= htmlspecialchars($p['orderid']) ?></td>
              <td><?= htmlspecialchars($p['fecha'] ?? '') ?></td>
              <td>
                <?= htmlspecialchars($p['destinatario']) ?><br>
                <small class="text-muted"><?= htmlspecialchars($p['telefono']) ?> · <?= htmlspecialchars($p['direccion']) ?></small>
              </td>
              <td><?= htmlspecialchars($p['departamento'] ?: '-') ?></td>
              <td>
                <?php foreach ($p['lineas'] as $l): ?>
                  <span class="badge bg-light text-dark border mb-1">
                    <?= htmlspecialchars($l['codigo']) ?> × <?= (int) $l['cantidad'] ?>
                  </span>
                <?php endforeach; ?>
              </td>
              <td class="text-end"><?= array_sum(array_column($p['lineas'], 'cantidad')) ?></td>
              <td>
                <?php if (!empty($p['omitido'])): ?>
                  <span class="badge badge-omitido">Omitido</span><br><small><?= htmlspecialchars($p['motivo_omitido']) ?></small>
                <?php elseif (!empty($p['faltantes'])): ?>
                  <span class="badge badge-faltante">Faltante</span>
                <?php else: ?>
                  <span class="badge badge-ok">OK</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php if (!$preview['errores'] && $r['pedidos_ok'] > 0 && $tokenArchivo): ?>
      <div class="card p-4">
        <form method="post" class="d-flex gap-2">
          <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
          <input type="hidden" name="accion" value="commit">
          <input type="hidden" name="token_archivo" value="<?= htmlspecialchars($tokenArchivo) ?>">
          <input type="hidden" name="archivo_nombre" value="<?= htmlspecialchars($nombreOriginal !== '' ? $nombreOriginal : 'pedidos.xlsx') ?>">
          <input type="hidden" name="cliente_id" value="<?= $clienteId ?>">
          <input type="hidden" name="lugar_id" value="<?= $lugarId ?>">
          <button class="btn btn-success"><i class="bi bi-check-circle me-1"></i> Confirmar e importar</button>
          <button class="btn btn-outline-secondary" name="accion" value="cancel"><i class="bi bi-x-circle me-1"></i> Cancelar</button>
        </form>
        <div class="text-muted small mt-2">
          Se crearán salidas pendientes (una por pedido) y un remito borrador por pedido. Los lotes se asignan por FEFO y, a igual vencimiento, FIFO.
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>

  <div class="card p-3 mt-4">
    <h6 class="mb-3">Últimas importaciones</h6>
    <div class="table-responsive">
      <table class="table table-sm align-middle mb-0">
        <thead><tr><th>#</th><th>Fecha</th><th>Archivo</th><th>Pedidos</th><th>Omitidos</th><th>Líneas</th><th>Unidades</th><th>Faltantes</th></tr></thead>
        <tbody>
        <?php if (!$recientes): ?>
          <tr><td colspan="8" class="text-muted text-center py-3">Sin importaciones todavía</td></tr>
        <?php endif; ?>
        <?php foreach ($recientes as $imp): ?>
          <tr>
            <td><?= (int) $imp['id'] ?></td>
            <td><?= htmlspecialchars($imp['creado_en']) ?></td>
            <td><small><?= htmlspecialchars($imp['archivo']) ?></small></td>
            <td><?= (int) $imp['pedidos_ok'] ?></td>
            <td><?= (int) $imp['pedidos_omitidos'] ?></td>
            <td><?= (int) $imp['lineas_ok'] ?></td>
            <td><?= (int) $imp['unidades'] ?></td>
            <td class="<?= (int) $imp['faltantes'] ? 'text-danger fw-bold' : '' ?>"><?= (int) $imp['faltantes'] ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

</div>
</body>
</html>

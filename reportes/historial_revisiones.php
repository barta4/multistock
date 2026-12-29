<?php
// --- INICIO DEPURACIÓN ---
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
$debug_log = ["Script iniciado a las " . date('Y-m-d H:i:s')];
// --- FIN DEPURACIÓN ---

require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_permission('reportes.historial.ver', $pdo);

$debug_log[] = "Autorización correcta. Usuario es supervisor o admin.";

try {
    // Obtener lista de operadores para el filtro
    $stmt_operadores = $pdo->prepare("
        SELECT u.id, u.username 
        FROM usuarios u
        JOIN roles r ON u.rol_id = r.id
        WHERE r.nombre = 'operador'
        ORDER BY u.username
    ");
    $stmt_operadores->execute();
    $operadores = $stmt_operadores->fetchAll(PDO::FETCH_ASSOC);
    $debug_log[] = "Consulta de operadores ejecutada. " . count($operadores) . " operadores encontrados.";
} catch (PDOException $e) {
    $debug_log[] = "ERROR FATAL en consulta de operadores: " . $e->getMessage();
    die("<pre>Error al obtener operadores: " . print_r($debug_log, true) . "</pre>");
}

// Filtros
$operador_id = isset($_GET['operador_id']) ? intval($_GET['operador_id']) : 0;
$fecha_desde = $_GET['fecha_desde'] ?? date('Y-m-01');
$fecha_hasta = $_GET['fecha_hasta'] ?? date('Y-m-d');

// Construcción de la consulta
$sql = "
    SELECT 
        m.id,
        m.grupo_operacion,
        m.tipo,
        m.cantidad,
        m.cantidad_revisada,
        m.comentario_operario,
        m.fecha_revision_operario,
        COALESCE(p.descripcion, CONCAT('Producto #', COALESCE(m.producto_id, s.producto_id, 0))) as producto_nombre,
        COALESCE(c.razon_social, 'Sin cliente') as cliente_nombre,
        u_creador.username as creador,
        u_revisor.username as revisor
    FROM movimientos_stock m
    LEFT JOIN stock s ON m.stock_id = s.id
    LEFT JOIN productos p ON COALESCE(m.producto_id, s.producto_id) = p.id
    LEFT JOIN clientes c ON COALESCE(m.cliente_id, s.cliente_id) = c.id
    LEFT JOIN usuarios u_creador ON m.usuario_id = u_creador.id
    LEFT JOIN usuarios u_revisor ON m.revisor_operario_id = u_revisor.id
    WHERE m.revisor_operario_id IS NOT NULL
      AND m.fecha_revision_operario BETWEEN :fecha_desde AND :fecha_hasta_fin
";

$params = [
    ':fecha_desde' => $fecha_desde,
    ':fecha_hasta_fin' => $fecha_hasta . ' 23:59:59'
];

if ($operador_id > 0) {
    $sql .= " AND m.revisor_operario_id = :operador_id";
    $params[':operador_id'] = $operador_id;
}

$sql .= " ORDER BY m.fecha_revision_operario DESC";

$debug_log[] = "SQL principal construido. Operador ID: $operador_id, Desde: $fecha_desde, Hasta: $fecha_hasta";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $revisiones = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $debug_log[] = "Consulta principal de revisiones ejecutada. " . count($revisiones) . " revisiones encontradas.";
} catch (PDOException $e) {
    $debug_log[] = "ERROR FATAL en consulta principal: " . $e->getMessage();
    die("<pre>Error al obtener revisiones: " . print_r($debug_log, true) . "</pre>");
}

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historial de Revisiones de Operador</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../css/style.css" rel="stylesheet">
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'reportes'); ?>

    <div class="container">
        <div class="main-card">
            <div class="header-section">
                <h1 class="header-title"><i class="bi bi-person-check-fill me-3"></i>Historial de Revisiones</h1>
            </div>
            <div class="content-section">
                <?php if (isset($_GET['debug'])): ?>
                    <div class="alert alert-warning">
                        <h5 class="alert-heading">Log de Depuración</h5>
                        <pre><?= htmlspecialchars(print_r($debug_log, true)) ?></pre>
                    </div>
                <?php endif; ?>

                <form method="get" class="row g-3 align-items-end mb-4 p-3 bg-light rounded border">
                    <div class="col-md-4">
                        <label for="operador_id" class="form-label fw-bold">Operador Revisor</label>
                        <select name="operador_id" id="operador_id" class="form-select">
                            <option value="0">Todos los operadores</option>
                            <?php foreach ($operadores as $op): ?>
                                <option value="<?= $op['id'] ?>" <?= ($operador_id == $op['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($op['username']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="fecha_desde" class="form-label fw-bold">Desde</label>
                        <input type="date" name="fecha_desde" id="fecha_desde" class="form-control" value="<?= htmlspecialchars($fecha_desde) ?>">
                    </div>
                    <div class="col-md-3">
                        <label for="fecha_hasta" class="form-label fw-bold">Hasta</label>
                        <input type="date" name="fecha_hasta" id="fecha_hasta" class="form-control" value="<?= htmlspecialchars($fecha_hasta) ?>">
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-search"></i> Filtrar</button>
                    </div>
                </form>

                <div class="table-responsive">
                    <table class="table table-hover table-bordered">
                        <thead class="table-light">
                            <tr>
                                <th>Fecha Revisión</th>
                                <th>Revisor</th>
                                <th>Operación</th>
                                <th>Producto</th>
                                <th>Cliente</th>
                                <th>Cant. Original</th>
                                <th>Cant. Revisada</th>
                                <th>Comentario</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($revisiones)): ?>
                                <tr>
                                    <td colspan="8" class="text-center text-muted p-4">No se encontraron revisiones con los filtros seleccionados.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($revisiones as $rev): ?>
                                    <tr>
                                        <td><?= date('d/m/Y H:i', strtotime($rev['fecha_revision_operario'])) ?></td>
                                        <td><strong><?= htmlspecialchars($rev['revisor']) ?></strong></td>
                                        <td>
                                            <span class="badge bg-<?= $rev['tipo'] == 'entrada' ? 'success' : 'danger' ?>"><?= ucfirst($rev['tipo']) ?></span>
                                            <br>
                                            <small class="text-muted">#<?= substr($rev['grupo_operacion'], 0, 15) ?>...</small>
                                        </td>
                                        <td><?= htmlspecialchars($rev['producto_nombre']) ?></td>
                                        <td><?= htmlspecialchars($rev['cliente_nombre']) ?></td>
                                        <td><?= number_format($rev['cantidad'], 2) ?></td>
                                        <td class="fw-bold <?= $rev['cantidad'] != $rev['cantidad_revisada'] ? 'text-warning' : '' ?>">
                                            <?= number_format($rev['cantidad_revisada'], 2) ?>
                                            <?php if ($rev['cantidad'] != $rev['cantidad_revisada']): ?>
                                                <i class="bi bi-pencil-fill" title="Cantidad modificada"></i>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($rev['comentario_operario']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
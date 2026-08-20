<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_permission('admin.auditoria.ver', $pdo);

// --- FILTROS Y PAGINACIÓN ---
$filtros = [
    'usuario_id' => $_GET['usuario_id'] ?? 0,
    'accion' => $_GET['accion'] ?? '',
    'fecha_desde' => $_GET['fecha_desde'] ?? date('Y-m-d', strtotime('-7 days')),
    'fecha_hasta' => $_GET['fecha_hasta'] ?? date('Y-m-d'),
];

$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$perPage = 25;
$offset = ($page - 1) * $perPage;

// --- CONSTRUCCIÓN DE LA CONSULTA ---
$whereClauses = [];
$params = [];

if (!empty($filtros['usuario_id'])) {
    $whereClauses[] = "a.usuario_id = :usuario_id";
    $params[':usuario_id'] = $filtros['usuario_id'];
}
if (!empty($filtros['accion'])) {
    $whereClauses[] = "a.accion LIKE :accion";
    $params[':accion'] = '%' . $filtros['accion'] . '%';
}
if (!empty($filtros['fecha_desde'])) {
    $whereClauses[] = "a.fecha >= :fecha_desde";
    $params[':fecha_desde'] = $filtros['fecha_desde'] . ' 00:00:00';
}
if (!empty($filtros['fecha_hasta'])) {
    $whereClauses[] = "a.fecha <= :fecha_hasta";
    $params[':fecha_hasta'] = $filtros['fecha_hasta'] . ' 23:59:59';
}

$whereSql = count($whereClauses) > 0 ? 'WHERE ' . implode(' AND ', $whereClauses) : '';

// --- OBTENER TOTAL PARA PAGINACIÓN ---
$totalSql = "SELECT COUNT(*) FROM auditoria a " . $whereSql;
$stmtTotal = $pdo->prepare($totalSql);
$stmtTotal->execute($params);
$totalRows = $stmtTotal->fetchColumn();
$totalPages = ceil($totalRows / $perPage);

// --- OBTENER REGISTROS DE AUDITORÍA ---
$logSql = "
    SELECT a.id, a.fecha, a.accion, a.descripcion, a.ip_address, u.username 
    FROM auditoria a
    LEFT JOIN usuarios u ON a.usuario_id = u.id
    $whereSql
    ORDER BY a.fecha DESC
    LIMIT :limit OFFSET :offset
";
$stmtLog = $pdo->prepare($logSql);
$stmtLog->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmtLog->bindValue(':offset', $offset, PDO::PARAM_INT);
foreach ($params as $key => &$val) {
    $stmtLog->bindParam($key, $val);
}
$stmtLog->execute();
$logs = $stmtLog->fetchAll(PDO::FETCH_ASSOC);

// Obtener usuarios para el filtro
$usuarios = $pdo->query("SELECT id, username FROM usuarios ORDER BY username ASC")->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Log de Auditoría - WMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <div class="container">
        <div class="main-card">
            <div class="header-section">
                <h1 class="header-title"><i class="bi bi-journal-text me-3"></i>Log de Auditoría</h1>
                <p class="header-subtitle">Registro de todas las acciones críticas realizadas en el sistema.</p>
            </div>

            <div class="content-section">
                <!-- Filtros -->
                <form method="get" class="row g-3 align-items-end mb-4 p-3 bg-light rounded border">
                    <div class="col-md-3">
                        <label for="usuario_id" class="form-label fw-bold">Usuario</label>
                        <select name="usuario_id" id="usuario_id" class="form-select">
                            <option value="0">Todos</option>
                            <?php foreach ($usuarios as $usuario): ?>
                                <option value="<?= $usuario['id'] ?>" <?= ($filtros['usuario_id'] == $usuario['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($usuario['username']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="accion" class="form-label fw-bold">Acción</label>
                        <input type="text" name="accion" id="accion" class="form-control" value="<?= htmlspecialchars($filtros['accion']) ?>" placeholder="Ej: USUARIO_ELIMINADO">
                    </div>
                    <div class="col-md-2">
                        <label for="fecha_desde" class="form-label fw-bold">Desde</label>
                        <input type="date" name="fecha_desde" id="fecha_desde" class="form-control" value="<?= htmlspecialchars($filtros['fecha_desde']) ?>">
                    </div>
                    <div class="col-md-2">
                        <label for="fecha_hasta" class="form-label fw-bold">Hasta</label>
                        <input type="date" name="fecha_hasta" id="fecha_hasta" class="form-control" value="<?= htmlspecialchars($filtros['fecha_hasta']) ?>">
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-search"></i> Filtrar</button>
                    </div>
                </form>

                <!-- Tabla de resultados -->
                <div class="table-responsive">
                    <table class="table table-hover table-bordered">
                        <thead class="table-light">
                            <tr>
                                <th>Fecha</th>
                                <th>Usuario</th>
                                <th>Acción</th>
                                <th>Descripción</th>
                                <th>IP</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($logs)): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted p-4">No se encontraron registros con los filtros seleccionados.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($logs as $log): ?>
                                    <tr>
                                        <td><?= date('d/m/Y H:i:s', strtotime($log['fecha'])) ?></td>
                                        <td><?= htmlspecialchars($log['username'] ?? 'Sistema') ?></td>
                                        <td><span class="badge bg-secondary"><?= htmlspecialchars($log['accion']) ?></span></td>
                                        <td><?= htmlspecialchars($log['descripcion']) ?></td>
                                        <td><?= htmlspecialchars($log['ip_address']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Paginación -->
                <?php if ($totalPages > 1): ?>
                    <nav aria-label="Paginación de auditoría" class="mt-4">
                        <ul class="pagination justify-content-center">
                            <?php
                            // Botón Anterior
                            if ($page > 1): ?>
                                <li class="page-item">
                                    <a class="page-link" href="?<?= http_build_query(array_merge($filtros, ['page' => $page - 1])) ?>">Anterior</a>
                                </li>
                            <?php else: ?>
                                <li class="page-item disabled"><span class="page-link">Anterior</span></li>
                            <?php endif;

                            // Números de página
                            $startPage = max(1, $page - 2);
                            $endPage = min($totalPages, $page + 2);

                            if ($startPage > 1) {
                                echo '<li class="page-item"><a class="page-link" href="?'.http_build_query(array_merge($filtros, ['page' => 1])).'">1</a></li>';
                                if ($startPage > 2) echo '<li class="page-item disabled"><span class="page-link">...</span></li>';
                            }

                            for ($i = $startPage; $i <= $endPage; $i++): ?>
                                <li class="page-item <?= ($i == $page) ? 'active' : '' ?>">
                                    <a class="page-link" href="?<?= http_build_query(array_merge($filtros, ['page' => $i])) ?>"><?= $i ?></a>
                                </li>
                            <?php endfor;

                            if ($endPage < $totalPages) {
                                if ($endPage < $totalPages - 1) echo '<li class="page-item disabled"><span class="page-link">...</span></li>';
                                echo '<li class="page-item"><a class="page-link" href="?'.http_build_query(array_merge($filtros, ['page' => $totalPages])).'">'.$totalPages.'</a></li>';
                            }

                            // Botón Siguiente
                            if ($page < $totalPages): ?>
                                <li class="page-item">
                                    <a class="page-link" href="?<?= http_build_query(array_merge($filtros, ['page' => $page + 1])) ?>">Siguiente</a>
                                </li>
                            <?php else: ?>
                                <li class="page-item disabled"><span class="page-link">Siguiente</span></li>
                            <?php endif; ?>
                        </ul>
                    </nav>
                <?php endif; ?>

                <div class="mt-4 text-center">
                    <a href="../public/dashboard.php" class="btn btn-secondary">
                        <i class="bi bi-arrow-left-circle"></i> Volver al Dashboard
                    </a>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
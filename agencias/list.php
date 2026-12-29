<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/movimientos_helpers.php';
require_login();
require_permission('agencias.ver', $pdo);

// Asegurar que la tabla y columnas existan
asegurar_permisos_movimientos($pdo);

// Filtro de búsqueda
$q = trim($_GET['q'] ?? '');
$params = [];
$where_sql = '';
if ($q !== '') {
    $where_sql = "WHERE nombre LIKE ? OR telefono LIKE ? OR contacto LIKE ? OR direccion LIKE ?";
    $like = "%{$q}%";
    $params = [$like, $like, $like, $like];
}

$stmt = $pdo->prepare("SELECT * FROM agencias {$where_sql} ORDER BY activo DESC, nombre ASC");
$stmt->execute($params);
$agencias = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Conteo total y activas
$stmt_stats = $pdo->query("SELECT COUNT(*) as total, SUM(IF(activo = 1, 1, 0)) as activas FROM agencias");
$stats = $stmt_stats->fetch(PDO::FETCH_ASSOC);
$totalAgencias = (int)($stats['total'] ?? 0);
$totalActivas  = (int)($stats['activas'] ?? 0);

$mensaje = '';
if (isset($_GET['status'])) {
    if ($_GET['status'] === 'created') $mensaje = 'Agencia creada exitosamente.';
    if ($_GET['status'] === 'updated') $mensaje = 'Agencia actualizada exitosamente.';
    if ($_GET['status'] === 'deleted') $mensaje = 'Agencia eliminada exitosamente.';
    if ($_GET['status'] === 'deactivated') $mensaje = 'Agencia desactivada (mantiene histórico de remitos).';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Agencias de Transporte - MultiStock Manager</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/style.css">
    <style>
        .badge-activo { background-color: #d1fae5; color: #065f46; font-weight: 600; border: 1px solid #a7f3d0; }
        .badge-inactivo { background-color: #fee2e2; color: #991b1b; font-weight: 600; border: 1px solid #fecaca; }
        .agency-icon {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            background: linear-gradient(135deg, #e0f2fe 0%, #bae6fd 100%);
            color: #0284c7;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'maestros'); ?>

    <div class="container py-4">
        <div class="main-card">
            <!-- Header -->
            <div class="header-section d-flex justify-content-between align-items-center flex-wrap gap-3">
                <div>
                    <h1 class="header-title mb-1">
                        <i class="bi bi-building-up text-primary me-2"></i>
                        Agencias de Transporte
                    </h1>
                    <p class="header-subtitle mb-0">Empresas globales de transporte y logística para despachos en remitos</p>
                </div>
                <div class="d-flex gap-2">
                    <a href="add.php" class="btn btn-primary">
                        <i class="bi bi-plus-circle me-1"></i> Nueva Agencia
                    </a>
                </div>
            </div>

            <!-- Content -->
            <div class="content-section p-4">
                <?php if ($mensaje): ?>
                    <div class="alert alert-success alert-dismissible fade show d-flex align-items-center mb-4" role="alert">
                        <i class="bi bi-check-circle-fill me-2 fs-5"></i>
                        <div><?= htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8') ?></div>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <!-- Stats Section -->
                <div class="row g-3 mb-4">
                    <div class="col-sm-6 col-md-4">
                        <div class="card border-0 shadow-sm bg-light-subtle p-3 h-100">
                            <div class="d-flex align-items-center">
                                <div class="agency-icon me-3">
                                    <i class="bi bi-truck"></i>
                                </div>
                                <div>
                                    <div class="text-muted small">Total Registradas</div>
                                    <div class="fs-4 fw-bold text-dark"><?= $totalAgencias ?></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-md-4">
                        <div class="card border-0 shadow-sm bg-light-subtle p-3 h-100">
                            <div class="d-flex align-items-center">
                                <div class="agency-icon me-3 text-success" style="background: #dcfce7;">
                                    <i class="bi bi-check-circle"></i>
                                </div>
                                <div>
                                    <div class="text-muted small">Agencias Activas</div>
                                    <div class="fs-4 fw-bold text-success"><?= $totalActivas ?></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-12 col-md-4">
                        <div class="card border-0 shadow-sm bg-light-subtle p-3 h-100 d-flex justify-content-center">
                            <small class="text-muted">
                                <i class="bi bi-info-circle text-primary me-1"></i>
                                Las agencias son <strong>globales</strong> y aplican para despachar o recibir mercadería de cualquier cliente con número de guía en remito.
                            </small>
                        </div>
                    </div>
                </div>

                <!-- Buscador -->
                <form method="get" class="mb-4">
                    <div class="input-group">
                        <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                        <input type="text" name="q" class="form-control border-start-0" 
                               placeholder="Buscar agencia por nombre, teléfono, contacto o dirección..." 
                               value="<?= htmlspecialchars($q, ENT_QUOTES, 'UTF-8') ?>">
                        <?php if ($q !== ''): ?>
                            <a href="list.php" class="btn btn-outline-secondary">Limpiar</a>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-secondary">Buscar</button>
                    </div>
                </form>

                <!-- Table Section -->
                <?php if (empty($agencias)): ?>
                    <div class="alert alert-info text-center py-4">
                        <i class="bi bi-info-circle fs-3 d-block mb-2 text-primary"></i>
                        No se encontraron agencias de transporte registradas.
                        <div class="mt-2">
                            <a href="add.php" class="btn btn-sm btn-primary">Registrar Primera Agencia</a>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th style="width: 70px;">ID</th>
                                    <th>Nombre de la Agencia</th>
                                    <th>Teléfono / Contacto</th>
                                    <th>Dirección / Sucursal</th>
                                    <th class="text-center" style="width: 120px;">Estado</th>
                                    <th class="text-end" style="width: 150px;">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($agencias as $ag): ?>
                                    <tr>
                                        <td class="text-muted fw-semibold">#<?= $ag['id'] ?></td>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="agency-icon me-2" style="width: 32px; height: 32px; font-size: 1rem;">
                                                    <i class="bi bi-building"></i>
                                                </div>
                                                <div>
                                                    <span class="fw-bold text-dark"><?= htmlspecialchars($ag['nombre'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    <?php if (!empty($ag['contacto'])): ?>
                                                        <div class="text-muted small"><i class="bi bi-person me-1"></i><?= htmlspecialchars($ag['contacto'], ENT_QUOTES, 'UTF-8') ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if (!empty($ag['telefono'])): ?>
                                                <div><i class="bi bi-telephone me-1 text-primary"></i><?= htmlspecialchars($ag['telefono'], ENT_QUOTES, 'UTF-8') ?></div>
                                            <?php else: ?>
                                                <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="text-muted small"><?= htmlspecialchars($ag['direccion'] ?: '—', ENT_QUOTES, 'UTF-8') ?></span>
                                        </td>
                                        <td class="text-center">
                                            <?php if ($ag['activo']): ?>
                                                <span class="badge badge-activo px-2 py-1"><i class="bi bi-check-circle me-1"></i>Activo</span>
                                            <?php else: ?>
                                                <span class="badge badge-inactivo px-2 py-1"><i class="bi bi-slash-circle me-1"></i>Inactivo</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <div class="btn-group btn-group-sm">
                                                <a href="edit.php?id=<?= $ag['id'] ?>" class="btn btn-outline-primary" title="Editar agencia">
                                                    <i class="bi bi-pencil"></i>
                                                </a>
                                                <form method="post" action="delete.php" class="d-inline" onsubmit="return confirm('¿Desea gestionar la baja de esta agencia?');">
                                                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                    <input type="hidden" name="id" value="<?= (int)$ag['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-danger" title="Eliminar o desactivar agencia">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

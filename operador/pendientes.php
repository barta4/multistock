<?php
require_once __DIR__.'/../includes/auth.php';
header('Content-Type: text/html; charset=utf-8');
require_once __DIR__.'/../config/db.php';
require_operador();

$tipo = $_GET['tipo'] ?? 'entrada';
if (!in_array($tipo, ['entrada', 'salida'])) {
    $tipo = 'entrada';
}

$page_title = ($tipo === 'entrada') ? 'Entradas Pendientes de Revisión' : 'Salidas Pendientes de Revisión';
$icon = ($tipo === 'entrada') ? 'bi-box-arrow-in-down' : 'bi-box-arrow-up';
$header_color = ($tipo === 'entrada') ? 'bg-success' : 'bg-danger';

// Agrupar movimientos por grupo_operacion
$stmt = $pdo->prepare("
    SELECT 
        grupo_operacion, 
        MIN(fecha_creacion) as fecha_creacion, 
        COUNT(*) as total_items,
        (SELECT u.username FROM usuarios u WHERE u.id = m.usuario_id) as creador
    FROM movimientos_stock m
    WHERE m.tipo = ? AND m.estado = 'pendiente'
    GROUP BY m.grupo_operacion
    ORDER BY fecha_creacion DESC
");
$stmt->execute([$tipo]);
$operaciones = $stmt->fetchAll(PDO::FETCH_ASSOC);

function formatTimeAgo($dateString) {
    $date = new DateTime($dateString);
    $now = new DateTime();
    $diff = $now->diff($date);

    if ($diff->y > 0) return "hace " . $diff->y . " año(s)";
    if ($diff->m > 0) return "hace " . $diff->m . " mes(es)";
    if ($diff->d > 0) return "hace " . $diff->d . " día(s)";
    if ($diff->h > 0) return "hace " . $diff->h . " hora(s)";
    if ($diff->i > 0) return "hace " . $diff->i . " minuto(s)";
    return "hace unos segundos";
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?= $page_title ?> - WMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/operador.css">
</head>
<body>
    <div class="container-fluid">
        <header class="operator-header <?= $header_color ?>">
            <div class="d-flex justify-content-between align-items-center">
                <a href="dashboard.php" class="btn btn-sm btn-outline-light"><i class="bi bi-arrow-left"></i> Volver</a>
                <h1 class="h4 mb-0"><i class="bi <?= $icon ?>"></i> <?= $page_title ?></h1>
                <div style="width: 60px;"></div>
            </div>
        </header>

        <main class="mt-4">
            <?php if (empty($operaciones)): ?>
                <div class="card p-4 text-center text-muted">
                    <i class="bi bi-check2-circle" style="font-size: 3rem;"></i>
                    <h4 class="mt-3">¡Todo al día!</h4>
                    <p>No hay operaciones pendientes de revisión.</p>
                </div>
            <?php else: ?>
                <div class="list-group">
                    <?php foreach ($operaciones as $op): ?>
                        <a href="revision.php?grupo=<?= urlencode($op['grupo_operacion']) ?>" class="list-group-item list-group-item-action flex-column align-items-start">
                            <div class="d-flex w-100 justify-content-between">
                                <h5 class="mb-1">Operación #<?= substr(hash('sha256', $op['grupo_operacion']), 0, 8) ?></h5>
                                <small><?= formatTimeAgo($op['fecha_creacion']) ?></small>
                            </div>
                            <p class="mb-1">
                                <span class="badge bg-primary"><?= $op['total_items'] ?> producto(s)</span>
                                Creado por: <strong><?= htmlspecialchars($op['creador']) ?></strong>
                            </p>
                            <small class="text-muted">ID Grupo: <?= htmlspecialchars($op['grupo_operacion']) ?></small>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </main>
    </div>
</body>
</html>
<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

$usuario_id = $_SESSION['user_id'];

// Lógica para manejar acciones AJAX (marcar como leído/no leído, eliminar)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Token CSRF inválido.']);
        exit;
    }
    $accion = $_POST['accion'] ?? '';
    $id = $_POST['id'] ?? null;

    try {
        if ($accion === 'marcar_leido') {
            $stmt = $pdo->prepare("UPDATE notificaciones SET leido = 1 WHERE id = ? AND usuario_id = ?");
            $stmt->execute([$id, $usuario_id]);
        } elseif ($accion === 'marcar_no_leido') {
            $stmt = $pdo->prepare("UPDATE notificaciones SET leido = 0 WHERE id = ? AND usuario_id = ?");
            $stmt->execute([$id, $usuario_id]);
        } elseif ($accion === 'eliminar') {
            $stmt = $pdo->prepare("DELETE FROM notificaciones WHERE id = ? AND usuario_id = ?");
            $stmt->execute([$id, $usuario_id]);
        } elseif ($accion === 'marcar_todo_leido') {
            $stmt = $pdo->prepare("UPDATE notificaciones SET leido = 1 WHERE usuario_id = ?");
            $stmt->execute([$usuario_id]);
        } elseif ($accion === 'eliminar_todo') {
            $stmt = $pdo->prepare("DELETE FROM notificaciones WHERE usuario_id = ?");
            $stmt->execute([$usuario_id]);
        } else {
            throw new Exception('Acción no válida.');
        }
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Paginación
$por_pagina = 20;
$pagina_actual = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$offset = ($pagina_actual - 1) * $por_pagina;

// Contar total de notificaciones
$stmt_total = $pdo->prepare("SELECT COUNT(*) FROM notificaciones WHERE usuario_id = ?");
$stmt_total->execute([$usuario_id]);
$total_notificaciones = $stmt_total->fetchColumn();
$total_paginas = ceil($total_notificaciones / $por_pagina);

// Obtener notificaciones para la página actual
$stmt = $pdo->prepare("
    SELECT id, mensaje, url, tipo, leido, fecha_creacion 
    FROM notificaciones 
    WHERE usuario_id = ? 
    ORDER BY fecha_creacion DESC 
    LIMIT ? OFFSET ?
");
$stmt->bindValue(1, $usuario_id, PDO::PARAM_INT);
$stmt->bindValue(2, $por_pagina, PDO::PARAM_INT);
$stmt->bindValue(3, $offset, PDO::PARAM_INT);
$stmt->execute();
$notificaciones = $stmt->fetchAll(PDO::FETCH_ASSOC);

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
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historial de Notificaciones</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        body {
            background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
        }
        .main-card {
            max-width: 900px;
            margin: 2rem auto;
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(20px);
            border-radius: 24px;
            box-shadow: 0 20px 60px -10px rgba(13, 28, 39, 0.4);
            border: 1px solid rgba(255, 255, 255, 0.2);
            overflow: hidden;
        }
        .header-section {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 2rem;
            text-align: center;
        }
        .notification-item {
            display: flex;
            align-items: center;
            padding: 1rem;
            border-bottom: 1px solid #e9ecef;
            transition: background-color 0.3s;
        }
        .notification-item:last-child {
            border-bottom: none;
        }
        .notification-item.unread {
            background-color: #f8f9fa;
            font-weight: 600;
        }
        .notification-item:hover {
            background-color: #e9ecef;
        }
        .notification-icon {
            font-size: 1.5rem;
            margin-right: 1rem;
        }
        .notification-icon.warning { color: #ffc107; }
        .notification-icon.danger { color: #dc3545; }
        .notification-icon.info { color: #0dcaf0; }
        .notification-icon.success { color: #198754; }
        .notification-body {
            flex-grow: 1;
        }
        .notification-actions {
            display: flex;
            gap: 0.5rem;
        }
        .notification-actions .btn {
            opacity: 0;
            transition: opacity 0.3s;
        }
        .notification-item:hover .notification-actions .btn {
            opacity: 1;
        }
        .pagination .page-link {
            color: #667eea;
        }
        .pagination .page-item.active .page-link {
            background-color: #667eea;
            border-color: #667eea;
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, ''); ?>

    <div class="container">
        <div class="main-card">
            <div class="header-section">
                <h1 class="h2 mb-0"><i class="bi bi-clock-history me-2"></i>Historial de Notificaciones</h1>
            </div>
            <div class="card-body p-0">
                <div class="d-flex justify-content-end p-3 border-bottom">
                    <button class="btn btn-sm btn-outline-primary me-2" onclick="handleBulkAction('marcar_todo_leido')">
                        <i class="bi bi-check2-all"></i> Marcar todo como leído
                    </button>
                    <button class="btn btn-sm btn-outline-danger" onclick="handleBulkAction('eliminar_todo')">
                        <i class="bi bi-trash"></i> Eliminar todo
                    </button>
                </div>

                <?php if (empty($notificaciones)): ?>
                    <div class="text-center p-5">
                        <i class="bi bi-bell-slash fs-1 text-muted"></i>
                        <h5 class="mt-3">No tienes notificaciones</h5>
                        <p class="text-muted">Tu historial de notificaciones está vacío.</p>
                    </div>
                <?php else: ?>
                    <div id="notification-list">
                        <?php foreach ($notificaciones as $notif): ?>
                            <?php
                                $iconClass = 'bi-info-circle-fill';
                                if ($notif['tipo'] === 'warning') $iconClass = 'bi-exclamation-triangle-fill';
                                elseif ($notif['tipo'] === 'danger') $iconClass = 'bi-shield-fill-exclamation';
                                elseif ($notif['tipo'] === 'success') $iconClass = 'bi-check-circle-fill';
                            ?>
                            <div class="notification-item <?= $notif['leido'] == 0 ? 'unread' : '' ?>" id="notif-<?= $notif['id'] ?>">
                                <i class="bi <?= $iconClass ?> notification-icon <?= $notif['tipo'] ?>"></i>
                                <div class="notification-body">
                                    <a href="<?= htmlspecialchars($notif['url'] ?? '#') ?>" class="text-decoration-none text-dark">
                                        <?= htmlspecialchars($notif['mensaje']) ?>
                                    </a>
                                    <div class="text-muted small mt-1"><?= formatTimeAgo($notif['fecha_creacion']) ?></div>
                                </div>
                                <div class="notification-actions">
                                    <?php if ($notif['leido'] == 0): ?>
                                        <button class="btn btn-sm btn-outline-success" title="Marcar como leído" onclick="handleAction(<?= $notif['id'] ?>, 'marcar_leido')">
                                            <i class="bi bi-check-lg"></i>
                                        </button>
                                    <?php else: ?>
                                        <button class="btn btn-sm btn-outline-secondary" title="Marcar como no leído" onclick="handleAction(<?= $notif['id'] ?>, 'marcar_no_leido')">
                                            <i class="bi bi-envelope-open"></i>
                                        </button>
                                    <?php endif; ?>
                                    <button class="btn btn-sm btn-outline-danger" title="Eliminar" onclick="handleAction(<?= $notif['id'] ?>, 'eliminar')">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <!-- Paginación -->
                <?php if ($total_paginas > 1): ?>
                <div class="d-flex justify-content-center p-3">
                    <nav>
                        <ul class="pagination">
                            <li class="page-item <?= $pagina_actual <= 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=<?= $pagina_actual - 1 ?>">Anterior</a>
                            </li>
                            <?php for ($i = 1; $i <= $total_paginas; $i++): ?>
                                <li class="page-item <?= $i == $pagina_actual ? 'active' : '' ?>">
                                    <a class="page-link" href="?page=<?= $i ?>"><?= $i ?></a>
                                </li>
                            <?php endfor; ?>
                            <li class="page-item <?= $pagina_actual >= $total_paginas ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=<?= $pagina_actual + 1 ?>">Siguiente</a>
                            </li>
                        </ul>
                    </nav>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    const HIST_CSRF = <?= json_encode(generate_csrf_token()) ?>;
    function handleAction(id, accion) {
        const formData = new FormData();
        formData.append('ajax', '1');
        formData.append('id', id);
        formData.append('accion', accion);
        formData.append('csrf_token', HIST_CSRF);

        fetch(window.location.href, {
            method: 'POST',
            body: formData
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const notifElement = document.getElementById('notif-' + id);
                const link = notifElement.querySelector('a');
                const url = link ? link.getAttribute('href') : null;

                if (accion === 'eliminar') {
                    notifElement.style.transition = 'opacity 0.5s';
                    notifElement.style.opacity = '0';
                    setTimeout(() => notifElement.remove(), 500);
                } else if (accion === 'marcar_leido') {
                    // Si la notificación tiene una URL válida, redirigir.
                    // Si no, simplemente recargar la página para ver el cambio de estado.
                    if (url && url !== '#') {
                        window.location.href = url;
                    } else {
                        location.reload();
                    }
                } else {
                    // Recargar para ver el cambio de estado
                    location.reload();
                }
            } else {
                alert('Error: ' + (data.error || 'Ocurrió un problema.'));
            }
        })
        .catch(error => {
            console.error('Error:', error);
            alert('Error de conexión.');
        });
    }

    function handleBulkAction(accion) {
        let confirmationMessage = '';
        if (accion === 'marcar_todo_leido') {
            confirmationMessage = '¿Seguro que quieres marcar todas las notificaciones como leídas?';
        } else if (accion === 'eliminar_todo') {
            confirmationMessage = '¡ATENCIÓN! ¿Seguro que quieres eliminar TODAS tus notificaciones? Esta acción no se puede deshacer.';
        }

        if (!confirm(confirmationMessage)) {
            return;
        }

        const formData = new FormData();
        formData.append('ajax', '1');
        formData.append('accion', accion);
        formData.append('csrf_token', HIST_CSRF);

        fetch(window.location.href, {
            method: 'POST',
            body: formData
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                location.reload();
            } else {
                alert('Error: ' + (data.error || 'Ocurrió un problema.'));
            }
        })
        .catch(error => {
            console.error('Error:', error);
            alert('Error de conexión.');
        });
    }
    </script>
</body>
</html>

<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/audit.php';
require_permission('admin.configuracion', $pdo);

$success = '';
$error   = '';

// =============================================================================
// PROCESAR ACCIONES POST
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = "Error de validación CSRF. Recarga la página e intenta de nuevo.";
    } else {
        $accion = $_POST['accion'] ?? '';

        // --- Guardar permisos de un ROL ---
        if ($accion === 'guardar_rol') {
            $rol_id = intval($_POST['rol_id'] ?? 0);
            if ($rol_id > 0) {
                try {
                    $pdo->beginTransaction();

                    // Eliminar todos los permisos actuales del rol
                    $pdo->prepare("DELETE FROM rol_permisos WHERE rol_id = ?")->execute([$rol_id]);

                    // Insertar los nuevos permisos seleccionados
                    $permisos_nuevos = $_POST['permisos'] ?? [];
                    if (!empty($permisos_nuevos)) {
                        $stmt = $pdo->prepare("INSERT IGNORE INTO rol_permisos (rol_id, permiso_id) VALUES (?, ?)");
                        foreach ($permisos_nuevos as $permiso_id) {
                            $stmt->execute([$rol_id, intval($permiso_id)]);
                        }
                    }

                    $pdo->commit();
                    // Invalidar caché de TODOS los usuarios que tienen este rol
                    invalidate_permission_cache();
                    registrar_auditoria($pdo, 'PERMISOS_ROL_ACTUALIZADOS', "Se actualizaron los permisos del rol ID: {$rol_id}.");
                    $success = "Permisos del rol actualizados correctamente.";
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $error = "Error al guardar permisos del rol: " . $e->getMessage();
                }
            }
        }

        // --- Guardar overrides de un USUARIO ---
        if ($accion === 'guardar_usuario') {
            $usuario_id = intval($_POST['usuario_id'] ?? 0);
            if ($usuario_id > 0) {
                try {
                    $pdo->beginTransaction();

                    // Eliminar todos los overrides actuales del usuario
                    $pdo->prepare("DELETE FROM usuario_permisos WHERE usuario_id = ?")->execute([$usuario_id]);

                    // Insertar grants directos
                    $grants = $_POST['grants'] ?? [];
                    if (!empty($grants)) {
                        $stmt = $pdo->prepare("INSERT IGNORE INTO usuario_permisos (usuario_id, permiso_id, concedido) VALUES (?, ?, 1)");
                        foreach ($grants as $permiso_id) {
                            $stmt->execute([$usuario_id, intval($permiso_id)]);
                        }
                    }

                    // Insertar denys directos
                    $denys = $_POST['denys'] ?? [];
                    if (!empty($denys)) {
                        $stmt = $pdo->prepare("INSERT IGNORE INTO usuario_permisos (usuario_id, permiso_id, concedido) VALUES (?, ?, 0)");
                        foreach ($denys as $permiso_id) {
                            $stmt->execute([$usuario_id, intval($permiso_id)]);
                        }
                    }

                    $pdo->commit();
                    invalidate_permission_cache($usuario_id);
                    registrar_auditoria($pdo, 'PERMISOS_USUARIO_ACTUALIZADOS', "Se actualizaron los permisos directos del usuario ID: {$usuario_id}.");
                    $success = "Permisos del usuario actualizados correctamente.";
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $error = "Error al guardar permisos del usuario: " . $e->getMessage();
                }
            }
        }
    }
}

// =============================================================================
// CARGAR DATOS
// =============================================================================

// Roles
$roles = $pdo->query("SELECT id, nombre FROM roles ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

// Usuarios
$usuarios = $pdo->query("SELECT u.id, u.username, r.nombre AS rol_nombre FROM usuarios u LEFT JOIN roles r ON u.rol_id = r.id ORDER BY u.username")->fetchAll(PDO::FETCH_ASSOC);

// Todos los permisos, agrupados por módulo
$stmt_permisos = $pdo->query("SELECT id, clave, descripcion, modulo FROM permisos ORDER BY modulo, clave");
$todos_permisos = $stmt_permisos->fetchAll(PDO::FETCH_ASSOC);

// Agrupar por módulo
$permisos_por_modulo = [];
foreach ($todos_permisos as $p) {
    $permisos_por_modulo[$p['modulo']][] = $p;
}

// Permisos del rol seleccionado
$rol_sel = intval($_GET['rol_id'] ?? $roles[0]['id'] ?? 0);
$rol_permisos_ids = [];
if ($rol_sel > 0) {
    $stmt = $pdo->prepare("SELECT permiso_id FROM rol_permisos WHERE rol_id = ?");
    $stmt->execute([$rol_sel]);
    $rol_permisos_ids = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
}

// Overrides del usuario seleccionado
$usr_sel = intval($_GET['usuario_id'] ?? 0);
$usr_grants = [];
$usr_denys  = [];
if ($usr_sel > 0) {
    $stmt = $pdo->prepare("SELECT permiso_id, concedido FROM usuario_permisos WHERE usuario_id = ?");
    $stmt->execute([$usr_sel]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['concedido']) {
            $usr_grants[$row['permiso_id']] = true;
        } else {
            $usr_denys[$row['permiso_id']] = true;
        }
    }
}

$modulo_icons = [
    'stock'     => 'bi-box-seam',
    'reportes'  => 'bi-bar-chart',
    'clientes'  => 'bi-person-badge',
    'productos' => 'bi-bag',
    'remitos'   => 'bi-file-text',
    'terceros'  => 'bi-people',
    'usuarios'  => 'bi-person-lines-fill',
    'roles'     => 'bi-shield-check',
    'admin'     => 'bi-gear-fill',
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Permisos - WMS</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/style.css">
    <style>
        body { background: linear-gradient(135deg, #f0f4ff 0%, #faf0ff 100%); font-family: 'Inter', sans-serif; }

        .permission-card {
            background: white;
            border-radius: 16px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
            border: 1px solid #e8eaf6;
            overflow: hidden;
        }

        .permission-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 2rem;
        }

        .tab-nav { border-bottom: 2px solid #e8eaf6; margin-bottom: 1.5rem; }
        .tab-nav .nav-link { color: #6b7280; font-weight: 600; border: none; padding: 0.75rem 1.5rem; }
        .tab-nav .nav-link.active { color: #667eea; border-bottom: 3px solid #667eea; background: none; }

        .modulo-section { margin-bottom: 1.5rem; border-radius: 12px; border: 1px solid #e8eaf6; overflow: hidden; }
        .modulo-title {
            background: linear-gradient(135deg, #f8f9ff 0%, #f3f0ff 100%);
            padding: 0.75rem 1.25rem;
            font-weight: 700;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #5c35a0;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            border-bottom: 1px solid #e8eaf6;
        }

        .permission-row {
            display: flex;
            align-items: center;
            padding: 0.6rem 1.25rem;
            border-bottom: 1px solid #f5f5f5;
            gap: 1rem;
            transition: background 0.15s;
        }
        .permission-row:last-child { border-bottom: none; }
        .permission-row:hover { background: #fafbff; }

        .permission-key { font-family: monospace; font-size: 0.8rem; color: #6b7280; min-width: 200px; }
        .permission-desc { color: #374151; font-size: 0.9rem; flex: 1; }

        .check-grant { accent-color: #22c55e; transform: scale(1.2); }
        .check-deny  { accent-color: #ef4444; transform: scale(1.2); }

        .role-selector, .user-selector {
            background: white;
            border-radius: 12px;
            border: 2px solid #e8eaf6;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
        }

        .legend-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
        }

        .save-bar {
            position: sticky;
            bottom: 0;
            background: white;
            border-top: 2px solid #e8eaf6;
            padding: 1rem 1.5rem;
            display: flex;
            justify-content: flex-end;
            gap: 1rem;
            z-index: 100;
            box-shadow: 0 -4px 20px rgba(0,0,0,0.08);
        }
    </style>
</head>
<body>
<div class="container py-4">
    <div class="permission-card">
        <!-- Header -->
        <div class="permission-header">
            <h1 class="h3 mb-1 fw-800"><i class="bi bi-shield-lock-fill me-2"></i>Gestión de Permisos</h1>
            <p class="mb-0 opacity-90">Asigna permisos granulares a roles y usuarios individuales</p>
        </div>

        <div class="p-4">
            <!-- Alertas -->
            <?php if($success): ?>
                <div class="alert alert-success d-flex align-items-center gap-2">
                    <i class="bi bi-check-circle-fill"></i> <?= htmlspecialchars($success) ?>
                </div>
            <?php endif; ?>
            <?php if($error): ?>
                <div class="alert alert-danger d-flex align-items-center gap-2">
                    <i class="bi bi-exclamation-triangle-fill"></i> <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <!-- Tabs -->
            <ul class="nav tab-nav" id="permTabs">
                <li class="nav-item">
                    <a class="nav-link <?= !$usr_sel ? 'active' : '' ?>" href="?rol_id=<?= $rol_sel ?>">
                        <i class="bi bi-shield-check me-1"></i> Permisos por Rol
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $usr_sel ? 'active' : '' ?>" href="?usuario_id=<?= $usr_sel ?: ($usuarios[0]['id'] ?? 0) ?>">
                        <i class="bi bi-person-gear me-1"></i> Permisos por Usuario
                    </a>
                </li>
            </ul>

            <!-- ================================================================ -->
            <!-- TAB: Permisos por Rol -->
            <!-- ================================================================ -->
            <?php if (!$usr_sel): ?>
            <div class="role-selector">
                <div class="d-flex align-items-center gap-3 flex-wrap">
                    <label class="fw-bold me-2"><i class="bi bi-shield-fill text-primary"></i> Seleccionar Rol:</label>
                    <?php foreach ($roles as $rol): ?>
                        <a href="?rol_id=<?= $rol['id'] ?>"
                           class="btn btn-sm <?= $rol['id'] == $rol_sel ? 'btn-primary' : 'btn-outline-secondary' ?>">
                            <?= htmlspecialchars($rol['nombre']) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php if ($rol_sel > 0): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                <input type="hidden" name="accion" value="guardar_rol">
                <input type="hidden" name="rol_id" value="<?= $rol_sel ?>">

                <!-- Leyenda -->
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="legend-badge bg-success bg-opacity-10 text-success">
                        <i class="bi bi-check-circle-fill"></i> Checkbox marcado = Permiso concedido al rol
                    </span>
                </div>

                <?php foreach ($permisos_por_modulo as $modulo => $permisos_mod): ?>
                <div class="modulo-section">
                    <div class="modulo-title">
                        <i class="bi <?= $modulo_icons[$modulo] ?? 'bi-circle' ?>"></i>
                        <?= ucfirst($modulo) ?>
                        <span class="ms-auto text-muted fw-normal"><?= count($permisos_mod) ?> permisos</span>
                        <button type="button" class="btn btn-sm btn-link p-0 ms-3 text-muted"
                                onclick="toggleModulo(this, '<?= $modulo ?>')">Selec. todos</button>
                    </div>
                    <?php foreach ($permisos_mod as $perm): ?>
                    <div class="permission-row">
                        <div>
                            <input class="form-check-input check-grant modulo-<?= $modulo ?>"
                                   type="checkbox"
                                   name="permisos[]"
                                   value="<?= $perm['id'] ?>"
                                   id="rp_<?= $perm['id'] ?>"
                                   <?= isset($rol_permisos_ids[$perm['id']]) ? 'checked' : '' ?>>
                        </div>
                        <label for="rp_<?= $perm['id'] ?>" class="permission-key"><?= htmlspecialchars($perm['clave']) ?></label>
                        <label for="rp_<?= $perm['id'] ?>" class="permission-desc"><?= htmlspecialchars($perm['descripcion']) ?></label>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>

                <div class="save-bar">
                    <a href="../public/dashboard.php" class="btn btn-secondary">
                        <i class="bi bi-arrow-left-circle"></i> Volver
                    </a>
                    <button type="submit" class="btn btn-primary px-4">
                        <i class="bi bi-save-fill"></i> Guardar Permisos del Rol
                    </button>
                </div>
            </form>
            <?php endif; ?>

            <!-- ================================================================ -->
            <!-- TAB: Overrides por Usuario -->
            <!-- ================================================================ -->
            <?php else: ?>
            <div class="user-selector">
                <div class="d-flex align-items-center gap-3 flex-wrap">
                    <label class="fw-bold me-2"><i class="bi bi-person-fill text-primary"></i> Seleccionar Usuario:</label>
                    <select class="form-select w-auto" onchange="window.location='?usuario_id='+this.value">
                        <option value="">-- Seleccionar --</option>
                        <?php foreach ($usuarios as $usr): ?>
                            <option value="<?= $usr['id'] ?>" <?= $usr['id'] == $usr_sel ? 'selected' : '' ?>>
                                <?= htmlspecialchars($usr['username']) ?> (<?= htmlspecialchars($usr['rol_nombre']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <?php if ($usr_sel > 0): ?>
            <!-- Leyenda -->
            <div class="d-flex align-items-center gap-3 mb-3 flex-wrap">
                <span class="legend-badge bg-success bg-opacity-10 text-success">
                    <i class="bi bi-check-circle-fill"></i> GRANT — Concede el permiso aunque el rol no lo tenga
                </span>
                <span class="legend-badge bg-danger bg-opacity-10 text-danger">
                    <i class="bi bi-x-circle-fill"></i> DENY — Niega el permiso aunque el rol lo tenga
                </span>
                <span class="text-muted small ms-auto">Dejar ambos sin marcar = heredar del rol</span>
            </div>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                <input type="hidden" name="accion" value="guardar_usuario">
                <input type="hidden" name="usuario_id" value="<?= $usr_sel ?>">

                <?php foreach ($permisos_por_modulo as $modulo => $permisos_mod): ?>
                <div class="modulo-section">
                    <div class="modulo-title">
                        <i class="bi <?= $modulo_icons[$modulo] ?? 'bi-circle' ?>"></i>
                        <?= ucfirst($modulo) ?>
                        <div class="ms-auto d-flex gap-3 fw-normal text-muted" style="font-size: 0.75rem;">
                            <span style="min-width: 60px; text-align: center;">GRANT ✓</span>
                            <span style="min-width: 60px; text-align: center;">DENY ✗</span>
                        </div>
                    </div>
                    <?php foreach ($permisos_mod as $perm): ?>
                    <div class="permission-row">
                        <span class="permission-key"><?= htmlspecialchars($perm['clave']) ?></span>
                        <span class="permission-desc"><?= htmlspecialchars($perm['descripcion']) ?></span>
                        <!-- Grant checkbox -->
                        <div style="min-width: 60px; text-align: center;">
                            <input class="form-check-input check-grant"
                                   type="checkbox"
                                   name="grants[]"
                                   value="<?= $perm['id'] ?>"
                                   id="grant_<?= $perm['id'] ?>"
                                   <?= isset($usr_grants[$perm['id']]) ? 'checked' : '' ?>
                                   onchange="if(this.checked) document.getElementById('deny_<?= $perm['id'] ?>').checked=false;">
                        </div>
                        <!-- Deny checkbox -->
                        <div style="min-width: 60px; text-align: center;">
                            <input class="form-check-input check-deny"
                                   type="checkbox"
                                   name="denys[]"
                                   value="<?= $perm['id'] ?>"
                                   id="deny_<?= $perm['id'] ?>"
                                   <?= isset($usr_denys[$perm['id']]) ? 'checked' : '' ?>
                                   onchange="if(this.checked) document.getElementById('grant_<?= $perm['id'] ?>').checked=false;">
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>

                <div class="save-bar">
                    <a href="../public/dashboard.php" class="btn btn-secondary">
                        <i class="bi bi-arrow-left-circle"></i> Volver
                    </a>
                    <button type="submit" class="btn btn-primary px-4">
                        <i class="bi bi-save-fill"></i> Guardar Overrides del Usuario
                    </button>
                </div>
            </form>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
function toggleModulo(btn, modulo) {
    const checkboxes = document.querySelectorAll('.modulo-' + modulo);
    const allChecked = [...checkboxes].every(c => c.checked);
    checkboxes.forEach(c => c.checked = !allChecked);
    btn.textContent = allChecked ? 'Selec. todos' : 'Deselec. todos';
}
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

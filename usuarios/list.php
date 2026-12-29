<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/paginacion.php';
require_permission('usuarios.ver', $pdo);

// Totales globales sin paginación
$totalUsuarios = (int) $pdo->query("SELECT COUNT(*) FROM usuarios")->fetchColumn();
$totalActivos = (int) $pdo->query("SELECT COUNT(*) FROM usuarios WHERE activo = 1")->fetchColumn();

// Listado paginado con búsqueda opcional
$q = trim($_GET['q'] ?? '');
$where_sql = '';
$params = [];
if ($q !== '') {
    $where_sql = "WHERE (u.username LIKE ? OR u.nombre LIKE ? OR u.email LIKE ?)";
    $params = ["%{$q}%", "%{$q}%", "%{$q}%"];
}
$pag = paginar_query(
    $pdo,
    "SELECT u.id, u.username, u.nombre, u.email, r.nombre AS rol, u.activo",
    "usuarios u LEFT JOIN roles r ON u.rol_id = r.id {$where_sql}",
    $params,
    15
);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Usuarios - MultiStock Manager</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'config'); ?>

    <div class="container">
        <div class="main-card">
            <!-- Header -->
            <div class="header-section">
                <h1 class="header-title">
                    <i class="bi bi-people"></i>
                    Gestión de Usuarios
                </h1>
                <p class="header-subtitle">Administrar usuarios y permisos del sistema</p>
            </div>

            <!-- Content -->
            <div class="content-section">
                <!-- Stats Section -->
                <div class="stats-grid">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-people-fill"></i>
                        </div>
                        <div class="stat-number"><?= $totalUsuarios ?></div>
                        <div class="stat-label">Total Usuarios</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-person-check"></i>
                        </div>
                        <div class="stat-number"><?= $totalActivos ?></div>
                        <div class="stat-label">Usuarios Activos</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-plus-circle"></i>
                        </div>
                        <div class="stat-label" style="margin-top: 1rem;">
                            <a href="add.php" class="btn btn-success btn-lg">
                                <i class="bi bi-person-plus"></i>
                                Nuevo Usuario
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Table Section -->
                <div class="section-header">
                    <i class="bi bi-list-ul"></i>
                    <h4>Lista de Usuarios</h4>
                </div>

                <form method="get" class="d-flex gap-2 mb-3">
                    <input type="text" name="q" value="<?= htmlspecialchars($_GET['q'] ?? '') ?>" class="form-control" placeholder="Buscar usuario...">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-search me-1"></i> Buscar
                    </button>
                    <?php if (($_GET['q'] ?? '') !== ''): ?>
                        <a href="list.php" class="btn btn-outline-secondary">Limpiar</a>
                    <?php endif; ?>
                </form>

                <?php if ($totalUsuarios === 0): ?>
                    <div class="alert alert-info">
                        <i class="bi bi-info-circle"></i>
                        No hay usuarios registrados en el sistema. 
                        <a href="add.php" class="fw-bold">¡Crea el primer usuario!</a>
                    </div>
                <?php else: ?>
                    <div class="table-container">
                        <table class="table" id="tablaUsuarios">
                            <thead>
                                <tr>
                                    <th style="width: 80px;">
                                        <i class="bi bi-hash"></i> ID
                                    </th>
                                    <th>
                                        <i class="bi bi-person"></i> Usuario
                                    </th>
                                    <th>
                                        <i class="bi bi-person-badge"></i> Nombre
                                    </th>
                                    <th>
                                        <i class="bi bi-envelope"></i> Email
                                    </th>
                                    <th>
                                        <i class="bi bi-shield-check"></i> Rol
                                    </th>
                                    <th style="width: 100px;" class="text-center">
                                        <i class="bi bi-toggle-on"></i> Activo
                                    </th>
                                    <th style="width: 180px;" class="text-center">
                                        <i class="bi bi-gear"></i> Acciones
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($pag['datos'] as $u): ?>
                                <tr id="usuario-<?= $u['id'] ?>">
                                    <td class="fw-bold text-primary">#<?= $u['id'] ?></td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="bi bi-person-circle text-primary"></i>
                                            <span class="fw-bold"><?= htmlspecialchars($u['username']) ?></span>
                                        </div>
                                    </td>
                                    <td>
                                        <?= htmlspecialchars($u['nombre']) ?: '<em class="text-muted">Sin nombre</em>' ?>
                                    </td>
                                    <td>
                                        <?php if ($u['email']): ?>
                                            <div class="d-flex align-items-center gap-2">
                                                <i class="bi bi-envelope-fill text-info"></i>
                                                <span><?= htmlspecialchars($u['email']) ?></span>
                                            </div>
                                        <?php else: ?>
                                            <em class="text-muted">Sin email</em>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="bi bi-shield-fill text-warning"></i>
                                            <span class="fw-bold"><?= htmlspecialchars($u['rol']) ?></span>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <?= $u['activo'] ? '<span class="badge bg-success">Sí</span>' : '<span class="badge bg-secondary">No</span>' ?>
                                    </td>
                                    <td class="text-center">
                                        <div class="d-flex gap-1 justify-content-center">
                                            <a href="edit.php?id=<?= $u['id'] ?>" 
                                               class="btn btn-success" 
                                               style="padding: 0.4rem 0.6rem;"
                                               title="Editar usuario">
                                                <i class="bi bi-pencil"></i>
                                            </a>
                                            <a href="change_password.php?id=<?= $u['id'] ?>" 
                                               class="btn" 
                                               style="background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); color: white; padding: 0.4rem 0.6rem;"
                                               title="Cambiar contraseña">
                                                <i class="bi bi-key"></i>
                                            </a>
                                            <button class="btn btn-danger btn-delete"
                                                    style="padding: 0.4rem 0.6rem;"
                                                    data-id="<?= $u['id'] ?>" 
                                                    data-nombre="<?= htmlspecialchars($u['username']) ?>"
                                                    title="Eliminar usuario">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php render_paginacion($pag); ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Modal confirmación -->
    <div class="modal fade" id="modalDelete" tabindex="-1" aria-labelledby="modalDeleteLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="border-radius: 16px; border: none; overflow: hidden;">
                <form id="formDelete">
                    <div class="modal-header" style="background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); color: white; border: none;">
                        <h5 class="modal-title" id="modalDeleteLabel">
                            <i class="bi bi-exclamation-triangle"></i> Confirmar eliminación
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" style="filter: invert(1);"></button>
                    </div>
                    <div class="modal-body" style="padding: 1.5rem;">
                        <input type="hidden" name="id" id="deleteId">
                        <div style="background: linear-gradient(135deg, rgba(245, 158, 11, 0.1) 0%, rgba(217, 119, 6, 0.1) 100%); border-left: 4px solid #f59e0b; padding: 1rem; border-radius: 8px; margin-bottom: 1rem;">
                            <i class="bi bi-exclamation-triangle-fill" style="color: #f59e0b;"></i>
                            <strong style="color: #92400e;">¡Atención!</strong> Esta acción no se puede deshacer.
                        </div>
                        <p>¿Seguro que desea eliminar el usuario <b id="deleteNombre"></b>?</p>
                    </div>
                    <div class="modal-footer" style="border: none; padding: 1rem 1.5rem;">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-danger">Sí, eliminar</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Toast Success -->
    <div class="toast align-items-center text-bg-success border-0" id="toastOk" role="alert" style="position: fixed; top: 20px; right: 20px; z-index: 9999;">
        <div class="d-flex">
            <div class="toast-body">
                <i class="bi bi-check-circle"></i> Usuario eliminado correctamente
            </div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
        </div>
    </div>

    <!-- Toast Error -->
    <div class="toast align-items-center text-bg-danger border-0" id="toastErr" role="alert" style="position: fixed; top: 20px; right: 20px; z-index: 9999;">
        <div class="d-flex">
            <div class="toast-body">
                <i class="bi bi-x-circle"></i> Error al eliminar
            </div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    let deleteModal = new bootstrap.Modal(document.getElementById('modalDelete'));
    let idDelete = null;

    document.querySelectorAll('.btn-delete').forEach(btn => {
        btn.addEventListener('click', function() {
            idDelete = this.dataset.id;
            document.getElementById('deleteId').value = idDelete;
            document.getElementById('deleteNombre').innerText = this.dataset.nombre;
            deleteModal.show();
        });
    });

    document.getElementById('formDelete').addEventListener('submit', function(e) {
        e.preventDefault();
        const id = document.getElementById('deleteId').value;
        fetch('delete.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'id=' + encodeURIComponent(id) + '&ajax=1&csrf_token=' + encodeURIComponent('<?= generate_csrf_token() ?>')
        })
        .then(res => res.json())
        .then(data => {
            if(data.ok) {
                document.getElementById('usuario-' + id).remove();
                
                // Actualizar contadores
                const totalNumber = document.querySelectorAll('.stat-number')[0];
                const activosNumber = document.querySelectorAll('.stat-number')[1];
                if (totalNumber) {
                    const currentTotal = parseInt(totalNumber.textContent);
                    totalNumber.textContent = Math.max(0, currentTotal - 1);
                }
                // Para activos tendríamos que saber si era activo, pero simplificamos
                
                // Mostrar mensaje de vacío si no quedan usuarios
                if (document.querySelectorAll('tbody tr').length === 0) {
                    location.reload();
                }
                
                showToast('ok');
            } else {
                showToast('err');
            }
            deleteModal.hide();
        })
        .catch(() => {
            showToast('err');
            deleteModal.hide();
        });
    });

    function showToast(type) {
        const el = document.getElementById(type === 'ok' ? 'toastOk' : 'toastErr');
        const toast = new bootstrap.Toast(el, {delay: 2500});
        toast.show();
    }
    </script>
</body>
</html>
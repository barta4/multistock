<?php
require_once __DIR__.'/../includes/auth.php';
require_login();

$stmt = $pdo->query("SELECT * FROM depositos ORDER BY nombre");
$depositos = $stmt->fetchAll();
$totalDepositos = count($depositos);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion de Depositos - MultiStock Manager</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <div class="container">
        <div class="main-card">
            <!-- Header -->
            <div class="header-section">
                <h1 class="header-title">
                    <i class="bi bi-building"></i>
                    Gestion de Depositos
                </h1>
                <p class="header-subtitle">Administrar depositos y almacenes del sistema</p>
            </div>

            <!-- Content -->
            <div class="content-section">
                <!-- Stats Section -->
                <div class="stats-grid">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-building-fill"></i>
                        </div>
                        <div class="stat-number"><?= $totalDepositos ?></div>
                        <div class="stat-label">Depositos Registrados</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-plus-circle"></i>
                        </div>
                        <div class="stat-label" style="margin-top: 1rem;">
                            <a href="add.php" class="btn btn-success btn-lg">
                                <i class="bi bi-plus-circle"></i>
                                Nuevo Deposito
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Table Section -->
                <div class="section-header">
                    <i class="bi bi-list-ul"></i>
                    <h4>Lista de Depositos</h4>
                </div>

                <?php if ($totalDepositos === 0): ?>
                    <div class="alert alert-info">
                        <i class="bi bi-info-circle"></i>
                        No hay depositos registrados en el sistema. 
                        <a href="add.php" class="fw-bold">Crea el primer deposito!</a>
                    </div>
                <?php else: ?>
                    <div class="table-container">
                        <table class="table" id="tablaDepositos">
                            <thead>
                                <tr>
                                    <th style="width: 80px;">
                                        <i class="bi bi-hash"></i> ID
                                    </th>
                                    <th>
                                        <i class="bi bi-building"></i> Nombre
                                    </th>
                                    <th>
                                        <i class="bi bi-geo-alt"></i> Ubicacion
                                    </th>
                                    <th>
                                        <i class="bi bi-card-text"></i> Descripcion
                                    </th>
                                    <th style="width: 150px;" class="text-center">
                                        <i class="bi bi-gear"></i> Acciones
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($depositos as $d): ?>
                                <tr id="deposito-<?= $d['id'] ?>">
                                    <td class="fw-bold text-primary">#<?= $d['id'] ?></td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="bi bi-building-fill text-primary"></i>
                                            <span class="fw-bold"><?= htmlspecialchars($d['nombre']) ?></span>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="bi bi-geo-alt-fill text-success"></i>
                                            <span><?= htmlspecialchars($d['ubicacion']) ?: '<em class="text-muted">Sin ubicacion</em>' ?></span>
                                        </div>
                                    </td>
                                    <td>
                                        <?= htmlspecialchars($d['descripcion']) ?: '<em class="text-muted">Sin descripcion</em>' ?>
                                    </td>
                                    <td class="text-center">
                                        <div class="d-flex gap-2 justify-content-center">
                                            <a href="edit.php?id=<?= $d['id'] ?>" 
                                               class="btn btn-success" 
                                               style="padding: 0.5rem 0.75rem;"
                                               title="Editar deposito">
                                                <i class="bi bi-pencil"></i>
                                            </a>
                                            <button class="btn btn-danger btn-delete"
                                                    style="padding: 0.5rem 0.75rem;"
                                                    data-id="<?= $d['id'] ?>" 
                                                    data-nombre="<?= htmlspecialchars($d['nombre']) ?>"
                                                    title="Eliminar deposito">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <!-- Back Button -->
                <div class="d-flex justify-content-center mt-4">
                    <a href="../public/dashboard.php" class="btn btn-secondary btn-lg">
                        <i class="bi bi-house"></i>
                        Volver al Dashboard
                    </a>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal confirmacion -->
    <div class="modal fade" id="modalDelete" tabindex="-1" aria-labelledby="modalDeleteLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="border-radius: 16px; border: none; overflow: hidden;">
                <form id="formDelete">
                    <div class="modal-header" style="background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); color: white; border: none;">
                        <h5 class="modal-title" id="modalDeleteLabel">
                            <i class="bi bi-exclamation-triangle"></i> Confirmar eliminacion
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" style="filter: invert(1);"></button>
                    </div>
                    <div class="modal-body" style="padding: 1.5rem;">
                        <input type="hidden" name="id" id="deleteId">
                        <div style="background: linear-gradient(135deg, rgba(245, 158, 11, 0.1) 0%, rgba(217, 119, 6, 0.1) 100%); border-left: 4px solid #f59e0b; padding: 1rem; border-radius: 8px; margin-bottom: 1rem;">
                            <i class="bi bi-exclamation-triangle-fill" style="color: #f59e0b;"></i>
                            <strong style="color: #92400e;">Atencion!</strong> Esta accion no se puede deshacer.
                        </div>
                        <p>Seguro que desea eliminar el deposito <b id="deleteNombre"></b>?</p>
                    </div>
                    <div class="modal-footer" style="border: none; padding: 1rem 1.5rem;">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-danger">Si, eliminar</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Toast Success -->
    <div class="toast align-items-center text-bg-success border-0" id="toastOk" role="alert" style="position: fixed; top: 20px; right: 20px; z-index: 9999;">
        <div class="d-flex">
            <div class="toast-body">
                <i class="bi bi-check-circle"></i> Deposito eliminado correctamente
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
            body: 'id=' + encodeURIComponent(id) + '&ajax=1'
        })
        .then(res => res.json())
        .then(data => {
            if(data.ok) {
                document.getElementById('deposito-' + id).remove();
                
                // Actualizar contador
                const statNumber = document.querySelector('.stat-number');
                if (statNumber) {
                    const currentCount = parseInt(statNumber.textContent);
                    statNumber.textContent = Math.max(0, currentCount - 1);
                }
                
                // Mostrar mensaje de vacio si no quedan depositos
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
<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

$stmt = $pdo->query("SELECT * FROM marcas ORDER BY nombre");
$marcas = $stmt->fetchAll();
$totalMarcas = count($marcas);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Marcas - MultiStock Manager</title>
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
                    <i class="bi bi-bookmarks"></i>
                    Gestión de Marcas
                </h1>
                <p class="header-subtitle">Administrar marcas de productos en el sistema</p>
            </div>

            <!-- Content -->
            <div class="content-section">
                <!-- Stats Section -->
                <div class="stats-grid">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-bookmark-check"></i>
                        </div>
                        <div class="stat-number"><?= $totalMarcas ?></div>
                        <div class="stat-label">Marcas Registradas</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-plus-circle"></i>
                        </div>
                        <div class="stat-label" style="margin-top: 1rem;">
                            <a href="add.php" class="btn btn-success btn-lg">
                                <i class="bi bi-plus-circle"></i>
                                Nueva Marca
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Table Section -->
                <div class="section-header">
                    <i class="bi bi-list-ul"></i>
                    <h4>Lista de Marcas</h4>
                </div>

                <?php if ($totalMarcas === 0): ?>
                    <div class="alert alert-info">
                        <i class="bi bi-info-circle"></i>
                        No hay marcas registradas en el sistema. 
                        <a href="add.php" class="fw-bold">¡Crea la primera marca!</a>
                    </div>
                <?php else: ?>
                    <div class="table-container">
                        <table class="table" id="marcasTable">
                            <thead>
                                <tr>
                                    <th style="width: 80px;">
                                        <i class="bi bi-hash"></i> ID
                                    </th>
                                    <th>
                                        <i class="bi bi-tag"></i> Nombre
                                    </th>
                                    <th style="width: 150px;" class="text-center">
                                        <i class="bi bi-gear"></i> Acciones
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($marcas as $m): ?>
                                <tr data-id="<?= $m['id'] ?>">
                                    <td class="fw-bold text-primary">#<?= $m['id'] ?></td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="bi bi-bookmark-fill text-warning"></i>
                                            <span class="fw-bold"><?= htmlspecialchars($m['nombre'] ?? '') ?></span>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <div class="d-flex gap-2 justify-content-center">
                                            <a href="edit.php?id=<?= $m['id'] ?>" 
                                               class="btn btn-success" 
                                               style="padding: 0.5rem 0.75rem;"
                                               title="Editar marca">
                                                <i class="bi bi-pencil"></i>
                                            </a>
                                            <a href="#" 
                                               class="btn btn-danger btn-delete-marca"
                                               style="padding: 0.5rem 0.75rem;"
                                               data-id="<?= $m['id'] ?>"
                                               data-nombre="<?= htmlspecialchars($m['nombre'] ?? '') ?>"
                                               title="Eliminar marca">
                                               <i class="bi bi-trash"></i>
                                            </a>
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

    <!-- Modal de confirmación de borrado -->
    <div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="border-radius: 16px; border: none; overflow: hidden;">
                <form id="deleteForm">
                    <div class="modal-header" style="background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); color: white; border: none;">
                        <h5 class="modal-title" id="deleteModalLabel">
                            <i class="bi bi-exclamation-triangle"></i> Confirmar eliminación
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar" style="filter: invert(1);"></button>
                    </div>
                    <div class="modal-body" style="padding: 1.5rem;">
                        <div style="background: linear-gradient(135deg, rgba(245, 158, 11, 0.1) 0%, rgba(217, 119, 6, 0.1) 100%); border-left: 4px solid #f59e0b; padding: 1rem; border-radius: 8px; margin-bottom: 1rem;">
                            <i class="bi bi-exclamation-triangle-fill" style="color: #f59e0b;"></i>
                            <strong style="color: #92400e;">¡Atención!</strong> Esta acción no se puede deshacer.
                        </div>
                        ¿Seguro que deseas eliminar la marca <b id="modalMarcaNombre"></b>?
                    </div>
                    <div class="modal-footer" style="border: none; padding: 1rem 1.5rem;">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-danger">Sí, eliminar</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    let marcaIdAEliminar = null;
    let marcaRowAEliminar = null;

    document.querySelectorAll('.btn-delete-marca').forEach(btn => {
        btn.addEventListener('click', function(e){
            e.preventDefault();
            marcaIdAEliminar = this.getAttribute('data-id');
            marcaRowAEliminar = this.closest('tr');
            document.getElementById('modalMarcaNombre').textContent = this.getAttribute('data-nombre');
            new bootstrap.Modal(document.getElementById('deleteModal')).show();
        });
    });

    document.getElementById('deleteForm').addEventListener('submit', function(e){
        e.preventDefault();
        if (!marcaIdAEliminar) return;
        fetch('delete.php', {
            method: 'POST',
            headers: {'Content-Type':'application/x-www-form-urlencoded'},
            body: 'id='+encodeURIComponent(marcaIdAEliminar)
        }).then(r=>r.json()).then(data=>{
            if(data.ok){
                marcaRowAEliminar.remove();
                bootstrap.Modal.getInstance(document.getElementById('deleteModal')).hide();
                
                // Actualizar contador
                const statNumber = document.querySelector('.stat-number');
                if (statNumber) {
                    const currentCount = parseInt(statNumber.textContent);
                    statNumber.textContent = Math.max(0, currentCount - 1);
                }
                
                // Mostrar mensaje de vacío si no quedan marcas
                if (document.querySelectorAll('tbody tr').length === 0) {
                    location.reload();
                }
            } else {
                alert('Error al eliminar: '+(data.error||''));
            }
        });
    });
    </script>
</body>
</html>
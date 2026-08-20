<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

// Traer lugares y el nombre del depósito
$stmt = $pdo->query("
    SELECT l.*, d.nombre AS deposito_nombre 
    FROM lugares l 
    LEFT JOIN depositos d ON l.deposito_id = d.id
    ORDER BY d.nombre, l.codigo
");
$lugares = $stmt->fetchAll();
$totalLugares = count($lugares);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Lugares - MultiStock Manager</title>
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
                    <i class="bi bi-geo-alt"></i>
                    Gestión de Lugares
                </h1>
                <p class="header-subtitle">Administrar ubicaciones dentro de los depósitos</p>
            </div>

            <!-- Content -->
            <div class="content-section">
                <!-- Stats Section -->
                <div class="stats-grid">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <i class="bi bi-geo-alt-fill"></i>
                        </div>
                        <div class="stat-number"><?= $totalLugares ?></div>
                        <div class="stat-label">Lugares Registrados</div>
                    </div>
                    <div class="stat-card d-flex flex-column justify-content-center align-items-center gap-2">
                        <div>
                            <a href="add.php" class="btn btn-success btn-lg">
                                <i class="bi bi-plus-circle"></i>
                                Nuevo Lugar
                            </a>
                        </div>
                        <div>
                            <button type="button" id="printSelectedBtn" class="btn btn-info btn-lg" disabled>
                                <i class="bi bi-printer"></i> Imprimir (<span id="selectedCount">0</span>)
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Table Section -->
                <div class="section-header">
                    <i class="bi bi-list-ul"></i>
                    <h4>Lista de Lugares en Depósitos</h4>
                </div>

                <?php if ($totalLugares === 0): ?>
                    <div class="alert alert-info">
                        <i class="bi bi-info-circle"></i>
                        No hay lugares registrados en el sistema. 
                        <a href="add.php" class="fw-bold">¡Crea el primer lugar!</a>
                    </div>
                <?php else: ?>
                    <div class="table-container">
                        <table class="table" id="lugaresTable">
                            <thead>
                                <tr>
                                    <th style="width: 20px;">
                                        <input class="form-check-input" type="checkbox" id="selectAllCheckbox" title="Seleccionar todo">
                                    </th>
                                    <th style="width: 80px;">
                                        <i class="bi bi-hash"></i> ID
                                    </th>
                                    <th>
                                        <i class="bi bi-building"></i> Depósito
                                    </th>
                                    <th>
                                        <i class="bi bi-upc-scan"></i> Código
                                    </th>
                                    <th>
                                        <i class="bi bi-card-text"></i> Descripción
                                    </th>
                                    <th style="width: 150px;" class="text-center">
                                        <i class="bi bi-gear"></i> Acciones
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($lugares as $l): ?>
                                <tr>
                                    <td>
                                        <input class="form-check-input item-checkbox" type="checkbox" value="<?= $l['id'] ?>">
                                    </td>
                                    <td class="fw-bold text-primary">#<?= $l['id'] ?></td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="bi bi-building-fill text-primary"></i>
                                            <span class="fw-bold"><?= htmlspecialchars($l['deposito_nombre'] ?? '') ?></span>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="bi bi-qr-code text-secondary"></i>
                                            <span><?= htmlspecialchars($l['codigo'] ?? '') ?: '<em class="text-muted">Sin código</em>' ?></span>
                                        </div>
                                    </td>
                                    <td>
                                        <?= htmlspecialchars($l['descripcion'] ?? '') ?: '<em class="text-muted">Sin descripción</em>' ?>
                                    </td>
                                    <td class="text-center">
                                        <div class="d-flex gap-2 justify-content-center">
                                            <a href="edit.php?id=<?= $l['id'] ?>" 
                                               class="btn btn-success" 
                                               style="padding: 0.5rem 0.75rem;"
                                               title="Editar lugar">
                                                <i class="bi bi-pencil"></i>
                                            </a>
                                            <a href="../reportes/etiqueta_pdf.php?tipo=lugar&id=<?= $l['id'] ?>"
                                               target="_blank"
                                               class="btn btn-secondary"
                                               style="padding: 0.5rem 0.75rem;"
                                               title="Imprimir etiqueta">
                                                <i class="bi bi-printer"></i>
                                            </a>
                                            <a href="#" 
                                               class="btn btn-danger btn-delete-lugar"
                                               style="padding: 0.5rem 0.75rem;"
                                               data-id="<?= $l['id'] ?>"
                                               data-desc="<?= htmlspecialchars(($l['deposito_nombre'] ?? '').' / '.($l['codigo'] ?? '')) ?>"
                                               title="Eliminar lugar">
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
                        ¿Seguro que deseas eliminar el lugar <b id="modalLugarDesc"></b>?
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
    let lugarIdAEliminar = null;
    let lugarRowAEliminar = null;

    document.querySelectorAll('.btn-delete-lugar').forEach(btn => {
        btn.addEventListener('click', function(e){
            e.preventDefault();
            lugarIdAEliminar = this.getAttribute('data-id');
            lugarRowAEliminar = this.closest('tr');
            document.getElementById('modalLugarDesc').textContent = this.getAttribute('data-desc');
            new bootstrap.Modal(document.getElementById('deleteModal')).show();
        });
    });

    document.getElementById('deleteForm').addEventListener('submit', function(e){
        e.preventDefault();
        if (!lugarIdAEliminar) return;
        fetch('delete.php', {
            method: 'POST',
            headers: {'Content-Type':'application/x-www-form-urlencoded'},
            body: 'id='+encodeURIComponent(lugarIdAEliminar)
        }).then(r=>r.json()).then(data=>{
            if(data.ok){
                lugarRowAEliminar.remove();
                bootstrap.Modal.getInstance(document.getElementById('deleteModal')).hide();
                
                // Actualizar contador
                const statNumber = document.querySelector('.stat-number');
                if (statNumber) {
                    const currentCount = parseInt(statNumber.textContent);
                    statNumber.textContent = Math.max(0, currentCount - 1);
                }
                
                // Mostrar mensaje de vacío si no quedan lugares
                if (document.querySelectorAll('tbody tr').length === 0) {
                    location.reload();
                }
            } else {
                alert('Error al eliminar: '+(data.error||''));
            }
        });
    });

    // --- Lógica para selección múltiple ---
    const selectAllCheckbox = document.getElementById('selectAllCheckbox');
    const itemCheckboxes = document.querySelectorAll('.item-checkbox');
    const printSelectedBtn = document.getElementById('printSelectedBtn');
    const selectedCountSpan = document.getElementById('selectedCount');

    function updatePrintButtonState() {
        const selectedCheckboxes = document.querySelectorAll('.item-checkbox:checked');
        const count = selectedCheckboxes.length;
        selectedCountSpan.textContent = count;
        printSelectedBtn.disabled = count === 0;
    }

    if (selectAllCheckbox) {
        selectAllCheckbox.addEventListener('change', function() {
            itemCheckboxes.forEach(checkbox => {
                checkbox.checked = this.checked;
            });
            updatePrintButtonState();
        });
    }

    itemCheckboxes.forEach(checkbox => {
        checkbox.addEventListener('change', function() {
            if (selectAllCheckbox) {
                if (!this.checked) {
                    selectAllCheckbox.checked = false;
                } else {
                    const allChecked = Array.from(itemCheckboxes).every(cb => cb.checked);
                    selectAllCheckbox.checked = allChecked;
                }
            }
            updatePrintButtonState();
        });
    });

    printSelectedBtn.addEventListener('click', function() {
        const selectedIds = Array.from(document.querySelectorAll('.item-checkbox:checked')).map(cb => cb.value);
        if (selectedIds.length > 0) {
            const url = `../reportes/etiqueta_pdf.php?tipo=lugar&ids=${selectedIds.join(',')}`;
            window.open(url, '_blank');
        }
    });
    </script>
</body>
</html>
<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/paginacion.php';
require_once __DIR__.'/../includes/lotes_helpers.php';
require_login();
asegurar_esquema_lotes($pdo);

// Obtener terceros con información de cliente
$q = trim($_GET['q'] ?? '');
$where_sql = '';
$params = [];
if ($q !== '') {
    $like = "%{$q}%";
    $where_sql = "WHERE (t.nombre LIKE ? OR t.apellido LIKE ? OR c.razon_social LIKE ? OR t.direccion LIKE ? OR t.localidad LIKE ?)";
    $params = [$like, $like, $like, $like, $like];
}
$pag = paginar_query(
    $pdo,
    "SELECT t.*, c.razon_social as cliente_nombre",
    "FROM terceros t
    LEFT JOIN clientes c ON t.cliente_id = c.id
    {$where_sql}
    ORDER BY t.nombre, t.apellido",
    $params,
    20
);
?>
<!DOCTYPE html>
<html>
<head>
    <title>Gestión de Terceros - MultiStock Pro</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body { 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
        }

        /* Navbar moderna */
        .navbar-modern {
            background: rgba(255, 255, 255, 0.95) !important;
            backdrop-filter: blur(10px);
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
            box-shadow: 0 8px 32px rgba(0, 0, 0, 0.1);
        }

        .navbar-brand {
            color: #667eea !important;
            font-weight: 700;
            font-size: 1.5rem;
        }

        .nav-link {
            color: #4a5568 !important;
            font-weight: 500;
            transition: all 0.3s ease;
            border-radius: 8px;
            margin: 0 4px;
            padding: 8px 16px !important;
        }

        .nav-link:hover, .nav-link.active {
            background: linear-gradient(135deg, #667eea, #764ba2);
            color: white !important;
            transform: translateY(-2px);
        }

        /* Header principal */
        .page-header {
            background: white;
            border-radius: 20px;
            padding: 2rem;
            margin-bottom: 2rem;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .page-title {
            font-size: 2.5rem;
            font-weight: 700;
            background: linear-gradient(135deg, #667eea, #764ba2);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .btn-add-tercero {
            background: linear-gradient(135deg, #48bb78, #38a169);
            border: none;
            border-radius: 12px;
            color: white;
            padding: 12px 24px;
            font-weight: 600;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
        }

        .btn-add-tercero:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(72, 187, 120, 0.4);
            color: white;
        }

        /* Contenedor de tabla moderna */
        .table-container {
            background: white;
            border-radius: 20px;
            padding: 0;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            overflow: hidden;
        }

        .table-header {
            background: linear-gradient(135deg, #667eea, #764ba2);
            color: white;
            padding: 1.5rem 2rem;
            margin: 0;
            font-size: 1.2rem;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        /* Tabla moderna */
        .modern-table {
            margin: 0;
            border: none;
        }

        .modern-table thead th {
            background: linear-gradient(135deg, #f8fafc, #e2e8f0);
            border: none;
            padding: 1rem;
            font-weight: 600;
            color: #4a5568;
            text-transform: uppercase;
            font-size: 0.85rem;
            letter-spacing: 0.5px;
        }

        .modern-table tbody tr {
            border: none;
            transition: all 0.3s ease;
            cursor: pointer;
        }

        .modern-table tbody tr:hover {
            background: linear-gradient(135deg, rgba(102, 126, 234, 0.05), rgba(118, 75, 162, 0.05));
            transform: translateX(5px);
        }

        .modern-table tbody td {
            border: none;
            padding: 1rem;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
        }

        /* Botones de acción */
        .action-buttons {
            display: flex;
            gap: 8px;
        }

        .btn-edit {
            background: linear-gradient(135deg, #667eea, #764ba2);
            border: none;
            border-radius: 8px;
            color: white;
            padding: 8px 12px;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .btn-edit:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(102, 126, 234, 0.4);
            color: white;
        }

        .btn-delete {
            background: linear-gradient(135deg, #f56565, #e53e3e);
            border: none;
            border-radius: 8px;
            color: white;
            padding: 8px 12px;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .btn-delete:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(245, 101, 101, 0.4);
            color: white;
        }

        /* Badge de cliente */
        .client-badge {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.85rem;
            font-weight: 600;
            background: linear-gradient(135deg, #4299e1, #3182ce);
            color: white;
        }

        /* Botón volver */
        .btn-back {
            background: rgba(255, 255, 255, 0.2);
            border: 2px solid rgba(255, 255, 255, 0.3);
            border-radius: 12px;
            color: white;
            padding: 12px 24px;
            font-weight: 600;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            backdrop-filter: blur(10px);
        }

        .btn-back:hover {
            background: rgba(255, 255, 255, 0.3);
            transform: translateY(-2px);
            color: white;
        }

        /* Modal moderno */
        .modal-modern .modal-content {
            border: none;
            border-radius: 20px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.2);
        }

        .modal-modern .modal-header {
            background: linear-gradient(135deg, #f56565, #e53e3e);
            color: white;
            border: none;
            border-radius: 20px 20px 0 0;
            padding: 1.5rem 2rem;
        }

        .modal-modern .modal-title {
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .modal-modern .btn-close {
            filter: invert(1);
        }

        .modal-modern .modal-body {
            padding: 2rem;
        }

        .modal-modern .modal-footer {
            border: none;
            padding: 1rem 2rem 2rem 2rem;
        }

        .btn-confirm-delete {
            background: linear-gradient(135deg, #f56565, #e53e3e);
            border: none;
            border-radius: 10px;
            color: white;
            padding: 10px 20px;
            font-weight: 600;
        }

        .btn-cancel {
            background: #e2e8f0;
            border: none;
            border-radius: 10px;
            color: #4a5568;
            padding: 10px 20px;
            font-weight: 600;
        }

        /* Toast moderno */
        .toast-modern {
            border: none;
            border-radius: 16px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2);
        }

        .toast-success {
            background: linear-gradient(135deg, #48bb78, #38a169);
            color: white;
        }

        .toast-error {
            background: linear-gradient(135deg, #f56565, #e53e3e);
            color: white;
        }

        /* Responsive */
        @media (max-width: 768px) {
            .page-header {
                padding: 1.5rem;
            }
            
            .page-title {
                font-size: 2rem;
                flex-direction: column;
                text-align: center;
                gap: 1rem;
            }
            
            .modern-table {
                font-size: 0.9rem;
            }
            
            .modern-table thead th,
            .modern-table tbody td {
                padding: 0.75rem 0.5rem;
            }
        }

        /* Animaciones */
        .fade-in {
            animation: fadeIn 0.8s ease-out;
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(30px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .slide-up {
            animation: slideUp 0.6s ease-out;
        }

        @keyframes slideUp {
            from {
                opacity: 0;
                transform: translateY(50px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* Tabla responsive mejorada */
        .table-responsive {
            border-radius: 0 0 20px 20px;
            max-height: 70vh;
        }

        /* Scrollbar personalizada */
        .table-responsive::-webkit-scrollbar {
            width: 8px;
            height: 8px;
        }

        .table-responsive::-webkit-scrollbar-track {
            background: #f1f5f9;
        }

        .table-responsive::-webkit-scrollbar-thumb {
            background: linear-gradient(135deg, #667eea, #764ba2);
            border-radius: 4px;
        }

        .table-responsive::-webkit-scrollbar-thumb:hover {
            background: linear-gradient(135deg, #5a67d8, #6b46c1);
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'maestros'); ?>

<!-- Menú principal superior -->


<div class="container-fluid" style="max-width:1600px; padding: 0 2rem;">
    <!-- Header de la página -->
    <div class="page-header fade-in">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <h1 class="page-title">
                <i class="bi bi-person-badge-fill"></i>
                Gestión de Terceros
            </h1>
            <a href="add.php" class="btn-add-tercero">
                <i class="bi bi-person-plus-fill"></i> 
                Nuevo Tercero
            </a>
        </div>
        <div class="mt-3">
            <p class="text-muted mb-0">
                <i class="bi bi-info-circle me-2"></i>
                Total de terceros registrados: <strong><?= $pag['total'] ?></strong>
            </p>
        </div>
    </div>

    <!-- Contenedor de tabla -->
    <div class="table-container slide-up">
        <div class="table-header">
            <i class="bi bi-table"></i>
            Lista de Terceros
        </div>
        
        <div class="px-3 pt-3">
            <form method="get" class="d-flex gap-2">
                <input type="text" name="q" value="<?= htmlspecialchars($_GET['q'] ?? '') ?>" class="form-control" placeholder="Buscar tercero...">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-search me-1"></i> Buscar
                </button>
                <?php if (($_GET['q'] ?? '') !== ''): ?>
                    <a href="list.php" class="btn btn-outline-secondary">Limpiar</a>
                <?php endif; ?>
            </form>
        </div>

        <div class="table-responsive">
            <table class="table modern-table align-middle" id="tablaTerceros">
                <thead>
                    <tr>
                        <th>ID/Doc</th>
                        <th>Nombre Completo</th>
                        <th>Dirección / Localidad</th>
                        <th>Email</th>
                        <th>Celular</th>
                        <th>Cliente Asociado</th>
                        <th>Fecha Registro</th>
                        <th style="text-align: center;">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($pag['datos'] as $t): ?>
                    <tr id="tercero-<?= htmlspecialchars($t['id']) ?>"
                        class="clickable-row">
                        <td>
                            <span class="badge bg-primary"><?= htmlspecialchars($t['id']) ?></span>
                        </td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <div class="avatar-placeholder bg-success text-white rounded-circle d-flex align-items-center justify-content-center" 
                                     style="width: 32px; height: 32px; font-size: 0.8rem; font-weight: bold;">
                                    <?= strtoupper(substr(htmlspecialchars($t['nombre']), 0, 1) . substr(htmlspecialchars($t['apellido']), 0, 1)) ?>
                                </div>
                                <strong><?= htmlspecialchars($t['nombre'] . ' ' . $t['apellido']) ?></strong>
                            </div>
                        </td>
                        <td>
                            <?php if (!empty($t['direccion']) || !empty($t['localidad'])): ?>
                                <div class="small"><?= htmlspecialchars($t['direccion'] ?? '') ?></div>
                                <?php if (!empty($t['localidad'])): ?>
                                    <small class="text-muted"><i class="bi bi-geo-alt me-1"></i><?= htmlspecialchars($t['localidad']) ?></small>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($t['email'])): ?>
                                <a href="mailto:<?= htmlspecialchars($t['email']) ?>" class="text-decoration-none">
                                    <i class="bi bi-envelope me-1"></i><?= htmlspecialchars($t['email']) ?>
                                </a>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($t['celular'])): ?>
                                <a href="tel:<?= htmlspecialchars($t['celular']) ?>" class="text-decoration-none">
                                    <i class="bi bi-telephone me-1"></i><?= htmlspecialchars($t['celular']) ?>
                                </a>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="client-badge">
                                <?= htmlspecialchars($t['cliente_nombre'] ?? 'Sin asignar') ?>
                            </span>
                        </td>
                        <td>
                            <?php if (!empty($t['created_at'])): ?>
                                <i class="bi bi-calendar me-1"></i>
                                <?= date('d/m/Y', strtotime($t['created_at'])) ?>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align: center;">
                            <div class="action-buttons">
                                <a href="edit.php?id=<?= urlencode($t['id']) ?>" 
                                   class="btn btn-edit btn-sm" 
                                   onclick="event.stopPropagation();"
                                   title="Editar tercero">
                                    <i class="bi bi-pencil-square"></i>
                                </a>
                                <button class="btn btn-delete btn-sm btn-delete-action"
                                        data-id="<?= htmlspecialchars($t['id']) ?>" 
                                        data-nombre="<?= htmlspecialchars($t['nombre'] . ' ' . $t['apellido']) ?>"
                                        onclick="event.stopPropagation();"
                                        title="Eliminar tercero">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php render_paginacion($pag); ?>
    </div>
</div>

<!-- Modal de confirmación de eliminación -->
<div class="modal fade modal-modern" id="modalDelete" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="bi bi-exclamation-triangle"></i>
                    Confirmar Eliminación
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="mb-3">¿Estás seguro de que deseas eliminar el tercero?</p>
                <div class="alert alert-warning">
                    <strong id="deleteNombre"></strong>
                </div>
                <p class="text-muted mb-0">Esta acción no se puede deshacer.</p>
            </div>
            <div class="modal-footer">
                <form id="formDelete">
                    <input type="hidden" id="deleteId" name="id">
                    <button type="button" class="btn btn-cancel me-2" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-confirm-delete">
                        <i class="bi bi-trash me-1"></i>Eliminar
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Toasts -->
<div class="toast-container position-fixed top-0 end-0 p-3">
    <div id="toastOk" class="toast toast-modern toast-success" role="alert">
        <div class="toast-body d-flex align-items-center">
            <i class="bi bi-check-circle-fill me-2"></i>
            Tercero eliminado correctamente
        </div>
    </div>
    <div id="toastErr" class="toast toast-modern toast-error" role="alert">
        <div class="toast-body d-flex align-items-center">
            <i class="bi bi-exclamation-circle-fill me-2"></i>
            Error al eliminar el tercero
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Animaciones de entrada
document.addEventListener('DOMContentLoaded', function() {
    // Efecto de aparición progresiva para las filas
    const rows = document.querySelectorAll('.clickable-row');
    rows.forEach((row, index) => {
        row.style.opacity = '0';
        row.style.transform = 'translateX(-20px)';
        setTimeout(() => {
            row.style.transition = 'all 0.3s ease';
            row.style.opacity = '1';
            row.style.transform = 'translateX(0)';
        }, index * 50);
    });
});

// Modal y eliminación
let deleteModal = new bootstrap.Modal(document.getElementById('modalDelete'));
let idDelete = null;

document.querySelectorAll('.btn-delete-action').forEach(btn => {
    btn.addEventListener('click', function(e) {
        e.stopPropagation();
        idDelete = this.dataset.id;
        document.getElementById('deleteId').value = idDelete;
        document.getElementById('deleteNombre').innerText = this.dataset.nombre;
        deleteModal.show();
    });
});

document.getElementById('formDelete').addEventListener('submit', function(e) {
    e.preventDefault();
    const id = document.getElementById('deleteId').value;
    
    // Animación de eliminación
    const row = document.getElementById('tercero-' + id);
    row.style.transition = 'all 0.3s ease';
    row.style.opacity = '0.5';
    row.style.transform = 'translateX(-100px)';
    
    fetch('delete.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'id=' + encodeURIComponent(id) + '&ajax=1'
    })
    .then(res => res.json())
    .then(data => {
        if(data.ok) {
            setTimeout(() => {
                row.remove();
            }, 300);
            showToast('ok');
        } else {
            // Restaurar fila si hay error
            row.style.opacity = '1';
            row.style.transform = 'translateX(0)';
            showToast('err');
        }
        deleteModal.hide();
    })
    .catch(() => {
        // Restaurar fila si hay error
        row.style.opacity = '1';
        row.style.transform = 'translateX(0)';
        showToast('err');
        deleteModal.hide();
    });
});

function showToast(type) {
    const el = document.getElementById(type === 'ok' ? 'toastOk' : 'toastErr');
    const toast = new bootstrap.Toast(el, {delay: 3000});
    toast.show();
}

// Efectos hover mejorados
document.querySelectorAll('.clickable-row').forEach(row => {
    row.addEventListener('mouseenter', function() {
        this.style.transform = 'translateX(5px)';
        this.style.boxShadow = '0 5px 15px rgba(102, 126, 234, 0.1)';
    });
    
    row.addEventListener('mouseleave', function() {
        this.style.transform = 'translateX(0)';
        this.style.boxShadow = 'none';
    });
});
</script>
</body>
</html>
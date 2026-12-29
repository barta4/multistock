<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/paginacion.php';
require_login();

$q = trim($_GET['q'] ?? '');
$where_sql = '';
$params = [];
if ($q !== '') {
    $like = "%{$q}%";
    $where_sql = "WHERE (p.descripcion LIKE ? OR p.codigo LIKE ? OR p.unidad LIKE ? OR cl.razon_social LIKE ? OR m.nombre LIKE ? OR c.nombre LIKE ?)";
    $params = [$like, $like, $like, $like, $like, $like];
}

$sql_select = "SELECT p.*, c.nombre AS categoria_nombre, m.nombre AS marca_nombre, cl.razon_social AS cliente_nombre";
$sql_from_where = "FROM productos p
    LEFT JOIN categorias c ON p.categoria_id = c.id
    LEFT JOIN marcas m ON p.marca_id = m.id
    LEFT JOIN clientes cl ON p.cliente_id = cl.id
    {$where_sql}
    ORDER BY p.id DESC";
$pag = paginar_query($pdo, $sql_select, $sql_from_where, $params, 20);

// Estadísticas agregadas sin paginación (respetan el filtro q)
$stmt_stats = $pdo->prepare("
    SELECT COUNT(*) AS total_productos,
        COUNT(DISTINCT p.cliente_id) AS total_clientes,
        COUNT(c.nombre) AS con_categoria,
        COALESCE(SUM(p.precio), 0) AS valor_total
    FROM productos p
    LEFT JOIN categorias c ON p.categoria_id = c.id
    LEFT JOIN marcas m ON p.marca_id = m.id
    LEFT JOIN clientes cl ON p.cliente_id = cl.id
    {$where_sql}
");
$stmt_stats->execute($params);
$stats = $stmt_stats->fetch();

// Función para formatear decimales - máximo 3 decimales, eliminar ceros innecesarios
function formatDecimal($number, $decimals = 3) {
    if ($number === null || $number === '') return '-';
    $formatted = number_format($number, $decimals, '.', '');
    // Eliminar ceros innecesarios al final
    $formatted = rtrim($formatted, '0');
    $formatted = rtrim($formatted, '.');
    return $formatted === '' ? '0' : $formatted;
}

// Función para formatear precio
function formatPrice($price) {
    return '$' . number_format($price ?? 0, 2, '.', ',');
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Productos</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        body { 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); 
            min-height: 100vh;
            padding: 20px 0;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        .container {
            background: rgba(255, 255, 255, 0.95);
            border-radius: 20px;
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.1);
            padding: 30px;
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }
        .table-container {
            background: white;
            border-radius: 15px;
            overflow: hidden;
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.1);
        }
        .table thead { 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: #fff; 
        }
        .table thead th {
            border: none;
            padding: 15px 8px;
            font-weight: 600;
            font-size: 0.85rem;
            text-align: center;
            white-space: nowrap;
        }
        .table tbody td {
            padding: 10px 8px;
            border-bottom: 1px solid #f0f0f0;
            font-size: 0.9rem;
            vertical-align: middle;
        }
        .table tbody tr:hover {
            background-color: #f8f9ff;
        }
        .btn { 
            font-size: 0.85rem;
            border-radius: 8px;
            font-weight: 500;
        }
        .btn-nuevo {
            background: linear-gradient(135deg, #4CAF50, #45a049);
            border: none;
            color: white;
            padding: 12px 24px;
            border-radius: 12px;
            box-shadow: 0 4px 15px rgba(76, 175, 80, 0.3);
            font-weight: 600;
        }
        .btn-nuevo:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(76, 175, 80, 0.4);
            color: white;
        }
        .btn-action {
            width: 32px;
            height: 32px;
            padding: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin: 0 2px;
            border-radius: 6px;
            border: 1px solid;
        }
        .page-title {
            color: #333;
            font-weight: 700;
            margin-bottom: 25px;
            text-shadow: 1px 1px 2px rgba(0,0,0,0.1);
        }
        .price-tag {
            color: #667eea;
            font-weight: 600;
            font-family: 'Courier New', monospace;
        }
        .modal-header {
            background: linear-gradient(135deg, #ff6b6b, #ee5a52);
            color: white;
            border-radius: 15px 15px 0 0;
        }
        .modal-content {
            border-radius: 15px;
            border: none;
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.2);
        }
        .btn-volver {
            background: linear-gradient(135deg, #6c757d, #5a6268);
            border: none;
            color: white;
            padding: 10px 20px;
            border-radius: 10px;
            font-weight: 600;
        }
        .btn-volver:hover {
            color: white;
            transform: translateY(-1px);
        }
        .codigo-badge {
            background: #f8f9fa;
            color: #495057;
            font-family: 'Courier New', monospace;
            font-size: 0.8rem;
            padding: 4px 8px;
            border-radius: 6px;
            border: 1px solid #dee2e6;
        }
        .cliente-badge {
            background: linear-gradient(135deg, #17a2b8, #138496);
            color: white;
            font-size: 0.75rem;
            padding: 4px 8px;
            border-radius: 8px;
            font-weight: 500;
        }
        .metric-value {
            font-family: 'Courier New', monospace;
            font-weight: 600;
            color: #495057;
        }
        .metric-unit {
            font-size: 0.75rem;
            color: #6c757d;
            font-weight: normal;
        }
        .search-container {
            position: relative;
            margin-bottom: 20px;
        }
        .search-input {
            border-radius: 12px;
            border: 2px solid #e2e8f0;
            padding: 12px 45px 12px 15px;
            font-size: 0.95rem;
            transition: all 0.3s ease;
        }
        .search-input:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.15);
        }
        .search-icon {
            position: absolute;
            right: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #6c757d;
        }
        .stats-cards {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 25px;
        }
        .stat-card {
            background: rgba(255, 255, 255, 0.9);
            border-radius: 12px;
            padding: 20px;
            text-align: center;
            border: 1px solid rgba(255, 255, 255, 0.3);
        }
        .stat-number {
            font-size: 2rem;
            font-weight: 700;
            color: #667eea;
        }
        .stat-label {
            color: #6c757d;
            font-size: 0.9rem;
            margin-top: 5px;
        }
        @media (max-width: 768px) {
            .container {
                padding: 15px;
                margin: 10px;
            }
            .table-responsive {
                font-size: 0.8rem;
            }
            .btn-nuevo {
                padding: 8px 16px;
                font-size: 0.8rem;
            }
            .table thead th,
            .table tbody td {
                padding: 8px 4px;
                font-size: 0.75rem;
            }
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/navbar.php'; render_navbar($pdo, 'maestros'); ?>

<div class="container my-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="page-title">
            <i class="bi bi-bag me-2"></i>Productos
            <small class="text-muted fs-6">(<?= $pag['total'] ?> productos)</small>
        </h2>
        <div>
            <button type="button" id="printSelectedBtn" class="btn btn-info" disabled>
                <i class="bi bi-printer me-2"></i> Imprimir Selección (<span id="selectedCount">0</span>)
            </button>
            <a href="add.php" class="btn btn-nuevo">
                <i class="bi bi-plus-circle me-2"></i> Agregar Nuevo Producto
            </a>
        </div>
    </div>

    <!-- Estadísticas rápidas -->
    <div class="stats-cards">
        <div class="stat-card">
            <div class="stat-number"><?= $stats['total_productos'] ?></div>
            <div class="stat-label">Total Productos</div>
        </div>
        <div class="stat-card">
            <div class="stat-number"><?= $stats['total_clientes'] ?></div>
            <div class="stat-label">Clientes</div>
        </div>
        <div class="stat-card">
            <div class="stat-number"><?= $stats['con_categoria'] ?></div>
            <div class="stat-label">Con Categoría</div>
        </div>
        <div class="stat-card">
            <div class="stat-number"><?= formatPrice($stats['valor_total']) ?></div>
            <div class="stat-label">Valor Total</div>
        </div>
    </div>

    <!-- Buscador -->
    <form method="get" class="search-container">
        <input type="text" id="searchInput" name="q" value="<?= htmlspecialchars($_GET['q'] ?? '') ?>" class="form-control search-input" placeholder="Buscar productos por nombre, código, cliente, marca...">
        <i class="bi bi-search search-icon"></i>
    </form>
    
    <div class="table-container">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" id="productosTable">
                <thead>
                    <tr>
                        <th style="width: 20px;">
                            <input class="form-check-input" type="checkbox" id="selectAllCheckbox" title="Seleccionar todo">
                        </th>
                        <th>ID</th>
                        <th>Código</th>
                        <th>Producto</th>
                        <th>Cliente</th>
                        <th>Categoría</th>
                        <th>Marca</th>
                        <th>Modelo</th>
                        <th>Volumen<br><small class="text-muted">(m³)</small></th>
                        <th>Peso<br><small class="text-muted">(kg)</small></th>
                        <th>Empaque</th>
                        <th>Stock Min.</th>
                        <th>Precio</th>
                        <th style="width:120px;">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($pag['datos'] as $p): ?>
                    <tr>
                        <td>
                            <input class="form-check-input item-checkbox" type="checkbox" 
                                   value="<?= $p['id'] ?>">
                        </td>
                        <td>
                            <span class="badge bg-primary"><?= $p['id'] ?></span>
                        </td>
                        <td>
                            <span class="codigo-badge"><?= htmlspecialchars($p['codigo'] ?? '') ?></span>
                        </td>
                        <td>
                            <div class="fw-bold text-dark"><?= htmlspecialchars($p['descripcion'] ?? '') ?></div>
                            <?php if (!empty($p['referencia_fabrica'])): ?>
                                <small class="text-muted">Ref: <?= htmlspecialchars($p['referencia_fabrica']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($p['cliente_nombre'])): ?>
                                <span class="cliente-badge"><?= htmlspecialchars($p['cliente_nombre']) ?></span>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="text-muted"><?= htmlspecialchars($p['categoria_nombre'] ?? '-') ?></span>
                        </td>
                        <td>
                            <span class="text-muted"><?= htmlspecialchars($p['marca_nombre'] ?? '-') ?></span>
                        </td>
                        <td>
                            <span class="text-muted"><?= htmlspecialchars($p['modelo'] ?? '-') ?></span>
                        </td>
                        <td class="text-center">
                            <?php if ($p['volumen']): ?>
                                <span class="metric-value"><?= formatDecimal($p['volumen']) ?></span>
                                <span class="metric-unit">m³</span>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <?php if ($p['peso_kg']): ?>
                                <span class="metric-value"><?= formatDecimal($p['peso_kg']) ?></span>
                                <span class="metric-unit">kg</span>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="text-muted"><?= htmlspecialchars($p['unidad'] ?? '-') ?></span>
                        </td>
                        <td class="text-center">
                            <span class="metric-value"><?= formatDecimal($p['stock_minimo'] ?? 0) ?></span>
                        </td>
                        <td class="text-end">
                            <span class="price-tag"><?= formatPrice($p['precio']) ?></span>
                        </td>
                        <td class="text-center">
                            <a href="edit.php?id=<?= $p['id'] ?>" 
                               class="btn btn-outline-primary btn-action" 
                               title="Editar producto">
                                <i class="bi bi-pencil"></i>
                            </a>
                            <a href="../reportes/etiqueta_pdf.php?tipo=producto&id=<?= $p['id'] ?>"
                               target="_blank"
                               class="btn btn-outline-secondary btn-action"
                               title="Imprimir etiqueta">
                                <i class="bi bi-printer"></i>
                            </a>
                            <button type="button"
                               class="btn btn-outline-danger btn-action btn-delete-producto"
                               data-id="<?= $p['id'] ?>"
                               data-desc="<?= htmlspecialchars($p['descripcion'] ?? '') ?>"
                               title="Eliminar producto">
                               <i class="bi bi-trash"></i>
                            </button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($pag['total'] === 0): ?>
                    <tr>
                        <td colspan="14" class="text-center text-muted py-5">
                            <i class="bi bi-inbox display-1 text-muted mb-3"></i>
                            <br><strong>No hay productos registrados</strong>
                            <br><small>Comienza agregando tu primer producto</small>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php render_paginacion($pag); ?>
    </div>
    
    <div class="mt-4 d-flex justify-content-end align-items-center">
        <div class="text-muted">
            <small>Última actualización: <?= date('d/m/Y H:i') ?></small>
        </div>
    </div>
</div>

<!-- Modal de confirmación de borrado -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header border-0">
        <h5 class="modal-title" id="deleteModalLabel">
            <i class="bi bi-exclamation-triangle me-2"></i> Confirmar eliminación
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
      </div>
      <div class="modal-body text-center py-4">
        <i class="bi bi-trash display-4 text-danger mb-3"></i>
        <p class="mb-2">¿Seguro que deseas eliminar el producto?</p>
        <p class="fw-bold text-danger mb-0" id="modalProdDesc"></p>
        <small class="text-muted">Esta acción no se puede deshacer</small>
      </div>
      <div class="modal-footer border-0 justify-content-center">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
            <i class="bi bi-x-circle me-2"></i>Cancelar
        </button>
        <button type="button" class="btn btn-danger" id="confirmDelete">
            <i class="bi bi-trash me-2"></i>Sí, eliminar
        </button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
let prodIdAEliminar = null;
let prodRowAEliminar = null;
let modalInstance = null;

// Funcionalidad de búsqueda
document.getElementById('searchInput').addEventListener('input', function() {
    const searchTerm = this.value.toLowerCase();
    const rows = document.querySelectorAll('#productosTable tbody tr');
    
    rows.forEach(row => {
        if (row.cells.length <= 2) return; // Skip empty state row
        
        const searchableText = [
            row.cells[1].textContent, // código
            row.cells[2].textContent, // producto
            row.cells[3].textContent, // cliente
            row.cells[4].textContent, // categoría
            row.cells[5].textContent, // marca
            row.cells[6].textContent  // modelo
        ].join(' ').toLowerCase();
        
        if (searchableText.includes(searchTerm)) {
            row.style.display = '';
        } else {
            row.style.display = 'none';
        }
    });
    
    // Actualizar contador de productos visibles
    const visibleRows = document.querySelectorAll('#productosTable tbody tr[style=""]').length;
    const totalRows = document.querySelectorAll('#productosTable tbody tr').length - 1; // -1 por la fila de "no hay productos"
    
    if (searchTerm && visibleRows === 0 && totalRows > 0) {
        showNoResultsMessage();
    } else {
        hideNoResultsMessage();
    }
});

function showNoResultsMessage() {
    const existingMessage = document.getElementById('noResultsRow');
    if (existingMessage) return;
    
    const tbody = document.querySelector('#productosTable tbody');
    const noResultsRow = document.createElement('tr');
    noResultsRow.id = 'noResultsRow';
    noResultsRow.innerHTML = `
        <td colspan="14" class="text-center text-muted py-4">
            <i class="bi bi-search display-4 text-muted mb-2"></i>
            <br><strong>No se encontraron productos</strong>
            <br><small>Intenta con otros términos de búsqueda</small>
        </td>
    `;
    tbody.appendChild(noResultsRow);
}

function hideNoResultsMessage() {
    const existingMessage = document.getElementById('noResultsRow');
    if (existingMessage) {
        existingMessage.remove();
    }
}

// Funcionalidad de eliminación
document.querySelectorAll('.btn-delete-producto').forEach(btn => {
    btn.addEventListener('click', function(e){
        e.preventDefault();
        prodIdAEliminar = this.getAttribute('data-id');
        prodRowAEliminar = this.closest('tr');
        document.getElementById('modalProdDesc').textContent = this.getAttribute('data-desc');
        modalInstance = new bootstrap.Modal(document.getElementById('deleteModal'));
        modalInstance.show();
    });
});

document.getElementById('confirmDelete').addEventListener('click', function(){
    if (!prodIdAEliminar) return;
    
    // Deshabilitar botón mientras se procesa
    this.disabled = true;
    this.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Eliminando...';
    
    fetch('delete.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-Requested-With': 'XMLHttpRequest'
        },
        body: 'id=' + encodeURIComponent(prodIdAEliminar) + '&ajax=1'
    })
    .then(response => {
        if (!response.ok) {
            throw new Error('Error en la respuesta del servidor');
        }
        return response.json();
    })
    .then(data => {
        if(data.success || data.ok) {
            // Animación de eliminación
            prodRowAEliminar.style.transition = 'all 0.3s ease';
            prodRowAEliminar.style.opacity = '0';
            prodRowAEliminar.style.transform = 'translateX(-20px)';
            
            setTimeout(() => {
                prodRowAEliminar.remove();
                modalInstance.hide();
                
                // Actualizar contador en el título
                const currentCount = document.querySelectorAll('#productosTable tbody tr').length;
                document.querySelector('.page-title small').textContent = `(${currentCount - 1} productos)`;
                
                // Mostrar mensaje de éxito
                showToast('Producto eliminado correctamente', 'success');
                
                // Actualizar estadísticas
                updateStats();
            }, 300);
        } else {
            throw new Error(data.error || data.message || 'Error desconocido');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showToast('Error al eliminar el producto: ' + error.message, 'error');
        
        // Restaurar botón
        document.getElementById('confirmDelete').disabled = false;
        document.getElementById('confirmDelete').innerHTML = '<i class="bi bi-trash me-2"></i>Sí, eliminar';
    });
});

// Función para actualizar estadísticas
function updateStats() {
    const rows = document.querySelectorAll('#productosTable tbody tr');
    const validRows = Array.from(rows).filter(row => row.cells.length > 1);
    
    // Actualizar contador total
    document.querySelector('.stat-number').textContent = validRows.length;
}

// Función para mostrar notificaciones toast
function showToast(message, type = 'info') {
    const toastContainer = document.getElementById('toastContainer') || createToastContainer();
    
    const toast = document.createElement('div');
    toast.className = `toast align-items-center text-white bg-${type === 'success' ? 'success' : 'danger'} border-0`;
    toast.setAttribute('role', 'alert');
    toast.innerHTML = `
        <div class="d-flex">
            <div class="toast-body">
                <i class="bi bi-${type === 'success' ? 'check-circle' : 'exclamation-circle'} me-2"></i>
                ${message}
            </div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
        </div>
    `;
    
    toastContainer.appendChild(toast);
    
    const bsToast = new bootstrap.Toast(toast, { delay: 4000 });
    bsToast.show();
    
    toast.addEventListener('hidden.bs.toast', () => {
        toast.remove();
    });
}

function createToastContainer() {
    const container = document.createElement('div');
    container.id = 'toastContainer';
    container.className = 'toast-container position-fixed top-0 end-0 p-3';
    container.style.zIndex = '9999';
    document.body.appendChild(container);
    return container;
}

// Limpiar variables cuando se cierre el modal
document.getElementById('deleteModal').addEventListener('hidden.bs.modal', function() {
    prodIdAEliminar = null;
    prodRowAEliminar = null;
    modalInstance = null;
    
    // Restaurar botón por si quedó en estado de carga
    const confirmBtn = document.getElementById('confirmDelete');
    confirmBtn.disabled = false;
    confirmBtn.innerHTML = '<i class="bi bi-trash me-2"></i>Sí, eliminar';
});

// Inicialización
document.addEventListener('DOMContentLoaded', function() {
    // Animar entrada de filas
    const rows = document.querySelectorAll('#productosTable tbody tr');
    rows.forEach((row, index) => {
        row.style.opacity = '0';
        row.style.transform = 'translateY(20px)';
        
        setTimeout(() => {
            row.style.transition = 'all 0.3s ease';
            row.style.opacity = '1';
            row.style.transform = 'translateY(0)';
        }, index * 50);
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

    selectAllCheckbox.addEventListener('change', function() {
        itemCheckboxes.forEach(checkbox => {
            checkbox.checked = this.checked;
        });
        updatePrintButtonState();
    });

    itemCheckboxes.forEach(checkbox => {
        checkbox.addEventListener('change', function() {
            if (!this.checked) {
                selectAllCheckbox.checked = false;
            } else {
                const allChecked = Array.from(itemCheckboxes).every(cb => cb.checked);
                selectAllCheckbox.checked = allChecked;
            }
            updatePrintButtonState();
        });
    });

    printSelectedBtn.addEventListener('click', function() {
        const selectedIds = Array.from(document.querySelectorAll('.item-checkbox:checked'))
                                .map(cb => cb.value);
        if (selectedIds.length > 0) {
            const url = `../reportes/etiqueta_pdf.php?tipo=producto&ids=${selectedIds.join(',')}`;
            window.open(url, '_blank');
        }
    });
});
</script>
</body>
</html>
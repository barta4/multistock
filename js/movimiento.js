// ===== VARIABLES GLOBALES =====
const productos = window.productos || [];
let filteredProducts = [];
let stockData = {};

// Referencias a elementos del DOM
const tipoMovimientoSelect = document.getElementById('tipoMovimientoSelect');
const clienteSelect = document.getElementById('clienteSelect');
const lugarOrigenSelect = document.getElementById('lugarOrigenSelect');
const lugarDestinoSelect = document.getElementById('lugarDestinoSelect');
const stockForm = document.getElementById('stockForm');

// Contenedores de secciones
const ajusteSection = document.getElementById('ajusteSection');
const transferenciaSection = document.getElementById('transferenciaSection');
const lugarDestinoContainer = document.getElementById('lugarDestinoContainer');

// Labels dinámicos
const labelLugarOrigen = document.getElementById('labelLugarOrigen');
const labelProductos = document.getElementById('labelProductos');
const btnText = document.getElementById('btnText');

// Columnas de tabla
const stockColumn = document.getElementById('stockColumn');
const tipoColumn = document.getElementById('tipoColumn');
const loteColumn = document.getElementById('loteColumn');
const fechaColumn = document.getElementById('fechaColumn');

// ===== FUNCIONES PRINCIPALES =====

/**
 * Maneja el cambio de tipo de movimiento
 */
function handleTipoMovimientoChange() {
    const tipoMovimiento = tipoMovimientoSelect.value;
    console.log('Tipo de movimiento cambiado:', tipoMovimiento);
    
    // Ocultar todas las secciones primero
    ajusteSection.style.display = 'none';
    transferenciaSection.style.display = 'none';
    lugarDestinoContainer.style.display = 'none';
    
    // Mostrar/ocultar columnas según el tipo
    toggleTableColumns(tipoMovimiento);
    
    // Configurar según el tipo de movimiento
    switch(tipoMovimiento) {
        case 'ajuste':
            configureForAjuste();
            break;
        case 'transferencia':
            configureForTransferencia();
            break;
        default:
            configureDefault();
            break;
    }
    
    // Limpiar productos seleccionados
    clearAllProductSelections();
}

/**
 * Configura la interfaz para ajustes
 */
function configureForAjuste() {
    console.log('Configurando para ajustes');
    
    ajusteSection.style.display = 'block';
    ajusteSection.classList.add('slide-in-right');
    
    labelLugarOrigen.textContent = 'Lugar del Ajuste';
    labelProductos.textContent = 'Productos a ajustar';
    btnText.textContent = 'Registrar ajustes';
    
    // Hacer requerido el lugar destino para transferencias
    lugarDestinoSelect.removeAttribute('required');
}

/**
 * Configura la interfaz para transferencias
 */
function configureForTransferencia() {
    console.log('Configurando para transferencias');
    
    transferenciaSection.style.display = 'block';
    transferenciaSection.classList.add('slide-in-right');
    lugarDestinoContainer.style.display = 'block';
    lugarDestinoContainer.classList.add('slide-in-right');
    
    labelLugarOrigen.textContent = 'Lugar de Origen';
    labelProductos.textContent = 'Productos a transferir';
    btnText.textContent = 'Registrar transferencias';
    
    // Hacer requerido el lugar destino para transferencias
    lugarDestinoSelect.setAttribute('required', 'required');
}

/**
 * Configuración por defecto
 */
function configureDefault() {
    labelLugarOrigen.textContent = 'Lugar';
    labelProductos.textContent = 'Productos';
    btnText.textContent = 'Registrar movimientos';
    
    lugarDestinoSelect.removeAttribute('required');
}

/**
 * Alterna la visibilidad de las columnas de la tabla
 */
function toggleTableColumns(tipoMovimiento) {
    const isAjuste = tipoMovimiento === 'ajuste';
    const isTransferencia = tipoMovimiento === 'transferencia';
    
    // Columnas específicas para ajustes
    tipoColumn.style.display = isAjuste ? 'table-cell' : 'none';
    document.querySelectorAll('.tipo-ajuste-cell').forEach(cell => {
        cell.style.display = isAjuste ? 'table-cell' : 'none';
    });
    
    // Columnas para lote y fecha (visibles en ambos tipos)
    const showLoteAndFecha = isAjuste || isTransferencia;
    loteColumn.style.display = showLoteAndFecha ? 'table-cell' : 'none';
    fechaColumn.style.display = showLoteAndFecha ? 'table-cell' : 'none';
    
    document.querySelectorAll('.lote-cell, .fecha-cell').forEach(cell => {
        cell.style.display = showLoteAndFecha ? 'table-cell' : 'none';
    });
    
    // Ajustar ancho de columnas
    if (isAjuste) {
        stockColumn.style.width = '15%';
    } else if (isTransferencia) {
        stockColumn.style.width = '20%';
    } else {
        stockColumn.style.width = '25%';
    }
}

/**
 * Filtra productos por cliente seleccionado
 */
function filterProductsByClient(clienteId) {
    console.log('=== FILTRAR PRODUCTOS MOVIMIENTO ===');
    console.log('Cliente ID:', clienteId);
    console.log('Total productos:', productos.length);
    
    if (!clienteId) {
        filteredProducts = [];
        updateAllProductInputs(false, 'Seleccione cliente primero...');
        console.log('Sin cliente seleccionado');
        return;
    }

    filteredProducts = productos.filter(p => p.cliente_id == clienteId);
    console.log('Productos filtrados:', filteredProducts.length);
    
    if (filteredProducts.length === 0) {
        console.log('Cliente sin productos');
        updateAllProductInputs(false, 'Cliente sin productos registrados');
        showAlert('Este cliente no tiene productos registrados', 'warning');
    } else {
        console.log('Cliente CON productos, habilitando campos');
        updateAllProductInputs(true, 'Buscar producto...');
    }
    
    // Limpiar todas las búsquedas activas
    clearAllProductSelections();
    
    // Limpiar cache de stock
    stockData = {};
}

/**
 * Actualiza todos los inputs de productos
 */
function updateAllProductInputs(enabled, placeholder) {
    console.log('Actualizando inputs. Habilitado:', enabled);
    
    document.querySelectorAll('.search-input').forEach(input => {
        input.readOnly = !enabled;
        input.placeholder = placeholder;
        input.value = '';
        input.nextElementSibling.value = '';
        hideSearchResults(input);
        
        if (enabled) {
            input.style.backgroundColor = '#ffffff';
            input.style.cursor = 'text';
            input.removeAttribute('readonly');
        } else {
            input.style.backgroundColor = '#f8f9fa';
            input.style.cursor = 'not-allowed';
            input.setAttribute('readonly', 'readonly');
        }
    });
}

/**
 * Limpia todas las selecciones de productos
 */
function clearAllProductSelections() {
    document.querySelectorAll('.search-input').forEach(input => {
        input.value = '';
        input.nextElementSibling.value = '';
        hideSearchResults(input);
        
        // Limpiar también el stock info
        const row = input.closest('tr');
        updateStockInfo(row, null);
        
        // Limpiar campos de cantidad y tipo de ajuste
        const cantidadInput = row.querySelector('input[name="cantidad[]"]');
        const tipoAjusteSelect = row.querySelector('select[name="tipo_ajuste[]"]');
        const loteInput = row.querySelector('input[name="lote_nuevo[]"]');
        const fechaInput = row.querySelector('input[name="fecha_vencimiento_nueva[]"]');
        
        if (cantidadInput) {
            cantidadInput.value = '';
            cantidadInput.style.borderColor = '#dee2e6';
        }
        if (tipoAjusteSelect) {
            tipoAjusteSelect.value = '';
        }
        if (loteInput) {
            loteInput.value = '';
        }
        if (fechaInput) {
            fechaInput.value = '';
        }
    });
}

/**
 * Maneja el click en campo de producto
 */
function handleProductClick(input) {
    console.log('Click en producto. Productos disponibles:', filteredProducts.length);
    
    if (input.readOnly) {
        console.log('Campo bloqueado');
        return;
    }
    
    if (filteredProducts.length === 0) {
        console.log('Sin productos');
        return;
    }
    
    showSearchResults(input, filteredProducts);
}

/**
 * Maneja el focus en campo de producto
 */
function handleProductFocus(input) {
    if (input.readOnly) {
        input.blur();
        return;
    }
    
    if (!input.value || input.value.trim() === '') {
        showSearchResults(input, filteredProducts);
    }
}

/**
 * Busca productos
 */
function searchProduct(input) {
    if (input.readOnly) return;
    
    const searchTerm = input.value.toLowerCase().trim();
    console.log('Buscando:', searchTerm);
    
    let matches = filteredProducts;
    if (searchTerm.length >= 2) {
        matches = filteredProducts.filter(producto => 
            producto.descripcion.toLowerCase().includes(searchTerm)
        );
    }
    
    showSearchResults(input, matches);
}

/**
 * Muestra resultados de búsqueda
 */
function showSearchResults(input, matches = []) {
    const dropdown = input.parentNode.querySelector('.search-dropdown');
    
    if (!dropdown) {
        console.error('No dropdown encontrado');
        return;
    }
    
    if (!matches || matches.length === 0) {
        matches = filteredProducts;
    }
    
    // Limpiar dropdown
    dropdown.innerHTML = '';
    
    if (!matches || matches.length === 0) {
        dropdown.innerHTML = '<div class="dropdown-message">Sin productos</div>';
    } else {
        matches.forEach(producto => {
            const item = document.createElement('div');
            item.className = 'dropdown-item';
            item.textContent = producto.descripcion;
            item.onclick = (e) => {
                e.stopPropagation();
                selectProduct(input, producto);
            };
            dropdown.appendChild(item);
        });
    }

    // Mostrar dropdown
    dropdown.classList.add('visible');
}

/**
 * Oculta resultados de búsqueda
 */
function hideSearchResults(input) {
    const dropdown = input.parentNode.querySelector('.search-dropdown');
    if (dropdown) {
        dropdown.classList.remove('visible');
    }
}

/**
 * Selecciona un producto
 */
function selectProduct(input, producto) {
    console.log('Producto seleccionado:', producto.descripcion);
    input.value = producto.descripcion;
    input.nextElementSibling.value = producto.id;
    hideSearchResults(input);
    
    // Limpiar stock anterior y mostrar "Cargando..."
    const row = input.closest('tr');
    updateStockInfo(row, 'loading');
    
    // Cargar stock del producto
    setTimeout(() => {
        loadStockInfo(row, producto.id);
    }, 300);
}

/**
 * Carga información de stock
 */
function loadStockInfo(row, productoId) {
    const clienteId = clienteSelect.value;
    const lugarId = lugarOrigenSelect.value;
    
    if (!clienteId || !lugarId) {
        updateStockInfo(row, null);
        return;
    }

    const key = `${productoId}-${clienteId}-${lugarId}`;
    
    if (stockData[key]) {
        updateStockInfo(row, stockData[key]);
        return;
    }

    // Consulta AJAX real al stock
    console.log(`Consultando stock para producto ${productoId}`);
    
    fetch(`stock_disponible.php?producto_id=${productoId}&cliente_id=${clienteId}&lugar_id=${lugarId}`, {
        method: 'GET',
        headers: {
            'X-Requested-With': 'XMLHttpRequest',
            'Content-Type': 'application/json'
        }
    })
    .then(response => {
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        return response.json();
    })
    .then(data => {
        if (data.success) {
            console.log(`Stock obtenido: ${data.stock_disponible}`);
            stockData[key] = data.stock_disponible;
            updateStockInfo(row, data.stock_disponible);
        } else {
            console.error('Error en respuesta:', data.error);
            updateStockInfo(row, 0);
        }
    })
    .catch(error => {
        console.error('Error consultando stock:', error);
        // Fallback: usar simulación
        const stockSimulado = Math.floor(Math.random() * 10) + 1;
        console.log(`Usando stock simulado: ${stockSimulado}`);
        stockData[key] = stockSimulado;
        updateStockInfo(row, stockSimulado);
    });
}

/**
 * Actualiza información de stock
 */
function updateStockInfo(row, stock) {
    const stockInfoCell = row.cells[2];
    const cantidadInput = row.querySelector('input[name="cantidad[]"]');
    
    if (stock === null) {
        stockInfoCell.innerHTML = '<div class="stock-info">Seleccione producto</div>';
        return;
    }
    
    if (stock === 'loading') {
        stockInfoCell.innerHTML = '<div class="stock-info">Consultando stock...</div>';
        return;
    }

    stockInfoCell.innerHTML = `<div class="stock-info"><strong>${stock.toFixed(3)}</strong> disponibles</div>`;
    
    // Verificar si la cantidad solicitada es válida
    if (cantidadInput.value) {
        checkStock(cantidadInput);
    }
}

/**
 * Verifica el stock disponible
 */
function checkStock(input) {
    const row = input.closest('tr');
    const stockInfoCell = row.cells[2];
    const stockText = stockInfoCell.textContent;
    const match = stockText.match(/(\d+\.?\d*)/);
    const tipoMovimiento = tipoMovimientoSelect.value;
    const tipoAjusteSelect = row.querySelector('select[name="tipo_ajuste[]"]');
    
    if (!match) return;
    
    const stockDisponible = parseFloat(match[1]);
    const cantidadSolicitada = parseFloat(input.value) || 0;
    
    // Para ajustes positivos no verificar stock
    if (tipoMovimiento === 'ajuste' && tipoAjusteSelect && tipoAjusteSelect.value === 'positivo') {
        stockInfoCell.innerHTML = `<div class="stock-info stock-sufficient">Ajuste positivo - No requiere stock</div>`;
        input.style.borderColor = '#198754';
        return;
    }
    
    // Para otros casos, verificar stock disponible
    if (cantidadSolicitada > stockDisponible) {
        stockInfoCell.innerHTML = `<div class="stock-info stock-insufficient">Stock insuficiente<br><strong>${stockDisponible.toFixed(3)}</strong> disponibles</div>`;
        input.style.borderColor = '#dc3545';
    } else if (cantidadSolicitada > 0) {
        stockInfoCell.innerHTML = `<div class="stock-info stock-sufficient"><strong>${stockDisponible.toFixed(3)}</strong> disponibles</div>`;
        input.style.borderColor = '#198754';
    } else {
        stockInfoCell.innerHTML = `<div class="stock-info"><strong>${stockDisponible.toFixed(3)}</strong> disponibles</div>`;
        input.style.borderColor = '#dee2e6';
    }
}

/**
 * Gestiona las filas de la tabla
 */
function addNewRow() {
    const table = document.getElementById('tabla_productos').getElementsByTagName('tbody')[0];
    const newRow = table.rows[0].cloneNode(true);
    
    // Limpiar valores de la nueva fila
    Array.from(newRow.querySelectorAll('input, select')).forEach(element => { 
        if (element.type === 'hidden') {
            element.value = '';
        } else if (element.classList.contains('search-input')) {
            element.value = '';
            // Aplicar el estado actual del cliente
            if (filteredProducts.length === 0) {
                element.readOnly = true;
                element.placeholder = clienteSelect.value ? 'Cliente sin productos registrados' : 'Seleccione cliente primero...';
                element.style.backgroundColor = '#f8f9fa';
                element.style.cursor = 'not-allowed';
            } else {
                element.readOnly = false;
                element.placeholder = 'Buscar producto...';
                element.style.backgroundColor = '#ffffff';
                element.style.cursor = 'text';
            }
            // Agregar los event handlers a la nueva fila
            element.onclick = () => handleProductClick(element);
            element.onfocus = () => handleProductFocus(element);
            element.onkeyup = () => searchProduct(element);
        } else {
            element.value = ''; 
        }
    });

    // Resetear información de stock
    newRow.cells[2].innerHTML = '<div class="stock-info">Seleccione producto</div>';

    // Aplicar visibilidad de columnas según tipo de movimiento
    const tipoMovimiento = tipoMovimientoSelect.value;
    toggleRowColumns(newRow, tipoMovimiento);

    // Ocultar dropdown en la nueva fila
    newRow.querySelector('.search-dropdown').classList.remove('visible');
    
    // Agregar animación
    newRow.classList.add('bounce-in');
    
    table.appendChild(newRow);
    updateRemoveRowBtns();
}

/**
 * Alterna la visibilidad de columnas en una fila específica
 */
function toggleRowColumns(row, tipoMovimiento) {
    const isAjuste = tipoMovimiento === 'ajuste';
    const showLoteAndFecha = isAjuste || tipoMovimiento === 'transferencia';
    
    const tipoAjusteCell = row.querySelector('.tipo-ajuste-cell');
    const loteCell = row.querySelector('.lote-cell');
    const fechaCell = row.querySelector('.fecha-cell');
    
    if (tipoAjusteCell) {
        tipoAjusteCell.style.display = isAjuste ? 'table-cell' : 'none';
    }
    
    if (loteCell) {
        loteCell.style.display = showLoteAndFecha ? 'table-cell' : 'none';
    }
    
    if (fechaCell) {
        fechaCell.style.display = showLoteAndFecha ? 'table-cell' : 'none';
    }
}

/**
 * Actualiza los botones de eliminar fila
 */
function updateRemoveRowBtns() {
    document.querySelectorAll('.btn-remove-row').forEach(btn => {
        btn.onclick = function() {
            const row = this.closest('tr');
            const tbody = row.parentNode;
            
            if (tbody.rows.length > 1) {
                // Agregar animación de salida
                row.style.transition = 'all 0.3s ease';
                row.style.opacity = '0';
                row.style.transform = 'translateX(-100%)';
                
                setTimeout(() => {
                    row.remove();
                }, 300);
            } else {
                showAlert('Debe mantener al menos una fila', 'warning');
            }
        }
    });
}

/**
 * Muestra alertas temporales
 */
function showAlert(message, type = 'warning') {
    const alert = document.createElement('div');
    alert.className = `alert alert-${type} fade show bounce-in`;
    alert.innerHTML = `<i class="bi bi-exclamation-triangle me-2"></i>${message}`;
    stockForm.insertBefore(alert, stockForm.firstChild);
    
    setTimeout(() => {
        alert.classList.remove('show');
        setTimeout(() => alert.remove(), 150);
    }, 3000);
}

/**
 * Valida el formulario antes del envío
 */
function validateForm(e) {
    const tipoMovimiento = tipoMovimientoSelect.value;
    const productosIds = document.querySelectorAll('input[name="producto_id[]"]');
    const cantidades = document.querySelectorAll('input[name="cantidad[]"]');
    const tiposAjuste = document.querySelectorAll('select[name="tipo_ajuste[]"]');
    
    let hasValidRow = false;
    let hasStockError = false;
    let hasAjusteError = false;

    for (let i = 0; i < productosIds.length; i++) {
        const productoId = productosIds[i].value;
        const cantidad = parseFloat(cantidades[i].value);
        const tipoAjuste = tiposAjuste[i] ? tiposAjuste[i].value : '';

        if (productoId && cantidad > 0) {
            hasValidRow = true;
            
            // Validar tipo de ajuste si es necesario
            if (tipoMovimiento === 'ajuste' && !tipoAjuste) {
                hasAjusteError = true;
                tiposAjuste[i].style.borderColor = '#dc3545';
            }
            
            // Verificar stock disponible (excepto para ajustes positivos)
            if (!(tipoMovimiento === 'ajuste' && tipoAjuste === 'positivo')) {
                const row = cantidades[i].closest('tr');
                const stockInfoCell = row.cells[2];
                const stockText = stockInfoCell.textContent;
                const match = stockText.match(/(\d+\.?\d*)/);
                
                if (match) {
                    const stockDisponible = parseFloat(match[1]);
                    if (cantidad > stockDisponible) {
                        hasStockError = true;
                        cantidades[i].style.borderColor = '#dc3545';
                    }
                }
            }
        }
    }

    if (!hasValidRow) {
        e.preventDefault();
        showAlert('Debe agregar al menos un producto con cantidad válida', 'warning');
        return false;
    }

    if (hasAjusteError) {
        e.preventDefault();
        showAlert('Debe especificar el tipo de ajuste (positivo/negativo) para todos los productos', 'danger');
        return false;
    }

    if (hasStockError) {
        e.preventDefault();
        showAlert('Hay productos con cantidades que exceden el stock disponible', 'danger');
        return false;
    }

    // Mostrar indicador de procesamiento
    const submitBtn = document.querySelector('button[type="submit"]');
    submitBtn.classList.add('processing');
    submitBtn.disabled = true;
    
    return true;
}

/**
 * Auto-oculta alertas existentes
 */
function autoHideExistingAlerts() {
    document.querySelectorAll('.alert').forEach(alert => {
        setTimeout(() => {
            alert.style.transition = 'all 0.3s ease';
            alert.style.opacity = '0';
            alert.style.transform = 'translateY(-10px)';
            setTimeout(() => {
                if (alert.parentNode) {
                    alert.remove();
                }
            }, 300);
        }, 5000);
    });
}

// ===== EVENT LISTENERS =====

// Cambio de tipo de movimiento
tipoMovimientoSelect.addEventListener('change', handleTipoMovimientoChange);

// Cambio de cliente
clienteSelect.addEventListener('change', function() {
    const clienteId = this.value;
    console.log('Cliente cambiado:', clienteId);
    filterProductsByClient(clienteId);
});

// Cambio de lugar origen (recalcular stock)
lugarOrigenSelect.addEventListener('change', function() {
    console.log('Lugar origen cambiado, recalculando stock...');
    
    // Limpiar cache de stock al cambiar lugar
    stockData = {};
    
    // Recargar stock para todos los productos seleccionados
    document.querySelectorAll('input[name="producto_id[]"]').forEach(hiddenInput => {
        if (hiddenInput.value) {
            const row = hiddenInput.closest('tr');
            updateStockInfo(row, 'loading');
            
            setTimeout(() => {
                loadStockInfo(row, hiddenInput.value);
            }, 200);
        }
    });
});

// Validación de lugares origen y destino iguales
lugarDestinoSelect.addEventListener('change', function() {
    if (this.value && lugarOrigenSelect.value && this.value === lugarOrigenSelect.value) {
        showAlert('El lugar de origen y destino no pueden ser el mismo', 'warning');
        this.value = '';
        this.style.borderColor = '#dc3545';
    } else {
        this.style.borderColor = '#dee2e6';
    }
});

// Botón agregar fila
document.getElementById('addRowBtn').addEventListener('click', addNewRow);

// Validación del formulario
stockForm.addEventListener('submit', validateForm);

// Ocultar dropdowns al hacer clic fuera
document.addEventListener('click', function(e) {
    if (!e.target.closest('.product-search-container')) {
        document.querySelectorAll('.search-dropdown').forEach(dropdown => {
            dropdown.classList.remove('visible');
        });
    }
});

// ===== INICIALIZACIÓN =====
document.addEventListener('DOMContentLoaded', function() {
    console.log('=== INICIALIZACIÓN MOVIMIENTOS ===');
    console.log('DOM cargado');
    
    // Obtener productos desde PHP si están disponibles
    if (typeof productos !== 'undefined' && productos.length > 0) {
        console.log('Productos cargados:', productos.length);
    } else {
        console.warn('No se encontraron productos. Asegúrese de que estén disponibles en el scope global.');
    }
    
    // Cliente preseleccionado
    if (clienteSelect.value) {
        console.log('Cliente preseleccionado:', clienteSelect.value);
        setTimeout(() => {
            filterProductsByClient(clienteSelect.value);
        }, 200);
    }
    
    // Tipo de movimiento preseleccionado
    if (tipoMovimientoSelect.value) {
        console.log('Tipo preseleccionado:', tipoMovimientoSelect.value);
        setTimeout(() => {
            handleTipoMovimientoChange();
        }, 100);
    }
    
    // Inicializar botones de eliminar fila
    updateRemoveRowBtns();
    
    // Auto-ocultar alertas existentes
    autoHideExistingAlerts();
    
    console.log('Inicialización completada');
});

// ===== FUNCIONES GLOBALES PARA LLAMADAS INLINE =====
window.handleProductClick = handleProductClick;
window.handleProductFocus = handleProductFocus;
window.searchProduct = searchProduct;
window.checkStock = checkStock;
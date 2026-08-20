<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../config/db.php';
require_login();

if (!empty($_GET['cliente_id'])) {
    $cliente_id = intval($_GET['cliente_id']);
    $_SESSION['cliente_id'] = $cliente_id;
} elseif (!empty($_SESSION['cliente_id'])) {
    $cliente_id = $_SESSION['cliente_id'];
} else {
    $first = $pdo->query("SELECT id FROM clientes ORDER BY razon_social LIMIT 1")->fetch();
    $cliente_id = $first ? $first['id'] : null;
    $_SESSION['cliente_id'] = $cliente_id;
}

if (!$cliente_id) die("No hay clientes cargados.");

// Traer datos cliente
$stmt = $pdo->prepare("SELECT * FROM clientes WHERE id = ?");
$stmt->execute([$cliente_id]);
$cliente = $stmt->fetch();
if (!$cliente) die("Cliente no encontrado.");

// Subida de imagen segura
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_FILES['foto_cliente'])) {
    $file = $_FILES['foto_cliente'];
    if ($file['error'] === 0 && $file['size'] > 0 && $file['size'] <= 2*1024*1024) {
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        
        // Verificar extensión y que sea una imagen real mediante getimagesize
        $check_img = @getimagesize($file['tmp_name']);
        if (in_array($ext, $allowed_exts) && $check_img !== false) {
            $destDir = __DIR__ . "/../img/clientes/";
            if (!is_dir($destDir)) { mkdir($destDir, 0755, true); }
            $dest = $destDir . "cliente_{$cliente_id}." . $ext;
            if (move_uploaded_file($file['tmp_name'], $dest)) {
                // Guardar path en DB
                $stmt = $pdo->prepare("UPDATE clientes SET foto=? WHERE id=?");
                $stmt->execute(["cliente_{$cliente_id}.".$ext, $cliente_id]);
                header("Location: cliente.php?cliente_id=$cliente_id");
                exit;
            }
        }
    }
}

// Traer path foto
$foto = null;
if (!empty($cliente['foto']) && file_exists(__DIR__."/../img/clientes/{$cliente['foto']}")) {
    $foto = "../img/clientes/{$cliente['foto']}";
}

// Rango fechas movimientos para exportar (predeterminado: últimos 30 días)
$desde = $_GET['desde'] ?? date('Y-m-d', strtotime('-30 days'));
$hasta = $_GET['hasta'] ?? date('Y-m-d');

// Traer remitos asociados al cliente
$canViewRemitos = can('remitos.ver', $pdo);
$remitos_cliente = [];
if ($canViewRemitos) {
    $stmt_remitos_cliente = $pdo->prepare("
        SELECT r.id,
               r.numero_remito,
               r.grupo_operacion,
               r.fecha_emision,
               r.condiciones_entrega,
               r.estado,
               t.nombre AS tercero_nombre,
               t.apellido AS tercero_apellido,
               m_info.tipo AS tipo_movimiento,
               m_info.total_items,
               m_info.total_unidades,
               m_info.numero_documento_cliente
        FROM remitos r
        LEFT JOIN terceros t ON r.tercero_id = t.id
        LEFT JOIN (
            SELECT grupo_operacion,
                   MAX(cliente_id) AS cliente_id,
                   MAX(tipo) AS tipo,
                   COUNT(*) AS total_items,
                   SUM(COALESCE(cantidad_revisada, cantidad)) AS total_unidades,
                   GROUP_CONCAT(DISTINCT numero_documento_cliente SEPARATOR ', ') AS numero_documento_cliente
            FROM movimientos_stock
            WHERE grupo_operacion IS NOT NULL AND grupo_operacion != ''
            GROUP BY grupo_operacion
        ) m_info ON r.grupo_operacion = m_info.grupo_operacion
        WHERE m_info.cliente_id = ? OR t.cliente_id = ?
        ORDER BY r.fecha_emision DESC, r.id DESC
    ");
    $stmt_remitos_cliente->execute([$cliente_id, $cliente_id]);
    $remitos_cliente = $stmt_remitos_cliente->fetchAll();
}
?>

<!DOCTYPE html>
<html>
<head>
    <title>Panel Cliente: <?php echo htmlspecialchars($cliente['razon_social']); ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <!-- Bootstrap & Icons -->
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

        /* Header del cliente */
        .client-header {
            background: white;
            border-radius: 20px;
            padding: 2rem;
            margin-bottom: 2rem;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .cliente-foto {
            width: 120px; 
            height: 120px; 
            border-radius: 50%;
            background: linear-gradient(135deg, #667eea, #764ba2);
            display: flex; 
            align-items: center;
            justify-content: center; 
            margin: 0 auto 16px auto; 
            overflow: hidden; 
            position: relative;
            box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
            border: 4px solid white;
        }

        .cliente-foto img { 
            width: 100%; 
            height: 100%; 
            object-fit: cover; 
        }

        .btn-cambiar-foto {
            position: absolute;
            bottom: -5px;
            left: 50%;
            transform: translateX(-50%);
            background: #667eea;
            color: white;
            border: none;
            border-radius: 20px;
            padding: 4px 12px;
            font-size: 0.8rem;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.4);
        }

        .btn-cambiar-foto:hover {
            background: #5a67d8;
            transform: translateX(-50%) translateY(-2px);
        }

        .cliente-nombre { 
            font-size: 2.5rem; 
            font-weight: 700; 
            margin-bottom: 1rem;
            background: linear-gradient(135deg, #667eea, #764ba2);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            text-align: center;
        }

        .cliente-info { 
            color: #4a5568; 
            margin-bottom: 8px;
            font-size: 1.1rem;
            text-align: center;
        }

        /* Botones de acción modernos */
        .action-buttons {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            margin: 2rem 0;
        }

        .action-btn {
            background: white;
            border: none;
            border-radius: 16px;
            padding: 1.5rem;
            text-decoration: none;
            transition: all 0.3s ease;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.1);
            border: 1px solid rgba(255, 255, 255, 0.2);
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 1rem;
            color: #4a5568;
            font-weight: 600;
        }

        .action-btn:hover {
            transform: translateY(-8px);
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.15);
            color: #667eea;
        }

        .action-btn i {
            font-size: 2.5rem;
            padding: 1rem;
            border-radius: 50%;
            width: 80px;
            height: 80px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .action-btn.entrada i {
            background: linear-gradient(135deg, #48bb78, #38a169);
            color: white;
        }

        .action-btn.salida i {
            background: linear-gradient(135deg, #ed8936, #dd6b20);
            color: white;
        }

        .action-btn.vencimientos i {
            background: linear-gradient(135deg, #667eea, #764ba2);
            color: white;
        }

        .action-btn.movimientos i {
            background: linear-gradient(135deg, #f093fb, #f5576c);
            color: white;
        }

        .action-btn.remitos i {
            background: linear-gradient(135deg, #0ea5e9, #2563eb);
            color: white;
        }

        /* Cards de contenido */
        .content-card {
            background: white;
            border-radius: 20px;
            padding: 2rem;
            margin-bottom: 2rem;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .section-title {
            font-size: 1.5rem;
            font-weight: 700;
            margin-bottom: 1.5rem;
            color: #2d3748;
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .section-title::before {
            content: '';
            width: 4px;
            height: 2rem;
            background: linear-gradient(135deg, #667eea, #764ba2);
            border-radius: 2px;
        }

        /* Formulario de exportación */
        .export-panel {
            background: linear-gradient(135deg, #f7fafc, #edf2f7);
            border-radius: 16px;
            padding: 1.5rem;
            margin-bottom: 1rem;
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .export-form {
            display: flex;
            align-items: center;
            gap: 1rem;
            flex-wrap: wrap;
            justify-content: flex-end;
        }

        .export-form label {
            font-weight: 600;
            color: #4a5568;
            margin: 0;
        }

        .export-form input[type=date] {
            border: 2px solid #e2e8f0;
            border-radius: 10px;
            padding: 8px 12px;
            transition: all 0.3s ease;
            background: white;
        }

        .export-form input[type=date]:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
            outline: none;
        }

        .export-btn {
            background: linear-gradient(135deg, #48bb78, #38a169);
            color: white;
            border: none;
            border-radius: 12px;
            padding: 10px 20px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .export-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(72, 187, 120, 0.4);
        }

        /* Botón cambiar cliente */
        .btn-cambiar-cliente {
            background: linear-gradient(135deg, #667eea, #764ba2);
            border: none;
            border-radius: 12px;
            color: white;
            padding: 12px 24px;
            font-weight: 600;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .btn-cambiar-cliente:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(102, 126, 234, 0.4);
            color: white;
        }

        /* Responsive */
        @media (max-width: 768px) {
            .client-header {
                padding: 1.5rem;
            }
            
            .cliente-nombre {
                font-size: 2rem;
            }
            
            .action-buttons {
                grid-template-columns: 1fr;
            }
            
            .export-form {
                justify-content: center;
                flex-direction: column;
                gap: 1rem;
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
    </style>
</head>
<body>
<!-- Menú principal superior -->
<nav class="navbar navbar-expand-lg navbar-modern mb-4">
    <div class="container-fluid">
        <a class="navbar-brand d-flex align-items-center gap-2" href="/public/dashboard.php">
            <i class="bi bi-box-seam fs-3"></i>
            <span>MultiStock Pro</span>
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#menuPrincipal">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="menuPrincipal">
            <ul class="navbar-nav ms-auto mb-2 mb-lg-0">
                <li class="nav-item"><a class="nav-link" href="/public/dashboard.php"><i class="bi bi-house-door"></i> Dashboard</a></li>
                <li class="nav-item"><a class="nav-link active" href="/clientes/list.php"><i class="bi bi-people"></i> Clientes</a></li>
                <?php if ($canViewRemitos): ?>
                <li class="nav-item"><a class="nav-link" href="/remitos/list.php"><i class="bi bi-receipt"></i> Remitos</a></li>
                <?php endif; ?>
                <li class="nav-item"><a class="nav-link" href="/public/logout.php"><i class="bi bi-box-arrow-right"></i> Salir</a></li>
            </ul>
        </div>
    </div>
</nav>

<div class="container-fluid" style="max-width:1400px; padding: 0 2rem;">
    <!-- Header del cliente -->
    <div class="client-header fade-in">
        <div class="row align-items-center">
            <div class="col-md-8">
                <div class="d-flex align-items-center gap-4 flex-wrap justify-content-center justify-content-md-start">
                    <div class="cliente-foto">
                        <?php if ($foto): ?>
                            <img src="<?php echo htmlspecialchars($foto); ?>" alt="Foto cliente">
                        <?php else: ?>
                            <span style="font-size:3.2em;color:white;">👤</span>
                        <?php endif; ?>
                        <form method="post" enctype="multipart/form-data">
                            <input type="file" name="foto_cliente" accept="image/*" style="display:none;" id="input_foto_cliente" onchange="this.form.submit()">
                            <label for="input_foto_cliente" class="btn-cambiar-foto">Cambiar</label>
                        </form>
                    </div>
                    <div class="flex-grow-1">
                        <div class="cliente-nombre"><?php echo htmlspecialchars($cliente['razon_social']); ?></div>
                        <div class="cliente-info"><i class="bi bi-geo-alt me-2"></i><?php echo htmlspecialchars($cliente['direccion'] ?? 'Sin dirección'); ?></div>
                        <div class="cliente-info">
                            <i class="bi bi-check-circle me-2" style="color: #48bb78;"></i>
                            <span style="color:#48bb78;font-weight:600;"><?php echo htmlspecialchars($cliente['estado'] ?? 'Activo'); ?></span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-4 text-end">
                <a href="/clientes/list.php" class="btn-cambiar-cliente text-decoration-none">
                    <i class="bi bi-arrow-left-circle"></i> Cambiar Cliente
                </a>
            </div>
        </div>
    </div>

    <!-- Botones de acción -->
    <div class="action-buttons slide-up">
        <a href="/stock/entrada.php?cliente_id=<?php echo $cliente_id; ?>" class="action-btn entrada text-decoration-none">
            <i class="bi bi-plus-circle"></i>
            <span>Nueva Entrada</span>
        </a>
        <a href="/stock/salida.php?cliente_id=<?php echo $cliente_id; ?>" class="action-btn salida text-decoration-none">
            <i class="bi bi-dash-circle"></i>
            <span>Nueva Salida</span>
        </a>
        <?php if ($canViewRemitos): ?>
        <a href="#seccion-remitos" class="action-btn remitos text-decoration-none">
            <i class="bi bi-receipt"></i>
            <span>Remitos (<?= count($remitos_cliente) ?>)</span>
        </a>
        <?php endif; ?>
        <a href="/reportes/reportevencimiento.php?cliente_id=<?php echo $cliente_id; ?>" class="action-btn vencimientos text-decoration-none">
            <i class="bi bi-calendar-event"></i>
            <span>Ver Vencimientos</span>
        </a>
        <a href="/reportes/movimiento.php?cliente_id=<?php echo $cliente_id; ?>" class="action-btn movimientos text-decoration-none">
            <i class="bi bi-arrow-repeat"></i>
            <span>Movimientos Internos</span>
        </a>
    </div>

    <?php if ($canViewRemitos): ?>
    <!-- Remitos del cliente -->
    <div class="content-card slide-up" id="seccion-remitos">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <h2 class="section-title mb-0">
                <i class="bi bi-receipt" style="color: #667eea;"></i>
                Remitos del Cliente (<?= count($remitos_cliente) ?>)
            </h2>
            <a href="/remitos/list.php?cliente_id=<?= $cliente_id ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                <i class="bi bi-box-arrow-up-right me-1"></i> Ver en Gestión de Remitos
            </a>
        </div>
        
        <div class="table-responsive">
            <table class="table modern-table align-middle">
                <thead>
                    <tr>
                        <th>N° Remito</th>
                        <th>Fecha Emisión</th>
                        <th>Tipo</th>
                        <th>Transporte / Tercero</th>
                        <th>Doc. Cliente</th>
                        <th>Items / Cantidad</th>
                        <th>Estado</th>
                        <th class="text-center">Imprimir / Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($remitos_cliente)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-4 text-muted">
                                <i class="bi bi-receipt fs-2 d-block mb-2 text-secondary"></i>
                                No hay remitos registrados para este cliente aún.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($remitos_cliente as $rc): 
                            $badge_color = 'bg-secondary';
                            if ($rc['estado'] === 'emitido') $badge_color = 'bg-success';
                            elseif ($rc['estado'] === 'entregado') $badge_color = 'bg-info text-dark';
                            elseif ($rc['estado'] === 'borrador') $badge_color = 'bg-warning text-dark';
                            elseif ($rc['estado'] === 'anulado') $badge_color = 'bg-danger';
                            
                            $tercero_txt = trim(($rc['tercero_nombre'] ?? '') . ' ' . ($rc['tercero_apellido'] ?? ''));
                            if (empty($tercero_txt)) $tercero_txt = '—';
                            $grupo_rc = $rc['grupo_operacion'] ?? '';
                        ?>
                            <tr>
                                <td>
                                    <span class="badge bg-light text-dark border fw-bold px-2 py-1">
                                        <?= htmlspecialchars($rc['numero_remito'] ?: ('#' . $rc['id'])) ?>
                                    </span>
                                </td>
                                <td>
                                    <strong><?= date('d/m/Y', strtotime($rc['fecha_emision'])) ?></strong>
                                    <small class="text-muted d-block"><?= date('H:i', strtotime($rc['fecha_emision'])) ?></small>
                                </td>
                                <td>
                                    <span class="badge <?= ($rc['tipo_movimiento'] ?? '') === 'entrada' ? 'bg-success' : 'bg-warning text-dark' ?>">
                                        <i class="bi bi-<?= ($rc['tipo_movimiento'] ?? '') === 'entrada' ? 'plus' : 'dash' ?>-circle me-1"></i>
                                        <?= ucfirst($rc['tipo_movimiento'] ?? 'Movimiento') ?>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars($tercero_txt) ?></td>
                                <td><?= htmlspecialchars($rc['numero_documento_cliente'] ?: '—') ?></td>
                                <td>
                                    <strong><?= number_format($rc['total_items'] ?? 0, 0) ?></strong> ítems
                                    <small class="text-muted">(<?= number_format($rc['total_unidades'] ?? 0, 0) ?> u.)</small>
                                </td>
                                <td>
                                    <span class="badge <?= $badge_color ?> rounded-pill px-3 py-2">
                                        <?= ucfirst($rc['estado']) ?>
                                    </span>
                                </td>
                                <td class="text-center">
                                    <?php if (!empty($grupo_rc)): ?>
                                        <a href="/remitos/genera_remito.php?grupo_operacion=<?= urlencode($grupo_rc) ?>" 
                                           target="_blank" 
                                           class="btn btn-sm btn-primary rounded-pill px-3 shadow-sm"
                                           title="Imprimir Remito PDF">
                                            <i class="bi bi-printer me-1"></i> Imprimir PDF
                                        </a>
                                    <?php else: ?>
                                        <a href="/remitos/genera_remito.php?id=<?= $rc['id'] ?>" 
                                           target="_blank" 
                                           class="btn btn-sm btn-outline-primary rounded-pill px-3"
                                           title="Imprimir Remito PDF">
                                            <i class="bi bi-printer me-1"></i> Imprimir PDF
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- Stock actual -->
    <div class="content-card slide-up">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="section-title mb-0">
                <i class="bi bi-boxes" style="color: #667eea;"></i>
                Stock Actual
            </h2>
        </div>
        
        <div class="export-panel">
            <form class="export-form" method="get" action="/reportes/exportar_stock.php" target="_blank">
                <input type="hidden" name="cliente_id" value="<?php echo $cliente_id; ?>">
                <label>Stock a la fecha:</label>
                <input type="date" name="fecha" value="<?php echo date('Y-m-d'); ?>">
                <button class="export-btn" type="submit">
                    <i class="bi bi-file-earmark-excel"></i> 
                    Descargar Excel
                </button>
            </form>
        </div>
        
        <div class="table-responsive">
            <?php
            $_GET['cliente_id'] = $cliente_id;
            include __DIR__.'/../reportes/reportestock.php';
            ?>
        </div>
    </div>

    <!-- Movimientos recientes -->
    <div class="content-card slide-up">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="section-title mb-0">
                <i class="bi bi-arrow-left-right" style="color: #667eea;"></i>
                Movimientos Recientes
            </h2>
        </div>
        
        <div class="export-panel">
            <form class="export-form" method="get" action="/reportes/exportar_movimientos.php" target="_blank">
                <input type="hidden" name="cliente_id" value="<?php echo $cliente_id; ?>">
                <label>Desde:</label>
                <input type="date" name="desde" value="<?php echo $desde; ?>">
                <label>Hasta:</label>
                <input type="date" name="hasta" value="<?php echo $hasta; ?>">
                <button class="export-btn" type="submit">
                    <i class="bi bi-file-earmark-excel"></i> 
                    Descargar Movimientos
                </button>
            </form>
        </div>
        
        <div class="table-responsive">
            <?php
            $_GET['cliente_id'] = $cliente_id;
            include __DIR__.'/../reportes/reportemov.php';
            ?>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Animaciones adicionales
document.addEventListener('DOMContentLoaded', function() {
    // Efecto de aparición progresiva para los elementos
    const elements = document.querySelectorAll('.slide-up');
    elements.forEach((el, index) => {
        el.style.animationDelay = `${index * 0.1}s`;
    });
    
    // Efecto hover mejorado para los botones de acción
    const actionBtns = document.querySelectorAll('.action-btn');
    actionBtns.forEach(btn => {
        btn.addEventListener('mouseenter', function() {
            this.style.transform = 'translateY(-8px) scale(1.02)';
        });
        
        btn.addEventListener('mouseleave', function() {
            this.style.transform = 'translateY(0) scale(1)';
        });
    });
});
</script>
</body>
</html>
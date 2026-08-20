<?php
require_once __DIR__.'/../includes/auth.php';
header('Content-Type: text/html; charset=utf-8');
require_operador(); // Permite acceso a 'operador' y 'admin'
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Dashboard Operador - WMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/operador.css">
</head>
<body>
    <div class="container-fluid">
        <header class="operator-header">
            <div class="d-flex justify-content-between align-items-center">
                <h1 class="h4 mb-0">
                    <i class="bi bi-grid-1x2-fill"></i> Panel de Operador
                </h1>
                <a href="logout.php" class="btn btn-sm btn-outline-light">
                    <i class="bi bi-box-arrow-right"></i> Salir
                </a>
            </div>
            <p class="text-light opacity-75 mb-0">Bienvenido, <?= htmlspecialchars($_SESSION['username']) ?></p>
        </header>

        <main class="mt-4">
            <div class="row g-3">
                <div class="col-12">
                    <a href="pendientes.php?tipo=entrada" class="dashboard-button bg-success text-white">
                        <i class="bi bi-box-arrow-in-down"></i>
                        <span>Revisar Entradas</span>
                    </a>
                </div>
                <div class="col-12">
                    <a href="pendientes.php?tipo=salida" class="dashboard-button bg-danger text-white">
                        <i class="bi bi-box-arrow-up"></i>
                        <span>Revisar Salidas</span>
                    </a>
                </div>
                <div class="col-12">
                    <a href="consulta.php" class="dashboard-button bg-info text-white">
                        <i class="bi bi-search"></i>
                        <span>Consultar Stock</span>
                    </a>
                </div>
                <div class="col-12">
                    <a href="inventario.php" class="dashboard-button bg-warning text-dark">
                        <i class="bi bi-clipboard-check"></i>
                        <span>Conteo de Inventario</span>
                    </a>
                </div>
            </div>
        </main>
    </div>
</body>
</html>
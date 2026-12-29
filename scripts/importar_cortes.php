<?php
/**
 * Procesa automáticamente los cortes XLSX que se depositen en imports/inbox.
 *
 * Uso:
 *   php scripts/importar_cortes.php [--dry-run] [--dir=/ruta/inbox]
 *
 * Pensado para ejecutarse por cron o por el servicio "importador" de Docker.
 * Los archivos procesados se mueven a imports/processed y los fallidos a
 * imports/errors, dejando un .json con el resumen al lado de cada archivo.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Solo CLI');
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/pedidos_service.php';

$opciones = getopt('', ['dry-run', 'dir::', 'cliente::']);
$dryRun = isset($opciones['dry-run']);
$base = dirname(__DIR__);
$inbox = rtrim($opciones['dir'] ?? ($base . '/imports/inbox'), '/');
$dirOk = $base . '/imports/processed';
$dirErr = $base . '/imports/errors';

foreach ([$inbox, $dirOk, $dirErr, $base . '/imports'] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
}

$log = static function (string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
};

// Evitar ejecuciones simultáneas
$lockPath = $base . '/imports/.import.lock';
$lock = fopen($lockPath, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    $log('Otra ejecución está en curso; se omite este ciclo.');
    exit(0);
}

try {
    pedidos_asegurar_tablas($pdo);

    $clienteId = 0;
    if (!empty($opciones['cliente'])) {
        $stmt = $pdo->prepare("SELECT id FROM clientes WHERE razon_social = ? OR id = ? LIMIT 1");
        $stmt->execute([$opciones['cliente'], (int) $opciones['cliente']]);
        $clienteId = (int) ($stmt->fetchColumn() ?: 0);
    } else {
        $fuxion = pedidos_cliente_fuxion($pdo);
        $clienteId = (int) ($fuxion['id'] ?? 0);
    }
    if ($clienteId <= 0) {
        $log('No se encontró el cliente configurado (Fuxion).');
        exit(1);
    }

    $lugar = pedidos_lugar_sugerido($pdo, $clienteId);
    $lugarId = (int) ($lugar['lugar_id'] ?? 0);
    if ($lugarId <= 0) {
        $log('No hay lugar de picking disponible.');
        exit(1);
    }

    $archivos = glob($inbox . '/*.xlsx') ?: [];
    sort($archivos);
    if (!$archivos) {
        $log('Sin archivos para procesar en ' . $inbox);
        exit(0);
    }

    foreach ($archivos as $archivo) {
        $nombre = basename($archivo);
        $log("Procesando {$nombre}...");
        $hash = hash_file('sha256', $archivo);

        $stmt = $pdo->prepare("SELECT id FROM importaciones WHERE hash = ? LIMIT 1");
        $stmt->execute([$hash]);
        if ($stmt->fetch()) {
            $log("  ya importado (hash {$hash}); se archiva sin reprocesar.");
            if (!$dryRun) {
                @rename($archivo, $dirOk . '/' . date('Ymd_His') . '_' . $nombre);
            }
            continue;
        }

        try {
            $lectura = pedidos_leer_archivo($archivo);
            if (!$lectura['pedidos']) {
                $motivo = $lectura['errores'][0]['mensaje'] ?? 'sin pedidos válidos';
                throw new RuntimeException($motivo);
            }
            if ($lectura['errores']) {
                $motivo = $lectura['errores'][0]['mensaje'] ?? 'errores de validación';
                throw new RuntimeException('Validación: ' . $motivo);
            }
            if ($dryRun) {
                $plan = pedidos_previsualizar($pdo, $lectura['pedidos'], $clienteId, $lugarId);
                $log('  DRY-RUN: ' . json_encode($plan['resumen'], JSON_UNESCAPED_UNICODE));
                continue;
            }
            $resultado = pedidos_importar($pdo, $lectura['pedidos'], $clienteId, $lugarId, 1,
                $nombre, $hash, count($lectura['pedidos']));
            if (empty($resultado['ok'])) {
                throw new RuntimeException($resultado['error'] ?? 'error de importación');
            }
            $destino = $dirOk . '/' . date('Ymd_His') . '_' . $nombre;
            @rename($archivo, $destino);
            @file_put_contents($destino . '.json', json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $r = $resultado['resumen'];
            $log("  OK: {$r['pedidos_ok']} pedidos, {$r['lineas_ok']} líneas, {$r['unidades']} unidades"
                . ($r['faltantes'] ? ", {$r['faltantes']} en backorder" : ''));
        } catch (Throwable $e) {
            $log('  ERROR: ' . $e->getMessage());
            if (!$dryRun) {
                $destino = $dirErr . '/' . date('Ymd_His') . '_' . $nombre;
                @rename($archivo, $destino);
                @file_put_contents($destino . '.txt', $e->getMessage() . PHP_EOL);
            }
        }
    }
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}

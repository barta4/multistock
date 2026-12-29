<?php
/**
 * Helpers del Maestro de Lotes (reglas WMS):
 *
 * 1. Inmutabilidad de vencimiento y fabricación por código de lote:
 *    Cada par (producto_id, codigo) tiene un único registro maestro en `lotes`
 *    con `fecha_vencimiento` y `fecha_fabricacion` únicas e inmutables.
 *    Cualquier intento de ingresar, revisar o aprobar un lote ya existente
 *    (en `lotes`, en `stock` o en otro movimiento pendiente) con fechas
 *    distintas es rechazado.
 *
 * 2. Separación de fecha de entrada vs. fecha de vencimiento:
 *    - `lotes` guarda exclusivamente vencimiento y fabricación (sin fecha de entrada).
 *    - `movimientos_stock` guarda la `fecha_ingreso` y `fecha` de cada recepción.
 *    - `stock` conserva su `fecha_ingreso` original sin sobrescribirla en
 *      entregas parciales posteriores.
 */

if (!defined('LOTES_HELPERS')) {
    define('LOTES_HELPERS', true);

    require_once __DIR__ . '/movimientos_helpers.php';

    /**
     * Asegura de forma idempotente la existencia de la tabla maestra `lotes`
     * y las columnas `lote_id` / `fecha_fabricacion` en `stock` y `movimientos_stock`.
     *
     * IMPORTANTE: Llamar siempre ANTES de abrir transacciones (PDO::beginTransaction),
     * ya que el DDL en MySQL/MariaDB provoca commit implícito.
     */
    function asegurar_esquema_lotes(PDO $pdo): void {
        static $verificado = false;
        if ($verificado) {
            return;
        }
        if ($pdo->inTransaction()) {
            return;
        }
        $verificado = true;

        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `lotes` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `producto_id` int(11) NOT NULL,
                    `cliente_id` int(11) NOT NULL,
                    `codigo` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `fecha_vencimiento` date DEFAULT NULL,
                    `fecha_fabricacion` date DEFAULT NULL,
                    `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_lotes_producto_codigo` (`producto_id`, `codigo`),
                    KEY `idx_lotes_cliente` (`cliente_id`),
                    KEY `idx_lotes_vencimiento` (`fecha_vencimiento`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            if (!$pdo->query("SHOW COLUMNS FROM `stock` LIKE 'lote_id'")->fetch()) {
                $pdo->exec("ALTER TABLE `stock` ADD COLUMN `lote_id` int(11) DEFAULT NULL AFTER `lote`");
                $pdo->exec("ALTER TABLE `stock` ADD KEY `idx_stock_lote_id` (`lote_id`)");
            }
            if (!$pdo->query("SHOW COLUMNS FROM `stock` LIKE 'fecha_fabricacion'")->fetch()) {
                $pdo->exec("ALTER TABLE `stock` ADD COLUMN `fecha_fabricacion` date DEFAULT NULL AFTER `fecha_vencimiento`");
            }

            if (!$pdo->query("SHOW COLUMNS FROM `movimientos_stock` LIKE 'lote_id'")->fetch()) {
                $pdo->exec("ALTER TABLE `movimientos_stock` ADD COLUMN `lote_id` int(11) DEFAULT NULL AFTER `lote`");
                $pdo->exec("ALTER TABLE `movimientos_stock` ADD KEY `idx_mov_lote_id` (`lote_id`)");
            }
            if (!$pdo->query("SHOW COLUMNS FROM `movimientos_stock` LIKE 'fecha_fabricacion'")->fetch()) {
                $pdo->exec("ALTER TABLE `movimientos_stock` ADD COLUMN `fecha_fabricacion` date DEFAULT NULL AFTER `fecha_vencimiento`");
            }

            // Índice para validación rápida de lotes pendientes
            $idx_mov = $pdo->query("SHOW INDEX FROM `movimientos_stock` WHERE Key_name = 'idx_mov_prod_lote_estado'")->fetch();
            if (!$idx_mov) {
                $pdo->exec("ALTER TABLE `movimientos_stock` ADD KEY `idx_mov_prod_lote_estado` (`producto_id`, `lote`, `estado`)");
            }

            // Índice único en stock(producto_id, cliente_id, lugar_id, lote) si no hay duplicados previos
            $idx_stk_uq = $pdo->query("SHOW INDEX FROM `stock` WHERE Key_name = 'uq_stock_prod_cli_lug_lote'")->fetch();
            if (!$idx_stk_uq) {
                $dups_stk = (int) $pdo->query("
                    SELECT COUNT(*) FROM (
                        SELECT producto_id, cliente_id, lugar_id, lote
                        FROM `stock`
                        GROUP BY producto_id, cliente_id, lugar_id, lote
                        HAVING COUNT(*) > 1
                    ) d
                ")->fetchColumn();
                if ($dups_stk === 0) {
                    $pdo->exec("ALTER TABLE `stock` ADD UNIQUE KEY `uq_stock_prod_cli_lug_lote` (`producto_id`, `cliente_id`, `lugar_id`, `lote`)");
                }
            }

            // Backfill rápido solo si existen filas en stock con lote no vacío sin lote_id
            $pend_backfill = (int) $pdo->query(
                "SELECT COUNT(*) FROM `stock` WHERE lote_id IS NULL AND lote IS NOT NULL AND TRIM(lote) <> ''"
            )->fetchColumn();

            if ($pend_backfill > 0) {
                $pdo->exec("
                    INSERT IGNORE INTO `lotes` (`producto_id`, `cliente_id`, `codigo`, `fecha_vencimiento`, `fecha_fabricacion`, `created_at`)
                    SELECT s.producto_id, s.cliente_id, TRIM(s.lote), s.fecha_vencimiento, s.fecha_fabricacion, COALESCE(s.created_at, CURRENT_TIMESTAMP)
                    FROM `stock` s
                    JOIN (
                        SELECT producto_id, TRIM(lote) AS codigo_norm, MIN(id) AS min_id
                        FROM `stock`
                        WHERE lote IS NOT NULL AND TRIM(lote) <> ''
                        GROUP BY producto_id, TRIM(lote)
                    ) fs ON fs.min_id = s.id
                ");
                $pdo->exec("
                    UPDATE `stock` s
                    JOIN `lotes` l ON l.producto_id = s.producto_id AND l.codigo = TRIM(s.lote)
                    SET s.lote_id = l.id
                    WHERE s.lote_id IS NULL AND s.lote IS NOT NULL AND TRIM(s.lote) <> ''
                ");
                $pdo->exec("
                    UPDATE `movimientos_stock` m
                    JOIN `stock` s ON m.stock_id = s.id
                    SET m.lote_id = s.lote_id
                    WHERE m.lote_id IS NULL AND s.lote_id IS NOT NULL
                ");
                $pdo->exec("
                    UPDATE `movimientos_stock` m
                    JOIN `lotes` l ON l.producto_id = m.producto_id AND l.codigo = TRIM(m.lote)
                    SET m.lote_id = l.id
                    WHERE m.lote_id IS NULL AND m.lote IS NOT NULL AND TRIM(m.lote) <> ''
                ");
            }

            // Reparar movimientos históricos creados solo con stock_id (sin producto_id/cliente_id/lugar_id)
            $pend_huerfanos = (int) $pdo->query(
                "SELECT COUNT(*) FROM `movimientos_stock` WHERE stock_id IS NOT NULL AND (producto_id IS NULL OR cliente_id IS NULL OR lugar_id IS NULL)"
            )->fetchColumn();
            if ($pend_huerfanos > 0) {
                $pdo->exec("
                    UPDATE `movimientos_stock` m
                    JOIN `stock` s ON m.stock_id = s.id
                    SET m.producto_id       = COALESCE(m.producto_id, s.producto_id),
                        m.cliente_id        = COALESCE(m.cliente_id, s.cliente_id),
                        m.lugar_id          = COALESCE(m.lugar_id, s.lugar_id),
                        m.lote              = COALESCE(NULLIF(m.lote, ''), s.lote),
                        m.lote_id           = COALESCE(m.lote_id, s.lote_id),
                        m.fecha_vencimiento = COALESCE(m.fecha_vencimiento, s.fecha_vencimiento),
                        m.fecha_fabricacion = COALESCE(m.fecha_fabricacion, s.fecha_fabricacion)
                    WHERE m.stock_id IS NOT NULL
                      AND (m.producto_id IS NULL OR m.cliente_id IS NULL OR m.lugar_id IS NULL)
                ");
            }

            // Columnas de control obligatorio de lote/vencimiento por producto
            if (!$pdo->query("SHOW COLUMNS FROM `productos` LIKE 'controla_lote'")->fetch()) {
                $pdo->exec("ALTER TABLE `productos` ADD COLUMN `controla_lote` tinyint(1) NOT NULL DEFAULT 0 AFTER `stock_minimo`");
            }
            if (!$pdo->query("SHOW COLUMNS FROM `productos` LIKE 'controla_vencimiento'")->fetch()) {
                $pdo->exec("ALTER TABLE `productos` ADD COLUMN `controla_vencimiento` tinyint(1) NOT NULL DEFAULT 0 AFTER `controla_lote`");
            }

            // Columnas de dirección/localidad en terceros
            if (!$pdo->query("SHOW COLUMNS FROM `terceros` LIKE 'direccion'")->fetch()) {
                $pdo->exec("ALTER TABLE `terceros` ADD COLUMN `direccion` varchar(255) DEFAULT NULL AFTER `celular`");
            }
            if (!$pdo->query("SHOW COLUMNS FROM `terceros` LIKE 'localidad'")->fetch()) {
                $pdo->exec("ALTER TABLE `terceros` ADD COLUMN `localidad` varchar(100) DEFAULT NULL AFTER `direccion`");
            }

            // Columnas de destino y documento de retiro en remitos
            if (!$pdo->query("SHOW COLUMNS FROM `remitos` LIKE 'cedula'")->fetch()) {
                $pdo->exec("ALTER TABLE `remitos` ADD COLUMN `cedula` varchar(30) DEFAULT NULL");
            }
            if (!$pdo->query("SHOW COLUMNS FROM `remitos` LIKE 'celular'")->fetch()) {
                $pdo->exec("ALTER TABLE `remitos` ADD COLUMN `celular` varchar(40) DEFAULT NULL");
            }
            if (!$pdo->query("SHOW COLUMNS FROM `remitos` LIKE 'direccion_entrega'")->fetch()) {
                $pdo->exec("ALTER TABLE `remitos` ADD COLUMN `direccion_entrega` varchar(255) DEFAULT NULL");
            }
            if (!$pdo->query("SHOW COLUMNS FROM `remitos` LIKE 'localidad_entrega'")->fetch()) {
                $pdo->exec("ALTER TABLE `remitos` ADD COLUMN `localidad_entrega` varchar(150) DEFAULT NULL");
            }

            // Flag para no dejar anulaciones cerradas colgadas en rechazados_ajuste.php
            if (!$pdo->query("SHOW COLUMNS FROM `movimientos_stock` LIKE 'rechazo_resuelto'")->fetch()) {
                $pdo->exec("ALTER TABLE `movimientos_stock` ADD COLUMN `rechazo_resuelto` tinyint(1) NOT NULL DEFAULT 0 AFTER `estado`");
                $pdo->exec("
                    UPDATE `movimientos_stock`
                    SET `rechazo_resuelto` = 1
                    WHERE `estado` = 'rechazado'
                      AND (`comentario_supervisor` LIKE '%[ANULADO%' OR `comentario_operario` LIKE '%[ANULADO%')
                ");
            }
        } catch (\Throwable $e) {
            error_log("Aviso en asegurar_esquema_lotes: " . $e->getMessage());
        }
    }

    /**
     * Normaliza un código de lote (trim). Devuelve '' si está vacío.
     */
    function lote_normalizar_codigo(?string $lote): string {
        return trim((string) ($lote ?? ''));
    }

    /**
     * Normaliza y valida una fecha opcional YYYY-MM-DD (vencimiento o fabricación).
     * Devuelve null si está vacía; lanza InvalidArgumentException si es inválida.
     */
    function lote_normalizar_fecha(?string $raw, string $etiqueta = 'fecha'): ?string {
        $val = trim((string) ($raw ?? ''));
        if ($val === '' || $val === '0000-00-00') {
            return null;
        }
        $dt = DateTime::createFromFormat('!Y-m-d', $val);
        if (!$dt || $dt->format('Y-m-d') !== $val) {
            throw new InvalidArgumentException("La {$etiqueta} ('{$val}') no es válida (use formato AAAA-MM-DD).");
        }
        return $val;
    }

    /**
     * Formatea una fecha YYYY-MM-DD o null para mensajes legibles al usuario.
     */
    function lote_formatear_fecha_msg(?string $fecha): string {
        if ($fecha === null || $fecha === '' || $fecha === '0000-00-00') {
            return 'sin fecha';
        }
        $ts = strtotime($fecha);
        return $ts ? date('d/m/Y', $ts) : $fecha;
    }

    /**
     * Valida formato de fecha_vencimiento y fecha_fabricacion y coherencia entre ambas.
     * Devuelve [$fecha_venc_norm, $fecha_fab_norm].
     */
    function lote_validar_fechas(?string $fecha_venc, ?string $fecha_fab = null): array {
        $venc = lote_normalizar_fecha($fecha_venc, 'fecha de vencimiento');
        $fab  = lote_normalizar_fecha($fecha_fab, 'fecha de fabricación');

        if ($venc !== null && $fab !== null && $fab > $venc) {
            throw new InvalidArgumentException(
                "La fecha de fabricación (" . lote_formatear_fecha_msg($fab) .
                ") no puede ser posterior a la fecha de vencimiento (" . lote_formatear_fecha_msg($venc) . ")."
            );
        }

        return [$venc, $fab];
    }

    /**
     * Busca el registro canónico de un lote en el maestro `lotes` (por producto_id + codigo).
     * Devuelve array o null si no existe.
     */
    function lote_buscar_maestro(PDO $pdo, int $producto_id, string $codigo, bool $for_update = false): ?array {
        $codigo = lote_normalizar_codigo($codigo);
        if ($producto_id <= 0 || $codigo === '') {
            return null;
        }
        $sql = "SELECT id, producto_id, cliente_id, codigo, fecha_vencimiento, fecha_fabricacion
                FROM lotes
                WHERE producto_id = ? AND codigo = ?
                LIMIT 1" . ($for_update ? " FOR UPDATE" : "");
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$producto_id, $codigo]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['fecha_vencimiento'] = lote_normalizar_fecha($row['fecha_vencimiento'] ?? null, 'fecha de vencimiento');
        $row['fecha_fabricacion'] = lote_normalizar_fecha($row['fecha_fabricacion'] ?? null, 'fecha de fabricación');
        return $row;
    }

    /**
     * Busca referencia existente de un lote (primero en maestro `lotes`, luego en `stock`,
     * y por último en movimientos aditivos pendientes `movimientos_stock`).
     *
     * Devuelve null si el lote es completamente nuevo, o array:
     *   ['origen' => 'maestro'|'stock'|'pendiente', 'lote_id' => ?int,
     *    'fecha_vencimiento' => ?string, 'fecha_fabricacion' => ?string]
     */
    function lote_buscar_referencia(
        PDO $pdo,
        int $producto_id,
        string $codigo,
        ?int $excluir_mov_id = null,
        ?string $excluir_grupo = null,
        bool $for_update = false
    ): ?array {
        $codigo = lote_normalizar_codigo($codigo);
        if ($producto_id <= 0 || $codigo === '') {
            return null;
        }

        // 1. Maestro canónico `lotes`
        $maestro = lote_buscar_maestro($pdo, $producto_id, $codigo, $for_update);
        if ($maestro) {
            return [
                'origen'            => 'maestro',
                'lote_id'           => (int) $maestro['id'],
                'codigo'            => $maestro['codigo'],
                'fecha_vencimiento' => $maestro['fecha_vencimiento'],
                'fecha_fabricacion' => $maestro['fecha_fabricacion'],
            ];
        }

        // 2. Respaldo defensivo en `stock` (si existiera alguna fila aún no migrada)
        $sql_stk = "SELECT id, lote, lote_id, fecha_vencimiento, fecha_fabricacion
                    FROM stock
                    WHERE producto_id = ? AND lote = ?
                    ORDER BY id ASC
                    LIMIT 1" . ($for_update ? " FOR UPDATE" : "");
        $stmt_stk = $pdo->prepare($sql_stk);
        $stmt_stk->execute([$producto_id, $codigo]);
        $stk = $stmt_stk->fetch(PDO::FETCH_ASSOC);
        if ($stk) {
            return [
                'origen'            => 'stock',
                'lote_id'           => !empty($stk['lote_id']) ? (int) $stk['lote_id'] : null,
                'codigo'            => $stk['lote'],
                'fecha_vencimiento' => lote_normalizar_fecha($stk['fecha_vencimiento'] ?? null, 'fecha de vencimiento'),
                'fecha_fabricacion' => lote_normalizar_fecha($stk['fecha_fabricacion'] ?? null, 'fecha de fabricación'),
            ];
        }

        // 3. Movimientos aditivos pendientes o revisados por operario
        $signo = movimientos_signo_sql('m');
        $where = [
            "m.producto_id = ?",
            "m.lote = ?",
            "m.estado IN ('pendiente', 'revisado_operario')",
            "{$signo} = 1",
        ];
        $params = [$producto_id, $codigo];
        if ($excluir_mov_id !== null && $excluir_mov_id > 0) {
            $where[] = "m.id <> ?";
            $params[] = $excluir_mov_id;
        }
        if ($excluir_grupo !== null && $excluir_grupo !== '') {
            $where[] = "(m.grupo_operacion IS NULL OR m.grupo_operacion <> ?)";
            $params[] = $excluir_grupo;
        }
        $sql_mov = "SELECT m.id, m.lote, m.lote_id, m.fecha_vencimiento, m.fecha_fabricacion
                    FROM movimientos_stock m
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY m.id ASC
                    LIMIT 1";
        $stmt_mov = $pdo->prepare($sql_mov);
        $stmt_mov->execute($params);
        $mov = $stmt_mov->fetch(PDO::FETCH_ASSOC);
        if ($mov) {
            return [
                'origen'            => 'pendiente',
                'lote_id'           => !empty($mov['lote_id']) ? (int) $mov['lote_id'] : null,
                'codigo'            => $mov['lote'],
                'fecha_vencimiento' => lote_normalizar_fecha($mov['fecha_vencimiento'] ?? null, 'fecha de vencimiento'),
                'fecha_fabricacion' => lote_normalizar_fecha($mov['fecha_fabricacion'] ?? null, 'fecha de fabricación'),
            ];
        }

        return null;
    }

    /**
     * Verifica si el producto exige obligatoriamente código de lote y/o fecha de vencimiento.
     */
    function lote_validar_requisitos_producto(PDO $pdo, int $producto_id, ?string $codigo_norm, ?string $venc_norm): void {
        if ($producto_id <= 0) {
            return;
        }
        try {
            $stmt = $pdo->prepare("SELECT descripcion, controla_lote, controla_vencimiento FROM productos WHERE id = ? LIMIT 1");
            $stmt->execute([$producto_id]);
            $prod = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            // Si aún no corrió la migración en una transacción previa, no bloquear
            return;
        }
        if (!$prod) {
            return;
        }
        $desc = $prod['descripcion'] ?? "ID #{$producto_id}";
        if (!empty($prod['controla_lote']) && ($codigo_norm === null || $codigo_norm === '')) {
            throw new InvalidArgumentException("El producto '{$desc}' exige ingresar un código de lote obligatorio.");
        }
        if (!empty($prod['controla_vencimiento']) && ($venc_norm === null || $venc_norm === '')) {
            throw new InvalidArgumentException("El producto '{$desc}' exige ingresar fecha de vencimiento obligatoria.");
        }
    }

    /**
     * Valida que (producto_id, codigo) no contradiga la fecha de vencimiento ni
     * la fecha de fabricación registradas previamente para ese mismo lote
     * (en `lotes`, `stock` o movimientos pendientes), además de verificar si el
     * producto exige lote y/o vencimiento obligatorios.
     *
     * Lanza RuntimeException / InvalidArgumentException si hay conflicto o fecha inválida.
     * Devuelve la referencia existente (array) o null si el lote es nuevo.
     */
    function lote_validar_consistencia(
        PDO $pdo,
        int $producto_id,
        ?string $codigo,
        ?string $fecha_venc,
        ?string $fecha_fab = null,
        ?int $excluir_mov_id = null,
        ?string $excluir_grupo = null,
        bool $for_update = false
    ): ?array {
        $codigo_norm = lote_normalizar_codigo($codigo);
        [$venc_norm, $fab_norm] = lote_validar_fechas($fecha_venc, $fecha_fab);
        lote_validar_requisitos_producto($pdo, $producto_id, $codigo_norm, $venc_norm);

        if ($codigo_norm === '') {
            return null;
        }

        $ref = lote_buscar_referencia($pdo, $producto_id, $codigo_norm, $excluir_mov_id, $excluir_grupo, $for_update);
        if (!$ref) {
            return null;
        }

        $etiqueta_origen = ($ref['origen'] === 'pendiente')
            ? 'en una recepción pendiente'
            : 'en el maestro de lotes';

        if ($ref['fecha_vencimiento'] !== $venc_norm) {
            throw new RuntimeException(
                "Conflicto de lote '{$codigo_norm}': ya está registrado {$etiqueta_origen} con fecha de vencimiento " .
                lote_formatear_fecha_msg($ref['fecha_vencimiento']) .
                " (no se permite ingresar con " . lote_formatear_fecha_msg($venc_norm) . ")."
            );
        }

        if ($ref['fecha_fabricacion'] !== $fab_norm) {
            throw new RuntimeException(
                "Conflicto de lote '{$codigo_norm}': ya está registrado {$etiqueta_origen} con fecha de fabricación " .
                lote_formatear_fecha_msg($ref['fecha_fabricacion']) .
                " (no se permite ingresar con " . lote_formatear_fecha_msg($fab_norm) . ")."
            );
        }

        return $ref;
    }

    /**
     * Valida consistencia dentro de un mismo lote/lote-batch en memoria
     * (ej. dos filas del mismo formulario con igual producto y código de lote).
     */
    function lote_validar_en_batch(
        array &$mapa_batch,
        int $producto_id,
        ?string $codigo,
        ?string $fecha_venc,
        ?string $fecha_fab = null
    ): void {
        $codigo_norm = lote_normalizar_codigo($codigo);
        if ($codigo_norm === '') {
            return;
        }
        [$venc_norm, $fab_norm] = lote_validar_fechas($fecha_venc, $fecha_fab);
        $clave = $producto_id . '|' . mb_strtolower($codigo_norm, 'UTF-8');

        if (!isset($mapa_batch[$clave])) {
            $mapa_batch[$clave] = [
                'codigo'            => $codigo_norm,
                'fecha_vencimiento' => $venc_norm,
                'fecha_fabricacion' => $fab_norm,
            ];
            return;
        }

        $prev = $mapa_batch[$clave];
        if ($prev['fecha_vencimiento'] !== $venc_norm) {
            throw new RuntimeException(
                "Conflicto en la misma operación para el lote '{$codigo_norm}': se ingresaron dos fechas de vencimiento distintas (" .
                lote_formatear_fecha_msg($prev['fecha_vencimiento']) . " vs. " . lote_formatear_fecha_msg($venc_norm) . ")."
            );
        }
        if ($prev['fecha_fabricacion'] !== $fab_norm) {
            throw new RuntimeException(
                "Conflicto en la misma operación para el lote '{$codigo_norm}': se ingresaron dos fechas de fabricación distintas (" .
                lote_formatear_fecha_msg($prev['fecha_fabricacion']) . " vs. " . lote_formatear_fecha_msg($fab_norm) . ")."
            );
        }
    }

    /**
     * Obtiene o crea el registro canónico en la tabla maestra `lotes` dentro de una
     * transacción (con lock pesimista FOR UPDATE).
     *
     * Si el lote ya existe en `lotes`, valida estrictamente que `fecha_vencimiento`
     * y `fecha_fabricacion` coincidan (inmutabilidad). Si difieren, lanza RuntimeException
     * y NUNCA sobrescribe el maestro.
     *
     * Devuelve el array del lote maestro, o null si el código está vacío.
     */
    function lote_obtener_o_crear(
        PDO $pdo,
        int $producto_id,
        int $cliente_id,
        ?string $codigo,
        ?string $fecha_venc,
        ?string $fecha_fab = null
    ): ?array {
        $codigo_norm = lote_normalizar_codigo($codigo);
        [$venc_norm, $fab_norm] = lote_validar_fechas($fecha_venc, $fecha_fab);

        if ($codigo_norm === '') {
            return null;
        }

        $existente = lote_buscar_maestro($pdo, $producto_id, $codigo_norm, true);
        if ($existente) {
            if ($existente['fecha_vencimiento'] !== $venc_norm) {
                throw new RuntimeException(
                    "Conflicto de lote '{$codigo_norm}': ya existe en el maestro con fecha de vencimiento " .
                    lote_formatear_fecha_msg($existente['fecha_vencimiento']) .
                    " (no se permite sobrescribir con " . lote_formatear_fecha_msg($venc_norm) . ")."
                );
            }
            if ($existente['fecha_fabricacion'] !== $fab_norm) {
                throw new RuntimeException(
                    "Conflicto de lote '{$codigo_norm}': ya existe en el maestro con fecha de fabricación " .
                    lote_formatear_fecha_msg($existente['fecha_fabricacion']) .
                    " (no se permite sobrescribir con " . lote_formatear_fecha_msg($fab_norm) . ")."
                );
            }
            return $existente;
        }

        try {
            $stmt_ins = $pdo->prepare("
                INSERT INTO lotes (producto_id, cliente_id, codigo, fecha_vencimiento, fecha_fabricacion)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt_ins->execute([$producto_id, $cliente_id, $codigo_norm, $venc_norm, $fab_norm]);
            return [
                'id'                => (int) $pdo->lastInsertId(),
                'producto_id'       => $producto_id,
                'cliente_id'        => $cliente_id,
                'codigo'            => $codigo_norm,
                'fecha_vencimiento' => $venc_norm,
                'fecha_fabricacion' => $fab_norm,
            ];
        } catch (\PDOException $e) {
            // Condición de carrera: otro proceso creó el mismo lote concurrentemente
            if ((string) $e->getCode() === '23000') {
                $existente = lote_buscar_maestro($pdo, $producto_id, $codigo_norm, true);
                if ($existente) {
                    if ($existente['fecha_vencimiento'] !== $venc_norm) {
                        throw new RuntimeException(
                            "Conflicto de lote '{$codigo_norm}': ya existe en el maestro con fecha de vencimiento " .
                            lote_formatear_fecha_msg($existente['fecha_vencimiento']) .
                            " (no se permite sobrescribir con " . lote_formatear_fecha_msg($venc_norm) . ")."
                        );
                    }
                    if ($existente['fecha_fabricacion'] !== $fab_norm) {
                        throw new RuntimeException(
                            "Conflicto de lote '{$codigo_norm}': ya existe en el maestro con fecha de fabricación " .
                            lote_formatear_fecha_msg($existente['fecha_fabricacion']) .
                            " (no se permite sobrescribir con " . lote_formatear_fecha_msg($fab_norm) . ")."
                        );
                    }
                    return $existente;
                }
            }
            throw $e;
        }
    }
}

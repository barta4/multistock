<?php
/**
 * Helpers centrales para la lógica de signos y disponibilidad de movimientos.
 *
 * REGLA CANÓNICA DE SIGNO (fuente única de verdad):
 *   - entrada        -> +1
 *   - salida         -> -1
 *   - ajuste         -> -1 si observaciones contiene '(Ajuste -)', si no +1
 *   - transferencia  -> -1 si observaciones contiene 'Salida de origen'
 *                       o el formato legado 'Traslado Origen', si no +1
 *
 * Toda consulta que calcule stock, disponible o saldos DEBE usar estos helpers
 * en lugar de duplicar la lógica.
 */

if (!defined('MOVIMIENTOS_HELPERS')) {
    define('MOVIMIENTOS_HELPERS', true);

    /**
     * Expresión SQL (CASE) que devuelve el signo (+1/-1) de un movimiento.
     * $alias: alias de la tabla movimientos_stock en la consulta.
     */
    function movimientos_signo_sql(string $alias = 'm'): string {
        $t = "{$alias}.tipo";
        $o = "{$alias}.observaciones";
        return "(CASE
            WHEN {$t} = 'entrada' THEN 1
            WHEN {$t} = 'salida' THEN -1
            WHEN {$t} = 'ajuste' AND {$o} LIKE '%(Ajuste -)%' THEN -1
            WHEN {$t} = 'ajuste' AND {$o} LIKE '%(Ajuste +)%' THEN 1
            WHEN {$t} = 'ajuste' AND {$o} LIKE '%Conteo de inventario%' THEN IF({$alias}.cantidad < 0, -1, 1)
            WHEN {$t} = 'ajuste' THEN 1
            WHEN {$t} = 'transferencia' AND ({$o} LIKE '%Salida de origen%' OR {$o} LIKE '%Traslado Origen%' OR {$o} LIKE '%(Salida de %') THEN -1
            WHEN {$t} = 'transferencia' AND {$alias}.cantidad < 0 THEN -1
            WHEN {$t} = 'transferencia' THEN 1
            ELSE 0
        END)";
    }

    /**
     * Expresión SQL que devuelve el impacto neto sobre stock de un movimiento
     * (signo * cantidad efectiva).
     */
    function movimientos_impacto_sql(string $alias = 'm'): string {
        return "COALESCE({$alias}.cantidad_revisada, {$alias}.cantidad) * " . movimientos_signo_sql($alias);
    }

    /**
     * Determina en PHP si un movimiento suma (+1) o resta (-1) stock.
     * $mov debe tener 'tipo', 'observaciones' y opcionalmente 'cantidad'.
     */
    function movimiento_direccion(array $mov): int {
        $tipo = strtolower(trim($mov['tipo'] ?? ''));
        $obs  = (string) ($mov['observaciones'] ?? '');
        if ($tipo === 'salida') return -1;
        if ($tipo === 'transferencia') {
            if (stripos($obs, 'Salida de origen') !== false
                || stripos($obs, 'Traslado Origen') !== false
                || stripos($obs, '(Salida de ') !== false) {
                return -1;
            }
            return (isset($mov['cantidad']) && floatval($mov['cantidad']) < 0) ? -1 : 1;
        }
        if ($tipo === 'ajuste') {
            if (strpos($obs, '(Ajuste -)') !== false) return -1;
            if (strpos($obs, '(Ajuste +)') !== false) return 1;
            // Formato legacy del conteo de inventario: diferencia con signo en cantidad
            $cant = isset($mov['cantidad']) ? floatval($mov['cantidad']) : 0;
            return $cant < 0 ? -1 : 1;
        }
        return 1; // entrada y desconocidos suman
    }

    /**
     * Subconsulta SQL de reservas pendientes sobre una fila de stock:
     * suma de cantidades de movimientos PENDIENTES cuyo impacto es negativo
     * (salidas, ajustes negativos, transferencias - pierna de origen).
     *
     * Uso:  disponible = s.cantidad - COALESCE(( <snippet> ), 0)
     */
    function movimientos_reservas_sql(string $stockCol = 's.id', string $alias = 'pm'): string {
        $signo = movimientos_signo_sql($alias);
        return "SELECT SUM(COALESCE({$alias}.cantidad_revisada, {$alias}.cantidad))
                FROM movimientos_stock {$alias}
                WHERE {$alias}.stock_id = {$stockCol}
                  AND {$alias}.estado IN ('pendiente', 'revisado_operario')
                  AND {$signo} = -1";
    }

    /**
     * Subconsulta SQL de entradas aprobadas del mismo stock posteriores a una
     * fecha de corte dada (placeholder `?` con fecha YYYY-MM-DD).
     *
     * Permite que entregas parciales del mismo lote en días distintos respeten
     * la disponibilidad cronológica: una entrega recibida el día 10 no puede
     * despacharse en una salida con fecha día 5 aunque el lote original exista
     * desde el día 1.
     */
    function movimientos_entradas_posteriores_sql(string $stockCol = 's.id', string $alias = 'ep'): string {
        return "SELECT SUM(COALESCE({$alias}.cantidad_revisada, {$alias}.cantidad))
                FROM movimientos_stock {$alias}
                WHERE {$alias}.stock_id = {$stockCol}
                  AND {$alias}.estado = 'aprobado'
                  AND {$alias}.tipo = 'entrada'
                  AND COALESCE({$alias}.fecha_ingreso, DATE({$alias}.fecha)) > ?";
    }

    /**
     * Impacto neto pendiente (con signo) para validaciones que sí deben
     * considerar entradas pendientes (p. ej. proyecciones de stock futuro).
     */
    function movimientos_pendiente_neto_sql(string $stockCol = 's.id'): string {
        return "SELECT COALESCE(SUM(" . movimientos_impacto_sql('pn') . "), 0)
                FROM movimientos_stock pn
                WHERE pn.stock_id = {$stockCol}
                  AND pn.estado IN ('pendiente', 'revisado_operario')";
    }

    /**
     * Valida una fecha de salida (YYYY-MM-DD) y la devuelve normalizada.
     * No permite fechas futuras: la salida es un hecho, no una programación.
     *
     * @param string|null $raw
     * @param string|null $error  Se completa con el motivo si la fecha no es válida.
     * @return string|null        Fecha YYYY-MM-DD o null si es inválida.
     */
    function normalizar_fecha_salida(?string $raw, ?string &$error = null): ?string {
        $error = null;
        $raw = trim((string) $raw);
        if ($raw === '') {
            $error = 'La fecha de salida es obligatoria.';
            return null;
        }
        $dt = DateTime::createFromFormat('!Y-m-d', $raw);
        if (!$dt || $dt->format('Y-m-d') !== $raw) {
            $error = 'La fecha de salida no es válida (formato AAAA-MM-DD).';
            return null;
        }
        if ($dt > new DateTime('today')) {
            $error = 'La fecha de salida no puede ser futura.';
            return null;
        }
        return $raw;
    }

    /**
     * Convierte una fecha YYYY-MM-DD al timestamp de negocio usado por los
     * movimientos: las 12:00 de ese día (mismo criterio que el importador).
     */
    function fecha_movimiento_sql(string $fecha): string {
        return $fecha . ' 12:00:00';
    }

    /**
     * Verifica si el usuario actual tiene permisos para cancelar/anular movimientos pendientes.
     */
    function puede_cancelar_movimiento(PDO $pdo): bool {
        if (!function_exists('can')) {
            require_once __DIR__ . '/auth.php';
        }
        return can('stock.movimientos.cancelar', $pdo) 
            || can('stock.revision.operario', $pdo) 
            || can('stock.revision.supervisor', $pdo) 
            || can('admin.configuracion', $pdo)
            || (isset($_SESSION['rol_id']) && in_array((int)$_SESSION['rol_id'], [1, 3, 4]))
            || (function_exists('user_has_role') && user_has_role(['Admin', 'Administrador', 'Superadmin', 'Supervisor', 'Operador'], $pdo));
    }

    /**
     * Verifica si el usuario actual tiene permisos para eliminar físicamente movimientos pendientes (Admin).
     */
    function puede_eliminar_movimiento(PDO $pdo): bool {
        if (!function_exists('can')) {
            require_once __DIR__ . '/auth.php';
        }
        return can('stock.movimientos.eliminar', $pdo) 
            || can('admin.configuracion', $pdo)
            || (isset($_SESSION['rol_id']) && (int)$_SESSION['rol_id'] === 3)
            || (function_exists('user_has_role') && user_has_role(['Admin', 'Administrador', 'Superadmin'], $pdo));
    }

    /**
     * Asegura de manera idempotente que la BD cuente con los permisos requeridos y el enum de remito 'anulado'.
     */
    function asegurar_permisos_movimientos(PDO $pdo): void {
        static $verificado = false;
        if ($verificado) return;
        // Evitar DDL (CREATE/ALTER TABLE) dentro de una transacción abierta (commit implícito en MariaDB)
        if ($pdo->inTransaction()) return;
        $verificado = true;

        try {
            $stmt = $pdo->prepare("SELECT id FROM permisos WHERE clave = 'stock.movimientos.cancelar' LIMIT 1");
            $stmt->execute();
            if (!$stmt->fetch()) {
                $pdo->exec("
                    INSERT INTO `permisos` (`clave`, `descripcion`, `modulo`) VALUES 
                    ('stock.movimientos.cancelar', 'Cancelar o anular operaciones pendientes', 'stock'),
                    ('stock.movimientos.eliminar', 'Eliminar operaciones pendientes definitivamente', 'stock')
                    ON DUPLICATE KEY UPDATE `descripcion` = VALUES(`descripcion`), `modulo` = VALUES(`modulo`);

                    INSERT IGNORE INTO `rol_permisos` (`rol_id`, `permiso_id`)
                    SELECT r.id, p.id FROM `roles` r CROSS JOIN `permisos` p 
                    WHERE p.clave = 'stock.movimientos.cancelar' AND r.id IN (1, 3, 4);

                    INSERT IGNORE INTO `rol_permisos` (`rol_id`, `permiso_id`)
                    SELECT 3, p.id FROM `permisos` p WHERE p.clave = 'stock.movimientos.eliminar';
                ");
            }

            $stmt_elim = $pdo->query("SELECT id FROM permisos WHERE clave = 'stock.movimientos.eliminar' LIMIT 1");
            if (!$stmt_elim || !$stmt_elim->fetch()) {
                $pdo->exec("
                    INSERT INTO `permisos` (`clave`, `descripcion`, `modulo`) VALUES 
                    ('stock.movimientos.eliminar', 'Eliminar operaciones pendientes definitivamente', 'stock')
                    ON DUPLICATE KEY UPDATE `descripcion` = VALUES(`descripcion`), `modulo` = VALUES(`modulo`);

                    INSERT IGNORE INTO `rol_permisos` (`rol_id`, `permiso_id`)
                    SELECT r.id, p.id FROM `roles` r CROSS JOIN `permisos` p 
                    WHERE p.clave = 'stock.movimientos.eliminar' AND (r.id = 3 OR LOWER(r.nombre) IN ('admin', 'administrador', 'superadmin'));
                ");
            }

            // Asegurar tabla agencias
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `agencias` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `nombre` varchar(150) NOT NULL,
                    `telefono` varchar(50) DEFAULT NULL,
                    `direccion` varchar(255) DEFAULT NULL,
                    `contacto` varchar(150) DEFAULT NULL,
                    `activo` tinyint(1) NOT NULL DEFAULT 1,
                    `created_at` timestamp NULL DEFAULT current_timestamp(),
                    `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                    PRIMARY KEY (`id`),
                    KEY `idx_agencias_activo` (`activo`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");

            // Semilla inicial de agencias si está vacía
            $stmt_ag_count = $pdo->query("SELECT COUNT(*) FROM `agencias`");
            if ($stmt_ag_count && (int)$stmt_ag_count->fetchColumn() === 0) {
                $pdo->exec("
                    INSERT INTO `agencias` (`nombre`, `telefono`, `direccion`, `contacto`, `activo`) VALUES
                    ('DAC (Grupo Agencia)', '2900 0000', 'Montevideo / Agencias todo el país', 'Atención Envíos', 1),
                    ('De Punta ProCargo', '2902 3844', 'Montevideo y Maldonado', 'Despacho Cargas', 1),
                    ('Mirtrans', '2900 1111', 'Red Nacional de Encomiendas', 'Atención Logística', 1),
                    ('Turil Cargo', '2900 2222', 'Ruta 5 / Terminal Tres Cruces', 'Recepción de Encomiendas', 1),
                    ('Núñez / Cynsa', '2487 7777', 'Terminal Tres Cruces', 'Cargas y Fletes', 1),
                    ('Correo Uruguayo', '0800 2108', 'Buenos Aires 451, Montevideo', 'Servicio Paquetería', 1),
                    ('Central de Envíos', '2900 3333', 'Montevideo e Interior', 'Coordinación Fletes', 1);
                ");
            }

            // Asegurar columnas en remitos (agencia_id y numero_guia)
            $col_rem_ag = $pdo->query("SHOW COLUMNS FROM `remitos` LIKE 'agencia_id'")->fetch();
            if (!$col_rem_ag) {
                $pdo->exec("ALTER TABLE `remitos` ADD COLUMN `agencia_id` int(11) DEFAULT NULL AFTER `tercero_id`");
                $pdo->exec("ALTER TABLE `remitos` ADD KEY `idx_remitos_agencia` (`agencia_id`)");
            }
            $col_rem_guia = $pdo->query("SHOW COLUMNS FROM `remitos` LIKE 'numero_guia'")->fetch();
            if (!$col_rem_guia) {
                $pdo->exec("ALTER TABLE `remitos` ADD COLUMN `numero_guia` varchar(100) DEFAULT NULL AFTER `agencia_id`");
            }

            // Asegurar columnas en movimientos_stock (agencia_id y numero_guia)
            $col_mov_ag = $pdo->query("SHOW COLUMNS FROM `movimientos_stock` LIKE 'agencia_id'")->fetch();
            if (!$col_mov_ag) {
                $pdo->exec("ALTER TABLE `movimientos_stock` ADD COLUMN `agencia_id` int(11) DEFAULT NULL AFTER `tercero_id`");
                $pdo->exec("ALTER TABLE `movimientos_stock` ADD KEY `idx_mov_agencia` (`agencia_id`)");
            }
            $col_mov_guia = $pdo->query("SHOW COLUMNS FROM `movimientos_stock` LIKE 'numero_guia'")->fetch();
            if (!$col_mov_guia) {
                $pdo->exec("ALTER TABLE `movimientos_stock` ADD COLUMN `numero_guia` varchar(100) DEFAULT NULL AFTER `agencia_id`");
            }

            // Asegurar columna remitos estado
            $stmt_col = $pdo->query("SHOW COLUMNS FROM `remitos` LIKE 'estado'");
            $col_info = $stmt_col->fetch(PDO::FETCH_ASSOC);
            if ($col_info && strpos($col_info['Type'], "'anulado'") === false) {
                $pdo->exec("ALTER TABLE `remitos` MODIFY COLUMN `estado` ENUM('borrador','emitido','entregado','anulado') DEFAULT 'borrador'");
            }

            // Asegurar columna movimientos_stock estado (backorders usan 'anulado')
            $stmt_col_mov = $pdo->query("SHOW COLUMNS FROM `movimientos_stock` LIKE 'estado'");
            $col_info_mov = $stmt_col_mov->fetch(PDO::FETCH_ASSOC);
            if ($col_info_mov && strpos($col_info_mov['Type'], "'anulado'") === false) {
                $pdo->exec("ALTER TABLE `movimientos_stock` MODIFY COLUMN `estado` ENUM('pendiente','revisado_operario','aprobado','rechazado','anulado','backorder') NOT NULL");
            }

            // Asegurar columnas de trazabilidad de entrega en remitos
            $col_rem_fent = $pdo->query("SHOW COLUMNS FROM `remitos` LIKE 'fecha_entrega'")->fetch();
            if (!$col_rem_fent) {
                $pdo->exec("ALTER TABLE `remitos` ADD COLUMN `fecha_entrega` datetime DEFAULT NULL AFTER `fecha_emision`");
            }
            $col_rem_uent = $pdo->query("SHOW COLUMNS FROM `remitos` LIKE 'usuario_entrega_id'")->fetch();
            if (!$col_rem_uent) {
                $pdo->exec("ALTER TABLE `remitos` ADD COLUMN `usuario_entrega_id` int(11) DEFAULT NULL AFTER `fecha_entrega`");
                $pdo->exec("ALTER TABLE `remitos` ADD KEY `idx_remitos_usuario_entrega` (`usuario_entrega_id`)");
            }
            $col_rem_rec = $pdo->query("SHOW COLUMNS FROM `remitos` LIKE 'receptor_nombre'")->fetch();
            if (!$col_rem_rec) {
                $pdo->exec("ALTER TABLE `remitos` ADD COLUMN `receptor_nombre` varchar(150) DEFAULT NULL AFTER `usuario_entrega_id`");
            }

            // Índices para reportes de movimientos (fecha y filtros frecuentes)
            $indices_mov = [
                'idx_mov_fecha'          => 'fecha',
                'idx_mov_cliente_fecha'  => 'cliente_id, fecha',
                'idx_mov_producto_fecha' => 'producto_id, fecha',
                'idx_mov_tipo_fecha'     => 'tipo, fecha',
            ];
            $idx_existentes = [];
            foreach ($pdo->query("SHOW INDEX FROM `movimientos_stock`")->fetchAll(PDO::FETCH_ASSOC) as $fila_idx) {
                $idx_existentes[$fila_idx['Key_name']] = true;
            }
            foreach ($indices_mov as $nombre_indice => $columnas) {
                if (!isset($idx_existentes[$nombre_indice])) {
                    $cols_sql = '`' . str_replace(', ', '`,`', $columnas) . '`';
                    $pdo->exec("ALTER TABLE `movimientos_stock` ADD KEY `{$nombre_indice}` ({$cols_sql})");
                }
            }
        } catch (\Throwable $e) {
            // Silencioso para no romper requests en producción
            error_log("Aviso en asegurar_permisos_movimientos: " . $e->getMessage());
        }
    }

    /**
     * Indica si existe la tabla `pedidos` en la base actual (consulta pura sin DDL).
     */
    function tabla_pedidos_existe(PDO $pdo): bool {
        static $existe = null;
        if ($existe !== null) {
            return $existe;
        }
        try {
            $stmt = $pdo->query("
                SELECT 1
                FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'pedidos'
                LIMIT 1
            ");
            $existe = (bool)($stmt && $stmt->fetchColumn());
        } catch (\Throwable $e) {
            $existe = false;
        }
        return $existe;
    }

    /**
     * Marca como 'anulado' (o elimina físicamente si $eliminar_fisico = true) cualquier pedido
     * importado asociado a $grupo_operacion, liberando además el hash de `importaciones`
     * si todos los pedidos de esa importación quedaron anulados/eliminados.
     */
    function anular_pedido_por_grupo(PDO $pdo, string $grupo_operacion, bool $eliminar_fisico = false): void {
        $grupo_operacion = trim($grupo_operacion);
        if ($grupo_operacion === '' || !tabla_pedidos_existe($pdo)) {
            return;
        }

        $stmt_ped = $pdo->prepare("SELECT id, importacion_id, estado FROM pedidos WHERE grupo_operacion = ?");
        $stmt_ped->execute([$grupo_operacion]);
        $filas = $stmt_ped->fetchAll(PDO::FETCH_ASSOC);
        if (empty($filas)) {
            return;
        }

        if ($eliminar_fisico) {
            $pdo->prepare("DELETE FROM pedidos WHERE grupo_operacion = ?")
                ->execute([$grupo_operacion]);
        } else {
            $pdo->prepare("UPDATE pedidos SET estado = 'anulado' WHERE grupo_operacion = ? AND estado != 'anulado'")
                ->execute([$grupo_operacion]);
        }

        $imp_ids = array_values(array_unique(array_filter(array_map(
            static fn($r) => !empty($r['importacion_id']) ? (int)$r['importacion_id'] : 0,
            $filas
        ))));
        foreach ($imp_ids as $imp_id) {
            $stmt_act = $pdo->prepare("SELECT COUNT(*) FROM pedidos WHERE importacion_id = ? AND estado = 'procesado'");
            $stmt_act->execute([$imp_id]);
            if ((int)$stmt_act->fetchColumn() === 0) {
                $pdo->prepare("UPDATE importaciones SET hash = NULL WHERE id = ?")
                    ->execute([$imp_id]);
            }
        }
    }

    /**
     * Sincroniza el estado del remito y del pedido importado de un `grupo_operacion`
     * según los estados reales de todos sus renglones en `movimientos_stock`:
     *  - Si TODOS los renglones están en ('rechazado', 'anulado') -> remito 'anulado' y pedido 'anulado'.
     *  - Si hay >= 1 renglón 'aprobado' y 0 en ('pendiente', 'revisado_operario') -> remito 'borrador' pasa a 'emitido'.
     *  - Si hay 0 'aprobado' y quedan renglones en ('pendiente', 'revisado_operario', 'backorder') -> remito 'emitido' vuelve a 'borrador'.
     */
    function sincronizar_estado_grupo_operacion(PDO $pdo, string $grupo_operacion, string $motivo_anulacion = ''): void {
        $grupo_operacion = trim($grupo_operacion);
        if ($grupo_operacion === '') {
            return;
        }

        $stmt = $pdo->prepare("
            SELECT
                COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN estado IN ('rechazado', 'anulado') THEN 1 ELSE 0 END), 0) AS cancelados,
                COALESCE(SUM(CASE WHEN estado = 'aprobado' THEN 1 ELSE 0 END), 0) AS aprobados,
                COALESCE(SUM(CASE WHEN estado IN ('pendiente', 'revisado_operario') THEN 1 ELSE 0 END), 0) AS en_flujo,
                COALESCE(SUM(CASE WHEN estado = 'backorder' THEN 1 ELSE 0 END), 0) AS en_backorder
            FROM movimientos_stock
            WHERE grupo_operacion = ?
        ");
        $stmt->execute([$grupo_operacion]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$res || (int)$res['total'] === 0) {
            return;
        }

        $cancelados   = (int)$res['cancelados'];
        $aprobados    = (int)$res['aprobados'];
        $en_flujo     = (int)$res['en_flujo'];
        $en_backorder = (int)$res['en_backorder'];

        if ($aprobados === 0 && $en_flujo === 0 && $en_backorder === 0 && $cancelados > 0) {
            $motivo_limpio = trim($motivo_anulacion);
            $leyenda = $motivo_limpio !== '' ? "[ANULADO]: {$motivo_limpio}" : "[ANULADO]";
            $stmt_rem = $pdo->prepare("
                UPDATE remitos
                SET estado = 'anulado',
                    condiciones_entrega = CONCAT(
                        COALESCE(condiciones_entrega, ''),
                        IF(condiciones_entrega IS NULL OR condiciones_entrega = '', '', ' | '),
                        ?
                    ),
                    updated_at = NOW()
                WHERE grupo_operacion = ? AND estado != 'anulado'
            ");
            $stmt_rem->execute([$leyenda, $grupo_operacion]);

            anular_pedido_por_grupo($pdo, $grupo_operacion, false);
        } elseif ($aprobados > 0 && $en_flujo === 0) {
            $pdo->prepare("UPDATE remitos SET estado = 'emitido', updated_at = NOW() WHERE grupo_operacion = ? AND estado = 'borrador'")
                ->execute([$grupo_operacion]);
        } elseif ($aprobados === 0 && ($en_flujo > 0 || $en_backorder > 0)) {
            $pdo->prepare("UPDATE remitos SET estado = 'borrador', updated_at = NOW() WHERE grupo_operacion = ? AND estado = 'emitido'")
                ->execute([$grupo_operacion]);
        }
    }

    /**
     * Cancela o anula una operación o movimiento pendiente.
     * Cambia el estado del movimiento a 'rechazado', pone cantidad_revisada en 0,
     * sincroniza el remito y pedido a 'anulado' cuando ya no quedan renglones activos/aprobados,
     * libera el stock reservado y registra auditoría.
     *
     * @param PDO $pdo
     * @param string|null $grupo_operacion
     * @param int $usuario_id
     * @param string $motivo
     * @param int|null $movimiento_id
     * @param array|null $ids_especificos Renglones puntuales a cancelar dentro del grupo (ej. saldo 0 parcial)
     * @return array
     */
    function cancelar_operacion_stock(PDO $pdo, ?string $grupo_operacion, int $usuario_id, string $motivo, ?int $movimiento_id = null, ?array $ids_especificos = null): array {
        $motivo = trim($motivo);
        if (empty($motivo)) {
            throw new InvalidArgumentException("El motivo de la anulación es obligatorio.");
        }
        $ids_limpios = array_values(array_unique(array_filter(array_map('intval', $ids_especificos ?? []), static fn($v) => $v > 0)));
        if (empty($grupo_operacion) && empty($movimiento_id) && empty($ids_limpios)) {
            throw new InvalidArgumentException("Debe especificarse el grupo de operación o el ID de movimiento.");
        }

        require_once __DIR__ . '/audit.php';
        asegurar_permisos_movimientos($pdo);

        // Nombre de usuario para la traza
        $stmt_u = $pdo->prepare("SELECT username, nombre FROM usuarios WHERE id = ?");
        $stmt_u->execute([$usuario_id]);
        $u_data = $stmt_u->fetch(PDO::FETCH_ASSOC);
        $usuario_nom = $u_data['nombre'] ?? $u_data['username'] ?? "Usuario #{$usuario_id}";

        // Obtener movimientos objetivo
        if (!empty($ids_limpios)) {
            $marks_ids = implode(',', array_fill(0, count($ids_limpios), '?'));
            $sql_sel = "SELECT id, estado, tipo, cantidad, stock_id, producto_id, grupo_operacion FROM movimientos_stock WHERE id IN ({$marks_ids})";
            $params_sel = $ids_limpios;
            if (!empty($grupo_operacion)) {
                $sql_sel .= " AND grupo_operacion = ?";
                $params_sel[] = $grupo_operacion;
            }
            $stmt = $pdo->prepare($sql_sel);
            $stmt->execute($params_sel);
        } elseif (!empty($grupo_operacion)) {
            $stmt = $pdo->prepare("SELECT id, estado, tipo, cantidad, stock_id, producto_id, grupo_operacion FROM movimientos_stock WHERE grupo_operacion = ?");
            $stmt->execute([$grupo_operacion]);
        } else {
            $stmt = $pdo->prepare("SELECT id, estado, tipo, cantidad, stock_id, producto_id, grupo_operacion FROM movimientos_stock WHERE id = ?");
            $stmt->execute([$movimiento_id]);
        }
        $movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($movimientos)) {
            throw new RuntimeException("No se encontraron movimientos para la operación indicada.");
        }

        // Si ya hay movimientos aprobados entre los objetivos, no permitir anulación silenciosa que descuadre inventario
        foreach ($movimientos as $m) {
            if ($m['estado'] === 'aprobado') {
                throw new RuntimeException("No se puede anular una operación que ya contiene movimientos aprobados en el stock físico.");
            }
        }

        $yaEnTransaccion = $pdo->inTransaction();
        if (!$yaEnTransaccion) {
            $pdo->beginTransaction();
        }

        try {
            $ids = array_column($movimientos, 'id');
            $inQuery = implode(',', array_fill(0, count($ids), '?'));
            $marca = date('d/m/Y H:i');
            $nota = "[ANULADO {$marca} por {$usuario_nom}]: {$motivo}";

            // Si existe la columna rechazo_resuelto, marcar las anulaciones formales como resueltas
            // para que no queden colgadas en rechazados_ajuste.php
            $set_resuelto = '';
            try {
                $col_rr = $pdo->query("
                    SELECT 1 FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = 'movimientos_stock' AND column_name = 'rechazo_resuelto'
                    LIMIT 1
                ");
                if ($col_rr && $col_rr->fetchColumn()) {
                    $set_resuelto = 'rechazo_resuelto = 1,';
                }
            } catch (\Throwable $e) {}

            $stmt_upd = $pdo->prepare("
                UPDATE movimientos_stock
                SET estado = 'rechazado',
                    {$set_resuelto}
                    cantidad_revisada = 0,
                    fecha_revision_operario = COALESCE(fecha_revision_operario, NOW()),
                    revisor_operario_id = COALESCE(revisor_operario_id, ?),
                    comentario_operario = CONCAT(COALESCE(comentario_operario, ''), IF(comentario_operario IS NULL OR comentario_operario = '', '', ' | '), ?),
                    comentario_supervisor = CONCAT(COALESCE(comentario_supervisor, ''), IF(comentario_supervisor IS NULL OR comentario_supervisor = '', '', ' | '), ?)
                WHERE id IN ({$inQuery})
            ");
            $params = array_merge([$usuario_id, $nota, $nota], $ids);
            $stmt_upd->execute($params);

            // Sincronizar remito(s) y pedido(s) asociados: solo se anulan si no quedan renglones activos/aprobados en el grupo
            $grupos = array_filter(array_unique(array_column($movimientos, 'grupo_operacion')));
            foreach ($grupos as $grp) {
                sincronizar_estado_grupo_operacion($pdo, (string)$grp, $motivo);
            }

            // Registrar auditoría
            $desc = "Operación stock cancelada/anulada. Grupo: " . ($grupo_operacion ?: (reset($grupos) ?: 'N/A')) . 
                    ", Movimientos IDs: " . implode(',', $ids) . 
                    ". Motivo: {$motivo}";
            registrar_auditoria($pdo, 'OPERACION_STOCK_CANCELADA', $desc, $usuario_id);

            if (!$yaEnTransaccion) {
                $pdo->commit();
            }

            return [
                'success' => true,
                'mensaje' => 'Operación anulada correctamente y reserva de stock liberada.',
                'afectados' => count($ids)
            ];
        } catch (\Throwable $e) {
            if (!$yaEnTransaccion && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Elimina físicamente una operación o movimiento pendiente (exclusivo para administradores).
     *
     * @param PDO $pdo
     * @param string|null $grupo_operacion
     * @param int $usuario_id
     * @param string $motivo
     * @param int|null $movimiento_id
     * @return array
     */
    function eliminar_operacion_stock(PDO $pdo, ?string $grupo_operacion, int $usuario_id, string $motivo, ?int $movimiento_id = null): array {
        $motivo = trim($motivo);
        if (empty($motivo)) {
            throw new InvalidArgumentException("El motivo de eliminación es obligatorio.");
        }
        if (empty($grupo_operacion) && empty($movimiento_id)) {
            throw new InvalidArgumentException("Debe especificarse el grupo de operación o el ID de movimiento.");
        }

        require_once __DIR__ . '/audit.php';
        asegurar_permisos_movimientos($pdo);

        $stmt_u = $pdo->prepare("SELECT username, nombre FROM usuarios WHERE id = ?");
        $stmt_u->execute([$usuario_id]);
        $u_data = $stmt_u->fetch(PDO::FETCH_ASSOC);
        $usuario_nom = $u_data['nombre'] ?? $u_data['username'] ?? "Usuario #{$usuario_id}";

        if (!empty($grupo_operacion)) {
            $stmt = $pdo->prepare("SELECT id, estado, grupo_operacion FROM movimientos_stock WHERE grupo_operacion = ?");
            $stmt->execute([$grupo_operacion]);
        } else {
            $stmt = $pdo->prepare("SELECT id, estado, grupo_operacion FROM movimientos_stock WHERE id = ?");
            $stmt->execute([$movimiento_id]);
        }
        $movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($movimientos)) {
            throw new RuntimeException("No se encontraron movimientos para eliminar.");
        }

        foreach ($movimientos as $m) {
            if ($m['estado'] === 'aprobado') {
                throw new RuntimeException("No se puede eliminar un movimiento que ya fue aprobado.");
            }
        }

        $yaEnTransaccion = $pdo->inTransaction();
        if (!$yaEnTransaccion) {
            $pdo->beginTransaction();
        }

        try {
            $ids = array_column($movimientos, 'id');
            $inQuery = implode(',', array_fill(0, count($ids), '?'));
            $grupos = array_filter(array_unique(array_column($movimientos, 'grupo_operacion')));

            // Eliminar primero los movimientos seleccionados
            $stmt_del = $pdo->prepare("DELETE FROM movimientos_stock WHERE id IN ({$inQuery})");
            $stmt_del->execute($ids);

            // Si el grupo quedó vacío, eliminar remito borrador/anulado y pedido asociado; si quedan renglones, sincronizar
            $stmt_restantes = $pdo->prepare("SELECT COUNT(*) FROM movimientos_stock WHERE grupo_operacion = ?");
            foreach ($grupos as $grp) {
                $stmt_restantes->execute([$grp]);
                if ((int)$stmt_restantes->fetchColumn() === 0) {
                    $pdo->prepare("DELETE FROM remitos WHERE grupo_operacion = ? AND estado IN ('borrador', 'anulado')")
                        ->execute([$grp]);
                    anular_pedido_por_grupo($pdo, (string)$grp, true);
                } else {
                    sincronizar_estado_grupo_operacion($pdo, (string)$grp, $motivo);
                }
            }

            // Registrar auditoría
            $desc = "Operación eliminada físicamente por {$usuario_nom}. Grupo: " . ($grupo_operacion ?: (reset($grupos) ?: 'N/A')) . 
                    ", Movimientos IDs eliminados: " . implode(',', $ids) . 
                    ". Motivo: {$motivo}";
            registrar_auditoria($pdo, 'OPERACION_STOCK_ELIMINADA', $desc, $usuario_id);

            if (!$yaEnTransaccion) {
                $pdo->commit();
            }

            return [
                'success' => true,
                'mensaje' => 'Operación eliminada físicamente de la base de datos.',
                'eliminados' => count($ids)
            ];
        } catch (\Throwable $e) {
            if (!$yaEnTransaccion && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

<?php

function msm_session_secure_start(): void {
    if (session_status() === PHP_SESSION_NONE) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (intval($_SERVER['SERVER_PORT'] ?? 0) === 443);
        session_set_cookie_params(['lifetime'=>0,'path'=>'/','httponly'=>true,'samesite'=>'Lax','secure'=>$https]);
        session_start();
    }
}

msm_session_secure_start();

require_once __DIR__.'/../config/db.php';

// =============================================================================
// FUNCIONES BASE DE SESIÓN
// =============================================================================

function is_logged_in(): bool {
    return isset($_SESSION['user_id']);
}

function require_login(): void {
    if (!is_logged_in()) {
        header('Location: /public/login.php');
        exit;
    }
}

function msm_get_current_user(PDO $pdo): ?array {
    if (!is_logged_in()) return null;
    $stmt = $pdo->prepare("SELECT * FROM usuarios WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// =============================================================================
// SISTEMA DE PERMISOS GRANULARES (RBAC con permisos directos)
// =============================================================================

/**
 * Carga todos los permisos del usuario desde la BD y los almacena en caché de sesión.
 * Lógica de prioridad: deny_directo > grant_directo > permiso_de_rol
 *
 * @param int $uid  ID del usuario
 * @param PDO $pdo  Conexión a la base de datos
 * @return array    ['rol' => [...], 'grant' => [...], 'deny' => [...]]
 */
function _load_user_permissions(int $uid, PDO $pdo): array {
    $cache = ['rol' => [], 'grant' => [], 'deny' => []];

    // 1. Permisos heredados del rol
    $stmt = $pdo->prepare("
        SELECT p.clave
        FROM usuarios u
        JOIN rol_permisos rp ON rp.rol_id = u.rol_id
        JOIN permisos p ON p.id = rp.permiso_id
        WHERE u.id = ?
    ");
    $stmt->execute([$uid]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $clave) {
        $cache['rol'][$clave] = true;
    }

    // 2. Overrides directos del usuario (grant o deny)
    $stmt = $pdo->prepare("
        SELECT p.clave, up.concedido
        FROM usuario_permisos up
        JOIN permisos p ON p.id = up.permiso_id
        WHERE up.usuario_id = ?
    ");
    $stmt->execute([$uid]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['concedido']) {
            $cache['grant'][$row['clave']] = true;
        } else {
            $cache['deny'][$row['clave']] = true;
        }
    }

    return $cache;
}

/**
 * Devuelve la versión global de permisos almacenada en `configuracion` (cacheada por request).
 */
function _get_permissions_version(PDO $pdo): string {
    static $version_req = null;
    if ($version_req !== null) {
        return $version_req;
    }
    try {
        $stmt = $pdo->query("SELECT valor FROM configuracion WHERE clave = 'permisos_version' LIMIT 1");
        $val = $stmt ? $stmt->fetchColumn() : false;
        $version_req = ($val !== false && $val !== null) ? (string)$val : '0';
    } catch (\Throwable $e) {
        $version_req = '0';
    }
    return $version_req;
}

/**
 * Invalida la caché de permisos del usuario en sesión y opcionalmente
 * incrementa la versión global en BD para invalidar otras sesiones activas.
 *
 * @param int|null $uid  ID del usuario a invalidar. Si null, invalida el usuario actual.
 */
function invalidate_permission_cache(?int $uid = null, ?PDO $pdo = null): void {
    if ($uid === null) {
        unset($_SESSION['_permisos_cache'], $_SESSION['_permisos_version']);
    } else {
        unset($_SESSION['_permisos_cache'][$uid], $_SESSION['_permisos_version']);
    }
    if ($pdo !== null) {
        try {
            $nueva_ver = (string)microtime(true);
            $pdo->prepare("
                INSERT INTO configuracion (clave, valor) VALUES ('permisos_version', ?)
                ON DUPLICATE KEY UPDATE valor = VALUES(valor)
            ")->execute([$nueva_ver]);
        } catch (\Throwable $e) {
            error_log("Aviso invalidando permisos_version: " . $e->getMessage());
        }
    }
}

/**
 * Verifica si el usuario actual tiene un permiso específico.
 * Prioridad: DENY directo > GRANT directo > permiso de rol
 *
 * @param string $permiso  Clave del permiso (ej: 'stock.entrada.crear')
 * @param PDO    $pdo      Conexión a la base de datos
 * @return bool
 */
function can(string $permiso, PDO $pdo): bool {
    if (!is_logged_in()) return false;

    $uid = (int) $_SESSION['user_id'];
    $ver_actual = _get_permissions_version($pdo);

    // Recargar caché si no existe o si el admin actualizó permisos en otra sesión
    if (!isset($_SESSION['_permisos_cache'][$uid]) || ($_SESSION['_permisos_version'] ?? '') !== $ver_actual) {
        // Verificar que las tablas de permisos existen antes de consultar
        try {
            $_SESSION['_permisos_cache'][$uid] = _load_user_permissions($uid, $pdo);
            $_SESSION['_permisos_version'] = $ver_actual;
        } catch (\Exception $e) {
            // Si las tablas aún no existen (migración pendiente), fallback a user_has_role
            return false;
        }
    }

    $cache = $_SESSION['_permisos_cache'][$uid];

    // 1. DENY directo tiene precedencia absoluta
    if (isset($cache['deny'][$permiso])) return false;

    // 2. GRANT directo tiene segunda precedencia
    if (isset($cache['grant'][$permiso])) return true;

    // 3. Permiso heredado del rol
    return isset($cache['rol'][$permiso]);
}

/**
 * Requiere un permiso específico. Si no lo tiene, detiene la ejecución con 403.
 *
 * @param string $permiso  Clave del permiso (ej: 'admin.configuracion')
 * @param PDO    $pdo      Conexión a la base de datos
 */
function require_permission(string $permiso, PDO $pdo): void {
    if (!is_logged_in()) {
        header('Location: /public/login.php');
        exit;
    }
    if (!can($permiso, $pdo)) {
        http_response_code(403);
        die("Acceso denegado. Se requiere el permiso: <strong>" . htmlspecialchars($permiso) . "</strong>");
    }
}

// =============================================================================
// FUNCIONES LEGACY — Mantenidas por retrocompatibilidad durante la migración
// NOTA: Estas funciones serán eliminadas en versiones futuras.
//       Migrar al uso de can() y require_permission()
// =============================================================================

/**
 * @deprecated Usar can() con los permisos correspondientes al rol
 */
function user_has_role($roles_names, PDO $pdo): bool {
    if (!is_logged_in()) return false;
    if (!is_array($roles_names)) {
        $roles_names = [$roles_names];
    }
    // Normalizar nombres (la BD tiene mayúsculas: 'Admin', 'Operador', etc.)
    $roles_upper = array_map('ucfirst', array_map('strtolower', $roles_names));
    $placeholders = implode(',', array_fill(0, count($roles_upper), '?'));
    $stmt = $pdo->prepare(
        "SELECT 1 FROM usuarios u JOIN roles r ON u.rol_id = r.id
         WHERE u.id = ? AND r.nombre IN ($placeholders)"
    );
    $stmt->execute(array_merge([$_SESSION['user_id']], $roles_upper));
    return $stmt->fetchColumn() ? true : false;
}

/**
 * @deprecated Usar require_permission('stock.revision.operario') o similar
 */
function require_operador(): void {
    global $pdo;
    if (!is_logged_in()) {
        header('Location: /public/login.php');
        exit;
    }
    // Mismo criterio que operador/login.php: Operador (1) o Admin (3)
    $rol_operador = (int) ($_SESSION['rol_id'] ?? 0);
    if (!in_array($rol_operador, [1, 3], true)) {
        http_response_code(403);
        die("Acceso denegado. Se requiere rol de Operador o Administrador.");
    }
}

/**
 * @deprecated Usar require_permission('admin.configuracion') o similar
 */
function require_admin(): void {
    global $pdo;
    if (!is_logged_in()) {
        header('Location: /public/login.php');
        exit;
    }
    if (!can('admin.configuracion', $pdo)) {
        http_response_code(403);
        die("Acceso denegado. Se requiere rol de Administrador.");
    }
}

// =============================================================================
// CSRF PROTECTION
// =============================================================================

function generate_csrf_token(): string {
    if (session_status() === PHP_SESSION_NONE) {
        msm_session_secure_start();
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validate_csrf_token($submitted_token): bool {
    if (session_status() === PHP_SESSION_NONE) {
        msm_session_secure_start();
    }
    if (
        !isset($_SESSION['csrf_token']) ||
        !is_string($submitted_token) ||
        !hash_equals($_SESSION['csrf_token'], $submitted_token)
    ) {
        return false;
    }
    return true;
}

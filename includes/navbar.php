<?php
/**
 * Navbar compartido del WMS.
 *
 * Replica el menú superior del dashboard (mismo gradiente y estructura) y lo
 * hace disponible en todas las páginas. Los ítems se muestran según permisos.
 *
 * Uso:  render_navbar($pdo, 'operaciones'|'maestros'|'almacen'|'reportes'|'config'|'dashboard');
 */

if (!function_exists('msm_nav_perm')) {
    function msm_nav_perm(string $permiso, ?PDO $pdo): bool
    {
        if (!$pdo || !function_exists('can')) {
            return false;
        }
        try {
            return (bool) can($permiso, $pdo);
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('render_navbar_operador')) {
    /**
     * Barra reducida del área de operador.
     *
     * El operador trabaja en un circuito cerrado (revisar entradas/salidas,
     * consultar stock, contar inventario). No debe ver los menús de maestros,
     * reportes ni configuración, aunque su rol tenga otros permisos.
     */
    function render_navbar_operador(): void
    {
        $usuario = (string) ($_SESSION['nombre'] ?? $_SESSION['username'] ?? '');
        ?>
<style>
.msm-nav{background:linear-gradient(135deg,#1976d2 0%,#7b1fa2 100%);box-shadow:0 2px 10px rgba(0,0,0,.1);position:relative;z-index:1030;margin:0 0 1.25rem;font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif}
.msm-nav *{box-sizing:border-box}
.msm-nav-inner{max-width:1320px;margin:0 auto;padding:.55rem 1rem;display:flex;align-items:center;gap:1rem;flex-wrap:wrap}
.msm-nav-brand{color:#fff;text-decoration:none;font-weight:700;font-size:1.25rem;display:inline-flex;align-items:center;gap:.5rem;white-space:nowrap}
.msm-nav-brand:hover{color:#fff;text-decoration:none}
.msm-nav-burger{display:none;background:transparent;border:1px solid rgba(255,255,255,.55);color:#fff;border-radius:8px;padding:.2rem .55rem;font-size:1.15rem;line-height:1.2;cursor:pointer}
.msm-nav-menu{display:flex;align-items:center;justify-content:space-between;gap:1rem;flex:1;min-width:0;flex-wrap:nowrap}
.msm-nav-links{display:flex;align-items:center;gap:.1rem;flex-wrap:nowrap}
.msm-nav-right{display:flex;align-items:center;gap:.35rem;margin-left:auto}
.msm-nav-link{color:#fff!important;text-decoration:none!important;padding:.45rem .6rem;border-radius:8px;font-size:.92rem;line-height:1.2;display:inline-flex;align-items:center;gap:.35rem;background:transparent;border:0;white-space:nowrap}
.msm-nav-link:hover,.msm-nav-link.active{background:rgba(255,255,255,.2);color:#fff!important;text-decoration:none!important}
.msm-nav-user{color:rgba(255,255,255,.92);font-size:.85rem;padding:.3rem .45rem;white-space:nowrap;max-width:160px;overflow:hidden;text-overflow:ellipsis}
@media (max-width:1100px){
 .msm-nav-burger{display:inline-block;margin-left:auto}
 .msm-nav-menu{display:none;flex:1 0 100%;flex-direction:column;align-items:stretch;width:100%;gap:.25rem}
 .msm-nav.open .msm-nav-menu{display:flex}
 .msm-nav-links,.msm-nav-right{flex-direction:column;align-items:stretch;gap:.15rem;margin-left:0}
 .msm-nav-right{border-top:1px solid rgba(255,255,255,.25);padding-top:.4rem;margin-top:.3rem}
}
</style>
<nav class="msm-nav msm-nav-operador" id="msmNav" aria-label="Navegación de operador">
  <div class="msm-nav-inner">
    <a class="msm-nav-brand" href="/operador/dashboard.php">
      <i class="bi bi-grid-1x2-fill"></i><span>Panel de Operador</span>
    </a>
    <button type="button" class="msm-nav-burger" aria-label="Abrir menú" aria-controls="msmNavMenu" aria-expanded="false">☰</button>
    <div class="msm-nav-menu" id="msmNavMenu">
      <div class="msm-nav-links">
        <a class="msm-nav-link" href="/operador/dashboard.php"><i class="bi bi-house-door"></i> Inicio</a>
        <a class="msm-nav-link" href="/operador/pendientes.php?tipo=entrada"><i class="bi bi-box-arrow-in-down"></i> Revisar Entradas</a>
        <a class="msm-nav-link" href="/operador/pendientes.php?tipo=salida"><i class="bi bi-box-arrow-up"></i> Revisar Salidas</a>
        <a class="msm-nav-link" href="/operador/consulta.php"><i class="bi bi-search"></i> Consultar Stock</a>
        <a class="msm-nav-link" href="/operador/inventario.php"><i class="bi bi-clipboard-check"></i> Inventario</a>
      </div>
      <div class="msm-nav-right">
        <?php if ($usuario !== ''): ?><span class="msm-nav-user"><i class="bi bi-person-circle"></i> <?= htmlspecialchars($usuario) ?></span><?php endif; ?>
        <a class="msm-nav-link" href="/operador/logout.php"><i class="bi bi-box-arrow-right"></i> Salir</a>
      </div>
    </div>
  </div>
</nav>
<script>
(function () {
  if (window.msmNavReady) { return; }
  window.msmNavReady = true;
  document.addEventListener('click', function (e) {
    var burger = e.target.closest('.msm-nav-burger');
    if (burger) {
      var nav = burger.closest('.msm-nav');
      var abierto = nav.classList.toggle('open');
      burger.setAttribute('aria-expanded', abierto ? 'true' : 'false');
      return;
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      var nav = document.querySelector('.msm-nav.open');
      if (nav) { nav.classList.remove('open'); }
    }
  });
})();
</script>
        <?php
    }
}

if (!function_exists('render_navbar')) {
    function render_navbar(?PDO $pdo = null, string $active = ''): void
    {
        if ($pdo === null) {
            global $pdo;
        }
        if (!$pdo) {
            return;
        }

        // El operador tiene su propio menú reducido, sin acceso a los
        // módulos de administración aunque su rol tenga permisos extra.
        if ((int) ($_SESSION['rol_id'] ?? 0) === 1) {
            render_navbar_operador();
            return;
        }

        $usuario = (string) ($_SESSION['nombre'] ?? $_SESSION['username'] ?? '');
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $noLeidas = 0;
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM notificaciones WHERE usuario_id = ? AND leido = 0");
            $stmt->execute([$userId]);
            $noLeidas = (int) $stmt->fetchColumn();
        } catch (Throwable $e) {
            $noLeidas = 0;
        }

        // Operaciones
        $opEntrada = msm_nav_perm('stock.entrada.crear', $pdo);
        $opSalida  = msm_nav_perm('stock.salida.crear', $pdo);
        $opImport  = $opSalida;
        $opPend    = msm_nav_perm('stock.pendientes.ver', $pdo);
        $opSup     = msm_nav_perm('stock.revision.supervisor', $pdo);
        $opBack    = msm_nav_perm('stock.backorders.ver', $pdo);
        $opRem     = msm_nav_perm('remitos.ver', $pdo);
        $opAny     = $opEntrada || $opSalida || $opPend || $opSup || $opBack || $opRem;

        // Maestros
        $mProd  = msm_nav_perm('productos.ver', $pdo);
        $mCli   = msm_nav_perm('clientes.ver', $pdo);
        $mTer   = msm_nav_perm('terceros.ver', $pdo);
        $mAgen  = msm_nav_perm('agencias.ver', $pdo);
        $mAny   = $mProd || $mCli || $mTer || $mAgen;

        // Almacén
        $alStock = msm_nav_perm('stock.ver', $pdo);

        // Reportes
        $repVer   = msm_nav_perm('reportes.ver', $pdo);
        $repMay   = msm_nav_perm('reportes.mayores.ver', $pdo);
        $repHist  = msm_nav_perm('reportes.historial.ver', $pdo);
        $repAny   = $repVer || $repMay || $repHist;

        // Configuración
        $cfgAdmin = msm_nav_perm('admin.configuracion', $pdo);
        $cfgUsers = msm_nav_perm('usuarios.ver', $pdo);
        $cfgAudit = msm_nav_perm('admin.auditoria.ver', $pdo);
        $cfgRoles = msm_nav_perm('roles.ver', $pdo);
        $cfgAny   = $cfgAdmin || $cfgUsers || $cfgAudit || $cfgRoles;

        $act = static function (string $seccion) use ($active): string {
            return $seccion === $active ? ' active' : '';
        };
        ?>
<style>
.msm-nav{background:linear-gradient(135deg,#1976d2 0%,#7b1fa2 100%);box-shadow:0 2px 10px rgba(0,0,0,.1);position:relative;z-index:1030;margin:0 0 1.5rem;font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif}
.msm-nav *{box-sizing:border-box}
.msm-nav-inner{max-width:1320px;margin:0 auto;padding:.55rem 1rem;display:flex;align-items:center;gap:1rem;flex-wrap:wrap}
.msm-nav-brand{color:#fff;text-decoration:none;font-weight:700;font-size:1.3rem;display:inline-flex;align-items:center;gap:.5rem;white-space:nowrap}
.msm-nav-brand:hover{color:#fff;text-decoration:none}
.msm-nav-burger{display:none;background:transparent;border:1px solid rgba(255,255,255,.55);color:#fff;border-radius:8px;padding:.2rem .55rem;font-size:1.15rem;line-height:1.2;cursor:pointer}
.msm-nav-menu{display:flex;align-items:center;justify-content:space-between;gap:1rem;flex:1;min-width:0;flex-wrap:nowrap}
.msm-nav-links{display:flex;align-items:center;gap:.05rem;flex-wrap:nowrap}
.msm-nav-right{display:flex;align-items:center;gap:.35rem;margin-left:auto}
.msm-nav-link{color:#fff!important;text-decoration:none!important;padding:.45rem .55rem;border-radius:8px;font-size:.93rem;line-height:1.2;display:inline-flex;align-items:center;gap:.35rem;background:transparent;border:0;cursor:pointer;white-space:nowrap}
.msm-nav-link:hover,.msm-nav-link.active,.msm-nav-link[aria-expanded="true"]{background:rgba(255,255,255,.2);color:#fff!important;text-decoration:none!important}
.msm-nav-caret{font-size:.68rem;opacity:.85;margin-left:.15rem}
.msm-nav-user{color:rgba(255,255,255,.92);font-size:.85rem;padding:.3rem .45rem;white-space:nowrap;max-width:160px;overflow:hidden;text-overflow:ellipsis;display:inline-block;vertical-align:middle}
.msm-nav-badge{background:#ff5252;color:#fff;border-radius:999px;font-size:.68rem;padding:.05rem .35rem;font-weight:700}
.msm-nav-drop{position:relative}
.msm-nav-dropmenu{position:absolute;top:calc(100% + 6px);left:0;min-width:255px;background:#fff;border-radius:10px;box-shadow:0 12px 30px rgba(0,0,0,.18);padding:.4rem;display:none;z-index:1040}
.msm-nav-drop.open>.msm-nav-dropmenu{display:block}
.msm-nav-dropmenu a{display:flex;align-items:center;gap:.5rem;padding:.5rem .65rem;border-radius:7px;color:#2d3748;text-decoration:none;font-size:.9rem;white-space:nowrap}
.msm-nav-dropmenu a:hover{background:#f1f5f9;color:#1a202c}
.msm-nav-dropmenu .msm-nav-sep{height:1px;background:#e2e8f0;margin:.3rem .4rem}
@media (max-width:1100px){
 .msm-nav-burger{display:inline-block;margin-left:auto}
 .msm-nav-inner{row-gap:.35rem}
 .msm-nav-menu{display:none;flex:1 0 100%;flex-direction:column;align-items:stretch;width:100%;gap:.25rem}
 .msm-nav.open .msm-nav-menu{display:flex}
 .msm-nav-links{flex-direction:column;align-items:stretch;gap:.15rem}
 .msm-nav-right{flex-direction:column;align-items:stretch;gap:.15rem;border-top:1px solid rgba(255,255,255,.25);padding-top:.4rem;margin-top:.3rem;margin-left:0}
 .msm-nav-dropmenu{position:static;box-shadow:none;min-width:0;margin-top:.2rem}
 .msm-nav-dropmenu a{padding:.45rem .8rem}
 .msm-nav-user{padding:.35rem .7rem}
}
</style>
<nav class="msm-nav" id="msmNav" aria-label="Navegación principal">
  <div class="msm-nav-inner">
    <a class="msm-nav-brand" href="/public/dashboard.php">
      <i class="bi bi-box-seam"></i><span>MultiStock Pro</span>
    </a>
    <button type="button" class="msm-nav-burger" aria-label="Abrir menú" aria-controls="msmNavMenu" aria-expanded="false">☰</button>
    <div class="msm-nav-menu" id="msmNavMenu">
      <div class="msm-nav-links">
        <?php if ($opAny): ?>
        <div class="msm-nav-drop">
          <button type="button" class="msm-nav-link<?= $act('operaciones') ?>" aria-expanded="false">
            <i class="bi bi-cpu"></i> Operaciones <span class="msm-nav-caret">▾</span>
          </button>
          <div class="msm-nav-dropmenu">
            <?php if ($opEntrada): ?><a href="/stock/entrada.php"><i class="bi bi-box-arrow-in-down"></i> Nueva Entrada</a><?php endif; ?>
            <?php if ($opSalida): ?><a href="/stock/salida.php"><i class="bi bi-box-arrow-up"></i> Nueva Salida</a><?php endif; ?>
            <?php if ($opImport): ?><a href="/importar/fuxion.php"><i class="bi bi-file-earmark-arrow-up"></i> Importar pedidos</a><?php endif; ?>
            <?php if ($opPend || $opSup || $opBack): ?><div class="msm-nav-sep"></div><?php endif; ?>
            <?php if ($opPend): ?><a href="/stock/pendientes_operario.php"><i class="bi bi-clipboard-check"></i> Pendientes de Revisión</a><?php endif; ?>
            <?php if ($opSup): ?><a href="/stock/pendientes_supervisor.php"><i class="bi bi-shield-check"></i> Pendientes de Aprobación</a><?php endif; ?>
            <?php if ($opBack): ?><a href="/stock/backorders.php"><i class="bi bi-hourglass-bottom"></i> Gestionar Backorders</a><?php endif; ?>
            <?php if ($opPend || $opSup): ?><a href="/stock/rechazados_ajuste.php"><i class="bi bi-dash-circle"></i> Rechazados</a><?php endif; ?>
            <?php if ($opRem): ?><div class="msm-nav-sep"></div><a href="/remitos/list.php"><i class="bi bi-receipt"></i> Gestión de Remitos</a><?php endif; ?>
          </div>
        </div>
        <?php endif; ?>

        <?php if ($mAny): ?>
        <div class="msm-nav-drop">
          <button type="button" class="msm-nav-link<?= $act('maestros') ?>" aria-expanded="false">
            <i class="bi bi-archive"></i> Maestros <span class="msm-nav-caret">▾</span>
          </button>
          <div class="msm-nav-dropmenu">
            <?php if ($mProd): ?><a href="/productos/list.php"><i class="bi bi-bag"></i> Productos</a><?php endif; ?>
            <?php if ($mCli): ?><a href="/clientes/list.php"><i class="bi bi-person-badge"></i> Clientes</a><?php endif; ?>
            <?php if ($mTer): ?><a href="/terceros/list.php"><i class="bi bi-people"></i> Terceros</a><?php endif; ?>
            <?php if ($mAgen): ?><a href="/agencias/list.php"><i class="bi bi-building-up"></i> Agencias de Transporte</a><?php endif; ?>
            <div class="msm-nav-sep"></div>
            <a href="/marcas/list.php"><i class="bi bi-bookmark"></i> Marcas</a>
            <a href="/categorias/list.php"><i class="bi bi-grid"></i> Categorías</a>
          </div>
        </div>
        <?php endif; ?>

        <?php if ($alStock): ?>
        <div class="msm-nav-drop">
          <button type="button" class="msm-nav-link<?= $act('almacen') ?>" aria-expanded="false">
            <i class="bi bi-house-door"></i> Almacén <span class="msm-nav-caret">▾</span>
          </button>
          <div class="msm-nav-dropmenu">
            <a href="/stock/list.php"><i class="bi bi-table"></i> Consulta de Stock</a>
            <a href="/depositos/list.php"><i class="bi bi-building"></i> Depósitos</a>
            <a href="/lugares/list.php"><i class="bi bi-geo-alt"></i> Lugares</a>
          </div>
        </div>
        <?php endif; ?>

        <?php if ($repAny): ?>
        <div class="msm-nav-drop">
          <button type="button" class="msm-nav-link<?= $act('reportes') ?>" aria-expanded="false">
            <i class="bi bi-bar-chart"></i> Reportes <span class="msm-nav-caret">▾</span>
          </button>
          <div class="msm-nav-dropmenu">
            <?php if ($repVer): ?>
            <a href="/reportes/reportemov.php"><i class="bi bi-activity"></i> Movimientos</a>
            <a href="/reportes/reportestock.php"><i class="bi bi-calendar2-week"></i> Stock a una fecha</a>
            <?php endif; ?>
            <?php if ($repMay): ?><a href="/reportes/mayores.php"><i class="bi bi-journal-text"></i> Reporte Mayores</a><?php endif; ?>
            <?php if ($repHist): ?><a href="/reportes/historial_revisiones.php"><i class="bi bi-person-check"></i> Historial de Revisiones</a><?php endif; ?>
            <?php if ($repVer): ?><a href="/reportes/reportevencimiento.php"><i class="bi bi-alarm"></i> Próximos a vencer</a><?php endif; ?>
          </div>
        </div>
        <?php endif; ?>

        <?php if ($cfgAny): ?>
        <div class="msm-nav-drop">
          <button type="button" class="msm-nav-link<?= $act('config') ?>" aria-expanded="false">
            <i class="bi bi-gear"></i> Configuración <span class="msm-nav-caret">▾</span>
          </button>
          <div class="msm-nav-dropmenu">
            <?php if ($cfgAdmin): ?><a href="/admin/configuracion.php"><i class="bi bi-sliders"></i> Configuración General</a><?php endif; ?>
            <?php if ($cfgUsers): ?><a href="/usuarios/list.php"><i class="bi bi-person-lines-fill"></i> Usuarios</a><?php endif; ?>
            <?php if ($cfgAdmin): ?><a href="/admin/permisos.php"><i class="bi bi-shield-lock"></i> Gestión de Permisos</a><?php endif; ?>
            <?php if ($cfgAudit): ?><a href="/admin/auditoria.php"><i class="bi bi-journal-text"></i> Log de Auditoría</a><?php endif; ?>
            <?php if ($cfgRoles): ?><a href="/roles/list.php"><i class="bi bi-shield-check"></i> Roles</a><?php endif; ?>
          </div>
        </div>
        <?php endif; ?>
      </div>

      <div class="msm-nav-right">
        <a class="msm-nav-link" href="/notificaciones/historial.php" title="Ver notificaciones">
          <i class="bi bi-bell-fill"></i>
          <?php if ($noLeidas > 0): ?><span class="msm-nav-badge"><?= $noLeidas > 99 ? '99+' : $noLeidas ?></span><?php endif; ?>
        </a>
        <?php if ($usuario !== ''): ?><span class="msm-nav-user"><i class="bi bi-person-circle"></i> <?= htmlspecialchars($usuario) ?></span><?php endif; ?>
        <a class="msm-nav-link" href="/public/logout.php"><i class="bi bi-box-arrow-right"></i> Salir</a>
      </div>
    </div>
  </div>
</nav>
<script>
(function () {
  if (window.msmNavReady) { return; }
  window.msmNavReady = true;
  function cerrarTodos(excepto) {
    document.querySelectorAll('.msm-nav-drop.open').forEach(function (d) {
      if (d !== excepto) {
        d.classList.remove('open');
        var b = d.querySelector('.msm-nav-link');
        if (b) { b.setAttribute('aria-expanded', 'false'); }
      }
    });
  }
  document.addEventListener('click', function (e) {
    var burger = e.target.closest('.msm-nav-burger');
    if (burger) {
      var nav = burger.closest('.msm-nav');
      var abierto = nav.classList.toggle('open');
      burger.setAttribute('aria-expanded', abierto ? 'true' : 'false');
      return;
    }
    var btn = e.target.closest('.msm-nav-drop > .msm-nav-link');
    if (btn) {
      var drop = btn.parentElement;
      var abrir = !drop.classList.contains('open');
      cerrarTodos(drop);
      drop.classList.toggle('open', abrir);
      btn.setAttribute('aria-expanded', abrir ? 'true' : 'false');
      e.preventDefault();
      return;
    }
    cerrarTodos(null);
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { cerrarTodos(null); }
  });
})();
</script>
        <?php
    }
}

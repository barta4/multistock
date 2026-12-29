<?php
/**
 * Helper de paginación server-side compartido.
 *
 * Uso:
 *   require_once __DIR__.'/../includes/paginacion.php';
 *   $pag = paginar_query($pdo, "SELECT ...", "tabla/joins [WHERE ...]", $params, 20);
 *   foreach ($pag['datos'] as $fila) { ... }
 *   render_paginacion($pag);
 */

if (!defined('PAGINACION_HELPERS')) {
    define('PAGINACION_HELPERS', true);

    /**
     * Quita un ORDER BY de nivel superior (no dentro de paréntesis)
     * para poder construir el COUNT(*) sin cláusulas inválidas.
     */
    function paginacion_quitar_order_by(string $sql): string {
        $len = strlen($sql);
        $depth = 0;
        for ($i = 0; $i + 9 <= $len; $i++) {
            $ch = $sql[$i];
            if ($ch === '(') { $depth++; continue; }
            if ($ch === ')') { $depth--; continue; }
            if ($depth === 0 && ($ch === 'O' || $ch === 'o')) {
                if (strcasecmp(substr($sql, $i, 8), 'ORDER BY') === 0) {
                    $prev = $i > 0 ? $sql[$i - 1] : ' ';
                    if ($prev === ' ' || $prev === "\n" || $prev === "\t" || $prev === "\r") {
                        return rtrim(substr($sql, 0, $i));
                    }
                }
            }
        }
        return $sql;
    }

    /**
     * Ejecuta una consulta paginada.
     *
     * @param PDO    $pdo
     * @param string $sql_select     Parte SELECT con columnas (sin FROM).
     * @param string $sql_from_where  FROM + JOINs + WHERE [+ ORDER BY] (placeholders ya incluidos).
     * @param array  $params          Parámetros para ambos statements.
     * @param int    $por_pagina_defecto
     * @return array{datos:array,total:int,pagina:int,paginas:int,por_pagina:int,offset:int}
     */
    function paginar_query(PDO $pdo, string $sql_select, string $sql_from_where, array $params = [], int $por_pagina_defecto = 20): array {
        $por_pagina = isset($_GET['por_pagina']) ? max(1, min(100, intval($_GET['por_pagina']))) : max(1, $por_pagina_defecto);

        // Normalizar: aceptar con o sin la palabra FROM inicial
        $from = preg_replace('/^\s*(FROM)\s+/i', '', $sql_from_where);

        $from_count = paginacion_quitar_order_by($from);
        $stmt_count = $pdo->prepare("SELECT COUNT(*) FROM " . $from_count);
        $stmt_count->execute($params);
        $total = intval($stmt_count->fetchColumn());

        $paginas = max(1, (int) ceil($total / $por_pagina));
        $pagina  = isset($_GET['pag']) ? max(1, intval($_GET['pag'])) : 1;
        $pagina  = min($pagina, $paginas);
        $offset  = ($pagina - 1) * $por_pagina;

        $stmt = $pdo->prepare("{$sql_select} FROM {$from} LIMIT {$por_pagina} OFFSET {$offset}");
        $stmt->execute($params);

        return [
            'datos'      => $stmt->fetchAll(),
            'total'      => $total,
            'pagina'     => $pagina,
            'paginas'    => $paginas,
            'por_pagina' => $por_pagina,
            'offset'     => $offset,
        ];
    }

    /** Construye la URL de una página conservando todos los filtros actuales. */
    function url_pagina(int $n): string {
        $qs = $_GET;
        if ($n <= 1) unset($qs['pag']); else $qs['pag'] = $n;
        $str = http_build_query($qs);
        return '?' . $str;
    }

    /** Renderiza el nav de paginación (Bootstrap 5) + resumen "X–Y de Z". */
    function render_paginacion(array $p, string $etiqueta = 'registros'): void {
        $desde = $p['total'] > 0 ? $p['offset'] + 1 : 0;
        $hasta = min($p['offset'] + $p['por_pagina'], $p['total']);

        echo '<nav aria-label="Paginación" class="mt-3">';
        echo '<div class="d-flex justify-content-between align-items-center flex-wrap gap-2">';
        echo '<small class="text-muted">Mostrando ' . $desde . '–' . $hasta . ' de ' . $p['total'] . ' ' . htmlspecialchars($etiqueta) . '</small>';

        if ($p['paginas'] > 1) {
            echo '<ul class="pagination pagination-sm mb-0">';

            // Anterior
            echo $p['pagina'] > 1
                ? '<li class="page-item"><a class="page-link" href="' . htmlspecialchars(url_pagina($p['pagina'] - 1)) . '">&laquo;</a></li>'
                : '<li class="page-item disabled"><span class="page-link">&laquo;</span></li>';

            // Ventana de páginas: ±2 alrededor de la actual, siempre 1 y última
            $ini = max(1, $p['pagina'] - 2);
            $fin = min($p['paginas'], $p['pagina'] + 2);

            if ($ini > 1) {
                echo '<li class="page-item"><a class="page-link" href="' . htmlspecialchars(url_pagina(1)) . '">1</a></li>';
                if ($ini > 2) echo '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
            }
            for ($i = $ini; $i <= $fin; $i++) {
                echo $i === $p['pagina']
                    ? '<li class="page-item active"><span class="page-link">' . $i . '</span></li>'
                    : '<li class="page-item"><a class="page-link" href="' . htmlspecialchars(url_pagina($i)) . '">' . $i . '</a></li>';
            }
            if ($fin < $p['paginas']) {
                if ($fin < $p['paginas'] - 1) echo '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
                echo '<li class="page-item"><a class="page-link" href="' . htmlspecialchars(url_pagina($p['paginas'])) . '">' . $p['paginas'] . '</a></li>';
            }

            // Siguiente
            echo $p['pagina'] < $p['paginas']
                ? '<li class="page-item"><a class="page-link" href="' . htmlspecialchars(url_pagina($p['pagina'] + 1)) . '">&raquo;</a></li>'
                : '<li class="page-item disabled"><span class="page-link">&raquo;</span></li>';

            echo '</ul>';
        }

        echo '</div></nav>';
    }
}

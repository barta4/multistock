<?php
/**
 * Punto de entrada alternativo del área pública.
 * (Antes mostraba phpinfo(); se redirige al dashboard o al login.)
 */
require_once __DIR__ . '/../includes/auth.php';

header('Location: ' . (is_logged_in() ? '/public/dashboard.php' : '/public/login.php'));
exit;

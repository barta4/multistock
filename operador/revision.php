<?php
require_once __DIR__.'/../includes/auth.php';
require_operador();
$qs = $_SERVER['QUERY_STRING'] ?? '';
header('Location: ../stock/revision_operario.php' . ($qs !== '' ? '?' . $qs : ''));
exit;

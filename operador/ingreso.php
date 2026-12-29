<?php
require_once __DIR__.'/../includes/auth.php';
require_operador();
header('Location: dashboard.php');
exit;

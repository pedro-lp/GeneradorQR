<?php
// Ejecuta index.php con un POST simulado: php tests/ejecutar.php '{"post":{...},"descargar":false}'
$caso = json_decode($argv[1], true);
$_POST = $caso['post'];
unset($_POST['lang']);
if (!empty($caso['post']['lang'])) $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $caso['post']['lang'];
$_SERVER['REQUEST_METHOD'] = 'POST';
if (!empty($caso['descargar'])) $_GET['descargar'] = '';
require __DIR__ . '/../index.php';

<?php
header('Content-Type: text/html; charset=utf-8');
header('X-Fixture: yes');
setcookie('server_cookie', 'abc');
$h = function_exists('getallheaders') ? getallheaders() : [];
echo '<!doctype html><html><head><title>Headers</title></head><body><pre id="h">', htmlspecialchars(json_encode([
    'ua' => $_SERVER['HTTP_USER_AGENT'] ?? '',
    'x' => $_SERVER['HTTP_X_TEST'] ?? '',
    'cookie' => $_SERVER['HTTP_COOKIE'] ?? '',
])), '</pre></body></html>';

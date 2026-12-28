<?php
// En el servidor local solo se publican la aplicacion y sus recursos visuales.
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if ($path === '/' || $path === '/index.php') {
    require __DIR__ . '/index.php';
    return true;
}
if (preg_match('~\A/assets/[a-zA-Z0-9_-]+\.(js|css)\z~', $path) && is_file(__DIR__ . $path)) {
    return false;
}
http_response_code(404);
echo 'No encontrado';
return true;

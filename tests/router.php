<?php
/** Router for PHP's built-in server: does what the .htaccess files do in Apache. */
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/(config|includes|auth|cron|migrations|tests|\.git)(/|$)|\.(sql|md|log)$#', $path)) {
    http_response_code(404);
    exit;
}
if (strpos($path, '/api/') === 0) {
    $_SERVER['SCRIPT_NAME'] = '/api/index.php';
    require __DIR__ . '/../api/index.php';
    return true;
}
return false;

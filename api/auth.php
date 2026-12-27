<?php
/** Sign in, sign out and current user */
if (!defined('API_ROUTER')) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../auth/auth.php';

if ($method === 'POST' && $action === 'login') {
    if (!isset($input['username'], $input['password'])) {
        apiRespond(['error' => 'Username and password required'], 400);
    }
    if (!(new Auth())->login(sanitizeInput($input['username']), $input['password'])) {
        apiRespond(['error' => 'Invalid credentials'], 401);
    }
    apiRespond(['success' => true, 'user' => getCurrentUser()]);
}
if ($method === 'POST' && $action === 'logout') {
    (new Auth())->logout();
    apiRespond(['success' => true]);
}
if ($method === 'GET' && $action === 'user') {
    if (!isLoggedIn()) {
        apiRespond(['error' => 'Authentication required'], 401);
    }
    apiRespond(['user' => getCurrentUser()]);
}

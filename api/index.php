<?php
/**
 * JSON API router: /api/{endpoint}/{action}
 *
 * Uses the same session cookie as the website, so it is for same-origin use.
 */
define('API_ROUTER', true);
require_once __DIR__ . '/../config/config.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function apiRespond($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function apiRequire($permissions) {
    if (!isLoggedIn()) {
        apiRespond(['error' => 'Authentication required'], 401);
    }
    if (!hasAnyPermission((array)$permissions)) {
        apiRespond(['error' => 'You do not have permission to do that'], 403);
    }
}

/** Page, limit and offset from the query string. */
function apiPaging() {
    $limit = min(100, max(1, (int)($_GET['limit'] ?? ITEMS_PER_PAGE)));
    $page = max(1, (int)($_GET['page'] ?? 1));
    return [$page, $limit, ($page - 1) * $limit];
}

function apiList($key, $select, $from, array $params, $order) {
    list($page, $limit, $offset) = apiPaging();
    $total = (int)dbValue("SELECT COUNT(*) $from", $params);
    apiRespond([
        $key => dbAll("$select $from ORDER BY $order LIMIT $limit OFFSET $offset", $params),
        'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total, 'pages' => (int)ceil($total / $limit)],
    ]);
}

// Works at the web root and in a subfolder such as /procurement/api.
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (strpos($path, $base . '/') === 0) {
    $path = substr($path, strlen($base));
}
$parts = array_values(array_filter(explode('/', $path), function ($part) { return $part !== '' && $part !== 'index.php'; }));
$endpoint = $parts[0] ?? '';
$action = $parts[1] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
$id = (int)($_GET['id'] ?? 0);
$input = [];

if (!in_array($endpoint, ['auth', 'vendors', 'requisitions', 'approvals', 'inventory', 'analytics'], true)) {
    apiRespond(['error' => 'Endpoint not found'], 404);
}
if ($method !== 'GET') {
    // Browsers cannot send this content type across sites without permission.
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        apiRespond(['error' => 'Send requests as application/json'], 415);
    }
    $body = file_get_contents('php://input');
    $input = $body === '' ? [] : json_decode($body, true);
    if (!is_array($input)) {
        apiRespond(['error' => 'The request body is not valid JSON'], 400);
    }
}

try {
    require __DIR__ . '/' . $endpoint . '.php';
} catch (UserError $e) {
    apiRespond(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    apiRespond(['error' => errorMessage($e)], 500);
}
apiRespond(['error' => 'Action not found'], 404);

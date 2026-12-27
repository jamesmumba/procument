<?php
/**
 * Application configuration and shared helpers
 */

/**
 * Read a setting: environment variable first, then config/local.php, then the default.
 */
function appConfig($key, $default = null) {
    static $local = null;
    if ($local === null) {
        $file = __DIR__ . '/local.php';
        $local = is_file($file) ? (array)require $file : [];
    }
    $env = getenv($key);
    if ($env !== false) {
        return $env;
    }
    return array_key_exists($key, $local) ? $local[$key] : $default;
}

function appFlag($key, $default = false) {
    return filter_var(appConfig($key, $default), FILTER_VALIDATE_BOOLEAN);
}

error_reporting(E_ALL);
ini_set('display_errors', appFlag('APP_DEBUG') ? '1' : '0');
ini_set('log_errors', '1');
date_default_timezone_set(appConfig('APP_TIMEZONE', 'Africa/Lusaka'));

define('APP_NAME', 'Procurement Platform');
define('APP_VERSION', '2.0.0');
define('APP_URL', rtrim(appConfig('APP_URL', 'http://localhost/procurement'), '/'));
define('CSRF_TOKEN_NAME', 'csrf_token');
define('SESSION_TIMEOUT', 3600); // seconds without activity
define('ITEMS_PER_PAGE', 20);
define('MIN_PASSWORD_LENGTH', 8);
define('DATE_DISPLAY_FORMAT', 'M d, Y');
define('ENABLE_AUTO_APPROVE', appFlag('ENABLE_AUTO_APPROVE'));

require_once __DIR__ . '/database.php';

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'path' => '/',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

/** An error whose message is safe and useful to show to the user. */
class UserError extends Exception {}

/* ---------- Database helpers ---------- */

function db() {
    return (new Database())->getConnection();
}

function dbQuery($sql, array $params = []) {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function dbRow($sql, array $params = []) {
    return dbQuery($sql, $params)->fetch() ?: null;
}

function dbAll($sql, array $params = []) {
    return dbQuery($sql, $params)->fetchAll();
}

function dbValue($sql, array $params = []) {
    return dbQuery($sql, $params)->fetchColumn();
}

/** Insert a row from column => value pairs (column names come from code, never from input). */
function dbInsert($table, array $data) {
    $columns = implode(', ', array_keys($data));
    $marks = implode(', ', array_fill(0, count($data), '?'));
    dbQuery("INSERT INTO $table ($columns) VALUES ($marks)", array_values($data));
    return (int)db()->lastInsertId();
}

function dbUpdate($table, $id, array $data) {
    $set = implode(', ', array_map(function ($c) { return "$c = ?"; }, array_keys($data)));
    dbQuery("UPDATE $table SET $set WHERE id = ?", array_merge(array_values($data), [$id]));
}

/** Run $work in a transaction; joins the current one when already inside it. */
function transactional(callable $work) {
    $conn = db();
    if ($conn->inTransaction()) {
        return $work();
    }
    $conn->beginTransaction();
    try {
        $result = $work();
        $conn->commit();
        return $result;
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }
}

/** Turn an exception into text for the user, logging anything unexpected. */
function errorMessage(Throwable $e) {
    if ($e instanceof UserError) {
        return $e->getMessage();
    }
    error_log(get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    if ($e instanceof PDOException && isset($e->errorInfo[1])) {
        if ($e->errorInfo[1] == 1062) {
            return 'That name, code or number is already in use.';
        }
        if ($e->errorInfo[1] == 1451) {
            return 'This record is used elsewhere and cannot be deleted. Deactivate it instead.';
        }
    }
    return 'Something went wrong and nothing was saved. Please try again.';
}

/* ---------- Security ---------- */

function generateCSRFToken() {
    if (!isset($_SESSION[CSRF_TOKEN_NAME])) {
        $_SESSION[CSRF_TOKEN_NAME] = bin2hex(random_bytes(32));
    }
    return $_SESSION[CSRF_TOKEN_NAME];
}

function verifyCSRFToken($token) {
    return is_string($token) && isset($_SESSION[CSRF_TOKEN_NAME])
        && hash_equals($_SESSION[CSRF_TOKEN_NAME], $token);
}

/** Copy a user row (with role_name and permissions) into the session. */
function storeUserInSession(array $user) {
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['email'] = $user['email'];
    $_SESSION['first_name'] = $user['first_name'];
    $_SESSION['last_name'] = $user['last_name'];
    $_SESSION['role_id'] = (int)$user['role_id'];
    $_SESSION['role_name'] = $user['role_name'];
    $_SESSION['permissions'] = json_decode((string)$user['permissions'], true) ?: [];
}

/**
 * Check the session against the timeout and the users table, once per request.
 * Deactivated users and changed roles therefore take effect immediately.
 */
function isLoggedIn() {
    static $checkedUser = null;
    if (empty($_SESSION['user_id'])) {
        return false;
    }
    if ($checkedUser === $_SESSION['user_id'] || PHP_SAPI === 'cli') {
        return true;
    }
    $expired = time() - ($_SESSION['last_activity'] ?? 0) > SESSION_TIMEOUT;
    $user = $expired ? null : dbRow(
        'SELECT u.*, r.name AS role_name, r.permissions FROM users u
         JOIN roles r ON r.id = u.role_id WHERE u.id = ? AND u.is_active = 1',
        [$_SESSION['user_id']]
    );
    // A password change signs out every other session.
    if ($user && !hash_equals($_SESSION['password_mark'] ?? '', passwordMark($user['password_hash']))) {
        $user = null;
    }
    if (!$user) {
        $_SESSION = [];
        return false;
    }
    storeUserInSession($user);
    if (!defined('BACKGROUND_REQUEST')) {
        $_SESSION['last_activity'] = time();
    }
    $checkedUser = $_SESSION['user_id'];
    return true;
}

function passwordMark($passwordHash) {
    return hash('sha256', $passwordHash);
}

function getCurrentUser() {
    if (!isLoggedIn()) {
        return null;
    }
    return [
        'id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'email' => $_SESSION['email'],
        'first_name' => $_SESSION['first_name'],
        'last_name' => $_SESSION['last_name'],
        'role_id' => $_SESSION['role_id'],
        'role_name' => $_SESSION['role_name'],
    ];
}

function currentUserId() {
    return (int)($_SESSION['user_id'] ?? 0);
}

function isAdmin() {
    return isLoggedIn() && (int)$_SESSION['role_id'] === 1;
}

/** Permissions that can be granted to a role, with their labels. */
function permissionList() {
    return [
        'create_requisition' => 'Create requisitions',
        'view_requisitions' => 'View all requisitions',
        'approve_requisition' => 'Approve requisitions',
        'create_po' => 'Manage purchase orders',
        'manage_vendors' => 'Manage vendors',
        'manage_budgets' => 'Manage budgets',
        'view_inventory' => 'View inventory',
        'manage_inventory' => 'Edit items, locations and stock',
        'issue_inventory' => 'Request and issue stock',
        'approve_inventory_issues' => 'Approve stock issues',
        'transfer_stock' => 'Request and complete transfers',
        'approve_stock_transfers' => 'Approve stock transfers',
        'manage_consumption' => 'Record consumption',
        'process_returns' => 'Manage returns',
        'view_analytics' => 'View analytics',
        'audit_logs' => 'View audit logs',
        'manage_users' => 'Manage users and roles',
        'all' => 'All permissions',
    ];
}

function hasPermission($permission) {
    if (!isLoggedIn()) {
        return false;
    }
    if (isAdmin()) {
        return true;
    }
    $permissions = $_SESSION['permissions'] ?? [];
    return !empty($permissions['all']) || !empty($permissions[$permission]);
}

function hasAnyPermission(array $permissions) {
    foreach ($permissions as $permission) {
        if (hasPermission($permission)) {
            return true;
        }
    }
    return false;
}

function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: login.php');
        exit;
    }
}

function requirePermission($permission) {
    requireLogin();
    if (!hasAnyPermission((array)$permission)) {
        http_response_code(403);
        die('Access denied. You do not have permission to perform this action.');
    }
}

/* ---------- Input and output ---------- */

/** Trim text input. Values are stored as typed and escaped with e() when displayed. */
function sanitizeInput($input) {
    return is_scalar($input) ? trim((string)$input) : '';
}

/** Escape for HTML text and attributes. */
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Encode a value as an argument inside an HTML event attribute such as onclick. */
function jsArg($value) {
    return e(json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
}

/** Require one of the given values. */
function oneOf($value, array $allowed, $label) {
    if (!in_array($value, $allowed, true)) {
        throw new UserError("Choose a valid $label.");
    }
    return $value;
}

function requiredText($value, $label, $maxLength = 255) {
    $value = sanitizeInput($value);
    if ($value === '') {
        throw new UserError("$label is required.");
    }
    if (mb_strlen($value) > $maxLength) {
        throw new UserError("$label can be at most $maxLength characters.");
    }
    return $value;
}

function wholeNumber($value, $label, $min = 1) {
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => 1000000000]]);
    if ($number === false) {
        throw new UserError("$label must be a whole number of $min or more.");
    }
    return $number;
}

function moneyValue($value, $label) {
    if (!is_numeric($value) || $value < 0 || $value > 99999999) {
        throw new UserError("$label must be a number of 0 or more.");
    }
    return round((float)$value, 2);
}

function dateOrNull($value, $label) {
    $value = sanitizeInput($value);
    if ($value === '') {
        return null;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        throw new UserError("$label is not a valid date.");
    }
    return $value;
}

function formatCurrency($amount) {
    return 'K' . number_format((float)$amount, 2);
}

function formatDate($date, $format = DATE_DISPLAY_FORMAT) {
    return $date ? date($format, strtotime($date)) : '-';
}

/* ---------- Audit trail and numbering ---------- */

function withoutSecrets($values) {
    if (!is_array($values)) {
        return $values;
    }
    foreach ($values as $key => $value) {
        if (preg_match('/pass(word)?|secret|token/i', (string)$key)) {
            unset($values[$key]);
        } elseif (is_array($value)) {
            $values[$key] = withoutSecrets($value);
        }
    }
    return $values;
}

function logAudit($action, $table_name, $record_id, $old_values = null, $new_values = null) {
    try {
        $old_values = withoutSecrets($old_values);
        $new_values = withoutSecrets($new_values);
        dbInsert('audit_logs', [
            'user_id' => $_SESSION['user_id'] ?? null,
            'action' => $action,
            'table_name' => $table_name,
            'record_id' => $record_id,
            'old_values' => $old_values ? json_encode($old_values) : null,
            'new_values' => $new_values ? json_encode($new_values) : null,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        ]);
    } catch (Exception $e) {
        error_log('Audit log error: ' . $e->getMessage());
    }
}

/** Table and column come from code, never from input. The column's unique key is the final guard. */
function generateUniqueNumber($prefix, $table, $column) {
    do {
        $number = $prefix . date('Y') . str_pad((string)random_int(1, 999999), 6, '0', STR_PAD_LEFT);
    } while (dbValue("SELECT COUNT(*) FROM $table WHERE $column = ?", [$number]) > 0);
    return $number;
}

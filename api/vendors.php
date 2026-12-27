<?php
/** Vendors: list, get, create, update, delete (deactivates) */
if (!defined('API_ROUTER')) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../includes/vendors.php';
apiRequire('manage_vendors');

if ($method === 'GET' && $action === 'list') {
    $search = '%' . sanitizeInput($_GET['search'] ?? '') . '%';
    apiList('vendors', 'SELECT *', 'FROM vendors WHERE (name LIKE ? OR contact_person LIKE ? OR email LIKE ?)', [$search, $search, $search], 'name');
}
if ($method === 'POST' && $action === 'create') {
    apiRespond(['success' => true, 'vendor_id' => saveVendor(0, $input + ['is_active' => 1])], 201);
}
if (in_array($action, ['get', 'update', 'delete'], true)) {
    $vendor = dbRow('SELECT * FROM vendors WHERE id = ?', [$id]);
    if (!$vendor) {
        apiRespond(['error' => 'Vendor not found'], 404);
    }
    if ($method === 'GET' && $action === 'get') {
        apiRespond(['vendor' => $vendor]);
    }
    if ($method === 'PUT' && $action === 'update') {
        saveVendor($id, $input + $vendor);
        apiRespond(['success' => true]);
    }
    if ($method === 'DELETE' && $action === 'delete') {
        dbUpdate('vendors', $id, ['is_active' => 0]);
        logAudit('deactivate_vendor', 'vendors', $id);
        apiRespond(['success' => true]);
    }
}

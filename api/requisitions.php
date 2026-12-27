<?php
/** Requisitions: list, get, create, update, submit, cancel */
if (!defined('API_ROUTER')) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../includes/requisitions.php';
apiRequire(['create_requisition', 'view_requisitions']);

if ($method === 'GET' && $action === 'list') {
    $own = !hasPermission('view_requisitions');
    apiList('requisitions', 'SELECT pr.*', 'FROM purchase_requisitions pr WHERE ' . ($own ? 'pr.requested_by = ?' : '1 = 1'), $own ? [currentUserId()] : [], 'pr.id DESC');
}
if ($method === 'GET' && $action === 'get') {
    $requisition = getRequisition($id);
    $requisition ? apiRespond(['requisition' => $requisition]) : apiRespond(['error' => 'Requisition not found'], 404);
}
if ($method === 'POST' && $action === 'create') {
    apiRespond(['success' => true, 'requisition_id' => saveRequisition($input)], 201);
}
if ($method === 'PUT' && $action === 'update' && $id) {
    saveRequisition($input, $id);
    apiRespond(['success' => true]);
}
if ($method === 'POST' && $action === 'submit' && $id) {
    submitRequisition($id);
    apiRespond(['success' => true]);
}
if ($method === 'POST' && $action === 'cancel' && $id) {
    cancelRequisition($id);
    apiRespond(['success' => true]);
}

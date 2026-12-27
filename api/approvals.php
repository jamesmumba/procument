<?php
/** Approvals assigned to the current user: list, approve, reject */
if (!defined('API_ROUTER')) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../includes/requisitions.php';
apiRequire('approve_requisition');

if ($method === 'GET' && $action === 'list') {
    apiList('approvals', 'SELECT a.id, a.requisition_id, a.approval_level, a.created_at, pr.requisition_number, pr.department, pr.priority, pr.total_amount',
        "FROM approvals a JOIN purchase_requisitions pr ON pr.id = a.requisition_id WHERE a.approver_id = ? AND a.status = 'pending' AND pr.status = 'submitted'",
        [currentUserId()], 'a.id');
}
if ($method === 'POST' && in_array($action, ['approve', 'reject'], true) && $id) {
    decideApproval($id, $action === 'approve' ? 'approved' : 'rejected', $input['comments'] ?? '');
    apiRespond(['success' => true]);
}

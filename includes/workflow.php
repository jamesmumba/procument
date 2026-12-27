<?php
/**
 * Status changes for every document type.
 *
 * All status changes go through changeStatus(), which locks the record and
 * checks the current status, the user's permission and self-approval.
 */

require_once __DIR__ . '/notifications.php';

/**
 * table => [requester column, target status => rule]. A rule has:
 *   from        statuses the change is allowed from
 *   permission  permission needed
 *   owner       only the requester or an admin
 *   independent anyone but the requester, admins included
 */
function workflowRules() {
    return [
        'purchase_requisitions' => ['requested_by', [
            'submitted' => ['from' => ['draft', 'rejected'], 'permission' => 'create_requisition', 'owner' => true],
            'approved' => ['from' => ['submitted'], 'permission' => 'approve_requisition', 'independent' => true],
            'rejected' => ['from' => ['submitted'], 'permission' => 'approve_requisition', 'independent' => true],
            'cancelled' => ['from' => ['draft', 'submitted', 'rejected', 'approved'], 'permission' => 'create_requisition', 'owner' => true],
            'converted_to_po' => ['from' => ['approved'], 'permission' => 'create_po'],
        ]],
        'purchase_orders' => ['created_by', [
            'sent' => ['from' => ['draft'], 'permission' => 'create_po'],
            'acknowledged' => ['from' => ['sent'], 'permission' => 'create_po'],
            'closed' => ['from' => ['partially_received', 'fully_received'], 'permission' => 'create_po'],
            'cancelled' => ['from' => ['draft', 'sent', 'acknowledged'], 'permission' => 'create_po'],
        ]],
        'inventory_issues' => ['requested_by', [
            'submitted' => ['from' => ['draft'], 'permission' => 'issue_inventory', 'owner' => true],
            'approved' => ['from' => ['submitted'], 'permission' => 'approve_inventory_issues', 'independent' => true],
            'rejected' => ['from' => ['submitted'], 'permission' => 'approve_inventory_issues', 'independent' => true],
            'issued' => ['from' => ['approved'], 'permission' => 'issue_inventory'],
            'cancelled' => ['from' => ['draft', 'submitted', 'approved'], 'permission' => 'issue_inventory', 'owner' => true],
        ]],
        'stock_transfers' => ['requested_by', [
            'submitted' => ['from' => ['draft'], 'permission' => 'transfer_stock', 'owner' => true],
            'approved' => ['from' => ['submitted'], 'permission' => 'approve_stock_transfers', 'independent' => true],
            'rejected' => ['from' => ['submitted'], 'permission' => 'approve_stock_transfers', 'independent' => true],
            'transferred' => ['from' => ['approved'], 'permission' => 'transfer_stock'],
            'cancelled' => ['from' => ['draft', 'submitted', 'approved'], 'permission' => 'transfer_stock', 'owner' => true],
        ]],
        'inventory_returns' => ['returned_by', [
            'approved' => ['from' => ['pending'], 'permission' => 'process_returns', 'independent' => true],
            'rejected' => ['from' => ['pending'], 'permission' => 'process_returns', 'independent' => true],
            'processed' => ['from' => ['approved'], 'permission' => 'process_returns'],
            'disposed' => ['from' => ['approved'], 'permission' => 'process_returns'],
        ]],
    ];
}

/** Why the current user cannot make this change, or null when they can. */
function statusChangeProblem($table, array $record, $to) {
    list($requesterColumn, $rules) = workflowRules()[$table];
    if (!isset($rules[$to])) {
        return 'That action is not available.';
    }
    $rule = $rules[$to];
    if (!in_array($record['status'], $rule['from'], true)) {
        return 'This record is ' . str_replace('_', ' ', $record['status']) . ', so that action is no longer available.';
    }
    if (!hasPermission($rule['permission'])) {
        return 'You do not have permission to do that.';
    }
    $isRequester = (int)$record[$requesterColumn] === currentUserId();
    if (!empty($rule['owner']) && !$isRequester && !isAdmin()) {
        return 'Only the person who created this record can do that.';
    }
    if (!empty($rule['independent']) && $isRequester) {
        return 'You cannot approve or reject your own request.';
    }
    return null;
}

function canChangeStatus($table, array $record, $to) {
    return statusChangeProblem($table, $record, $to) === null;
}

/** Lock a record for the rest of the transaction. */
function lockRecord($table, $id) {
    if (!db()->inTransaction()) {
        throw new LogicException('lockRecord needs a transaction');
    }
    $record = dbRow("SELECT * FROM $table WHERE id = ? FOR UPDATE", [$id]);
    if (!$record) {
        throw new UserError('Record not found.');
    }
    return $record;
}

/** Lock, check and update a record's status. Returns the record as it was before. */
function changeStatus($table, $id, $to, array $extra = []) {
    $record = lockRecord($table, $id);
    $problem = statusChangeProblem($table, $record, $to);
    if ($problem !== null) {
        throw new UserError($problem);
    }
    dbUpdate($table, $id, ['status' => $to] + $extra);
    logAudit($to . '_' . rtrim(str_replace('inventory_', '', $table), 's'), $table, $id, ['status' => $record['status']], ['status' => $to]);
    return $record;
}

/** Lock a draft the current user may edit. */
function lockEditable($table, $id, array $statuses = ['draft']) {
    $record = lockRecord($table, $id);
    $requesterColumn = workflowRules()[$table][0];
    if (!in_array($record['status'], $statuses, true)) {
        throw new UserError('This record can no longer be edited.');
    }
    if ((int)$record[$requesterColumn] !== currentUserId() && !isAdmin()) {
        throw new UserError('Only the person who created this record can edit it.');
    }
    return $record;
}

/**
 * Validate submitted item rows and return them with current item data.
 * Unit costs are taken from the item unless $withDetails allows entering them.
 */
function validateLines($lines, $withDetails = false) {
    if (!is_array($lines) || !$lines) {
        throw new UserError('Add at least one item.');
    }
    $result = [];
    foreach (array_values($lines) as $index => $line) {
        $label = 'Item ' . ($index + 1);
        $item = dbRow('SELECT * FROM inventory_items WHERE id = ?', [(int)($line['item_id'] ?? 0)]);
        if (!$item) {
            throw new UserError("$label: choose an item.");
        }
        $quantity = wholeNumber($line['quantity'] ?? null, "$label: quantity");
        $cost = (float)$item['unit_cost'];
        if ($withDetails) {
            $cost = moneyValue($line['unit_cost'] ?? null, "$label: unit cost");
            if ($cost <= 0) {
                throw new UserError("$label: unit cost must be more than 0.");
            }
        }
        $total = round($quantity * $cost, 2);
        if ($total > 9999999999.99) {
            throw new UserError("$label: the total is too large.");
        }
        $result[] = [
            'item_id' => (int)$item['id'],
            'quantity' => $quantity,
            'unit_cost' => $cost,
            'total_cost' => $total,
            'specifications' => sanitizeInput($line['specifications'] ?? ''),
        ];
    }
    return $result;
}

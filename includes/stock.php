<?php
/**
 * Stock movements, issues, transfers, consumption and returns.
 *
 * moveStock() is the only code that changes stock. It keeps the item total,
 * the quantity at each location and the transaction log in step.
 */

require_once __DIR__ . '/workflow.php';

function moveStock($itemId, $locationId, $change, $type, $referenceType, $referenceId, $notes = '', $unitCost = null) {
    if ($change === 0) {
        return;
    }
    $item = lockRecord('inventory_items', $itemId);
    $location = dbRow('SELECT * FROM inventory_locations WHERE id = ?', [$locationId]);
    if (!$location) {
        throw new UserError('Choose a stock location.');
    }
    if ($change > 0 && !$location['is_active']) {
        throw new UserError("{$location['location_name']} is inactive, so it cannot receive stock.");
    }
    // The item row is locked, so nobody else can change this quantity meanwhile.
    $available = stockAt($itemId, $locationId);
    if ($available + $change < 0) {
        throw new UserError("Not enough {$item['name']} at {$location['location_name']}: $available available, " . abs($change) . ' needed.');
    }
    dbQuery(
        'INSERT INTO item_location_stock (item_id, location_id, quantity) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)',
        [$itemId, $locationId, $available + $change]
    );
    dbQuery('UPDATE inventory_items SET current_stock = current_stock + ? WHERE id = ?', [$change, $itemId]);
    $unitCost = $unitCost === null ? (float)$item['unit_cost'] : (float)$unitCost;
    dbInsert('inventory_transactions', [
        'item_id' => $itemId,
        'location_id' => $locationId,
        'transaction_type' => $type,
        'quantity_change' => $change,
        'unit_cost' => $unitCost,
        'total_value' => round(abs($change) * $unitCost, 2),
        'reference_type' => $referenceType,
        'reference_id' => $referenceId,
        'notes' => $notes,
        'created_by' => currentUserId(),
    ]);
    if ($change < 0) {
        (new NotificationSystem())->checkLowStockNotifications([$itemId]);
    }
}

function stockAt($itemId, $locationId) {
    return (int)dbValue('SELECT quantity FROM item_location_stock WHERE item_id = ? AND location_id = ?', [$itemId, $locationId]);
}

function activeLocation($id, $label = 'location') {
    if (!dbValue('SELECT COUNT(*) FROM inventory_locations WHERE id = ? AND is_active = 1', [(int)$id])) {
        throw new UserError("Choose a valid $label.");
    }
    return (int)$id;
}

function adjustStock($itemId, $locationId, $direction, $quantity, $reason) {
    if (!hasPermission('manage_inventory')) {
        throw new UserError('You do not have permission to do that.');
    }
    $quantity = wholeNumber($quantity, 'Quantity');
    $change = oneOf($direction, ['add', 'subtract'], 'adjustment type') === 'add' ? $quantity : -$quantity;
    $reason = requiredText($reason, 'Reason', 1000);
    transactional(function () use ($itemId, $locationId, $change, $reason) {
        moveStock((int)$itemId, (int)$locationId, $change, 'adjustment', 'adjustment', (int)$itemId, $reason);
        logAudit('adjust_stock', 'inventory_items', $itemId, null, ['location_id' => (int)$locationId, 'change' => $change, 'reason' => $reason]);
    });
}

/* ---------- Issues ---------- */

function saveIssue(array $input, $id = null) {
    if (!hasPermission('issue_inventory')) {
        throw new UserError('You do not have permission to do that.');
    }
    $data = [
        'department' => requiredText($input['department'] ?? '', 'Department', 100),
        'cost_center' => mb_substr(sanitizeInput($input['cost_center'] ?? ''), 0, 50),
        'location_id' => activeLocation($input['location_id'] ?? 0),
        'priority' => oneOf($input['priority'] ?? 'medium', ['low', 'medium', 'high', 'urgent'], 'priority'),
        'justification' => requiredText($input['justification'] ?? '', 'Justification', 5000),
    ];
    $lines = validateLines($input['lines'] ?? null);
    $data['total_value'] = array_sum(array_column($lines, 'total_cost'));

    return transactional(function () use ($data, $lines, $id) {
        if ($id) {
            lockEditable('inventory_issues', $id);
            dbUpdate('inventory_issues', $id, $data);
            dbQuery('DELETE FROM inventory_issue_items WHERE issue_id = ?', [$id]);
        } else {
            $id = dbInsert('inventory_issues', $data + [
                'issue_number' => generateUniqueNumber('ISS', 'inventory_issues', 'issue_number'),
                'requested_by' => currentUserId(),
            ]);
        }
        foreach ($lines as $line) {
            dbInsert('inventory_issue_items', [
                'issue_id' => $id, 'item_id' => $line['item_id'], 'quantity_requested' => $line['quantity'],
                'unit_cost' => $line['unit_cost'], 'total_cost' => $line['total_cost'],
            ]);
        }
        logAudit('save_issue', 'inventory_issues', $id, null, $data + ['items' => $lines]);
        return (int)$id;
    });
}

function submitIssue($id) {
    transactional(function () use ($id) {
        $issue = changeStatus('inventory_issues', $id, 'submitted');
        (new NotificationSystem())->notifyPermission(
            'approve_inventory_issues', 'Stock Issue Approval Request', "Stock issue {$issue['issue_number']} needs approval.",
            'info', 'approval', 'inventory_issue.php?action=view&id=' . $id, null, currentUserId()
        );
    });
}

/** Approve an issue. $quantities maps issue item ids to approved amounts. */
function approveIssue($id, array $quantities) {
    transactional(function () use ($id, $quantities) {
        $issue = changeStatus('inventory_issues', $id, 'approved', [
            'approved_by' => currentUserId(), 'approved_at' => date('Y-m-d H:i:s'),
        ]);
        $approvedTotal = 0;
        $value = 0;
        foreach (dbAll('SELECT * FROM inventory_issue_items WHERE issue_id = ?', [$id]) as $line) {
            $quantity = wholeNumber($quantities[$line['id']] ?? $line['quantity_requested'], 'Approved quantity', 0);
            if ($quantity > $line['quantity_requested']) {
                throw new UserError('You cannot approve more than was requested.');
            }
            $total = round($quantity * $line['unit_cost'], 2);
            dbUpdate('inventory_issue_items', $line['id'], ['quantity_approved' => $quantity, 'total_cost' => $total]);
            $approvedTotal += $quantity;
            $value += $total;
        }
        if ($approvedTotal === 0) {
            throw new UserError('Approve at least one item, or reject the issue.');
        }
        dbUpdate('inventory_issues', $id, ['total_value' => $value]);
        notifyUser($issue['requested_by'], 'Stock Issue Approved', "Stock issue {$issue['issue_number']} has been approved.",
            'success', 'inventory', 'inventory_issue.php?action=view&id=' . $id);
    });
}

function rejectRequest($table, $numberColumn, $page, $id, $category = 'inventory') {
    transactional(function () use ($table, $numberColumn, $page, $id, $category) {
        $record = changeStatus($table, $id, 'rejected');
        $requester = $record[workflowRules()[$table][0]];
        notifyUser($requester, 'Request Rejected', "{$record[$numberColumn]} was rejected.", 'error', $category, "$page?action=view&id=$id");
    });
}

function issueStock($id) {
    transactional(function () use ($id) {
        $issue = changeStatus('inventory_issues', $id, 'issued', [
            'issued_by' => currentUserId(), 'issued_at' => date('Y-m-d H:i:s'),
        ]);
        foreach (dbAll('SELECT * FROM inventory_issue_items WHERE issue_id = ? ORDER BY item_id', [$id]) as $line) {
            moveStock((int)$line['item_id'], (int)$issue['location_id'], -(int)$line['quantity_approved'], 'issue',
                'inventory_issue', $id, 'Issue ' . $issue['issue_number'], $line['unit_cost']);
            dbUpdate('inventory_issue_items', $line['id'], ['quantity_issued' => $line['quantity_approved']]);
        }
    });
}

/* ---------- Transfers ---------- */

function saveTransfer(array $input, $id = null) {
    if (!hasPermission('transfer_stock')) {
        throw new UserError('You do not have permission to do that.');
    }
    $data = [
        'from_location_id' => activeLocation($input['from_location_id'] ?? 0, 'location to transfer from'),
        'to_location_id' => activeLocation($input['to_location_id'] ?? 0, 'location to transfer to'),
        'department' => mb_substr(sanitizeInput($input['department'] ?? ''), 0, 100),
        'priority' => oneOf($input['priority'] ?? 'medium', ['low', 'medium', 'high', 'urgent'], 'priority'),
        'reason' => requiredText($input['reason'] ?? '', 'Reason', 5000),
    ];
    if ($data['from_location_id'] === $data['to_location_id']) {
        throw new UserError('Choose two different locations.');
    }
    $lines = validateLines($input['lines'] ?? null);
    $data['total_value'] = array_sum(array_column($lines, 'total_cost'));

    return transactional(function () use ($data, $lines, $id) {
        if ($id) {
            lockEditable('stock_transfers', $id);
            dbUpdate('stock_transfers', $id, $data);
            dbQuery('DELETE FROM stock_transfer_items WHERE transfer_id = ?', [$id]);
        } else {
            $id = dbInsert('stock_transfers', $data + [
                'transfer_number' => generateUniqueNumber('TRF', 'stock_transfers', 'transfer_number'),
                'requested_by' => currentUserId(),
            ]);
        }
        foreach ($lines as $line) {
            dbInsert('stock_transfer_items', [
                'transfer_id' => $id, 'item_id' => $line['item_id'], 'quantity_transferred' => $line['quantity'],
                'unit_cost' => $line['unit_cost'], 'total_cost' => $line['total_cost'],
            ]);
        }
        logAudit('save_transfer', 'stock_transfers', $id, null, $data + ['items' => $lines]);
        return (int)$id;
    });
}

function submitTransfer($id) {
    transactional(function () use ($id) {
        $transfer = changeStatus('stock_transfers', $id, 'submitted');
        (new NotificationSystem())->notifyPermission(
            'approve_stock_transfers', 'Stock Transfer Approval Request', "Transfer {$transfer['transfer_number']} needs approval.",
            'info', 'approval', 'stock_transfer.php?action=view&id=' . $id, null, currentUserId()
        );
    });
}

function approveTransfer($id) {
    transactional(function () use ($id) {
        $transfer = changeStatus('stock_transfers', $id, 'approved', [
            'approved_by' => currentUserId(), 'approved_at' => date('Y-m-d H:i:s'),
        ]);
        notifyUser($transfer['requested_by'], 'Stock Transfer Approved', "Transfer {$transfer['transfer_number']} has been approved.",
            'success', 'inventory', 'stock_transfer.php?action=view&id=' . $id);
    });
}

function completeTransfer($id) {
    transactional(function () use ($id) {
        $transfer = changeStatus('stock_transfers', $id, 'transferred', [
            'transferred_by' => currentUserId(), 'transferred_at' => date('Y-m-d H:i:s'),
        ]);
        $note = 'Transfer ' . $transfer['transfer_number'];
        foreach (dbAll('SELECT * FROM stock_transfer_items WHERE transfer_id = ? ORDER BY item_id', [$id]) as $line) {
            $quantity = (int)$line['quantity_transferred'];
            // Stock arrives before it leaves, so the item total never dips and triggers a false alert.
            moveStock((int)$line['item_id'], (int)$transfer['to_location_id'], $quantity, 'transfer_in', 'stock_transfer', $id, $note, $line['unit_cost']);
            moveStock((int)$line['item_id'], (int)$transfer['from_location_id'], -$quantity, 'transfer_out', 'stock_transfer', $id, $note, $line['unit_cost']);
        }
    });
}

/* ---------- Consumption and returns ---------- */

function recordConsumption(array $input) {
    if (!hasPermission('manage_consumption')) {
        throw new UserError('You do not have permission to do that.');
    }
    $line = validateLines([$input])[0];
    $date = dateOrNull($input['consumption_date'] ?? '', 'Date') ?: date('Y-m-d');
    if ($date > date('Y-m-d')) {
        throw new UserError('The date cannot be in the future.');
    }
    $data = [
        'item_id' => $line['item_id'],
        'location_id' => (int)($input['location_id'] ?? 0),
        'consumption_type' => oneOf($input['consumption_type'] ?? '', ['daily', 'project', 'maintenance', 'operational', 'other'], 'consumption type'),
        'quantity_consumed' => $line['quantity'],
        'unit_cost' => $line['unit_cost'],
        'total_cost' => $line['total_cost'],
        'consumption_date' => $date,
        'department' => mb_substr(sanitizeInput($input['department'] ?? ''), 0, 100),
        'project_code' => mb_substr(sanitizeInput($input['project_code'] ?? ''), 0, 50),
        'notes' => sanitizeInput($input['notes'] ?? ''),
        'recorded_by' => currentUserId(),
    ];
    return transactional(function () use ($data) {
        activeLocation($data['location_id']);
        $id = dbInsert('inventory_consumption', $data);
        moveStock($data['item_id'], $data['location_id'], -$data['quantity_consumed'], 'consumption', 'consumption', $id, $data['notes']);
        logAudit('record_consumption', 'inventory_consumption', $id, null, $data);
        return $id;
    });
}

function createReturn(array $input) {
    if (!hasPermission('process_returns')) {
        throw new UserError('You do not have permission to do that.');
    }
    $line = validateLines([$input])[0];
    $data = [
        'return_type' => oneOf($input['return_type'] ?? '', ['damaged', 'defective', 'excess', 'supplier_return', 'customer_return'], 'return type'),
        'item_id' => $line['item_id'],
        'quantity_returned' => $line['quantity'],
        'unit_cost' => $line['unit_cost'],
        'total_value' => $line['total_cost'],
        'return_reason' => requiredText($input['return_reason'] ?? '', 'Reason', 5000),
        'condition_description' => sanitizeInput($input['condition_description'] ?? ''),
        'location_id' => activeLocation($input['location_id'] ?? 0),
        'department' => mb_substr(sanitizeInput($input['department'] ?? ''), 0, 100),
        'returned_by' => currentUserId(),
    ];
    return transactional(function () use ($data) {
        $data['return_number'] = generateUniqueNumber('RET', 'inventory_returns', 'return_number');
        $id = dbInsert('inventory_returns', $data);
        logAudit('create_return', 'inventory_returns', $id, null, $data);
        (new NotificationSystem())->notifyPermission('process_returns', 'Return Approval Request', "Return {$data['return_number']} needs approval.",
            'info', 'inventory', 'inventory_returns.php', null, currentUserId());
        return $id;
    });
}

function approveReturn($id) {
    transactional(function () use ($id) {
        changeStatus('inventory_returns', $id, 'approved', ['approved_by' => currentUserId(), 'approved_at' => date('Y-m-d H:i:s')]);
    });
}

/**
 * Finish an approved return. Supplier returns leave stock; other returns go
 * back into stock when restocked, and never enter it when disposed.
 */
function completeReturn($id, $outcome) {
    oneOf($outcome, ['processed', 'disposed'], 'outcome');
    transactional(function () use ($id, $outcome) {
        $return = changeStatus('inventory_returns', $id, $outcome, [
            'processed_by' => currentUserId(), 'processed_at' => date('Y-m-d H:i:s'),
        ]);
        $toSupplier = $return['return_type'] === 'supplier_return';
        if ($outcome === 'disposed') {
            if ($toSupplier) {
                throw new UserError('Supplier returns are sent back, not disposed of.');
            }
            return;
        }
        moveStock((int)$return['item_id'], (int)$return['location_id'], ($toSupplier ? -1 : 1) * (int)$return['quantity_returned'],
            'return', 'return', $id, 'Return ' . $return['return_number'], $return['unit_cost']);
    });
}

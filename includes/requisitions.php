<?php
/**
 * Purchase requisitions and their approval
 */

require_once __DIR__ . '/budgets.php';

/** Create a requisition, or update it when $id is given. Returns its id. */
function saveRequisition(array $input, $id = null) {
    if (!hasPermission('create_requisition')) {
        throw new UserError('You do not have permission to do that.');
    }
    $data = [
        'department' => requiredText($input['department'] ?? '', 'Department', 100),
        'cost_center' => mb_substr(sanitizeInput($input['cost_center'] ?? ''), 0, 50),
        'priority' => oneOf($input['priority'] ?? 'medium', ['low', 'medium', 'high', 'urgent'], 'priority'),
        'justification' => requiredText($input['justification'] ?? '', 'Justification', 5000),
    ];
    $lines = validateLines($input['lines'] ?? null, true);

    return transactional(function () use ($data, $lines, $id) {
        if ($id) {
            $before = lockEditable('purchase_requisitions', $id, ['draft', 'rejected']);
            dbUpdate('purchase_requisitions', $id, $data);
            dbQuery('DELETE FROM requisition_items WHERE requisition_id = ?', [$id]);
            logAudit('update_requisition', 'purchase_requisitions', $id, $before, $data + ['items' => $lines]);
        } else {
            $id = dbInsert('purchase_requisitions', $data + [
                'requisition_number' => generateUniqueNumber('REQ', 'purchase_requisitions', 'requisition_number'),
                'requested_by' => currentUserId(),
            ]);
            logAudit('create_requisition', 'purchase_requisitions', $id, null, $data + ['items' => $lines]);
        }
        foreach ($lines as $line) {
            dbInsert('requisition_items', ['requisition_id' => $id] + $line);
        }
        return (int)$id;
    });
}

/** Active rules that apply to an amount. Each is one approval level, lowest threshold first. */
function approvalRulesFor($amount) {
    return dbAll(
        'SELECT * FROM approval_rules WHERE is_active = 1 AND min_amount <= ? AND (max_amount IS NULL OR max_amount >= ?)
         ORDER BY min_amount, id',
        [$amount, $amount]
    );
}

function submitRequisition($id) {
    transactional(function () use ($id) {
        $requisition = changeStatus('purchase_requisitions', $id, 'submitted');
        if (!dbValue('SELECT COUNT(*) FROM requisition_items WHERE requisition_id = ?', [$id])) {
            throw new UserError('Add at least one item before submitting.');
        }
        if (!approvalRulesFor($requisition['total_amount'])) {
            throw new UserError('No approval rule covers this amount. Ask an administrator to add one.');
        }
        startNextApproval($requisition);
    });
}

/**
 * Ask the approvers of the next unapproved rule, or finish when none remain.
 * Each approval records its rule, so rules can be changed while requisitions wait.
 */
function startNextApproval(array $requisition) {
    $rules = approvalRulesFor($requisition['total_amount']);
    // Approvals from before the last rejection belong to an earlier submission.
    $done = dbAll(
        "SELECT approval_level, approval_rule_id FROM approvals WHERE requisition_id = ? AND status = 'approved'
         AND id > (SELECT COALESCE(MAX(id), 0) FROM approvals WHERE requisition_id = ? AND status = 'rejected')",
        [$requisition['id'], $requisition['id']]
    );
    $doneRules = [];
    $level = 1;
    foreach ($done as $row) {
        // Approvals made before rules were recorded count as the first rule.
        $doneRules[] = (int)($row['approval_rule_id'] ?: ($rules[0]['id'] ?? 0));
        $level = max($level, (int)$row['approval_level'] + 1);
    }
    $rule = null;
    foreach ($rules as $candidate) {
        if (in_array((int)$candidate['id'], $doneRules, true)) {
            continue;
        }
        $conditions = json_decode((string)$candidate['conditions'], true) ?: [];
        if (ENABLE_AUTO_APPROVE && !empty($conditions['auto_approve'])) {
            logAudit('auto_approve_rule', 'purchase_requisitions', $requisition['id'], null, ['rule' => $candidate['rule_name']]);
            continue;
        }
        $rule = $candidate;
        break;
    }
    if (!$rule) {
        finishApproval($requisition);
        return;
    }

    $allowed = usersWithPermission('approve_requisition');
    $candidates = function ($roleId) use ($requisition, $allowed) {
        $ids = array_map('intval', array_column(
            dbAll('SELECT id FROM users WHERE is_active = 1 AND role_id = ? AND id <> ?', [$roleId, $requisition['requested_by']]), 'id'
        ));
        return array_values(array_intersect($ids, $allowed));
    };
    // Fall back to administrators when the role has nobody else who can approve.
    $approvers = $candidates($rule['role_to_notify']) ?: $candidates(1);
    if (!$approvers) {
        throw new UserError('Nobody else can approve this requisition. Ask an administrator to add an approver.');
    }
    foreach ($approvers as $approverId) {
        dbInsert('approvals', [
            'requisition_id' => $requisition['id'], 'approver_id' => $approverId,
            'approval_level' => $level, 'approval_rule_id' => $rule['id'],
        ]);
        notifyUser(
            $approverId, 'New Requisition Approval Request',
            "Requisition {$requisition['requisition_number']} for " . formatCurrency($requisition['total_amount']) . ' needs your approval.',
            'info', 'approval', 'approval.php?requisition_id=' . $requisition['id']
        );
    }
}

function finishApproval(array $requisition) {
    dbUpdate('purchase_requisitions', $requisition['id'], ['status' => 'approved']);
    logAudit('approve_requisition', 'purchase_requisitions', $requisition['id'], ['status' => 'submitted'], ['status' => 'approved']);
    commitBudget($requisition);
    notifyUser(
        $requisition['requested_by'], 'Requisition Approved',
        "Requisition {$requisition['requisition_number']} has been approved.",
        'success', 'requisition', 'requisition.php?action=view&id=' . $requisition['id']
    );
}

/** Record the current user's decision on an approval assigned to them. */
function decideApproval($approvalId, $decision, $comments = '') {
    oneOf($decision, ['approved', 'rejected'], 'decision');
    transactional(function () use ($approvalId, $decision, $comments) {
        $requisitionId = dbValue('SELECT requisition_id FROM approvals WHERE id = ? AND approver_id = ?', [$approvalId, currentUserId()]);
        if (!$requisitionId) {
            throw new UserError('This approval is not assigned to you.');
        }
        // Lock the requisition first so two approvers cannot decide at once.
        $requisition = lockRecord('purchase_requisitions', $requisitionId);
        $approval = lockRecord('approvals', $approvalId);
        if ($approval['status'] !== 'pending') {
            throw new UserError('This approval has already been decided.');
        }
        $problem = statusChangeProblem('purchase_requisitions', $requisition, $decision);
        if ($problem !== null) {
            throw new UserError($problem);
        }
        if ($decision === 'rejected' && sanitizeInput($comments) === '') {
            throw new UserError('Give a reason for rejecting the requisition.');
        }
        dbUpdate('approvals', $approvalId, [
            'status' => $decision, 'comments' => sanitizeInput($comments), 'approved_at' => date('Y-m-d H:i:s'),
        ]);
        closePendingApprovals($requisitionId);
        logAudit($decision . '_approval', 'approvals', $approvalId, null, [
            'requisition_id' => $requisitionId, 'level' => $approval['approval_level'], 'comments' => sanitizeInput($comments),
        ]);
        if ($decision === 'approved') {
            startNextApproval($requisition);
            return;
        }
        changeStatus('purchase_requisitions', $requisitionId, 'rejected');
        notifyUser(
            $requisition['requested_by'], 'Requisition Rejected',
            "Requisition {$requisition['requisition_number']} was rejected: " . sanitizeInput($comments),
            'error', 'requisition', 'requisition.php?action=view&id=' . $requisitionId
        );
    });
}

/** Other approvers no longer need to respond. */
function closePendingApprovals($requisitionId) {
    dbQuery("UPDATE approvals SET status = 'skipped' WHERE requisition_id = ? AND status = 'pending'", [$requisitionId]);
}

function cancelRequisition($id) {
    transactional(function () use ($id) {
        changeStatus('purchase_requisitions', $id, 'cancelled');
        closePendingApprovals($id);
        releaseBudget('purchase_requisition', $id);
    });
}

/** Requisition with items and approval history, if the current user may see it. */
function getRequisition($id) {
    $requisition = dbRow(
        'SELECT pr.*, u.first_name, u.last_name FROM purchase_requisitions pr JOIN users u ON u.id = pr.requested_by WHERE pr.id = ?',
        [$id]
    );
    if (!$requisition || ((int)$requisition['requested_by'] !== currentUserId()
        && !hasAnyPermission(['view_requisitions', 'approve_requisition', 'create_po']))) {
        return null;
    }
    $requisition['items'] = dbAll(
        'SELECT ri.*, ii.item_code, ii.name AS item_name, ii.unit_of_measure FROM requisition_items ri
         JOIN inventory_items ii ON ii.id = ri.item_id WHERE ri.requisition_id = ? ORDER BY ri.id', [$id]
    );
    $requisition['approvals'] = dbAll(
        'SELECT a.*, u.first_name, u.last_name FROM approvals a JOIN users u ON u.id = a.approver_id
         WHERE a.requisition_id = ? ORDER BY a.id', [$id]
    );
    return $requisition;
}

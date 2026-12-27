<?php
/**
 * Budget matching, commitments and checks
 */

require_once __DIR__ . '/workflow.php';

function budgetMode() {
    $mode = appConfig('BUDGET_ENFORCEMENT', 'warn');
    return in_array($mode, ['off', 'warn', 'block'], true) ? $mode : 'warn';
}

/**
 * The approved budget for this year that best matches a requisition:
 * cost centre first, then department, then a general budget.
 */
function findBudget($department, $costCenter) {
    return dbRow(
        "SELECT * FROM budgets
         WHERE status IN ('approved', 'active') AND fiscal_year = ?
           AND (cost_center = ? OR (COALESCE(cost_center, '') = '' AND department = ?)
                OR (COALESCE(cost_center, '') = '' AND COALESCE(department, '') = ''))
         ORDER BY (cost_center = ?) DESC, (department = ?) DESC, id LIMIT 1",
        [date('Y'), (string)$costCenter, (string)$department, (string)$costCenter, (string)$department]
    );
}

function budgetUsed($budgetId) {
    return (float)dbValue('SELECT COALESCE(SUM(amount), 0) FROM budget_spend WHERE budget_id = ?', [$budgetId]);
}

/** Budget position for a requisition, or null when no budget applies. */
function budgetStatus(array $requisition) {
    if (budgetMode() === 'off') {
        return null;
    }
    $budget = findBudget($requisition['department'], $requisition['cost_center']);
    if (!$budget) {
        return null;
    }
    $committed = (bool)dbValue(
        "SELECT COUNT(*) FROM budget_spend WHERE reference_type = 'purchase_requisition' AND reference_id = ?",
        [$requisition['id'] ?? 0]
    );
    $remaining = (float)$budget['allocated_amount'] - budgetUsed($budget['id']);
    $after = $committed ? $remaining : $remaining - (float)$requisition['total_amount'];
    return ['budget' => $budget, 'remaining' => $remaining, 'after' => $after, 'over' => $after < 0];
}

/** Reserve budget when a requisition gets its final approval. */
function commitBudget(array $requisition) {
    if (budgetMode() === 'off') {
        return;
    }
    $budget = findBudget($requisition['department'], $requisition['cost_center']);
    if (!$budget) {
        return;
    }
    lockRecord('budgets', $budget['id']);
    releaseBudget('purchase_requisition', $requisition['id']);
    $after = (float)$budget['allocated_amount'] - budgetUsed($budget['id']) - (float)$requisition['total_amount'];
    if ($after < 0 && budgetMode() === 'block') {
        throw new UserError("This would exceed the budget {$budget['budget_name']} by " . formatCurrency(-$after) . '.');
    }
    dbInsert('budget_spend', [
        'budget_id' => $budget['id'],
        'reference_type' => 'purchase_requisition',
        'reference_id' => $requisition['id'],
        'amount' => $requisition['total_amount'],
        'spend_date' => date('Y-m-d'),
        'description' => 'Requisition ' . $requisition['requisition_number'],
        'department' => $requisition['department'],
        'cost_center' => $requisition['cost_center'],
    ]);
}

function releaseBudget($referenceType, $referenceId) {
    dbQuery('DELETE FROM budget_spend WHERE reference_type = ? AND reference_id = ?', [$referenceType, $referenceId]);
}

/** Move a commitment between a requisition and its purchase order. */
function moveBudget($fromType, $fromId, $toType, $toId, $description) {
    dbQuery(
        'UPDATE budget_spend SET reference_type = ?, reference_id = ?, description = ? WHERE reference_type = ? AND reference_id = ?',
        [$toType, $toId, $description, $fromType, $fromId]
    );
}

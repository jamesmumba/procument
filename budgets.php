<?php
/**
 * Budgets and what has been committed against them
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/budgets.php';

requirePermission('manage_budgets');

$statuses = ['draft' => 'Draft', 'active' => 'Active', 'closed' => 'Closed', 'cancelled' => 'Cancelled'];

handlePost(function ($action) use ($statuses) {
    $id = (int)($_POST['id'] ?? 0);
    $year = wholeNumber($_POST['fiscal_year'] ?? null, 'Year', 2000);
    $amount = $_POST['allocated_amount'] ?? null;
    if (!is_numeric($amount) || $amount <= 0 || $amount > 999999999999) {
        throw new UserError('Amount must be more than 0.');
    }
    $data = [
        'budget_code' => requiredText($_POST['budget_code'] ?? '', 'Code', 50),
        'budget_name' => requiredText($_POST['budget_name'] ?? '', 'Name'),
        'fiscal_year' => (string)$year,
        'department' => mb_substr(sanitizeInput($_POST['department'] ?? ''), 0, 100) ?: null,
        'cost_center' => mb_substr(sanitizeInput($_POST['cost_center'] ?? ''), 0, 50) ?: null,
        'allocated_amount' => round((float)$amount, 2),
        'status' => oneOf($_POST['status'] ?? '', array_keys($statuses), 'status'),
    ];
    transactional(function () use ($id, $data) {
        $old = $id ? lockRecord('budgets', $id) : null;
        if ($data['status'] === 'active' && (!$old || !in_array($old['status'], ['approved', 'active'], true))) {
            $data += ['approved_by' => currentUserId(), 'approved_at' => date('Y-m-d H:i:s')];
        }
        if ($id) {
            dbUpdate('budgets', $id, $data);
        } else {
            $id = dbInsert('budgets', $data + ['created_by' => currentUserId()]);
        }
        $change = $data['allocated_amount'] - ($old ? (float)$old['allocated_amount'] : 0);
        if (abs($change) >= 0.01) {
            dbInsert('budget_allocations', [
                'budget_id' => $id, 'allocation_type' => $old ? 'adjustment' : 'initial', 'amount' => $change,
                'allocation_date' => date('Y-m-d'), 'created_by' => currentUserId(),
            ]);
        }
        logAudit('save_budget', 'budgets', $id, $old, $data);
    });
    flash('success', 'Budget saved.');
    return 'budgets.php';
});

$id = (int)($_GET['id'] ?? 0);
$budget = $id ? dbRow('SELECT * FROM budgets WHERE id = ?', [$id]) : null;
$rows = dbAll('SELECT b.*, COALESCE((SELECT SUM(amount) FROM budget_spend s WHERE s.budget_id = b.id), 0) AS used FROM budgets b ORDER BY b.fiscal_year DESC, b.budget_name');
$spend = $budget ? dbAll('SELECT * FROM budget_spend WHERE budget_id = ? ORDER BY spend_date DESC, id DESC', [$id]) : [];
$field = function ($name, $default = '') use ($budget) { return e(old($name, $budget[$name] ?? $default)); };
$modeText = ['off' => 'Budget checks are off.', 'warn' => 'Approvers are warned when a budget would be exceeded.', 'block' => 'Approvals that would exceed a budget are blocked.'];
pageHeader('Budgets');
?>
<div class="d-flex justify-content-between align-items-center mb-2"><h2><?= $budget ? e($budget['budget_name']) : 'Budgets' ?></h2>
    <?php if ($budget): ?><a class="btn btn-sm btn-outline-secondary" href="budgets.php">Back</a><?php endif; ?></div>
<?php if (!$budget): ?>
<p class="text-muted">Approved requisitions are charged to this year's budget for their cost centre, then their department, then a general budget. <?= $modeText[budgetMode()] ?></p>
<div class="card mb-4"><div class="card-body table-responsive"><table class="table"><thead><tr><th>Code</th><th>Name</th><th>Year</th><th>Applies to</th><th>Allocated</th><th>Committed</th><th>Remaining</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($rows as $row): $left = $row['allocated_amount'] - $row['used']; ?><tr><td><?= e($row['budget_code']) ?></td><td><a href="?id=<?= $row['id'] ?>"><?= e($row['budget_name']) ?></a></td><td><?= e($row['fiscal_year']) ?></td>
        <td><?= e($row['cost_center'] ?: ($row['department'] ?: 'Everything else')) ?></td><td><?= formatCurrency($row['allocated_amount']) ?></td><td><?= formatCurrency($row['used']) ?></td>
        <td class="<?= $left < 0 ? 'text-danger fw-bold' : '' ?>"><?= formatCurrency($left) ?></td><td><?= statusBadge($row['status']) ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<?php elseif ($spend): ?>
<div class="card mb-4"><div class="card-body table-responsive"><table class="table mb-0"><thead><tr><th>Date</th><th>Description</th><th>Amount</th></tr></thead><tbody>
    <?php foreach ($spend as $row): ?><tr><td><?= formatDate($row['spend_date']) ?></td><td><?= e($row['description']) ?></td><td><?= formatCurrency($row['amount']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
<div class="card"><div class="card-header"><h5 class="mb-0"><?= $budget ? 'Edit budget' : 'Add budget' ?></h5></div><div class="card-body"><form method="POST" class="row g-3">
    <?= csrfField() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $budget ? $id : '' ?>">
    <div class="col-md-4"><label class="form-label" for="budget_code">Code *</label><input class="form-control" id="budget_code" name="budget_code" maxlength="50" required value="<?= $field('budget_code') ?>"></div>
    <div class="col-md-8"><label class="form-label" for="budget_name">Name *</label><input class="form-control" id="budget_name" name="budget_name" maxlength="255" required value="<?= $field('budget_name') ?>"></div>
    <div class="col-md-4"><label class="form-label" for="department">Department</label><input class="form-control" id="department" name="department" maxlength="100" value="<?= $field('department') ?>"></div>
    <div class="col-md-4"><label class="form-label" for="cost_center">Cost centre</label><input class="form-control" id="cost_center" name="cost_center" maxlength="50" value="<?= $field('cost_center') ?>"></div>
    <div class="col-md-4"><label class="form-label" for="fiscal_year">Year *</label><input type="number" min="2000" class="form-control" id="fiscal_year" name="fiscal_year" required value="<?= $field('fiscal_year', date('Y')) ?>"></div>
    <div class="col-md-4"><label class="form-label" for="allocated_amount">Amount *</label><input type="number" min="0.01" step="0.01" class="form-control" id="allocated_amount" name="allocated_amount" required value="<?= $field('allocated_amount') ?>"></div>
    <div class="col-md-4"><label class="form-label" for="status">Status</label><select class="form-select" id="status" name="status"><?= options($statuses, old('status', ($budget['status'] ?? 'active') === 'approved' ? 'active' : ($budget['status'] ?? 'active'))) ?></select></div>
    <div class="col-12"><button class="btn btn-primary">Save budget</button></div>
</form></div></div>
<?php pageFooter();

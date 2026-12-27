<?php
/**
 * Approvals assigned to the current user
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/requisitions.php';

requirePermission('approve_requisition');

handlePost(function ($action) {
    $decision = $action === 'approve' ? 'approved' : ($action === 'reject' ? 'rejected' : '');
    decideApproval((int)($_POST['approval_id'] ?? 0), $decision, $_POST['comments'] ?? '');
    flash('success', $decision === 'approved' ? 'Requisition approved.' : 'Requisition rejected.');
    return 'approval.php';
});

$requisitionId = (int)($_GET['requisition_id'] ?? 0);
$requisition = $requisitionId ? getRequisition($requisitionId) : null;
$listSql = "SELECT a.*, pr.requisition_number, pr.department, pr.priority, pr.total_amount, u.first_name, u.last_name
            FROM approvals a JOIN purchase_requisitions pr ON pr.id = a.requisition_id JOIN users u ON u.id = pr.requested_by
            WHERE a.approver_id = ? AND ";
$pending = dbAll($listSql . "a.status = 'pending' AND pr.status = 'submitted'
                 ORDER BY FIELD(pr.priority, 'urgent', 'high', 'medium', 'low'), a.created_at", [currentUserId()]);
$history = dbAll($listSql . "a.status IN ('approved', 'rejected') ORDER BY a.approved_at DESC LIMIT 20", [currentUserId()]);

pageHeader('Approvals');

if ($requisition):
    $mine = null;
    foreach ($pending as $row) {
        $mine = (int)$row['requisition_id'] === $requisitionId ? $row : $mine;
    }
    $budget = budgetStatus($requisition);
    ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2><?= e($requisition['requisition_number']) ?> <?= statusBadge($requisition['status']) ?></h2>
        <a class="btn btn-sm btn-outline-secondary" href="approval.php">Back</a>
    </div>
    <div class="card mb-4"><div class="card-body">
        <p><strong>Requested by:</strong> <?= e($requisition['first_name'] . ' ' . $requisition['last_name']) ?>, <?= e($requisition['department']) ?></p>
        <p><strong>Priority:</strong> <?= statusBadge($requisition['priority']) ?> &nbsp; <strong>Total:</strong> <?= formatCurrency($requisition['total_amount']) ?></p>
        <p><strong>Justification:</strong> <?= nl2br(e($requisition['justification'])) ?></p>
        <?php if ($mine && $budget): ?>
            <div class="alert alert-<?= $budget['over'] ? 'warning' : 'light' ?>">Budget <?= e($budget['budget']['budget_name']) ?>: <?= formatCurrency($budget['remaining']) ?> left.
            <?= $budget['over'] ? 'Approving this exceeds it by ' . formatCurrency(-$budget['after']) . '.' : formatCurrency($budget['after']) . ' will remain after approval.' ?></div>
        <?php elseif ($mine && budgetMode() !== 'off'): ?>
            <div class="alert alert-light">No budget covers this department and cost centre this year.</div>
        <?php endif; ?>
        <?php if ($mine): ?>
        <form method="POST">
            <?= csrfField() ?><input type="hidden" name="approval_id" value="<?= $mine['id'] ?>">
            <label class="form-label" for="comments">Comments (required to reject)</label>
            <textarea class="form-control mb-3" id="comments" name="comments" rows="2"><?= e(old('comments')) ?></textarea>
            <button class="btn btn-success" name="action" value="approve">Approve</button>
            <button class="btn btn-danger" name="action" value="reject">Reject</button>
        </form>
        <?php endif; ?>
    </div></div>
    <?php require 'includes/requisition_details.php'; ?>
<?php else:
    $table = function ($rows, $isHistory) { ?>
        <table class="table table-hover align-middle">
            <thead><tr><th>Requisition</th><th>Requested by</th><th>Department</th><th>Priority</th><th>Total</th><th><?= $isHistory ? 'Your decision' : 'Level' ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr><td><?= e($row['requisition_number']) ?></td><td><?= e($row['first_name'] . ' ' . $row['last_name']) ?></td><td><?= e($row['department']) ?></td>
                    <td><?= statusBadge($row['priority']) ?></td><td><?= formatCurrency($row['total_amount']) ?></td>
                    <td><?= $isHistory ? statusBadge($row['status']) . ' ' . formatDate($row['approved_at']) : (int)$row['approval_level'] ?></td>
                    <td><a class="btn btn-sm btn-outline-primary" href="?requisition_id=<?= $row['requisition_id'] ?>"><?= $isHistory ? 'View' : 'Review' ?></a></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php }; ?>
    <h2 class="mb-4">Approvals</h2>
    <div class="card mb-4"><div class="card-header"><h5 class="mb-0">Waiting for you (<?= count($pending) ?>)</h5></div><div class="card-body table-responsive">
        <?php if ($pending) { $table($pending, false); } else { echo '<p class="text-muted mb-0">Nothing is waiting for your approval.</p>'; } ?></div></div>
    <?php if ($history): ?><div class="card"><div class="card-header"><h5 class="mb-0">Your recent decisions</h5></div><div class="card-body table-responsive"><?php $table($history, true); ?></div></div><?php endif; ?>
<?php endif;
pageFooter();

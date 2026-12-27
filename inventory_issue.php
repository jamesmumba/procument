<?php
/**
 * Stock issues: request, approve and issue stock from a location
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/stock.php';

requirePermission(['issue_inventory', 'approve_inventory_issues']);

$view = $_GET['action'] ?? 'list';
$id = (int)($_GET['id'] ?? 0);

handlePost(function ($action) {
    $id = (int)($_POST['id'] ?? 0);
    switch ($action) {
        case 'save':
            $id = saveIssue($_POST, $id ?: null);
            $message = 'Issue saved as a draft.';
            break;
        case 'submit':
            submitIssue($id);
            $message = 'Issue submitted for approval.';
            break;
        case 'approve':
            approveIssue($id, (array)($_POST['approved'] ?? []));
            $message = 'Issue approved.';
            break;
        case 'reject':
            rejectRequest('inventory_issues', 'issue_number', 'inventory_issue.php', $id);
            $message = 'Issue rejected.';
            break;
        case 'issue':
            issueStock($id);
            $message = 'Stock issued.';
            break;
        case 'cancel':
            transactional(function () use ($id) { changeStatus('inventory_issues', $id, 'cancelled'); });
            $message = 'Issue cancelled.';
            break;
        default:
            throw new UserError('Unknown action.');
    }
    flash('success', $message);
    return "inventory_issue.php?action=view&id=$id";
});

$issue = $id ? dbRow('SELECT i.*, u.first_name, u.last_name, l.location_name FROM inventory_issues i JOIN users u ON u.id = i.requested_by
                      LEFT JOIN inventory_locations l ON l.id = i.location_id WHERE i.id = ?', [$id]) : null;
if ($id && !$issue) {
    http_response_code(404);
    flash('error', 'Issue not found.');
    $view = 'list';
}
$lines = $issue ? dbAll('SELECT ii.*, ii.quantity_requested AS quantity, it.item_code, it.name, COALESCE(s.quantity, 0) AS available
                         FROM inventory_issue_items ii JOIN inventory_items it ON it.id = ii.item_id
                         LEFT JOIN item_location_stock s ON s.item_id = ii.item_id AND s.location_id = ? WHERE ii.issue_id = ? ORDER BY ii.id',
                        [$issue['location_id'], $id]) : [];
$editable = $issue && $issue['status'] === 'draft' && ($issue['requested_by'] == currentUserId() || isAdmin()) && hasPermission('issue_inventory');
$can = function ($to) use (&$issue) { return canChangeStatus('inventory_issues', $issue, $to); };

pageHeader('Stock Issues');

if (($view === 'create' && hasPermission('issue_inventory')) || ($view === 'edit' && $editable)):
    $rows = (array)old('lines', $lines);
    ?>
    <div class="card"><div class="card-header"><h5 class="mb-0"><?= $issue ? 'Edit ' . e($issue['issue_number']) : 'New Stock Issue' ?></h5></div><div class="card-body">
        <form method="POST">
            <?= csrfField() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $issue ? $id : '' ?>">
            <div class="row">
                <div class="col-md-6 mb-3"><label class="form-label" for="department">Department *</label><input class="form-control" id="department" name="department" maxlength="100" required value="<?= e(old('department', $issue['department'] ?? '')) ?>"></div>
                <div class="col-md-6 mb-3"><label class="form-label" for="cost_center">Cost centre</label><input class="form-control" id="cost_center" name="cost_center" maxlength="50" value="<?= e(old('cost_center', $issue['cost_center'] ?? '')) ?>"></div>
                <div class="col-md-6 mb-3"><label class="form-label" for="location_id">Issue from *</label><select class="form-select" id="location_id" name="location_id" required><?= options(locationChoices(), old('location_id', $issue['location_id'] ?? ''), 'Choose a location...') ?></select></div>
                <div class="col-md-6 mb-3"><label class="form-label" for="priority">Priority</label><select class="form-select" id="priority" name="priority"><?= priorityOptions(old('priority', $issue['priority'] ?? 'medium')) ?></select></div>
            </div>
            <div class="mb-3"><label class="form-label" for="justification">Justification *</label><textarea class="form-control" id="justification" name="justification" rows="2" required><?= e(old('justification', $issue['justification'] ?? '')) ?></textarea></div>
            <h6>Items</h6><div class="mb-4"><?php lineEditor(itemRows(array_column($rows, 'item_id')), $rows, false); ?></div>
            <button class="btn btn-primary">Save draft</button> <a class="btn btn-outline-secondary" href="inventory_issue.php">Back</a>
        </form>
    </div></div>
<?php elseif ($issue): $approving = $can('approved'); ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2><?= e($issue['issue_number']) ?> <?= statusBadge($issue['status']) ?></h2>
        <div>
            <?php if ($editable): ?><a class="btn btn-sm btn-outline-primary" href="?action=edit&amp;id=<?= $id ?>">Edit</a><?php endif; ?>
            <?= $can('submitted') ? actionButton('submit', $id, 'Submit for approval', 'primary') : '' ?>
            <?= $can('issued') ? actionButton('issue', $id, 'Issue stock', 'success', 'Issue this stock now?') : '' ?>
            <?= $can('rejected') ? actionButton('reject', $id, 'Reject', 'outline-danger', 'Reject this issue?') : '' ?>
            <?= $can('cancelled') ? actionButton('cancel', $id, 'Cancel', 'outline-danger', 'Cancel this issue?') : '' ?>
            <a class="btn btn-sm btn-outline-secondary" href="inventory_issue.php">Back</a>
        </div>
    </div>
    <div class="card mb-4"><div class="card-body">
        <p><strong>Requested by:</strong> <?= e($issue['first_name'] . ' ' . $issue['last_name']) ?>, <?= e($issue['department']) ?></p>
        <p><strong>Issue from:</strong> <?= e($issue['location_name'] ?: 'Not set') ?> &nbsp; <strong>Priority:</strong> <?= statusBadge($issue['priority']) ?> &nbsp; <strong>Value:</strong> <?= formatCurrency($issue['total_value']) ?></p>
        <p class="mb-0"><strong>Justification:</strong> <?= nl2br(e($issue['justification'])) ?></p>
    </div></div>
    <div class="card"><div class="card-header"><h5 class="mb-0">Items</h5></div><div class="card-body"><form method="POST">
        <?= csrfField() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= $id ?>">
        <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Item</th><th>Available there</th><th>Requested</th><th>Approved</th><th>Issued</th><th>Unit cost</th></tr></thead><tbody>
        <?php foreach ($lines as $line): ?>
            <tr><td><?= e($line['item_code'] . ' - ' . $line['name']) ?></td><td><?= (int)$line['available'] ?></td><td><?= (int)$line['quantity_requested'] ?></td>
                <td><?php if ($approving): ?><input type="number" class="form-control form-control-sm" min="0" max="<?= (int)$line['quantity_requested'] ?>" required aria-label="Approve <?= e($line['name']) ?>" name="approved[<?= $line['id'] ?>]" value="<?= (int)$line['quantity_requested'] ?>"><?php else: ?><?= (int)$line['quantity_approved'] ?><?php endif; ?></td>
                <td><?= (int)$line['quantity_issued'] ?></td><td><?= formatCurrency($line['unit_cost']) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
        <?php if ($approving): ?><button class="btn btn-success">Approve these quantities</button><?php endif; ?>
    </form></div></div>
<?php else:
    $page = currentPage();
    $total = dbValue('SELECT COUNT(*) FROM inventory_issues');
    $rows = dbAll('SELECT i.*, u.first_name, u.last_name FROM inventory_issues i JOIN users u ON u.id = i.requested_by
                   ORDER BY i.created_at DESC, i.id DESC LIMIT ' . ITEMS_PER_PAGE . ' OFFSET ' . ($page - 1) * ITEMS_PER_PAGE);
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4"><h2>Stock Issues</h2>
        <?php if (hasPermission('issue_inventory')): ?><a class="btn btn-primary" href="?action=create"><i class="bi bi-plus-circle me-2"></i>New Issue</a><?php endif; ?></div>
    <div class="card"><div class="card-body table-responsive"><?php if (!$rows): ?><p class="text-muted mb-0">No stock issues yet.</p><?php else: ?>
        <table class="table table-hover"><thead><tr><th>Number</th><th>Requested by</th><th>Department</th><th>Priority</th><th>Value</th><th>Status</th><th>Created</th></tr></thead><tbody>
        <?php foreach ($rows as $row): ?><tr><td><a href="?action=view&amp;id=<?= $row['id'] ?>"><?= e($row['issue_number']) ?></a></td><td><?= e($row['first_name'] . ' ' . $row['last_name']) ?></td><td><?= e($row['department']) ?></td>
            <td><?= statusBadge($row['priority']) ?></td><td><?= formatCurrency($row['total_value']) ?></td><td><?= statusBadge($row['status']) ?></td><td><?= formatDate($row['created_at']) ?></td></tr><?php endforeach; ?>
        </tbody></table><?= pagination($total, $page) ?><?php endif; ?></div></div>
<?php endif;
pageFooter();

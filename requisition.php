<?php
/**
 * Purchase requisitions: list, create, edit, view, submit, cancel
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/requisitions.php';

requirePermission(['create_requisition', 'view_requisitions']);

$view = $_GET['action'] ?? 'list';
$id = (int)($_GET['id'] ?? 0);

handlePost(function ($action) {
    $id = (int)($_POST['id'] ?? 0);
    switch ($action) {
        case 'save':
            $id = saveRequisition($_POST, $id ?: null);
            if (!empty($_POST['submit_now'])) {
                try {
                    submitRequisition($id);
                    flash('success', 'Requisition submitted for approval.');
                } catch (UserError $e) {
                    flash('success', 'Saved as a draft, but not submitted: ' . $e->getMessage());
                }
            } else {
                flash('success', 'Requisition saved as a draft.');
            }
            return "requisition.php?action=view&id=$id";
        case 'submit':
            submitRequisition($id);
            flash('success', 'Requisition submitted for approval.');
            return "requisition.php?action=view&id=$id";
        case 'cancel':
            cancelRequisition($id);
            flash('success', 'Requisition cancelled.');
            return "requisition.php?action=view&id=$id";
    }
    throw new UserError('Unknown action.');
});

$requisition = $id ? getRequisition($id) : null;
if ($id && !$requisition) {
    http_response_code(404);
    flash('error', 'Requisition not found.');
    $view = 'list';
}
$editable = $requisition && in_array($requisition['status'], ['draft', 'rejected'], true)
    && ($requisition['requested_by'] == currentUserId() || isAdmin()) && hasPermission('create_requisition');
if ($view === 'edit' && !$editable) {
    $view = $requisition ? 'view' : 'list';
}
if ($view === 'create' && !hasPermission('create_requisition')) {
    $view = 'list';
}

pageHeader('Requisitions');

if ($view === 'create' || $view === 'edit'):
    $lines = old('lines', $requisition['items'] ?? []);
    ?>
    <div class="card">
        <div class="card-header"><h5 class="mb-0"><?= $requisition ? 'Edit ' . e($requisition['requisition_number']) : 'New Requisition' ?></h5></div>
        <div class="card-body">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= $requisition ? $id : '' ?>">
                <div class="row">
                    <div class="col-md-4 mb-3"><label class="form-label" for="department">Department *</label>
                        <input class="form-control" id="department" name="department" maxlength="100" required value="<?= e(old('department', $requisition['department'] ?? '')) ?>"></div>
                    <div class="col-md-4 mb-3"><label class="form-label" for="cost_center">Cost centre</label>
                        <input class="form-control" id="cost_center" name="cost_center" maxlength="50" value="<?= e(old('cost_center', $requisition['cost_center'] ?? '')) ?>"></div>
                    <div class="col-md-4 mb-3"><label class="form-label" for="priority">Priority</label>
                        <select class="form-select" id="priority" name="priority"><?= priorityOptions(old('priority', $requisition['priority'] ?? 'medium')) ?></select></div>
                </div>
                <div class="mb-3"><label class="form-label" for="justification">Justification *</label>
                    <textarea class="form-control" id="justification" name="justification" rows="3" required><?= e(old('justification', $requisition['justification'] ?? '')) ?></textarea></div>
                <h6>Items</h6>
                <div class="mb-4"><?php lineEditor(itemRows(array_column((array)$lines, 'item_id')), (array)$lines, true); ?></div>
                <button class="btn btn-primary" name="submit_now" value="1">Save and submit</button>
                <button class="btn btn-outline-primary">Save as draft</button>
                <a class="btn btn-outline-secondary" href="requisition.php<?= $requisition ? "?action=view&amp;id=$id" : '' ?>">Back</a>
            </form>
        </div>
    </div>
<?php elseif ($view === 'view' && $requisition):
    $budget = budgetStatus($requisition);
    ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2><?= e($requisition['requisition_number']) ?> <?= statusBadge($requisition['status']) ?></h2>
        <div>
            <?php if ($editable): ?><a class="btn btn-sm btn-outline-primary" href="?action=edit&amp;id=<?= $id ?>">Edit</a><?php endif; ?>
            <?php if (canChangeStatus('purchase_requisitions', $requisition, 'submitted')): ?><?= actionButton('submit', $id, 'Submit for approval', 'primary') ?><?php endif; ?>
            <?php if (canChangeStatus('purchase_requisitions', $requisition, 'cancelled')): ?><?= actionButton('cancel', $id, 'Cancel', 'outline-danger', 'Cancel this requisition?') ?><?php endif; ?>
            <a class="btn btn-sm btn-outline-secondary" href="requisition.php">Back</a>
        </div>
    </div>
    <div class="card mb-4"><div class="card-body row">
        <div class="col-md-6">
            <p><strong>Requested by:</strong> <?= e($requisition['first_name'] . ' ' . $requisition['last_name']) ?></p>
            <p><strong>Department:</strong> <?= e($requisition['department']) ?></p>
            <p><strong>Cost centre:</strong> <?= e($requisition['cost_center'] ?: '-') ?></p>
        </div>
        <div class="col-md-6">
            <p><strong>Priority:</strong> <?= statusBadge($requisition['priority']) ?></p>
            <p><strong>Created:</strong> <?= formatDate($requisition['created_at']) ?></p>
            <p><strong>Total:</strong> <?= formatCurrency($requisition['total_amount']) ?></p>
        </div>
        <?php if ($budget && in_array($requisition['status'], ['draft', 'submitted', 'rejected'], true)): ?>
        <div class="col-12"><div class="alert alert-<?= $budget['over'] ? 'warning' : 'light' ?> py-2">
            Budget <?= e($budget['budget']['budget_name']) ?>: <?= formatCurrency($budget['remaining']) ?> left,
            <?= $budget['over'] ? 'exceeded by ' . formatCurrency(-$budget['after']) : formatCurrency($budget['after']) . ' after this' ?>.</div></div>
        <?php endif; ?>
        <div class="col-12"><strong>Justification</strong><p class="mb-0"><?= nl2br(e($requisition['justification'])) ?></p></div>
    </div></div>
    <?php require 'includes/requisition_details.php'; ?>
<?php else:
    // Requesters see their own requisitions; others need view permission to see all.
    $where = hasPermission('view_requisitions') ? '1 = 1' : 'pr.requested_by = ' . currentUserId();
    $params = [];
    $status = sanitizeInput($_GET['status'] ?? '');
    $search = sanitizeInput($_GET['search'] ?? '');
    if ($status !== '') {
        $where .= ' AND pr.status = ?';
        $params[] = $status;
    }
    if ($search !== '') {
        $where .= ' AND (pr.requisition_number LIKE ? OR pr.department LIKE ?)';
        array_push($params, "%$search%", "%$search%");
    }
    $page = currentPage();
    $total = dbValue("SELECT COUNT(*) FROM purchase_requisitions pr WHERE $where", $params);
    $rows = dbAll("SELECT pr.*, u.first_name, u.last_name FROM purchase_requisitions pr JOIN users u ON u.id = pr.requested_by
                   WHERE $where ORDER BY pr.created_at DESC, pr.id DESC LIMIT " . ITEMS_PER_PAGE . ' OFFSET ' . ($page - 1) * ITEMS_PER_PAGE, $params);
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2>Requisitions</h2>
        <?php if (hasPermission('create_requisition')): ?><a class="btn btn-primary" href="?action=create"><i class="bi bi-plus-circle me-2"></i>New Requisition</a><?php endif; ?>
    </div>
    <form method="GET" class="row g-2 mb-3">
        <div class="col-md-5"><input class="form-control" name="search" aria-label="Search" placeholder="Number or department" value="<?= e($search) ?>"></div>
        <div class="col-md-3"><select class="form-select" name="status" aria-label="Status"><?= options([
            'draft' => 'Draft', 'submitted' => 'Submitted', 'approved' => 'Approved', 'rejected' => 'Rejected',
            'cancelled' => 'Cancelled', 'converted_to_po' => 'Ordered'], $status, 'All statuses') ?></select></div>
        <div class="col-md-2"><button class="btn btn-outline-primary">Filter</button></div>
    </form>
    <div class="card"><div class="card-body table-responsive">
        <?php if (!$rows): ?><p class="text-muted mb-0">No requisitions found.</p><?php else: ?>
        <table class="table table-hover align-middle">
            <thead><tr><th>Number</th><th>Department</th><th>Requested by</th><th>Priority</th><th>Total</th><th>Status</th><th>Created</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr><td><a href="?action=view&amp;id=<?= $row['id'] ?>"><?= e($row['requisition_number']) ?></a></td><td><?= e($row['department']) ?></td>
                    <td><?= e($row['first_name'] . ' ' . $row['last_name']) ?></td><td><?= statusBadge($row['priority']) ?></td>
                    <td><?= formatCurrency($row['total_amount']) ?></td><td><?= statusBadge($row['status']) ?></td><td><?= formatDate($row['created_at']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?= pagination($total, $page) ?><?php endif; ?>
    </div></div>
<?php endif;
pageFooter();

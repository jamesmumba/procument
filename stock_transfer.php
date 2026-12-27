<?php
/**
 * Stock transfers between locations
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/stock.php';

requirePermission(['transfer_stock', 'approve_stock_transfers']);

$view = $_GET['action'] ?? 'list';
$id = (int)($_GET['id'] ?? 0);

handlePost(function ($action) {
    $id = (int)($_POST['id'] ?? 0);
    switch ($action) {
        case 'save':
            $id = saveTransfer($_POST, $id ?: null);
            $message = 'Transfer saved as a draft.';
            break;
        case 'submit':
            submitTransfer($id);
            $message = 'Transfer submitted for approval.';
            break;
        case 'approve':
            approveTransfer($id);
            $message = 'Transfer approved.';
            break;
        case 'reject':
            rejectRequest('stock_transfers', 'transfer_number', 'stock_transfer.php', $id);
            $message = 'Transfer rejected.';
            break;
        case 'transfer':
            completeTransfer($id);
            $message = 'Stock transferred.';
            break;
        case 'cancel':
            transactional(function () use ($id) { changeStatus('stock_transfers', $id, 'cancelled'); });
            $message = 'Transfer cancelled.';
            break;
        default:
            throw new UserError('Unknown action.');
    }
    flash('success', $message);
    return "stock_transfer.php?action=view&id=$id";
});

$select = 'SELECT t.*, u.first_name, u.last_name, f.location_name AS from_name, d.location_name AS to_name FROM stock_transfers t
           JOIN users u ON u.id = t.requested_by JOIN inventory_locations f ON f.id = t.from_location_id JOIN inventory_locations d ON d.id = t.to_location_id';
$transfer = $id ? dbRow("$select WHERE t.id = ?", [$id]) : null;
if ($id && !$transfer) {
    http_response_code(404);
    flash('error', 'Transfer not found.');
    $view = 'list';
}
$lines = $transfer ? dbAll('SELECT ti.*, ti.quantity_transferred AS quantity, it.item_code, it.name, COALESCE(s.quantity, 0) AS available
                            FROM stock_transfer_items ti JOIN inventory_items it ON it.id = ti.item_id
                            LEFT JOIN item_location_stock s ON s.item_id = ti.item_id AND s.location_id = ? WHERE ti.transfer_id = ? ORDER BY ti.id',
                           [$transfer['from_location_id'], $id]) : [];
$editable = $transfer && $transfer['status'] === 'draft' && ($transfer['requested_by'] == currentUserId() || isAdmin()) && hasPermission('transfer_stock');
$can = function ($to) use (&$transfer) { return canChangeStatus('stock_transfers', $transfer, $to); };

pageHeader('Stock Transfers');

if (($view === 'create' && hasPermission('transfer_stock')) || ($view === 'edit' && $editable)):
    $rows = (array)old('lines', $lines);
    $locations = locationChoices();
    ?>
    <div class="card"><div class="card-header"><h5 class="mb-0"><?= $transfer ? 'Edit ' . e($transfer['transfer_number']) : 'New Transfer' ?></h5></div><div class="card-body">
        <form method="POST">
            <?= csrfField() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $transfer ? $id : '' ?>">
            <div class="row">
                <div class="col-md-6 mb-3"><label class="form-label" for="from_location_id">From *</label><select class="form-select" id="from_location_id" name="from_location_id" required><?= options($locations, old('from_location_id', $transfer['from_location_id'] ?? ''), 'Choose a location...') ?></select></div>
                <div class="col-md-6 mb-3"><label class="form-label" for="to_location_id">To *</label><select class="form-select" id="to_location_id" name="to_location_id" required><?= options($locations, old('to_location_id', $transfer['to_location_id'] ?? ''), 'Choose a location...') ?></select></div>
                <div class="col-md-6 mb-3"><label class="form-label" for="department">Department</label><input class="form-control" id="department" name="department" maxlength="100" value="<?= e(old('department', $transfer['department'] ?? '')) ?>"></div>
                <div class="col-md-6 mb-3"><label class="form-label" for="priority">Priority</label><select class="form-select" id="priority" name="priority"><?= priorityOptions(old('priority', $transfer['priority'] ?? 'medium')) ?></select></div>
            </div>
            <div class="mb-3"><label class="form-label" for="reason">Reason *</label><textarea class="form-control" id="reason" name="reason" rows="2" required><?= e(old('reason', $transfer['reason'] ?? '')) ?></textarea></div>
            <h6>Items</h6><div class="mb-4"><?php lineEditor(itemRows(array_column($rows, 'item_id')), $rows, false); ?></div>
            <button class="btn btn-primary">Save draft</button> <a class="btn btn-outline-secondary" href="stock_transfer.php">Back</a>
        </form>
    </div></div>
<?php elseif ($transfer): ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2><?= e($transfer['transfer_number']) ?> <?= statusBadge($transfer['status']) ?></h2>
        <div>
            <?php if ($editable): ?><a class="btn btn-sm btn-outline-primary" href="?action=edit&amp;id=<?= $id ?>">Edit</a><?php endif; ?>
            <?= $can('submitted') ? actionButton('submit', $id, 'Submit for approval', 'primary') : '' ?>
            <?= $can('approved') ? actionButton('approve', $id, 'Approve', 'success') : '' ?>
            <?= $can('rejected') ? actionButton('reject', $id, 'Reject', 'outline-danger', 'Reject this transfer?') : '' ?>
            <?= $can('transferred') ? actionButton('transfer', $id, 'Complete transfer', 'success', 'Move this stock now?') : '' ?>
            <?= $can('cancelled') ? actionButton('cancel', $id, 'Cancel', 'outline-danger', 'Cancel this transfer?') : '' ?>
            <a class="btn btn-sm btn-outline-secondary" href="stock_transfer.php">Back</a>
        </div>
    </div>
    <div class="card mb-4"><div class="card-body">
        <p><strong><?= e($transfer['from_name']) ?></strong> to <strong><?= e($transfer['to_name']) ?></strong></p>
        <p><strong>Requested by:</strong> <?= e($transfer['first_name'] . ' ' . $transfer['last_name']) ?> &nbsp; <strong>Priority:</strong> <?= statusBadge($transfer['priority']) ?> &nbsp; <strong>Value:</strong> <?= formatCurrency($transfer['total_value']) ?></p>
        <p class="mb-0"><strong>Reason:</strong> <?= nl2br(e($transfer['reason'])) ?></p>
    </div></div>
    <div class="card"><div class="card-body table-responsive"><table class="table mb-0"><thead><tr><th>Item</th><th>Quantity</th><th>Available at <?= e($transfer['from_name']) ?></th><th>Unit cost</th><th>Total</th></tr></thead><tbody>
        <?php foreach ($lines as $line): ?><tr><td><?= e($line['item_code'] . ' - ' . $line['name']) ?></td><td><?= (int)$line['quantity'] ?></td><td><?= (int)$line['available'] ?></td><td><?= formatCurrency($line['unit_cost']) ?></td><td><?= formatCurrency($line['total_cost']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div></div>
<?php else:
    $page = currentPage();
    $total = dbValue('SELECT COUNT(*) FROM stock_transfers');
    $rows = dbAll("$select ORDER BY t.created_at DESC, t.id DESC LIMIT " . ITEMS_PER_PAGE . ' OFFSET ' . ($page - 1) * ITEMS_PER_PAGE);
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4"><h2>Stock Transfers</h2>
        <?php if (hasPermission('transfer_stock')): ?><a class="btn btn-primary" href="?action=create"><i class="bi bi-plus-circle me-2"></i>New Transfer</a><?php endif; ?></div>
    <div class="card"><div class="card-body table-responsive"><?php if (!$rows): ?><p class="text-muted mb-0">No transfers yet.</p><?php else: ?>
        <table class="table table-hover"><thead><tr><th>Number</th><th>From</th><th>To</th><th>Requested by</th><th>Value</th><th>Status</th><th>Created</th></tr></thead><tbody>
        <?php foreach ($rows as $row): ?><tr><td><a href="?action=view&amp;id=<?= $row['id'] ?>"><?= e($row['transfer_number']) ?></a></td><td><?= e($row['from_name']) ?></td><td><?= e($row['to_name']) ?></td>
            <td><?= e($row['first_name'] . ' ' . $row['last_name']) ?></td><td><?= formatCurrency($row['total_value']) ?></td><td><?= statusBadge($row['status']) ?></td><td><?= formatDate($row['created_at']) ?></td></tr><?php endforeach; ?>
        </tbody></table><?= pagination($total, $page) ?><?php endif; ?></div></div>
<?php endif;
pageFooter();

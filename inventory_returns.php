<?php
/**
 * Returns: goods coming back into stock, going back to a supplier, or disposed of
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/stock.php';

requirePermission('process_returns');

handlePost(function ($action) {
    $id = (int)($_POST['id'] ?? 0);
    switch ($action) {
        case 'create':
            createReturn($_POST);
            $message = 'Return recorded. Someone else needs to approve it.';
            break;
        case 'approve':
            approveReturn($id);
            $message = 'Return approved.';
            break;
        case 'reject':
            rejectRequest('inventory_returns', 'return_number', 'inventory_returns.php', $id);
            $message = 'Return rejected.';
            break;
        case 'process':
            completeReturn($id, 'processed');
            $message = 'Return completed and stock updated.';
            break;
        case 'dispose':
            completeReturn($id, 'disposed');
            $message = 'Return marked as disposed.';
            break;
        default:
            throw new UserError('Unknown action.');
    }
    flash('success', $message);
    return 'inventory_returns.php';
});

$types = ['excess' => 'Unused, back to stock', 'customer_return' => 'Customer return', 'damaged' => 'Damaged', 'defective' => 'Defective', 'supplier_return' => 'Back to supplier'];
$page = currentPage();
$total = dbValue('SELECT COUNT(*) FROM inventory_returns');
$rows = dbAll('SELECT r.*, ii.item_code, ii.name, l.location_name, u.first_name, u.last_name FROM inventory_returns r
               JOIN inventory_items ii ON ii.id = r.item_id LEFT JOIN inventory_locations l ON l.id = r.location_id JOIN users u ON u.id = r.returned_by
               ORDER BY r.created_at DESC, r.id DESC LIMIT ' . ITEMS_PER_PAGE . ' OFFSET ' . ($page - 1) * ITEMS_PER_PAGE);
pageHeader('Returns');
?>
<h2 class="mb-4">Returns</h2>
<div class="card mb-4"><div class="card-header"><h5 class="mb-0">New return</h5></div><div class="card-body"><form method="POST" class="row g-3">
    <?= csrfField() ?><input type="hidden" name="action" value="create">
    <div class="col-md-5"><label class="form-label" for="item_id">Item *</label><select class="form-select" id="item_id" name="item_id" required><?= itemOptions(itemRows(), old('item_id')) ?></select></div>
    <div class="col-md-4"><label class="form-label" for="return_type">Type *</label><select class="form-select" id="return_type" name="return_type" required><?= options($types, old('return_type')) ?></select></div>
    <div class="col-md-3"><label class="form-label" for="quantity">Quantity *</label><input type="number" min="1" class="form-control" id="quantity" name="quantity" required value="<?= e(old('quantity')) ?>"></div>
    <div class="col-md-6"><label class="form-label" for="location_id">Stock location *</label><select class="form-select" id="location_id" name="location_id" required><?= options(locationChoices(), old('location_id'), 'Choose a location...') ?></select></div>
    <div class="col-md-6"><label class="form-label" for="department">Department</label><input class="form-control" id="department" name="department" maxlength="100" value="<?= e(old('department')) ?>"></div>
    <div class="col-md-6"><label class="form-label" for="return_reason">Reason *</label><input class="form-control" id="return_reason" name="return_reason" required value="<?= e(old('return_reason')) ?>"></div>
    <div class="col-md-6"><label class="form-label" for="condition_description">Condition</label><input class="form-control" id="condition_description" name="condition_description" value="<?= e(old('condition_description')) ?>"></div>
    <div class="col-12"><button class="btn btn-primary">Record return</button></div>
</form></div></div>
<div class="card"><div class="card-body table-responsive"><?php if (!$rows): ?><p class="text-muted mb-0">No returns yet.</p><?php else: ?>
    <table class="table align-middle"><thead><tr><th>Number</th><th>Item</th><th>Type</th><th>Quantity</th><th>Location</th><th>Reason</th><th>Returned by</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $row): $can = function ($to) use ($row) { return canChangeStatus('inventory_returns', $row, $to); }; $toSupplier = $row['return_type'] === 'supplier_return'; ?>
        <tr><td><?= e($row['return_number']) ?></td><td><?= e($row['item_code'] . ' - ' . $row['name']) ?></td><td><?= e($types[$row['return_type']]) ?></td><td><?= (int)$row['quantity_returned'] ?></td><td><?= e($row['location_name'] ?: '-') ?></td>
            <td><?= e($row['return_reason']) ?></td><td><?= e($row['first_name'] . ' ' . $row['last_name']) ?></td><td><?= statusBadge($row['status']) ?></td>
            <td><?= $can('approved') ? actionButton('approve', $row['id'], 'Approve', 'success') : '' ?>
                <?= $can('rejected') ? actionButton('reject', $row['id'], 'Reject', 'outline-danger', 'Reject this return?') : '' ?>
                <?= $can('processed') ? actionButton('process', $row['id'], $toSupplier ? 'Send to supplier' : 'Put in stock', 'success') : '' ?>
                <?= $can('disposed') && !$toSupplier ? actionButton('dispose', $row['id'], 'Dispose', 'outline-danger', 'Mark as disposed? It will not go back into stock.') : '' ?></td></tr>
    <?php endforeach; ?></tbody></table><?= pagination($total, $page) ?><?php endif; ?></div></div>
<?php pageFooter();

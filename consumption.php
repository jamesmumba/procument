<?php
/**
 * Record stock used directly from a location
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/stock.php';

requirePermission('manage_consumption');

handlePost(function ($action) {
    recordConsumption($_POST);
    flash('success', 'Consumption recorded.');
    return 'consumption.php';
});

$page = currentPage();
$total = dbValue('SELECT COUNT(*) FROM inventory_consumption');
$rows = dbAll('SELECT c.*, ii.item_code, ii.name, l.location_name, u.first_name, u.last_name FROM inventory_consumption c
               JOIN inventory_items ii ON ii.id = c.item_id LEFT JOIN inventory_locations l ON l.id = c.location_id JOIN users u ON u.id = c.recorded_by
               ORDER BY c.consumption_date DESC, c.id DESC LIMIT ' . ITEMS_PER_PAGE . ' OFFSET ' . ($page - 1) * ITEMS_PER_PAGE);
$types = ['operational' => 'Operational', 'daily' => 'Daily', 'project' => 'Project', 'maintenance' => 'Maintenance', 'other' => 'Other'];
pageHeader('Consumption');
?>
<h2 class="mb-4">Consumption</h2>
<div class="card mb-4"><div class="card-header"><h5 class="mb-0">Record consumption</h5></div><div class="card-body"><form method="POST" class="row g-3">
    <?= csrfField() ?><input type="hidden" name="action" value="record">
    <div class="col-md-5"><label class="form-label" for="item_id">Item *</label><select class="form-select" id="item_id" name="item_id" required><?= itemOptions(itemRows(), old('item_id')) ?></select></div>
    <div class="col-md-4"><label class="form-label" for="location_id">Location *</label><select class="form-select" id="location_id" name="location_id" required><?= options(locationChoices(), old('location_id'), 'Choose a location...') ?></select></div>
    <div class="col-md-3"><label class="form-label" for="quantity">Quantity *</label><input type="number" min="1" class="form-control" id="quantity" name="quantity" required value="<?= e(old('quantity')) ?>"></div>
    <div class="col-md-3"><label class="form-label" for="consumption_type">Type</label><select class="form-select" id="consumption_type" name="consumption_type"><?= options($types, old('consumption_type')) ?></select></div>
    <div class="col-md-3"><label class="form-label" for="consumption_date">Date *</label><input type="date" class="form-control" id="consumption_date" name="consumption_date" required max="<?= date('Y-m-d') ?>" value="<?= e(old('consumption_date', date('Y-m-d'))) ?>"></div>
    <div class="col-md-3"><label class="form-label" for="department">Department</label><input class="form-control" id="department" name="department" maxlength="100" value="<?= e(old('department')) ?>"></div>
    <div class="col-md-3"><label class="form-label" for="project_code">Project code</label><input class="form-control" id="project_code" name="project_code" maxlength="50" value="<?= e(old('project_code')) ?>"></div>
    <div class="col-md-9"><label class="form-label" for="notes">Notes</label><input class="form-control" id="notes" name="notes" value="<?= e(old('notes')) ?>"></div>
    <div class="col-md-3 d-flex align-items-end"><button class="btn btn-primary">Record</button></div>
</form></div></div>
<div class="card"><div class="card-body table-responsive"><?php if (!$rows): ?><p class="text-muted mb-0">Nothing recorded yet.</p><?php else: ?>
    <table class="table"><thead><tr><th>Date</th><th>Item</th><th>Location</th><th>Quantity</th><th>Cost</th><th>Type</th><th>Department</th><th>Recorded by</th></tr></thead><tbody>
    <?php foreach ($rows as $row): ?><tr><td><?= formatDate($row['consumption_date']) ?></td><td><?= e($row['item_code'] . ' - ' . $row['name']) ?></td><td><?= e($row['location_name'] ?: '-') ?></td><td><?= (int)$row['quantity_consumed'] ?></td>
        <td><?= formatCurrency($row['total_cost']) ?></td><td><?= e($types[$row['consumption_type']] ?? '-') ?></td><td><?= e($row['department']) ?></td><td><?= e($row['first_name'] . ' ' . $row['last_name']) ?></td></tr><?php endforeach; ?>
    </tbody></table><?= pagination($total, $page) ?><?php endif; ?></div></div>
<?php pageFooter();

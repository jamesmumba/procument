<?php
/**
 * Stock locations and what each one holds
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/stock.php';

requirePermission('view_inventory');

handlePost(function ($action) {
    if (!hasPermission('manage_inventory')) {
        throw new UserError('You do not have permission to do that.');
    }
    $id = (int)($_POST['id'] ?? 0);
    $data = [
        'location_code' => requiredText($_POST['location_code'] ?? '', 'Code', 20),
        'location_name' => requiredText($_POST['location_name'] ?? '', 'Name', 100),
        'address' => sanitizeInput($_POST['address'] ?? ''),
        'is_active' => empty($_POST['is_active']) ? 0 : 1,
    ];
    transactional(function () use ($id, $data) {
        if ($id) {
            lockRecord('inventory_locations', $id);
            if (!$data['is_active'] && dbValue('SELECT COALESCE(SUM(quantity), 0) FROM item_location_stock WHERE location_id = ?', [$id]) > 0) {
                throw new UserError('Move the stock out before deactivating this location.');
            }
            dbUpdate('inventory_locations', $id, $data);
        } else {
            $id = dbInsert('inventory_locations', $data);
        }
        logAudit('save_location', 'inventory_locations', $id, null, $data);
    });
    flash('success', 'Location saved.');
    return 'locations.php';
});

$locations = dbAll('SELECT l.*, COUNT(CASE WHEN s.quantity > 0 THEN 1 END) AS items, COALESCE(SUM(s.quantity * ii.unit_cost), 0) AS value
                    FROM inventory_locations l LEFT JOIN item_location_stock s ON s.location_id = l.id LEFT JOIN inventory_items ii ON ii.id = s.item_id
                    GROUP BY l.id ORDER BY l.location_name');
$id = (int)($_GET['id'] ?? 0);
$location = $id ? dbRow('SELECT * FROM inventory_locations WHERE id = ?', [$id]) : null;
$stock = $location ? dbAll('SELECT ii.id, ii.item_code, ii.name, ii.unit_of_measure, s.quantity FROM item_location_stock s JOIN inventory_items ii ON ii.id = s.item_id
                            WHERE s.location_id = ? AND s.quantity > 0 ORDER BY ii.name', [$id]) : [];
pageHeader('Locations');
?>
<div class="d-flex justify-content-between align-items-center mb-4"><h2><?= $location ? e($location['location_name']) : 'Locations' ?></h2>
    <?php if ($location): ?><a class="btn btn-sm btn-outline-secondary" href="locations.php">Back</a><?php endif; ?></div>
<?php if ($location): ?>
<div class="card mb-4"><div class="card-body table-responsive"><?php if (!$stock): ?><p class="text-muted mb-0">No stock here.</p><?php else: ?>
    <table class="table"><thead><tr><th>Item</th><th>Quantity</th></tr></thead><tbody>
    <?php foreach ($stock as $row): ?><tr><td><a href="inventory.php?action=view&amp;id=<?= $row['id'] ?>"><?= e($row['item_code'] . ' - ' . $row['name']) ?></a></td><td><?= number_format($row['quantity']) ?> <?= e($row['unit_of_measure']) ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?></div></div>
<?php else: ?>
<div class="card mb-4"><div class="card-body table-responsive"><table class="table"><thead><tr><th>Code</th><th>Name</th><th>Address</th><th>Items</th><th>Stock value</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($locations as $row): ?><tr><td><?= e($row['location_code']) ?></td><td><a href="?id=<?= $row['id'] ?>"><?= e($row['location_name']) ?></a></td><td><?= e($row['address']) ?></td>
        <td><?= (int)$row['items'] ?></td><td><?= formatCurrency($row['value']) ?></td><td><?= statusBadge($row['is_active'] ? 'active' : 'inactive') ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<?php endif; ?>
<?php if (hasPermission('manage_inventory')): ?>
<div class="card"><div class="card-header"><h5 class="mb-0"><?= $location ? 'Edit location' : 'Add location' ?></h5></div><div class="card-body"><form method="POST" class="row g-3">
    <?= csrfField() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $location ? $id : '' ?>">
    <div class="col-md-3"><label class="form-label" for="location_code">Code *</label><input class="form-control" id="location_code" name="location_code" maxlength="20" required value="<?= e(old('location_code', $location['location_code'] ?? '')) ?>"></div>
    <div class="col-md-4"><label class="form-label" for="location_name">Name *</label><input class="form-control" id="location_name" name="location_name" maxlength="100" required value="<?= e(old('location_name', $location['location_name'] ?? '')) ?>"></div>
    <div class="col-md-5"><label class="form-label" for="address">Address</label><input class="form-control" id="address" name="address" value="<?= e(old('address', $location['address'] ?? '')) ?>"></div>
    <div class="col-12 form-check ms-2"><input class="form-check-input" type="checkbox" id="is_active" name="is_active" value="1" <?= !$location || $location['is_active'] ? 'checked' : '' ?>><label class="form-check-label" for="is_active">Active</label></div>
    <div class="col-12"><button class="btn btn-primary">Save location</button></div>
</form></div></div>
<?php endif;
pageFooter();

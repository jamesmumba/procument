<?php
/**
 * Inventory items, stock by location and stock history
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/stock.php';

requirePermission('view_inventory');

$view = $_GET['action'] ?? 'list';
$id = (int)($_GET['id'] ?? 0);

function saveItem(array $input, $id) {
    if (!hasPermission('manage_inventory')) {
        throw new UserError('You do not have permission to do that.');
    }
    $supplierId = (int)($input['supplier_id'] ?? 0) ?: null;
    if ($supplierId && !dbValue('SELECT COUNT(*) FROM vendors WHERE id = ?', [$supplierId])) {
        throw new UserError('Choose a valid supplier.');
    }
    $data = [
        'item_code' => requiredText($input['item_code'] ?? '', 'Item code', 50),
        'name' => requiredText($input['name'] ?? '', 'Name', 100),
        'description' => sanitizeInput($input['description'] ?? ''),
        'category' => mb_substr(sanitizeInput($input['category'] ?? ''), 0, 50),
        'unit_of_measure' => mb_substr(sanitizeInput($input['unit_of_measure'] ?? ''), 0, 20),
        'reorder_point' => wholeNumber($input['reorder_point'] ?? 0, 'Reorder point', 0),
        'reorder_quantity' => wholeNumber($input['reorder_quantity'] ?? 0, 'Reorder quantity', 0),
        'unit_cost' => moneyValue($input['unit_cost'] ?? 0, 'Unit cost'),
        'supplier_id' => $supplierId,
        'is_active' => empty($input['is_active']) ? 0 : 1,
    ];
    return transactional(function () use ($input, $data, $id) {
        if ($id) {
            // Stock is never set here. It only changes through stock movements.
            $old = lockRecord('inventory_items', $id);
            if (!$data['is_active'] && $old['current_stock'] > 0) {
                throw new UserError('This item still has stock. Adjust it to 0 before deactivating the item.');
            }
            dbUpdate('inventory_items', $id, $data);
            logAudit('update_inventory_item', 'inventory_items', $id, $old, $data);
        } else {
            $id = dbInsert('inventory_items', $data);
            logAudit('create_inventory_item', 'inventory_items', $id, null, $data);
            $opening = wholeNumber($input['opening_stock'] ?? 0, 'Opening stock', 0);
            if ($opening > 0) {
                moveStock($id, activeLocation($input['location_id'] ?? 0), $opening, 'adjustment', 'adjustment', $id, 'Opening balance');
            }
        }
        (new NotificationSystem())->checkLowStockNotifications([$id]);
        return $id;
    });
}

handlePost(function ($action) {
    $id = (int)($_POST['id'] ?? 0);
    if ($action === 'save') {
        $id = saveItem($_POST, $id);
        flash('success', 'Item saved.');
    } elseif ($action === 'adjust') {
        adjustStock($id, $_POST['location_id'] ?? 0, $_POST['direction'] ?? '', $_POST['quantity'] ?? null, $_POST['reason'] ?? '');
        flash('success', 'Stock adjusted.');
    } else {
        throw new UserError('Unknown action.');
    }
    return "inventory.php?action=view&id=$id";
});

$item = $id ? dbRow('SELECT ii.*, v.name AS supplier_name FROM inventory_items ii LEFT JOIN vendors v ON v.id = ii.supplier_id WHERE ii.id = ?', [$id]) : null;
if ($id && !$item) {
    http_response_code(404);
    flash('error', 'Item not found.');
    $view = 'list';
}
$canManage = hasPermission('manage_inventory');
$stockBadge = function ($row) {
    if ($row['current_stock'] == 0) {
        return '<span class="badge bg-danger">Out of stock</span>';
    }
    return $row['current_stock'] <= $row['reorder_point'] ? '<span class="badge bg-warning">Low stock</span>' : '';
};

pageHeader('Inventory');

if ($canManage && ($view === 'create' || ($view === 'edit' && $item))):
    $field = function ($name, $default = '') use ($item) { return e(old($name, $item[$name] ?? $default)); };
    $categories = dbAll("SELECT DISTINCT category FROM inventory_items WHERE category <> '' ORDER BY category");
    $vendors = array_column(dbAll('SELECT id, name FROM vendors WHERE is_active = 1 OR id = ? ORDER BY name', [$item['supplier_id'] ?? 0]), 'name', 'id');
    ?>
    <div class="card"><div class="card-header"><h5 class="mb-0"><?= $item ? 'Edit ' . e($item['name']) : 'New Item' ?></h5></div><div class="card-body"><form method="POST" class="row g-3">
        <?= csrfField() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $item ? $id : '' ?>">
        <div class="col-md-4"><label class="form-label" for="item_code">Item code *</label><input class="form-control" id="item_code" name="item_code" maxlength="50" required value="<?= $field('item_code') ?>"></div>
        <div class="col-md-8"><label class="form-label" for="name">Name *</label><input class="form-control" id="name" name="name" maxlength="100" required value="<?= $field('name') ?>"></div>
        <div class="col-12"><label class="form-label" for="description">Description</label><textarea class="form-control" id="description" name="description" rows="2"><?= $field('description') ?></textarea></div>
        <div class="col-md-4"><label class="form-label" for="category">Category</label><input class="form-control" id="category" name="category" maxlength="50" list="categories" value="<?= $field('category') ?>"><datalist id="categories"><?php foreach ($categories as $row): ?><option value="<?= e($row['category']) ?>"><?php endforeach; ?></datalist></div>
        <div class="col-md-4"><label class="form-label" for="unit_of_measure">Unit</label><input class="form-control" id="unit_of_measure" name="unit_of_measure" maxlength="20" value="<?= $field('unit_of_measure', 'units') ?>"></div>
        <div class="col-md-4"><label class="form-label" for="supplier_id">Main supplier</label><select class="form-select" id="supplier_id" name="supplier_id"><?= options($vendors, old('supplier_id', $item['supplier_id'] ?? ''), 'None') ?></select></div>
        <div class="col-md-4"><label class="form-label" for="unit_cost">Unit cost</label><input type="number" min="0" step="0.01" class="form-control" id="unit_cost" name="unit_cost" value="<?= $field('unit_cost', '0') ?>"></div>
        <div class="col-md-4"><label class="form-label" for="reorder_point">Reorder point</label><input type="number" min="0" class="form-control" id="reorder_point" name="reorder_point" value="<?= $field('reorder_point', '0') ?>"></div>
        <div class="col-md-4"><label class="form-label" for="reorder_quantity">Reorder quantity</label><input type="number" min="0" class="form-control" id="reorder_quantity" name="reorder_quantity" value="<?= $field('reorder_quantity', '0') ?>"></div>
        <?php if (!$item): ?>
        <div class="col-md-4"><label class="form-label" for="opening_stock">Opening stock</label><input type="number" min="0" class="form-control" id="opening_stock" name="opening_stock" value="<?= e(old('opening_stock', '0')) ?>"></div>
        <div class="col-md-8"><label class="form-label" for="location_id">Held at</label><select class="form-select" id="location_id" name="location_id"><?= options(locationChoices(), old('location_id')) ?></select></div>
        <?php endif; ?>
        <div class="col-12 form-check ms-2"><input class="form-check-input" type="checkbox" id="is_active" name="is_active" value="1" <?= !$item || $item['is_active'] ? 'checked' : '' ?>><label class="form-check-label" for="is_active">Active</label></div>
        <div class="col-12"><button class="btn btn-primary">Save item</button> <a class="btn btn-outline-secondary" href="inventory.php<?= $item ? "?action=view&amp;id=$id" : '' ?>">Back</a></div>
    </form></div></div>
<?php elseif ($item):
    $places = dbAll('SELECT l.location_name, s.quantity FROM item_location_stock s JOIN inventory_locations l ON l.id = s.location_id WHERE s.item_id = ? AND s.quantity > 0 ORDER BY l.location_name', [$id]);
    $page = currentPage();
    $total = dbValue('SELECT COUNT(*) FROM inventory_transactions WHERE item_id = ?', [$id]);
    $history = dbAll('SELECT t.*, l.location_name, u.first_name, u.last_name FROM inventory_transactions t LEFT JOIN inventory_locations l ON l.id = t.location_id JOIN users u ON u.id = t.created_by
                      WHERE t.item_id = ? ORDER BY t.id DESC LIMIT ' . ITEMS_PER_PAGE . ' OFFSET ' . ($page - 1) * ITEMS_PER_PAGE, [$id]);
    ?>
    <div class="d-flex justify-content-between align-items-center mb-3"><h2><?= e($item['name']) ?> <?= $stockBadge($item) ?></h2>
        <div><?php if ($canManage): ?><a class="btn btn-sm btn-outline-primary" href="?action=edit&amp;id=<?= $id ?>">Edit</a><?php endif; ?> <a class="btn btn-sm btn-outline-secondary" href="inventory.php">Back</a></div></div>
    <div class="row">
        <div class="col-lg-6 mb-4"><div class="card h-100"><div class="card-body">
            <p><strong>Code:</strong> <?= e($item['item_code']) ?> &nbsp; <strong>Category:</strong> <?= e($item['category'] ?: '-') ?></p>
            <p><strong>Supplier:</strong> <?= e($item['supplier_name'] ?: '-') ?> &nbsp; <strong>Unit cost:</strong> <?= formatCurrency($item['unit_cost']) ?></p>
            <p><strong>Reorder point:</strong> <?= (int)$item['reorder_point'] ?> &nbsp; <strong>Reorder quantity:</strong> <?= (int)$item['reorder_quantity'] ?></p>
            <p class="mb-0"><?= nl2br(e($item['description'])) ?></p></div></div></div>
        <div class="col-lg-6 mb-4"><div class="card h-100"><div class="card-body">
            <h5><?= number_format($item['current_stock']) ?> <?= e($item['unit_of_measure']) ?> in stock</h5>
            <ul class="mb-0"><?php foreach ($places as $place): ?><li><?= e($place['location_name']) ?>: <?= number_format($place['quantity']) ?></li><?php endforeach; ?></ul></div></div></div>
    </div>
    <?php if ($canManage): ?><div class="card mb-4"><div class="card-header"><h5 class="mb-0">Adjust stock</h5></div><div class="card-body"><form method="POST" class="row g-2 align-items-end">
        <?= csrfField() ?><input type="hidden" name="action" value="adjust"><input type="hidden" name="id" value="<?= $id ?>">
        <div class="col-md-2"><label class="form-label" for="direction">Change</label><select class="form-select" id="direction" name="direction"><?= options(['add' => 'Add', 'subtract' => 'Subtract'], old('direction')) ?></select></div>
        <div class="col-md-2"><label class="form-label" for="quantity">Quantity</label><input type="number" min="1" class="form-control" id="quantity" name="quantity" required value="<?= e(old('quantity')) ?>"></div>
        <div class="col-md-3"><label class="form-label" for="location_id">Location</label><select class="form-select" id="location_id" name="location_id"><?= options(locationChoices(), old('location_id')) ?></select></div>
        <div class="col-md-3"><label class="form-label" for="reason">Reason</label><input class="form-control" id="reason" name="reason" required value="<?= e(old('reason')) ?>"></div>
        <div class="col-md-2"><button class="btn btn-primary">Adjust</button></div></form></div></div><?php endif; ?>
    <div class="card"><div class="card-header"><h5 class="mb-0">Stock history</h5></div><div class="card-body table-responsive"><table class="table"><thead><tr><th>Date</th><th>Type</th><th>Change</th><th>Location</th><th>Notes</th><th>By</th></tr></thead><tbody>
        <?php foreach ($history as $row): ?><tr><td><?= formatDate($row['transaction_date'], 'M d, Y H:i') ?></td><td><?= e(statusLabel($row['transaction_type'])) ?></td><td><?= sprintf('%+d', $row['quantity_change']) ?></td><td><?= e($row['location_name'] ?: '-') ?></td><td><?= e($row['notes']) ?></td><td><?= e($row['first_name'] . ' ' . $row['last_name']) ?></td></tr><?php endforeach; ?>
    </tbody></table><?= pagination($total, $page) ?></div></div>
<?php else:
    $search = sanitizeInput($_GET['search'] ?? '');
    $category = sanitizeInput($_GET['category'] ?? '');
    $stock = sanitizeInput($_GET['stock'] ?? '');
    $where = '1 = 1';
    $params = [];
    if ($search !== '') {
        $where .= ' AND (ii.item_code LIKE ? OR ii.name LIKE ? OR ii.description LIKE ?)';
        array_push($params, "%$search%", "%$search%", "%$search%");
    }
    if ($category !== '') {
        $where .= ' AND ii.category = ?';
        $params[] = $category;
    }
    if ($stock === 'low') {
        $where .= ' AND ii.is_active = 1 AND ii.current_stock <= ii.reorder_point';
    } elseif ($stock === 'out') {
        $where .= ' AND ii.is_active = 1 AND ii.current_stock = 0';
    }
    $page = currentPage();
    $total = dbValue("SELECT COUNT(*) FROM inventory_items ii WHERE $where", $params);
    $rows = dbAll("SELECT ii.*, v.name AS supplier_name FROM inventory_items ii LEFT JOIN vendors v ON v.id = ii.supplier_id WHERE $where
                   ORDER BY ii.name LIMIT " . ITEMS_PER_PAGE . ' OFFSET ' . ($page - 1) * ITEMS_PER_PAGE, $params);
    $categories = array_column(dbAll("SELECT DISTINCT category FROM inventory_items WHERE category <> '' ORDER BY category"), 'category', 'category');
    $counts = dbRow('SELECT COUNT(*) AS items, SUM(current_stock <= reorder_point) AS low, SUM(current_stock = 0) AS out_of FROM inventory_items WHERE is_active = 1');
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4"><h2>Inventory</h2>
        <?php if ($canManage): ?><a class="btn btn-primary" href="?action=create"><i class="bi bi-plus-circle me-2"></i>Add Item</a><?php endif; ?></div>
    <div class="row mb-3">
        <?php foreach ([['Active items', $counts['items'], ''], ['At or below reorder point', $counts['low'], 'warning'], ['Out of stock', $counts['out_of'], 'danger']] as list($label, $value, $style)): ?>
        <div class="col-md-4"><div class="stat-card <?= $style ?>"><h6><?= $label ?></h6><h3 class="fw-bold mb-0"><?= number_format((int)$value) ?></h3></div></div><?php endforeach; ?></div>
    <form method="GET" class="row g-2 mb-3">
        <div class="col-md-4"><input class="form-control" name="search" aria-label="Search" placeholder="Code, name or description" value="<?= e($search) ?>"></div>
        <div class="col-md-3"><select class="form-select" name="category" aria-label="Category"><?= options($categories, $category, 'All categories') ?></select></div>
        <div class="col-md-3"><select class="form-select" name="stock" aria-label="Stock level"><?= options(['low' => 'Low stock', 'out' => 'Out of stock'], $stock, 'All stock levels') ?></select></div>
        <div class="col-md-2"><button class="btn btn-outline-primary">Filter</button></div></form>
    <div class="card"><div class="card-body table-responsive"><?php if (!$rows): ?><p class="text-muted mb-0">No items found.</p><?php else: ?>
        <table class="table table-hover"><thead><tr><th>Code</th><th>Name</th><th>Category</th><th>Stock</th><th>Reorder point</th><th>Unit cost</th><th>Supplier</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($rows as $row): ?><tr><td><?= e($row['item_code']) ?></td><td><a href="?action=view&amp;id=<?= $row['id'] ?>"><?= e($row['name']) ?></a></td><td><?= e($row['category']) ?></td><td><?= number_format($row['current_stock']) ?> <?= $stockBadge($row) ?></td>
            <td><?= (int)$row['reorder_point'] ?></td><td><?= formatCurrency($row['unit_cost']) ?></td><td><?= e($row['supplier_name'] ?: '-') ?></td><td><?= statusBadge($row['is_active'] ? 'active' : 'inactive') ?></td></tr><?php endforeach; ?>
        </tbody></table><?= pagination($total, $page) ?><?php endif; ?></div></div>
<?php endif;
pageFooter();

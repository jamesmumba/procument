<?php
/**
 * Reorder suggestions, turned into draft requisitions
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/purchasing.php';

requirePermission('view_inventory');

handlePost(function ($action) {
    $suggestions = reorderSuggestions();
    $lines = [];
    foreach ((array)($_POST['items'] ?? []) as $itemId) {
        if (!isset($suggestions[(int)$itemId])) {
            throw new UserError('One of those items no longer needs reordering. Check the list and try again.');
        }
        $lines[] = [
            'item_id' => (int)$itemId,
            'quantity' => $_POST['quantity'][$itemId] ?? null,
            'unit_cost' => $suggestions[(int)$itemId]['unit_cost'],
        ];
    }
    if (!$lines) {
        throw new UserError('Select at least one item.');
    }
    $id = saveRequisition([
        'department' => $_POST['department'] ?? '', 'cost_center' => $_POST['cost_center'] ?? '', 'priority' => 'medium',
        'justification' => 'Stock at or below the reorder point', 'lines' => $lines,
    ]);
    flash('success', 'Draft requisition created. Check it, then submit it.');
    return "requisition.php?action=view&id=$id";
});

$suggestions = reorderSuggestions();
$canCreate = hasPermission('create_requisition');
pageHeader('Reorder');
?>
<h2>Reorder</h2>
<p class="text-muted">Items at or below their reorder point, after counting open requisitions and undelivered orders.</p>
<div class="card"><div class="card-body"><?php if (!$suggestions): ?><p class="text-success mb-0">Nothing needs reordering.</p><?php else: ?>
<form method="POST"><?= csrfField() ?><input type="hidden" name="action" value="create">
    <div class="table-responsive"><table class="table align-middle"><thead><tr><th></th><th>Item</th><th>Supplier</th><th>Stock</th><th>Incoming</th><th>Reorder point</th><th>Order quantity</th><th>Unit cost</th></tr></thead><tbody>
    <?php foreach ($suggestions as $itemId => $item): $priced = $item['unit_cost'] > 0; ?>
        <tr><td><input class="form-check-input" type="checkbox" name="items[]" value="<?= $itemId ?>" aria-label="Order <?= e($item['name']) ?>" <?= $canCreate && $priced ? 'checked' : 'disabled' ?>></td>
            <td><a href="inventory.php?action=view&amp;id=<?= $itemId ?>"><?= e($item['item_code'] . ' - ' . $item['name']) ?></a></td><td><?= e($item['supplier_name'] ?: '-') ?></td><td><?= (int)$item['current_stock'] ?></td><td><?= (int)$item['incoming'] ?></td><td><?= (int)$item['reorder_point'] ?></td>
            <td><input type="number" min="1" class="form-control form-control-sm" name="quantity[<?= $itemId ?>]" aria-label="Quantity of <?= e($item['name']) ?>" value="<?= (int)$item['suggested'] ?>"></td>
            <td><?= $priced ? formatCurrency($item['unit_cost']) : 'Set a unit cost first' ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
    <?php if ($canCreate): ?><div class="row g-2 align-items-end">
        <div class="col-md-4"><label class="form-label" for="department">Department *</label><input class="form-control" id="department" name="department" maxlength="100" required value="<?= e(old('department')) ?>"></div>
        <div class="col-md-4"><label class="form-label" for="cost_center">Cost centre</label><input class="form-control" id="cost_center" name="cost_center" maxlength="50" value="<?= e(old('cost_center')) ?>"></div>
        <div class="col-md-4"><button class="btn btn-primary">Create draft requisition</button></div></div><?php endif; ?>
</form><?php endif; ?></div></div>
<?php pageFooter();

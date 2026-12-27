<?php /* Items and approval history. Expects $requisition from getRequisition(). */ ?>
<div class="card mb-4"><div class="card-header"><h5 class="mb-0">Items</h5></div><div class="card-body table-responsive">
    <table class="table mb-0">
        <thead><tr><th>Item</th><th>Quantity</th><th>Unit cost</th><th>Total</th><th>Specifications</th></tr></thead>
        <tbody>
        <?php foreach ($requisition['items'] as $line): ?>
            <tr><td><?= e($line['item_code'] . ' - ' . $line['item_name']) ?></td><td><?= number_format($line['quantity']) ?> <?= e($line['unit_of_measure']) ?></td>
                <td><?= formatCurrency($line['unit_cost']) ?></td><td><?= formatCurrency($line['total_cost']) ?></td><td><?= e($line['specifications']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div></div>
<?php if ($requisition['approvals']): ?>
<div class="card mb-4"><div class="card-header"><h5 class="mb-0">Approvals</h5></div><div class="card-body table-responsive">
    <table class="table mb-0">
        <thead><tr><th>Level</th><th>Approver</th><th>Decision</th><th>Date</th><th>Comments</th></tr></thead>
        <tbody>
        <?php foreach ($requisition['approvals'] as $row): ?>
            <tr><td><?= (int)$row['approval_level'] ?></td><td><?= e($row['first_name'] . ' ' . $row['last_name']) ?></td>
                <td><?= $row['status'] === 'skipped' ? 'Not needed' : statusBadge($row['status']) ?></td><td><?= formatDate($row['approved_at']) ?></td><td><?= e($row['comments']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div></div>
<?php endif; ?>

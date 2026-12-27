<?php
/**
 * Purchase orders: create from requisitions, send, receive, close, cancel
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/purchasing.php';

requirePermission(['create_po', 'manage_inventory']);

$view = $_GET['action'] ?? 'list';
$id = (int)($_GET['id'] ?? 0);

handlePost(function ($action) {
    $id = (int)($_POST['id'] ?? 0);
    switch ($action) {
        case 'create':
            $id = createPurchaseOrder((int)($_POST['requisition_id'] ?? 0), $_POST);
            flash('success', 'Purchase order created.');
            break;
        case 'send':
            sendPurchaseOrder($id);
            flash('success', 'Purchase order marked as sent.');
            break;
        case 'acknowledge':
            transactional(function () use ($id) { changeStatus('purchase_orders', $id, 'acknowledged'); });
            flash('success', 'Purchase order marked as acknowledged.');
            break;
        case 'cancel':
            cancelPurchaseOrder($id);
            flash('success', 'Purchase order cancelled. Its requisition can be ordered again.');
            break;
        case 'close':
            closePurchaseOrder($id);
            flash('success', 'Purchase order closed.');
            break;
        case 'receive':
            receivePurchaseOrder($id, $_POST['location_id'] ?? 0, (array)($_POST['received'] ?? []), $_POST['notes'] ?? '');
            flash('success', 'Goods received.');
            break;
        default:
            throw new UserError('Unknown action.');
    }
    return "purchase_order.php?action=view&id=$id";
});

$order = $id ? getPurchaseOrder($id) : null;
if ($id && !$order) {
    http_response_code(404);
    flash('error', 'Purchase order not found.');
}

pageHeader('Purchase Orders');

if ($order):
    $receivable = in_array($order['status'], ['sent', 'acknowledged', 'partially_received'], true);
    $can = function ($to) use ($order) { return canChangeStatus('purchase_orders', $order, $to); };
    ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2><?= e($order['po_number']) ?> <?= statusBadge($order['status']) ?></h2>
        <div>
            <a class="btn btn-sm btn-outline-primary" href="po_pdf.php?id=<?= $id ?>">Download PDF</a>
            <?= $can('sent') ? actionButton('send', $id, 'Mark as sent', 'primary') : '' ?>
            <?= $can('acknowledged') ? actionButton('acknowledge', $id, 'Vendor acknowledged') : '' ?>
            <?= $can('closed') ? actionButton('close', $id, 'Close', 'outline-secondary', $order['status'] === 'partially_received' ? 'Some goods have not arrived. Close anyway?' : 'Close this order?') : '' ?>
            <?= $can('cancelled') ? actionButton('cancel', $id, 'Cancel', 'outline-danger', 'Cancel this order?') : '' ?>
            <a class="btn btn-sm btn-outline-secondary" href="purchase_order.php">Back</a>
        </div>
    </div>
    <div class="card mb-4"><div class="card-body row">
        <div class="col-md-6">
            <p><strong>Vendor:</strong> <?= e($order['vendor_name']) ?></p>
            <p><strong>Contact:</strong> <?= e(implode(', ', array_filter([$order['contact_person'], $order['email'], $order['phone']]))) ?></p>
            <p><strong>Address:</strong> <?= nl2br(e($order['address'])) ?></p>
        </div>
        <div class="col-md-6">
            <p><strong>Requisition:</strong> <?= e($order['requisition_number'] ?: '-') ?></p>
            <p><strong>Delivery date:</strong> <?= formatDate($order['delivery_date']) ?> &nbsp; <strong>Terms:</strong> <?= e($order['payment_terms'] ?: '-') ?></p>
            <p><strong>Created by:</strong> <?= e($order['first_name'] . ' ' . $order['last_name']) ?>, <?= formatDate($order['created_at']) ?></p>
            <p><strong>Total:</strong> <?= formatCurrency($order['total_amount']) ?></p>
        </div>
        <?php if ($order['notes']): ?><div class="col-12"><strong>Notes</strong><p class="mb-0"><?= nl2br(e($order['notes'])) ?></p></div><?php endif; ?>
    </div></div>
    <div class="card mb-4"><div class="card-header"><h5 class="mb-0">Items</h5></div><div class="card-body">
        <form method="POST">
            <?= csrfField() ?><input type="hidden" name="action" value="receive"><input type="hidden" name="id" value="<?= $id ?>">
            <div class="table-responsive"><table class="table align-middle">
                <thead><tr><th>Item</th><th>Ordered</th><th>Received</th><th>Unit cost</th><th>Total</th><?php if ($receivable): ?><th>Accept now</th><th>Reject now</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($order['items'] as $line): $left = $line['quantity'] - $line['received_quantity']; ?>
                    <tr><td><?= e($line['item_code'] . ' - ' . $line['item_name']) ?></td><td><?= (int)$line['quantity'] ?></td><td><?= (int)$line['received_quantity'] ?></td>
                        <td><?= formatCurrency($line['unit_cost']) ?></td><td><?= formatCurrency($line['total_cost']) ?></td>
                        <?php if ($receivable): foreach (['accepted' => 'Accept', 'rejected' => 'Reject'] as $field => $label): ?>
                        <td><input type="number" class="form-control form-control-sm" min="0" <?= $field === 'accepted' ? 'max="' . $left . '"' : '' ?> <?= $left ? '' : 'disabled' ?>
                            aria-label="<?= $label . ' ' . e($line['item_name']) ?>" name="received[<?= $line['id'] ?>][<?= $field ?>]" value="<?= e($_POST['received'][$line['id']][$field] ?? '') ?>"></td>
                        <?php endforeach; endif; ?></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($receivable): ?>
            <div class="row g-2 align-items-end">
                <div class="col-md-4"><label class="form-label" for="location_id">Receive into *</label><select class="form-select" id="location_id" name="location_id" required><?= options(locationChoices(), old('location_id'), 'Choose a location...') ?></select></div>
                <div class="col-md-5"><label class="form-label" for="receive_notes">Notes</label><input class="form-control" id="receive_notes" name="notes" value="<?= e(old('notes')) ?>"></div>
                <div class="col-md-3"><button class="btn btn-success">Receive goods</button></div>
            </div>
            <p class="text-muted small mt-2 mb-0">Rejected goods are not added to stock. They stay outstanding and lower the vendor's score.</p>
            <?php endif; ?>
        </form>
    </div></div>
<?php elseif ($view === 'create' && hasPermission('create_po')):
    $requisitions = dbAll("SELECT id, requisition_number, department, total_amount FROM purchase_requisitions WHERE status = 'approved' ORDER BY created_at");
    $choices = [];
    foreach ($requisitions as $row) {
        $choices[$row['id']] = $row['requisition_number'] . ' - ' . $row['department'] . ' - ' . formatCurrency($row['total_amount']);
    }
    $vendors = array_column(dbAll('SELECT id, name FROM vendors WHERE is_active = 1 ORDER BY name'), 'name', 'id');
    ?>
    <div class="card"><div class="card-header"><h5 class="mb-0">New Purchase Order</h5></div><div class="card-body">
        <?php if (!$choices): ?><p>No approved requisitions are waiting to be ordered.</p><a class="btn btn-outline-secondary" href="purchase_order.php">Back</a><?php else: ?>
        <form method="POST">
            <?= csrfField() ?><input type="hidden" name="action" value="create">
            <div class="row">
                <div class="col-md-6 mb-3"><label class="form-label" for="requisition_id">Approved requisition *</label><select class="form-select" id="requisition_id" name="requisition_id" required><?= options($choices, old('requisition_id'), 'Choose a requisition...') ?></select></div>
                <div class="col-md-6 mb-3"><label class="form-label" for="vendor_id">Vendor *</label><select class="form-select" id="vendor_id" name="vendor_id" required><?= options($vendors, old('vendor_id'), 'Choose a vendor...') ?></select></div>
                <div class="col-md-6 mb-3"><label class="form-label" for="delivery_date">Expected delivery date</label><input type="date" class="form-control" id="delivery_date" name="delivery_date" min="<?= date('Y-m-d') ?>" value="<?= e(old('delivery_date')) ?>"></div>
                <div class="col-md-6 mb-3"><label class="form-label" for="payment_terms">Payment terms</label><select class="form-select" id="payment_terms" name="payment_terms"><?= options(array_combine(paymentTerms(), paymentTerms()), old('payment_terms')) ?></select></div>
            </div>
            <div class="mb-3"><label class="form-label" for="notes">Notes</label><textarea class="form-control" id="notes" name="notes" rows="3"><?= e(old('notes')) ?></textarea></div>
            <button class="btn btn-primary">Create purchase order</button> <a class="btn btn-outline-secondary" href="purchase_order.php">Back</a>
        </form><?php endif; ?>
    </div></div>
<?php else:
    $status = sanitizeInput($_GET['status'] ?? '');
    $where = $status === '' ? '1 = 1' : 'po.status = ?';
    $params = $status === '' ? [] : [$status];
    $page = currentPage();
    $total = dbValue("SELECT COUNT(*) FROM purchase_orders po WHERE $where", $params);
    $rows = dbAll("SELECT po.*, v.name AS vendor_name, pr.requisition_number FROM purchase_orders po JOIN vendors v ON v.id = po.vendor_id
                   LEFT JOIN purchase_requisitions pr ON pr.id = po.requisition_id WHERE $where
                   ORDER BY po.created_at DESC, po.id DESC LIMIT " . ITEMS_PER_PAGE . ' OFFSET ' . ($page - 1) * ITEMS_PER_PAGE, $params);
    $statuses = ['draft', 'sent', 'acknowledged', 'partially_received', 'fully_received', 'closed', 'cancelled'];
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4"><h2>Purchase Orders</h2>
        <?php if (hasPermission('create_po')): ?><a class="btn btn-primary" href="?action=create"><i class="bi bi-plus-circle me-2"></i>New Purchase Order</a><?php endif; ?></div>
    <form method="GET" class="row g-2 mb-3"><div class="col-md-3"><select class="form-select" name="status" aria-label="Status"><?= options(array_combine($statuses, array_map('statusLabel', $statuses)), $status, 'All statuses') ?></select></div>
        <div class="col-md-2"><button class="btn btn-outline-primary">Filter</button></div></form>
    <div class="card"><div class="card-body table-responsive">
        <?php if (!$rows): ?><p class="text-muted mb-0">No purchase orders found.</p><?php else: ?>
        <table class="table table-hover"><thead><tr><th>Number</th><th>Requisition</th><th>Vendor</th><th>Total</th><th>Status</th><th>Delivery</th></tr></thead><tbody>
        <?php foreach ($rows as $row): ?>
            <tr><td><a href="?action=view&amp;id=<?= $row['id'] ?>"><?= e($row['po_number']) ?></a></td><td><?= e($row['requisition_number'] ?: '-') ?></td><td><?= e($row['vendor_name']) ?></td>
                <td><?= formatCurrency($row['total_amount']) ?></td><td><?= statusBadge($row['status']) ?></td><td><?= formatDate($row['delivery_date']) ?></td></tr>
        <?php endforeach; ?></tbody></table><?= pagination($total, $page) ?><?php endif; ?>
    </div></div>
<?php endif;
pageFooter();

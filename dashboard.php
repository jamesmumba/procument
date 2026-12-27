<?php
/**
 * Main dashboard
 */
require_once 'config/config.php';
require_once 'includes/layout.php';
require_once 'includes/requisitions.php';

requireLogin();

$user = getCurrentUser();
$seesAll = hasPermission('view_requisitions');
$mine = $seesAll ? '1 = 1' : 'pr.requested_by = ' . currentUserId();
$placed = "status NOT IN ('draft', 'cancelled')";

$cards = [[$seesAll ? 'Requisitions' : 'My requisitions', number_format(dbValue("SELECT COUNT(*) FROM purchase_requisitions pr WHERE $mine")), 'success', 'file-earmark-text', 'requisition.php']];
if (hasPermission('approve_requisition')) {
    $cards[] = ['Waiting for my approval', number_format(dbValue("SELECT COUNT(*) FROM approvals a JOIN purchase_requisitions pr ON pr.id = a.requisition_id
        WHERE a.status = 'pending' AND pr.status = 'submitted' AND a.approver_id = ?", [currentUserId()])), 'warning', 'clock', 'approval.php'];
}
if (hasPermission('create_po')) {
    $cards[] = ['Open purchase orders', number_format(dbValue("SELECT COUNT(*) FROM purchase_orders WHERE status IN ('draft', 'sent', 'acknowledged', 'partially_received')")), '', 'receipt', 'purchase_order.php'];
}
if (hasPermission('view_analytics')) {
    $cards[] = ['Ordered this month', formatCurrency(dbValue("SELECT COALESCE(SUM(total_amount), 0) FROM purchase_orders WHERE $placed AND created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')")), 'info', 'cash-coin', 'analytics.php'];
}
if (hasPermission('view_inventory')) {
    $cards[] = ['Low stock items', number_format(dbValue('SELECT COUNT(*) FROM inventory_items WHERE is_active = 1 AND current_stock <= reorder_point')), 'danger', 'exclamation-triangle', 'inventory.php?stock=low'];
}
$recent = dbAll("SELECT pr.*, u.first_name, u.last_name FROM purchase_requisitions pr JOIN users u ON u.id = pr.requested_by WHERE $mine ORDER BY pr.created_at DESC, pr.id DESC LIMIT 5");
$vendors = hasPermission('view_analytics') ? dbAll("SELECT v.name, SUM(po.total_amount) AS spend FROM vendors v JOIN purchase_orders po ON po.vendor_id = v.id WHERE po.$placed GROUP BY v.id, v.name ORDER BY spend DESC LIMIT 5") : [];

pageHeader('Dashboard');
?>
<div class="d-flex justify-content-between align-items-center mb-4"><h2>Welcome back, <?= e($user['first_name']) ?>!</h2><span class="badge bg-primary fs-6"><?= e(statusLabel($user['role_name'])) ?></span></div>
<div class="row mb-3"><?php foreach ($cards as list($label, $value, $style, $icon, $url)): ?>
    <div class="col-md-4"><a class="text-decoration-none" href="<?= $url ?>"><div class="stat-card <?= $style ?> d-flex justify-content-between"><div><h6><?= $label ?></h6><h3 class="fw-bold mb-0"><?= $value ?></h3></div><i class="bi bi-<?= $icon ?> fs-1 opacity-50"></i></div></a></div><?php endforeach; ?></div>
<div class="row">
    <div class="col-md-6 mb-4"><div class="card"><div class="card-header"><h5 class="mb-0">Recent requisitions</h5></div><div class="card-body"><?php if (!$recent): ?><p class="text-muted mb-0">No requisitions yet.</p><?php endif; ?>
        <?php foreach ($recent as $row): ?><div class="d-flex justify-content-between border-bottom py-2"><div><a href="requisition.php?action=view&amp;id=<?= $row['id'] ?>"><?= e($row['requisition_number']) ?></a><br><small class="text-muted">by <?= e($row['first_name'] . ' ' . $row['last_name']) ?></small></div><div class="text-end"><?= statusBadge($row['status']) ?><br><small class="text-muted"><?= formatDate($row['created_at']) ?></small></div></div><?php endforeach; ?></div></div></div>
    <?php if ($vendors): ?><div class="col-md-6 mb-4"><div class="card"><div class="card-header"><h5 class="mb-0">Top vendors by spend</h5></div><div class="card-body">
        <?php foreach ($vendors as $row): ?><div class="d-flex justify-content-between border-bottom py-2"><strong><?= e($row['name']) ?></strong><span><?= formatCurrency($row['spend']) ?></span></div><?php endforeach; ?></div></div></div><?php endif; ?>
</div>
<?php pageFooter();

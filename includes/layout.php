<?php
/**
 * Shared page layout, messages and form handling
 */

require_once __DIR__ . '/notifications.php';

function flash($type, $text) {
    if ($type === 'error') {
        $GLOBALS['page_error'] = $text;
    } else {
        $_SESSION['flash'] = $text;
    }
}

/**
 * Handle a form post. $handler gets the action name and returns the page to
 * go to afterwards. On an error the page renders again with the submitted values.
 */
function handlePost(callable $handler) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        flash('error', 'Your session has expired. Please try again.');
        return;
    }
    try {
        $url = $handler(sanitizeInput($_POST['action'] ?? ''));
    } catch (Throwable $e) {
        flash('error', errorMessage($e));
        return;
    }
    header('Location: ' . $url);
    exit;
}

/** Submitted value after a failed post, otherwise the default. */
function old($key, $default = '') {
    return !empty($GLOBALS['page_error']) && isset($_POST[$key]) ? $_POST[$key] : $default;
}

function navigationItems() {
    return [
        'dashboard.php' => ['Dashboard', 'speedometer2', null],
        'requisition.php' => ['Requisitions', 'file-earmark-text', ['create_requisition', 'view_requisitions']],
        'approval.php' => ['Approvals', 'check-circle', ['approve_requisition']],
        'purchase_order.php' => ['Purchase Orders', 'receipt', ['create_po', 'manage_inventory']],
        'vendor.php' => ['Vendors', 'building', ['manage_vendors']],
        'budgets.php' => ['Budgets', 'wallet2', ['manage_budgets']],
        'inventory.php' => ['Inventory', 'boxes', ['view_inventory']],
        'reorder.php' => ['Reorder', 'cart-plus', ['view_inventory']],
        'inventory_issue.php' => ['Stock Issues', 'box-arrow-up', ['issue_inventory', 'approve_inventory_issues']],
        'stock_transfer.php' => ['Transfers', 'arrow-left-right', ['transfer_stock', 'approve_stock_transfers']],
        'consumption.php' => ['Consumption', 'clipboard-minus', ['manage_consumption']],
        'inventory_returns.php' => ['Returns', 'arrow-return-left', ['process_returns']],
        'locations.php' => ['Locations', 'geo-alt', ['view_inventory']],
        'analytics.php' => ['Analytics', 'graph-up', ['view_analytics']],
        'admin_dashboard.php' => ['Admin Panel', 'shield-check', ['manage_users']],
        'notification_center.php' => ['Notifications', 'bell', null],
        'account.php' => ['My Account', 'person', null],
    ];
}

function pageHeader($title, $extraHead = '') {
    $current = basename($_SERVER['SCRIPT_NAME']);
    $unread = (new NotificationSystem())->getUnreadCount(currentUserId());
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> - <?= e(APP_NAME) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet">
    <link href="assets/app.css" rel="stylesheet">
    <?= $extraHead ?>
</head>
<body>
<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 col-lg-2 sidebar">
            <div class="p-3">
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="text-primary fw-bold mb-0"><?= e(APP_NAME) ?></h5>
                    <button class="btn btn-outline-secondary btn-sm d-md-none" type="button" data-bs-toggle="collapse" data-bs-target="#mainMenu" aria-controls="mainMenu" aria-expanded="false">Menu</button>
                </div>
                <hr>
                <nav class="collapse d-md-block" id="mainMenu"><div class="nav flex-column">
                    <?php foreach (navigationItems() as $file => list($label, $icon, $permissions)): ?>
                        <?php if ($permissions === null || hasAnyPermission($permissions)): ?>
                        <a class="nav-link<?= $file === $current ? ' active' : '' ?>" href="<?= $file ?>">
                            <i class="bi bi-<?= $icon ?> me-2"></i><?= $label ?><?php if ($file === 'notification_center.php'): ?>
                            <span class="badge bg-danger ms-2" id="unreadBadge"<?= $unread ? '' : ' hidden' ?>><?= (int)$unread ?></span><?php endif; ?>
                        </a>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <hr>
                    <a class="nav-link" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a>
                </div></nav>
            </div>
        </div>
        <div class="col-md-9 col-lg-10 main-content">
            <?php if ($flash): ?>
                <div class="alert alert-success" role="status"><i class="bi bi-check-circle me-2"></i><?= e($flash) ?></div>
            <?php endif; ?>
            <?php if (!empty($GLOBALS['page_error'])): ?>
                <div class="alert alert-danger" role="alert"><i class="bi bi-exclamation-triangle me-2"></i><?= e($GLOBALS['page_error']) ?></div>
            <?php endif; ?>
    <?php
}

function pageFooter($scripts = '') {
    ?>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/app.js"></script>
<?= $scripts ?>
</body>
</html>
    <?php
}

function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' . e(generateCSRFToken()) . '">';
}

/** A one-button form for an action on a record. */
function actionButton($action, $id, $label, $style = 'outline-primary', $confirm = null) {
    return '<form method="POST" class="d-inline"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>'
        . csrfField() . '<input type="hidden" name="action" value="' . e($action) . '">'
        . '<input type="hidden" name="id" value="' . (int)$id . '">'
        . '<button class="btn btn-sm btn-' . e($style) . '">' . e($label) . '</button></form>';
}

function statusLabel($status) {
    $labels = ['converted_to_po' => 'Ordered', '' => 'Not set'];
    return $labels[$status] ?? ucfirst(str_replace('_', ' ', (string)$status));
}

function statusBadge($status) {
    $colors = [
        'approved' => 'success', 'issued' => 'success', 'transferred' => 'success', 'fully_received' => 'success',
        'processed' => 'success', 'active' => 'success', 'submitted' => 'warning', 'pending' => 'warning',
        'partially_received' => 'warning', 'expiring' => 'warning', 'high' => 'warning', 'rejected' => 'danger',
        'cancelled' => 'danger', 'expired' => 'danger', 'terminated' => 'danger', 'urgent' => 'danger',
        'sent' => 'info', 'acknowledged' => 'info', 'converted_to_po' => 'info', 'medium' => 'info',
    ];
    return '<span class="badge bg-' . ($colors[$status] ?? 'secondary') . '">' . e(statusLabel($status)) . '</span>';
}

/** Option list from rows or a value => label array. */
function options(array $choices, $selected = null, $placeholder = null) {
    $html = $placeholder === null ? '' : '<option value="">' . e($placeholder) . '</option>';
    foreach ($choices as $value => $label) {
        $html .= '<option value="' . e($value) . '"' . ((string)$value === (string)$selected ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    return $html;
}

function priorityOptions($selected) {
    return options(['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'], $selected ?: 'medium');
}

function locationChoices() {
    return array_column(dbAll('SELECT id, location_name FROM inventory_locations WHERE is_active = 1 ORDER BY location_name'), 'location_name', 'id');
}

/** Active items, plus any already on the document being edited. */
function itemRows(array $includeIds = []) {
    $ids = implode(',', array_map('intval', $includeIds)) ?: '0';
    return dbAll("SELECT id, item_code, name, unit_cost, current_stock, unit_of_measure FROM inventory_items
                  WHERE is_active = 1 OR id IN ($ids) ORDER BY name");
}

function itemOptions(array $items, $selected = null) {
    $html = '<option value="">Choose an item...</option>';
    foreach ($items as $item) {
        $html .= '<option value="' . (int)$item['id'] . '" data-cost="' . e($item['unit_cost']) . '"'
            . ((string)$item['id'] === (string)$selected ? ' selected' : '') . '>'
            . e($item['item_code'] . ' - ' . $item['name'] . ' (' . $item['current_stock'] . ' in stock)') . '</option>';
    }
    return $html;
}

/**
 * Editable item rows, named lines[n][item_id] and so on.
 * $withDetails adds unit cost and specifications.
 */
function lineEditor(array $items, array $lines, $withDetails) {
    $lines = $lines ?: [[]];
    $row = function ($i, $line) use ($items, $withDetails) {
        ?>
        <div class="row g-2 mb-2 align-items-end line-row">
            <div class="col-md-<?= $withDetails ? 4 : 8 ?>"><label class="form-label">Item</label>
                <select class="form-select" name="lines[<?= $i ?>][item_id]" data-field="item_id" required><?= itemOptions($items, $line['item_id'] ?? null) ?></select></div>
            <div class="col-md-2"><label class="form-label">Quantity</label>
                <input type="number" min="1" step="1" class="form-control" name="lines[<?= $i ?>][quantity]" data-field="quantity" value="<?= e($line['quantity'] ?? '') ?>" required></div>
            <?php if ($withDetails): ?>
            <div class="col-md-2"><label class="form-label">Unit cost</label>
                <input type="number" min="0.01" step="0.01" class="form-control" name="lines[<?= $i ?>][unit_cost]" data-field="unit_cost" value="<?= e($line['unit_cost'] ?? '') ?>" required></div>
            <div class="col-md-3"><label class="form-label">Specifications</label>
                <input class="form-control" name="lines[<?= $i ?>][specifications]" data-field="specifications" value="<?= e($line['specifications'] ?? '') ?>"></div>
            <?php endif; ?>
            <div class="col-md-1"><button type="button" class="btn btn-outline-danger" data-remove-line aria-label="Remove item"><i class="bi bi-trash"></i></button></div>
        </div>
        <?php
    };
    echo '<div data-lines>';
    foreach (array_values($lines) as $i => $line) {
        $row($i, (array)$line);
    }
    echo '</div><button type="button" class="btn btn-sm btn-outline-secondary" data-add-line><i class="bi bi-plus me-1"></i>Add item</button>';
}

function currentPage() {
    return max(1, (int)($_GET['page'] ?? 1));
}

function pagination($total, $page) {
    $pages = (int)ceil($total / ITEMS_PER_PAGE);
    if ($pages < 2) {
        return '';
    }
    $html = '<nav aria-label="Pages"><ul class="pagination justify-content-center">';
    for ($i = 1; $i <= $pages; $i++) {
        $query = array_filter(['page' => $i] + $_GET, 'is_scalar');
        $html .= '<li class="page-item' . ($i === $page ? ' active' : '') . '"><a class="page-link" href="?' . e(http_build_query($query)) . '">' . $i . '</a></li>';
    }
    return $html . '</ul></nav>';
}

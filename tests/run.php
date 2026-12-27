<?php
/**
 * Test suite: php tests/run.php
 *
 * Recreates the database named by DB_NAME, which must end in "_test".
 * Needs a database user that may create it (DB_USER, DB_PASS, DB_HOST).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
error_reporting(E_ALL);
putenv('DB_NAME=' . (getenv('DB_NAME') ?: 'procurement_test'));
putenv('BUDGET_ENFORCEMENT=warn');
putenv('ENABLE_AUTO_APPROVE=0');
putenv('MAIL_TRANSPORT=log');
$mailLog = tempnam(sys_get_temp_dir(), 'mail');
putenv("MAIL_LOG=$mailLog");
if (substr(getenv('DB_NAME'), -5) !== '_test') {
    fwrite(STDERR, "Refusing to run: DB_NAME must end in _test because the database is erased.\n");
    exit(1);
}

require __DIR__ . '/../config/config.php';
require __DIR__ . '/../auth/auth.php';
require __DIR__ . '/../includes/vendors.php';
require __DIR__ . '/../migrations/sql.php';

$name = appConfig('DB_NAME');
if (substr($name, -5) !== '_test' || !preg_match('/^\w+$/', $name)) {
    fwrite(STDERR, "Refusing to run: the configured database is not a test database.\n");
    exit(1);
}
$server = new PDO('mysql:host=' . appConfig('DB_HOST', 'localhost') . (appConfig('DB_PORT', '') !== '' ? ';port=' . appConfig('DB_PORT', '') : ''),
    appConfig('DB_USER', 'root'), appConfig('DB_PASS', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS $name");
$server->exec("CREATE DATABASE $name CHARACTER SET utf8mb4");
runSqlFile(db(), __DIR__ . '/../schema.sql');
dbQuery('UPDATE budgets SET fiscal_year = ?', [date('Y')]);

$passed = 0;
$failed = 0;
function check($label, $ok, $detail = '') {
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    if (!$ok) {
        echo "FAIL  $label" . ($detail !== '' ? "  [$detail]" : '') . "\n";
    }
}
function same($label, $expected, $actual) {
    check($label, $expected == $actual, 'expected ' . json_encode($expected) . ', got ' . json_encode($actual));
}
function refused($label, callable $work, $contains = '') {
    try {
        $work();
        check($label, false, 'was allowed');
    } catch (UserError $e) {
        check($label, $contains === '' || stripos($e->getMessage(), $contains) !== false, $e->getMessage());
    }
}
function actAs($username) {
    storeUserInSession(dbRow('SELECT u.*, r.name AS role_name, r.permissions FROM users u JOIN roles r ON r.id = u.role_id WHERE username = ?', [$username]));
}
function stock($item) {
    return (int)dbValue('SELECT current_stock FROM inventory_items WHERE id = ?', [$item]);
}
function statusOf($table, $id) {
    return dbValue("SELECT status FROM $table WHERE id = ?", [$id]);
}
function requisition($quantity, $cost, $extra = []) {
    return saveRequisition($extra + ['department' => 'IT Department', 'cost_center' => 'IT-001', 'priority' => 'urgent', 'justification' => 'R&D "kit"',
        'lines' => [['item_id' => 1, 'quantity' => $quantity, 'unit_cost' => $cost]]]);
}
function myApproval($id) {
    return (int)dbValue("SELECT id FROM approvals WHERE requisition_id = ? AND approver_id = ? AND status = 'pending'", [$id, currentUserId()]);
}

/* ---------- Requisitions and approvals ---------- */
actAs('requester1');
$req = requisition(2, 1000);
same('urgent priority is stored', 'urgent', dbValue('SELECT priority FROM purchase_requisitions WHERE id = ?', [$req]));
same('text is stored unescaped', 'R&D "kit"', dbValue('SELECT justification FROM purchase_requisitions WHERE id = ?', [$req]));
same('total comes from the items', 2000, dbValue('SELECT total_amount FROM purchase_requisitions WHERE id = ?', [$req]));
saveRequisition(['department' => 'IT Department', 'cost_center' => 'IT-001', 'justification' => 'Edited', 'lines' => [
    ['item_id' => 1, 'quantity' => 3, 'unit_cost' => 1000], ['item_id' => 2, 'quantity' => 1, 'unit_cost' => 500]]], $req);
same('editing saves', 3500, dbValue('SELECT total_amount FROM purchase_requisitions WHERE id = ?', [$req]));
refused('negative quantity', function () { requisition(-1, 10); });
refused('no items', function () { requisition(1, 1, ['lines' => []]); });
submitRequisition($req);
refused('submitting twice', function () use ($req) { submitRequisition($req); });
refused('editing after submission', function () use ($req) { saveRequisition(['department' => 'x', 'justification' => 'x', 'lines' => [['item_id' => 1, 'quantity' => 1, 'unit_cost' => 1]]], $req); });
refused('requester cannot order', function () use ($req) { createPurchaseOrder($req, ['vendor_id' => 1]); });
actAs('cpo1');
$approval = myApproval($req);
check('CPO is asked to approve', $approval > 0);
refused('rejecting needs a reason', function () use ($approval) { decideApproval($approval, 'rejected'); }, 'reason');
$usedBefore = budgetUsed(1);
decideApproval($approval, 'approved');
same('one level approves', 'approved', statusOf('purchase_requisitions', $req));
same('approval commits budget', 3500, budgetUsed(1) - $usedBefore);
refused('deciding twice', function () use ($approval) { decideApproval($approval, 'approved'); });

actAs('requester1');
$big = requisition(100, 20000);
submitRequisition($big);
actAs('cpo1');
decideApproval(myApproval($big), 'approved');
same('large amounts need a second level', 'submitted', statusOf('purchase_requisitions', $big));
actAs('admin');
$adminApproval = myApproval($big);
check('second level goes to an administrator', $adminApproval > 0);
decideApproval($adminApproval, 'rejected', 'Too expensive');
same('second level can reject', 'rejected', statusOf('purchase_requisitions', $big));
actAs('requester1');
submitRequisition($big);
actAs('cpo1');
check('resubmitting starts from the first level', myApproval($big) > 0);

$own = requisition(1, 100);
submitRequisition($own);
same('own request is not sent to its author', 0, myApproval($own));
actAs('admin');
$own = requisition(1, 100);
submitRequisition($own);
same('administrators cannot approve their own request', 0, myApproval($own));

putenv('BUDGET_ENFORCEMENT=block');
actAs('requester1');
$over = requisition(1, 900000);
submitRequisition($over);
actAs('cpo1');
refused('blocking mode stops overspending', function () use ($over) { decideApproval(myApproval($over), 'approved'); }, 'exceed');
same('blocked approval changes nothing', 'submitted', statusOf('purchase_requisitions', $over));
putenv('BUDGET_ENFORCEMENT=warn');

/* ---------- Purchase orders ---------- */
$po = createPurchaseOrder($req, ['vendor_id' => 1, 'delivery_date' => date('Y-m-d', strtotime('+7 days'))]);
same('ordering moves the budget commitment', 3500, budgetUsed(1) - $usedBefore);
refused('one order per requisition', function () use ($req) { createPurchaseOrder($req, ['vendor_id' => 1]); });
$lines = array_column(dbAll('SELECT id, item_id FROM po_items WHERE po_id = ?', [$po]), 'id', 'item_id');
refused('drafts cannot be received', function () use ($po, $lines) { receivePurchaseOrder($po, 1, [$lines[1] => ['accepted' => 1]]); });
sendPurchaseOrder($po);
$before = stock(1);
receivePurchaseOrder($po, 1, [$lines[1] => ['accepted' => 2, 'rejected' => 1]]);
same('partial receipt', 'partially_received', statusOf('purchase_orders', $po));
same('only accepted goods enter stock', $before + 2, stock(1));
refused('over-receipt', function () use ($po, $lines) { receivePurchaseOrder($po, 1, [$lines[1] => ['accepted' => 2]]); }, 'still to be received');
refused('received orders cannot be cancelled', function () use ($po) { cancelPurchaseOrder($po); });
receivePurchaseOrder($po, 1, [$lines[1] => ['accepted' => 1], $lines[2] => ['accepted' => 1]]);
same('full receipt', 'fully_received', statusOf('purchase_orders', $po));
$vendor = dbRow('SELECT * FROM vendors WHERE id = 1');
same('defect rate from receipts', 20, $vendor['defect_rate']);
same('vendor score from receipts', 9.2, $vendor['vendor_score']);

actAs('requester1');
$second = requisition(1, 100);
submitRequisition($second);
actAs('cpo1');
decideApproval(myApproval($second), 'approved');
$cancelled = createPurchaseOrder($second, ['vendor_id' => 2]);
cancelPurchaseOrder($cancelled);
same('cancelling reopens the requisition', 'approved', statusOf('purchase_requisitions', $second));
check('and it can be ordered again', createPurchaseOrder($second, ['vendor_id' => 2]) > 0);

/* ---------- Stock ---------- */
actAs('inventory1');
$from = 1;
$to = (int)dbValue('SELECT id FROM inventory_locations WHERE id <> 1 AND is_active = 1 LIMIT 1');
$details = ['department' => 'IT', 'priority' => 'urgent', 'justification' => 'Needed', 'reason' => 'Needed', 'location_id' => $from, 'from_location_id' => $from, 'to_location_id' => $to];
$issue = saveIssue($details + ['lines' => [['item_id' => 3, 'quantity' => 4]]]);
submitIssue($issue);
refused('own issue approval', function () use ($issue) { approveIssue($issue, []); });
actAs('cpo1');
$issueLine = (int)dbValue('SELECT id FROM inventory_issue_items WHERE issue_id = ?', [$issue]);
refused('approving more than requested', function () use ($issue, $issueLine) { approveIssue($issue, [$issueLine => 9]); });
approveIssue($issue, [$issueLine => 3]);
actAs('inventory1');
$before = stock(3);
issueStock($issue);
same('issue removes approved quantity', $before - 3, stock(3));
check('crossing the reorder point alerts at once', dbValue("SELECT COUNT(*) FROM notifications WHERE title LIKE '%Stock%' AND message LIKE '%Ergonomic Office Chair%'") > 0);
refused('issuing twice', function () use ($issue) { issueStock($issue); });
refused('same-location transfer', function () use ($details) { saveTransfer(['to_location_id' => 1, 'lines' => [['item_id' => 5, 'quantity' => 1]]] + $details); }, 'different');
$transfer = saveTransfer($details + ['lines' => [['item_id' => 5, 'quantity' => 30]]]);
refused('draft transfer cannot be completed', function () use ($transfer) { completeTransfer($transfer); });
submitTransfer($transfer);
actAs('cpo1');
approveTransfer($transfer);
actAs('inventory1');
$before = stock(5);
completeTransfer($transfer);
same('transfer keeps the total', $before, stock(5));
same('transfer moves between locations', 30, stockAt(5, $to));
$consume = ['item_id' => 5, 'quantity' => 10, 'location_id' => $to, 'consumption_type' => 'daily', 'consumption_date' => date('Y-m-d')];
recordConsumption($consume);
same('consumption uses its location', 20, stockAt(5, $to));
refused('consumption beyond the location', function () use ($consume) { recordConsumption(['quantity' => 21] + $consume); }, 'Not enough');
refused('adjustment below zero', function () use ($to) { adjustStock(5, $to, 'subtract', 500, 'Count'); }, 'Not enough');
adjustStock(5, $to, 'add', 5, 'Count');
createReturn(['item_id' => 5, 'quantity' => 2, 'location_id' => $to, 'return_type' => 'excess', 'return_reason' => 'Unused']);
$return = (int)dbValue('SELECT MAX(id) FROM inventory_returns');
refused('own return approval', function () use ($return) { approveReturn($return); });
actAs('admin');
approveReturn($return);
completeReturn($return, 'processed');
same('return goes back to its location', 27, stockAt(5, $to));
same('totals match locations', 0, dbValue('SELECT COUNT(*) FROM inventory_items i WHERE current_stock <> (SELECT COALESCE(SUM(quantity), 0) FROM item_location_stock s WHERE s.item_id = i.id)'));
same('totals match the log', 0, dbValue('SELECT COUNT(*) FROM inventory_items i WHERE current_stock <> (SELECT COALESCE(SUM(quantity_change), 0) FROM inventory_transactions t WHERE t.item_id = i.id)'));

$notifications = new NotificationSystem();
$notifications->checkLowStockNotifications();
same('low stock check does not repeat itself', 0, $notifications->checkLowStockNotifications());
foreach (dbAll('SELECT id, name FROM inventory_items WHERE is_active = 1 AND current_stock <= reorder_point') as $row) {
    check("alert for {$row['name']}", dbValue('SELECT COUNT(*) FROM notifications WHERE message LIKE ?', ['%' . $row['name'] . '%']) > 0);
}
check('reorder suggestions', isset(reorderSuggestions()[6]));

/* ---------- Users ---------- */
$auth = new Auth();
$userId = $auth->createUser(['username' => 'temp1', 'email' => 'temp1@example.com', 'first_name' => 'T', 'last_name' => 'One', 'role_id' => 3, 'password' => 'secret-pass-1', 'is_active' => 1]);
check('passwords stay out of the audit log', !dbValue("SELECT COUNT(*) FROM audit_logs WHERE new_values LIKE '%secret-pass-1%' OR new_values LIKE '%$2y$%'"));

/* ---------- Pages and API over HTTP ---------- */
$port = 18000 + getmypid() % 2000;
$serverLog = tempnam(sys_get_temp_dir(), 'web');
$process = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=32767', '-S', "127.0.0.1:$port", '-t', dirname(__DIR__), __DIR__ . '/router.php'],
    [['pipe', 'r'], ['file', $serverLog, 'a'], ['file', $serverLog, 'a']], $pipes);
register_shutdown_function(function () use ($process, $serverLog, $mailLog) {
    proc_terminate($process);
    @unlink($serverLog);
    @unlink($mailLog);
});
$base = "http://127.0.0.1:$port";
for ($i = 0; $i < 50 && !@file_get_contents("$base/login.php"); $i++) {
    usleep(100000);
}

/** Minimal client that keeps cookies per user. Returns [status, body, location]. */
function http($who, $method, $path, $data = null, $json = false) {
    global $base;
    static $cookies = [];
    $headers = ['Content-Type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded')];
    if (!empty($cookies[$who])) {
        $headers[] = 'Cookie: ' . $cookies[$who];
    }
    $body = $data === null ? '' : ($json ? json_encode($data) : http_build_query($data));
    $context = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'content' => $body, 'ignore_errors' => true, 'follow_location' => 0]]);
    $response = file_get_contents("$base/$path", false, $context);
    preg_match('/\s(\d{3})/', $http_response_header[0], $match);
    $location = '';
    foreach ($http_response_header as $header) {
        if (preg_match('/^Set-Cookie: ([^;]+)/i', $header, $cookie)) {
            $cookies[$who] = $cookie[1];
        } elseif (stripos($header, 'Location: ') === 0) {
            $location = substr($header, 10);
        }
    }
    return [(int)$match[1], $response, $location];
}
function token($who, $page) {
    preg_match('/name="csrf_token" value="(\w+)"/', http($who, 'GET', $page)[1], $match);
    return $match[1] ?? '';
}
function signIn($who, $password = 'password123') {
    return http($who, 'POST', 'login.php', ['csrf_token' => token($who, 'login.php'), 'username' => $who, 'password' => $password]);
}

dbUpdate('vendors', 5, ['name' => "O'Neil </script><b>x</b> & Sons"]);
dbUpdate('inventory_items', 8, ['name' => '=1+1"><b>x</b>']);
$pages = ['dashboard.php', 'account.php', 'notification_center.php',
    'requisition.php', 'requisition.php?action=create', "requisition.php?action=view&id=$req", 'requisition.php?action=edit&id=3',
    'approval.php', "approval.php?requisition_id=$big",
    'purchase_order.php', 'purchase_order.php?action=create', "purchase_order.php?action=view&id=$po", "po_pdf.php?id=$po",
    'vendor.php', 'vendor.php?action=view&id=1', 'budgets.php', 'budgets.php?id=1',
    'inventory.php', 'inventory.php?stock=low', 'inventory.php?action=create', 'inventory.php?action=view&id=5', 'inventory.php?action=edit&id=5',
    'reorder.php', 'inventory_issue.php', 'inventory_issue.php?action=create', "inventory_issue.php?action=view&id=$issue",
    'stock_transfer.php', 'stock_transfer.php?action=create', "stock_transfer.php?action=view&id=$transfer",
    'consumption.php', 'inventory_returns.php', 'locations.php', 'locations.php?id=1',
    'analytics.php', 'analytics.php?report_type=audit', 'analytics.php?report_type=financial', 'analytics.php?report_type=performance', 'analytics.php?report_type=compliance',
    'admin_dashboard.php', 'admin_dashboard.php?tab=users', 'admin_dashboard.php?tab=users&id=2', 'admin_dashboard.php?tab=roles&id=2', 'admin_dashboard.php?tab=rules&id=1'];
$openTo = [
    'admin' => $pages,
    'cpo1' => ['approval.php', 'purchase_order.php', 'vendor.php', 'budgets.php', 'inventory.php', 'analytics.php', 'inventory_issue.php', 'stock_transfer.php'],
    'inventory1' => ['inventory.php', 'inventory_issue.php', 'stock_transfer.php', 'consumption.php', 'inventory_returns.php', 'locations.php', 'reorder.php', 'requisition.php'],
    'requester1' => ['dashboard.php', 'requisition.php', 'account.php', 'notification_center.php'],
];
$closedTo = [
    'cpo1' => ['admin_dashboard.php'],
    'inventory1' => ['admin_dashboard.php', 'approval.php', 'vendor.php', 'budgets.php'],
    'requester1' => ['admin_dashboard.php', 'approval.php', 'vendor.php', 'budgets.php', 'inventory.php', 'analytics.php', 'purchase_order.php', "po_pdf.php?id=$po"],
];
foreach ($openTo as $who => $allowed) {
    same("$who signs in", 302, signIn($who)[0]);
    foreach ($pages as $page) {
        list($status, $body) = http($who, 'GET', $page);
        $clean = $status < 500 && !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /', $body);
        check("$who $page has no PHP errors", $clean, $status . ' ' . substr(strip_tags((string)strstr($body, '<b>')), 0, 200));
        check("$who $page escapes names", strpos($body, '<b>x</b>') === false);
        if (in_array($page, $allowed, true)) {
            same("$who can open $page", 200, $status);
            check("$who $page is complete", strpos($page, 'po_pdf') === 0 ? strpos($body, '%PDF-') === 0 : strpos($body, '</html>') !== false);
        }
        if (in_array($page, $closedTo[$who] ?? [], true)) {
            check("$who cannot open $page", in_array($status, [302, 403], true), (string)$status);
        }
    }
}
list(, $csv) = http('admin', 'GET', 'analytics.php?export=csv');
check('CSV export works', strpos($csv, '<b>Warning') === false && strpos($csv, '<html') === false && strlen($csv) > 200, substr($csv, 0, 200));
check('CSV formulas are disarmed', !preg_match('/(^|,)"?=1\+1/m', $csv));
$requesterReq = dbValue('SELECT id FROM purchase_requisitions WHERE requested_by <> 4 LIMIT 1');
same('requesters cannot open other requisitions', 404, http('requester1', 'GET', "requisition.php?action=view&id=$requesterReq")[0]);

// Forms
http('requester1', 'POST', 'requisition.php', ['action' => 'submit', 'id' => 3]);
same('posts without a token change nothing', 'draft', statusOf('purchase_requisitions', 3));
$token = token('requester1', 'requisition.php?action=create');
$result = http('requester1', 'POST', 'requisition.php', ['csrf_token' => $token, 'action' => 'save', 'department' => 'HR & Admin', 'justification' => 'Test', 'priority' => 'low', 'submit_now' => 1,
    'lines' => [0 => ['item_id' => 1, 'quantity' => 1, 'unit_cost' => 5], 4 => ['item_id' => 2, 'quantity' => 2, 'unit_cost' => 5]]]);
same('requisition form redirects', 302, $result[0]);
$formReq = (int)dbValue('SELECT MAX(id) FROM purchase_requisitions');
same('requisition form saves and submits', ['submitted', 15], [statusOf('purchase_requisitions', $formReq), dbValue('SELECT total_amount FROM purchase_requisitions WHERE id = ?', [$formReq])]);
$result = http('requester1', 'POST', 'requisition.php?action=create', ['csrf_token' => $token, 'action' => 'save', 'department' => 'Kept value', 'justification' => '', 'lines' => []]);
check('a failed form keeps what was typed', strpos($result[1], 'Kept value') !== false);
$token = token('cpo1', "approval.php?requisition_id=$formReq");
http('cpo1', 'POST', 'approval.php', ['csrf_token' => $token, 'action' => 'approve', 'approval_id' => dbValue("SELECT id FROM approvals WHERE requisition_id = ? AND approver_id = 2", [$formReq])]);
same('approval form', 'approved', statusOf('purchase_requisitions', $formReq));

$token = token('admin', 'admin_dashboard.php?tab=roles&id=3');
$post = function ($data) use ($token) { return http('admin', 'POST', 'admin_dashboard.php', $data + ['csrf_token' => $token]); };
$post(['action' => 'save_role', 'id' => 3, 'name' => 'requester', 'permissions' => ['create_requisition' => '1', 'view_inventory' => '1']]);
actAs('requester1');
check('editing a role keeps its access', hasPermission('create_requisition') && hasPermission('view_inventory'));
same('role changes apply at once', 200, http('requester1', 'GET', 'inventory.php')[0]);
$post(['action' => 'delete_user', 'id' => 4]);
same('users with history cannot be deleted', 1, dbValue('SELECT COUNT(*) FROM users WHERE id = 4'));
$post(['action' => 'delete_user', 'id' => $userId]);
same('unused users can be deleted', 0, dbValue('SELECT COUNT(*) FROM users WHERE id = ?', [$userId]));
$post(['action' => 'save_rule', 'rule_name' => 'Extra', 'min_amount' => '5', 'max_amount' => '', 'role_to_notify' => 1]);
same('approval rules can be added', 1, dbValue("SELECT COUNT(*) FROM approval_rules WHERE rule_name = 'Extra'"));
$post(['action' => 'save_user', 'id' => 3, 'username' => 'inventory1', 'email' => 'inventory1@example.com', 'first_name' => 'A', 'last_name' => 'B', 'role_id' => 4]);
same('deactivated users are signed out', 302, http('inventory1', 'GET', 'dashboard.php')[0]);

$token = token('admin', 'inventory.php?action=create');
$form = ['csrf_token' => $token, 'action' => 'save', 'item_code' => 'NEW1', 'name' => 'New item', 'unit_cost' => '10', 'reorder_point' => '1', 'reorder_quantity' => '5', 'is_active' => 1, 'opening_stock' => 7, 'location_id' => 1];
http('admin', 'POST', 'inventory.php', $form);
$newItem = (int)dbValue("SELECT id FROM inventory_items WHERE item_code = 'NEW1'");
same('opening stock is logged', [7, 7], [stock($newItem), stockAt($newItem, 1)]);
http('admin', 'POST', 'inventory.php', ['id' => $newItem, 'name' => 'Renamed', 'current_stock' => 999] + $form);
same('editing an item leaves stock alone', ['Renamed', 7], [dbValue('SELECT name FROM inventory_items WHERE id = ?', [$newItem]), stock($newItem)]);
http('admin', 'POST', 'vendor.php', ['csrf_token' => $token, 'action' => 'create', 'name' => 'R&D Ltd', 'is_active' => 1]);
same('vendor form', 1, dbValue("SELECT COUNT(*) FROM vendors WHERE name = 'R&D Ltd'"));
$contract = ['csrf_token' => $token, 'action' => 'create_contract', 'vendor_id' => 2, 'contract_number' => 'C-1', 'contract_name' => 'Test', 'contract_type' => 'goods', 'status' => 'active', 'start_date' => date('Y-m-d'), 'end_date' => date('Y-m-d', strtotime('+20 days'))];
http('admin', 'POST', 'vendor.php', $contract);
http('admin', 'POST', 'vendor.php', ['contract_number' => 'C-2', 'end_date' => '2001-01-01'] + $contract);
same('contract dates are checked', ['C-1'], array_column(dbAll("SELECT contract_number FROM vendor_contracts WHERE contract_number IN ('C-1', 'C-2')"), 'contract_number'));
http('admin', 'POST', 'budgets.php', ['csrf_token' => $token, 'action' => 'save', 'budget_code' => 'B-1', 'budget_name' => 'Test', 'fiscal_year' => date('Y'), 'allocated_amount' => 100, 'status' => 'active', 'cost_center' => 'X-1']);
same('budget form records the allocation', 100, dbValue("SELECT SUM(a.amount) FROM budget_allocations a JOIN budgets b ON b.id = a.budget_id WHERE b.budget_code = 'B-1'"));
http('admin', 'POST', 'locations.php', ['csrf_token' => $token, 'action' => 'save', 'id' => 1, 'location_code' => 'X', 'location_name' => 'X']);
same('locations with stock stay active', 1, dbValue('SELECT is_active FROM inventory_locations WHERE id = 1'));
$pens = (int)dbValue('SELECT COUNT(*) FROM requisition_items WHERE item_id = 6');
http('admin', 'POST', 'reorder.php', ['csrf_token' => $token, 'action' => 'create', 'department' => 'Stores', 'items' => [6], 'quantity' => [6 => 25]]);
same('reorder makes a requisition', $pens + 1, dbValue('SELECT COUNT(*) FROM requisition_items WHERE item_id = 6'));

// API
same('API needs a session', 401, http('nobody', 'GET', 'api/vendors/list')[0]);
check('API has no registration', http('nobody', 'POST', 'api/auth/register', ['username' => 'x', 'role_id' => 1], true)[0] === 404);
same('API rejects form posts', 415, http('admin', 'POST', 'api/vendors/create', ['name' => 'X'])[0]);
same('API checks permissions', 403, http('requester1', 'GET', 'api/vendors/list')[0]);
same('API sign in', 200, http('api', 'POST', 'api/auth/login', ['username' => 'cpo1', 'password' => 'password123'], true)[0]);
foreach (['vendors/list?limit=-5', 'vendors/get?id=1', 'requisitions/list', "requisitions/get?id=$req", 'approvals/list', 'inventory/list', 'inventory/get?id=5', 'analytics/summary', 'auth/user'] as $path) {
    list($status, $body) = http('api', 'GET', "api/$path");
    check("API $path", $status === 200 && is_array(json_decode($body, true)), "$status " . substr($body, 0, 200));
}
list($status, $body) = http('api', 'POST', 'api/vendors/create', ['name' => 'API vendor'], true);
same('API creates vendors', 201, $status);
$apiVendor = json_decode($body, true)['vendor_id'] ?? 0;
same('API updates vendors', 200, http('api', 'PUT', "api/vendors/update?id=$apiVendor", ['phone' => '123'], true)[0]);
same('API update keeps other fields', ['API vendor', '123'], array_values(dbRow('SELECT name, phone FROM vendors WHERE id = ?', [$apiVendor]) ?: []));
same('API deactivates vendors', 200, http('api', 'DELETE', "api/vendors/delete?id=$apiVendor", null, true)[0]);
same('API validation', 422, http('api', 'POST', 'api/requisitions/create', ['department' => ''], true)[0]);
check('unread count', isset(json_decode(http('cpo1', 'GET', 'notification_center.php?count=1')[1], true)['count']));

/* ---------- Scheduled jobs ---------- */
foreach (['check_low_stock', 'check_contract_renewals', 'send_emails'] as $job) {
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . "/../cron/$job.php") . ' 2>&1', $output, $code);
    check("cron $job", $code === 0 && !preg_match('/Warning|Fatal/', implode("\n", $output)), implode(' ', $output));
}
check('emails are delivered to the log', strpos(file_get_contents($mailLog), 'needs your approval') !== false);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);

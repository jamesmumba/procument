<?php
/**
 * Upgrade an existing database to version 2.0.0.
 *
 * Back up the database first, then run: php migrations/migrate.php
 * It is safe to run again: a finished upgrade is skipped, and an interrupted
 * one continues.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/config.php';

$conn = db();
$schemaSql = file_get_contents(__DIR__ . '/../schema.sql');

function say($text) {
    echo $text . "\n";
}

function hasTable($table) {
    return dbValue('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]) > 0;
}

function hasColumn($table, $column) {
    return dbValue('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$table, $column]) > 0;
}

function hasConstraint($name) {
    return dbValue("SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND constraint_name = ? AND constraint_type = 'FOREIGN KEY'", [$name]) > 0;
}

function createTableSql($table) {
    global $schemaSql;
    preg_match("/CREATE TABLE `$table` \(.*?\n\) ENGINE[^;]*;/s", $schemaSql, $match);
    return $match[0];
}

if (hasTable('schema_migrations') && dbValue("SELECT COUNT(*) FROM schema_migrations WHERE name = '2.0.0'")) {
    say('Already up to date.');
    exit(0);
}
if (!hasTable('schema_migrations')) {
    $conn->exec(createTableSql('schema_migrations'));
}

$firstLocation = dbValue('SELECT id FROM inventory_locations WHERE is_active = 1 ORDER BY id LIMIT 1');
if (!$firstLocation) {
    fwrite(STDERR, "Add an active inventory location first.\n");
    exit(1);
}

say('Removing passwords from the audit log...');
foreach (dbAll('SELECT id, old_values, new_values FROM audit_logs') as $row) {
    $clean = [];
    foreach (['old_values', 'new_values'] as $column) {
        $values = json_decode((string)$row[$column], true);
        if (is_array($values) && withoutSecrets($values) !== $values) {
            $clean[$column] = json_encode(withoutSecrets($values));
        }
    }
    if ($clean) {
        dbUpdate('audit_logs', $row['id'], $clean);
        say("  Cleaned audit entry {$row['id']}. Ask that person to change their password.");
    }
}

say('Updating tables...');
$conn->exec("ALTER TABLE purchase_requisitions MODIFY priority enum('low','medium','high','urgent') DEFAULT 'medium'");
$conn->exec("UPDATE purchase_requisitions SET priority = 'urgent' WHERE priority = ''");
$conn->exec("ALTER TABLE approvals MODIFY status enum('pending','approved','rejected','skipped') DEFAULT 'pending'");
$conn->exec("ALTER TABLE purchase_orders MODIFY status enum('draft','sent','acknowledged','partially_received','fully_received','closed','cancelled') DEFAULT 'draft'");
if (!hasColumn('approvals', 'approval_rule_id')) {
    $conn->exec('ALTER TABLE approvals ADD approval_rule_id int(11) DEFAULT NULL AFTER approval_level');
}
if (!hasColumn('purchase_orders', 'sent_at')) {
    $conn->exec('ALTER TABLE purchase_orders ADD sent_at timestamp NULL DEFAULT NULL AFTER status');
    $conn->exec("UPDATE purchase_orders SET sent_at = created_at, updated_at = updated_at WHERE status NOT IN ('draft', 'cancelled')");
}
if (!hasColumn('notifications', 'dedupe_key')) {
    $conn->exec('ALTER TABLE notifications ADD dedupe_key varchar(100) DEFAULT NULL AFTER metadata, ADD KEY idx_notifications_dedupe (user_id, dedupe_key)');
}

say('Restoring missing links between tables...');
// The old schema.sql stopped part-way, leaving no foreign keys and rows for users that never existed.
preg_match_all('/ALTER TABLE `(\w+)`\s+((?:ADD CONSTRAINT .*?)+);/s', $schemaSql, $blocks, PREG_SET_ORDER);
$links = [];
foreach ($blocks as $block) {
    preg_match_all('/ADD CONSTRAINT `(\w+)` FOREIGN KEY \(`(\w+)`\) REFERENCES `(\w+)`.*$/m', $block[2], $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
        $links[] = [$block[1], $match[1], $match[2], $match[3], rtrim($match[0], ',')];
    }
}
foreach ($links as list($table, , $column, $target)) {
    if ($target !== 'users') {
        continue;
    }
    foreach (dbAll("SELECT DISTINCT t.$column AS id FROM $table t LEFT JOIN users u ON u.id = t.$column WHERE t.$column IS NOT NULL AND u.id IS NULL") as $missing) {
        dbInsert('users', [
            'id' => $missing['id'], 'username' => 'former_user_' . $missing['id'], 'email' => 'former_user_' . $missing['id'] . '@example.invalid',
            'password_hash' => '!', 'first_name' => 'Former', 'last_name' => 'User ' . $missing['id'],
            'role_id' => dbValue('SELECT MAX(id) FROM roles'), 'is_active' => 0,
        ]);
        say("  Added inactive placeholder for missing user {$missing['id']}.");
    }
}
foreach ($links as list($table, $name, , , $definition)) {
    if (!hasConstraint($name)) {
        try {
            $conn->exec("ALTER TABLE $table $definition");
        } catch (PDOException $e) {
            say("  Could not add $name on $table: " . $e->getMessage());
        }
    }
}
foreach (['item_location_stock', 'po_receipts', 'email_queue'] as $table) {
    if (!hasTable($table)) {
        $conn->exec(createTableSql($table));
    }
}
preg_match_all('/^CREATE ALGORITHM.*?VIEW.*$/m', $schemaSql, $views);
foreach ($views[0] as $view) {
    $conn->exec(preg_replace('/^CREATE /', 'CREATE OR REPLACE ', rtrim($view, " ;\r\n")));
}

say('Updating roles and data...');
transactional(function () use ($firstLocation) {
    // Role edits used to store "1" instead of true.
    foreach (dbAll('SELECT * FROM roles') as $role) {
        $permissions = array_map('boolval', json_decode((string)$role['permissions'], true) ?: []);
        if ($role['name'] === 'chief_procurement_officer') {
            $permissions += ['create_requisition' => true, 'manage_budgets' => true];
        } elseif ($role['name'] === 'inventory_manager') {
            $permissions += ['create_requisition' => true, 'manage_inventory' => true];
        }
        dbUpdate('roles', $role['id'], ['permissions' => json_encode((object)$permissions)]);
    }
    if (!dbValue("SELECT COUNT(*) FROM roles WHERE name = 'requester'")) {
        dbInsert('roles', ['name' => 'requester', 'description' => 'Requester', 'permissions' => '{"create_requisition": true}']);
    }

    if (!dbValue('SELECT COUNT(*) FROM approval_rules')) {
        $approverRole = dbValue("SELECT id FROM roles WHERE name = 'chief_procurement_officer'") ?: 1;
        dbInsert('approval_rules', ['rule_name' => 'Procurement approval', 'min_amount' => 0, 'role_to_notify' => $approverRole]);
        dbInsert('approval_rules', ['rule_name' => 'Executive approval', 'min_amount' => 1000000.01, 'role_to_notify' => 1]);
    }

    // Text used to be HTML-escaped before saving and again when shown.
    $text = [
        'vendors' => ['name', 'contact_person', 'email', 'phone', 'address', 'tax_id', 'payment_terms'],
        'vendor_contracts' => ['contract_number', 'contract_name', 'terms_and_conditions'],
        'inventory_items' => ['item_code', 'name', 'description', 'category', 'unit_of_measure'],
        'purchase_requisitions' => ['department', 'cost_center', 'justification'],
        'requisition_items' => ['specifications'],
        'purchase_orders' => ['payment_terms', 'notes'],
        'approvals' => ['comments'],
        'inventory_issues' => ['department', 'cost_center', 'justification'],
        'inventory_issue_items' => ['specifications'],
        'stock_transfers' => ['department', 'reason'],
        'users' => ['username', 'email', 'first_name', 'last_name'],
        'roles' => ['name', 'description'],
    ];
    foreach ($text as $table => $columns) {
        $matching = implode(' OR ', array_map(function ($c) { return "$c LIKE '%&%;%'"; }, $columns));
        foreach (dbAll("SELECT * FROM $table WHERE $matching") as $row) {
            $decoded = [];
            foreach ($columns as $column) {
                if ($row[$column] !== null) {
                    $decoded[$column] = html_entity_decode($row[$column], ENT_QUOTES, 'UTF-8');
                }
            }
            dbUpdate($table, $row['id'], $decoded);
        }
    }

    // Requisitions that already have an order must not be ordered again.
    dbQuery("UPDATE purchase_requisitions pr JOIN purchase_orders po ON po.requisition_id = pr.id
             SET pr.status = 'converted_to_po' WHERE pr.status = 'approved'");
    // One open question per person: earlier versions could ask the same approver several times.
    dbQuery("UPDATE approvals a JOIN purchase_requisitions pr ON pr.id = a.requisition_id SET a.status = 'skipped'
             WHERE a.status = 'pending' AND pr.status <> 'submitted'");
    dbQuery("UPDATE approvals a JOIN approvals b ON b.requisition_id = a.requisition_id AND b.approver_id = a.approver_id
             AND b.status = 'pending' AND b.id < a.id SET a.status = 'skipped' WHERE a.status = 'pending'");
    // Requests nobody was asked to approve go back to draft so they can be submitted again.
    $reopened = dbQuery("UPDATE purchase_requisitions pr SET status = 'draft' WHERE status = 'submitted' AND NOT EXISTS
             (SELECT 1 FROM approvals a JOIN users u ON u.id = a.approver_id AND u.is_active = 1
              JOIN roles r ON r.id = u.role_id AND (r.id = 1 OR JSON_EXTRACT(r.permissions, '$.approve_requisition') = true)
              WHERE a.requisition_id = pr.id AND a.status = 'pending' AND a.approver_id <> pr.requested_by)")->rowCount();
    if ($reopened) {
        say("  Returned $reopened requisition(s) with no available approver to draft. Submit them again.");
        dbQuery("UPDATE approvals a JOIN purchase_requisitions pr ON pr.id = a.requisition_id SET a.status = 'skipped'
                 WHERE a.status = 'pending' AND pr.status = 'draft'");
    }

    // Stock was only known in total. Hold it all at the first active location and square the log with it.
    $negative = dbQuery('UPDATE inventory_items SET current_stock = 0 WHERE current_stock < 0')->rowCount();
    if ($negative) {
        say("  Set $negative negative stock total(s) to 0. Count those items.");
    }
    dbQuery('INSERT INTO item_location_stock (item_id, location_id, quantity) SELECT id, ?, current_stock FROM inventory_items WHERE current_stock > 0
             ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)', [$firstLocation]);
    $userId = dbValue('SELECT id FROM users WHERE role_id = 1 ORDER BY is_active DESC, id LIMIT 1');
    dbQuery("INSERT INTO inventory_transactions (item_id, location_id, transaction_type, quantity_change, unit_cost, total_value, reference_type, reference_id, notes, created_by)
             SELECT ii.id, ?, 'adjustment', ii.current_stock - COALESCE(t.total, 0), ii.unit_cost,
                    ABS(ii.current_stock - COALESCE(t.total, 0)) * ii.unit_cost, 'adjustment', ii.id, 'Opening balance', ?
             FROM inventory_items ii LEFT JOIN (SELECT item_id, SUM(quantity_change) AS total FROM inventory_transactions GROUP BY item_id) t ON t.item_id = ii.id
             WHERE ii.current_stock <> COALESCE(t.total, 0)", [$firstLocation, $userId]);
    dbInsert('schema_migrations', ['name' => '2.0.0']);
});

say('All existing stock is now held at: ' . dbValue('SELECT location_name FROM inventory_locations WHERE id = ?', [$firstLocation]) . '. Use transfers to move it.');
say('Upgrade complete.');

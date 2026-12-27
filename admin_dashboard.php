<?php
/**
 * Administration: users, roles, approval rules and recent activity
 */
require_once 'config/config.php';
require_once 'auth/auth.php';
require_once 'includes/layout.php';

requirePermission('manage_users');

$tab = $_GET['tab'] ?? 'dashboard';
$id = (int)($_GET['id'] ?? 0);

function saveRole($id, array $input) {
    transactional(function () use ($id, $input) {
        $old = $id ? dbRow('SELECT * FROM roles WHERE id = ? FOR UPDATE', [$id]) : null;
        if ($id && !$old) {
            throw new UserError('Role not found.');
        }
        if ($id === 1) {
            throw new UserError('The admin role always has every permission and cannot be edited.');
        }
        // Keep permissions this form does not show.
        $permissions = $old ? (json_decode((string)$old['permissions'], true) ?: []) : [];
        foreach (array_keys(permissionList()) as $permission) {
            unset($permissions[$permission]);
            if (!empty($input['permissions'][$permission])) {
                $permissions[$permission] = true;
            }
        }
        $grantsAdmin = array_intersect_key($permissions, ['all' => 1, 'manage_users' => 1]);
        if ($grantsAdmin && !isAdmin()) {
            throw new UserError('Only an administrator can grant that permission.');
        }
        $data = [
            'name' => requiredText($input['name'] ?? '', 'Name', 50),
            'description' => sanitizeInput($input['description'] ?? ''),
            'permissions' => json_encode((object)$permissions),
        ];
        if ($id) {
            dbUpdate('roles', $id, $data);
        } else {
            $id = dbInsert('roles', $data);
        }
        logAudit('save_role', 'roles', $id, $old, $data);
    });
}

function saveRule($id, array $input) {
    $min = $input['min_amount'] ?? null;
    $max = sanitizeInput($input['max_amount'] ?? '');
    if (!is_numeric($min) || $min < 0 || $min > 9999999999 || ($max !== '' && (!is_numeric($max) || $max < $min || $max > 9999999999))) {
        throw new UserError('Enter a minimum of 0 or more, and a maximum that is not below it.');
    }
    $roleId = (int)($input['role_to_notify'] ?? 0);
    if (!dbValue('SELECT COUNT(*) FROM roles WHERE id = ?', [$roleId])) {
        throw new UserError('Choose a valid role.');
    }
    $data = [
        'rule_name' => requiredText($input['rule_name'] ?? '', 'Name', 100),
        'min_amount' => round((float)$min, 2),
        'max_amount' => $max === '' ? null : round((float)$max, 2),
        'role_to_notify' => $roleId,
        'conditions' => empty($input['auto_approve']) ? null : '{"auto_approve": true}',
        'is_active' => empty($input['is_active']) ? 0 : 1,
    ];
    transactional(function () use ($id, $data) {
        if ($id) {
            dbUpdate('approval_rules', $id, $data);
        } else {
            $id = dbInsert('approval_rules', $data);
        }
        logAudit('save_approval_rule', 'approval_rules', $id, null, $data);
    });
}

handlePost(function ($action) {
    $id = (int)($_POST['id'] ?? 0);
    switch ($action) {
        case 'save_user':
            $target = $id ? dbRow('SELECT role_id FROM users WHERE id = ?', [$id]) : null;
            if (!isAdmin() && ((int)($_POST['role_id'] ?? 0) === 1 || (int)($target['role_id'] ?? 0) === 1)) {
                throw new UserError('Only an administrator can manage administrator accounts.');
            }
            transactional(function () use ($id) {
                $auth = new Auth();
                $id ? $auth->updateUser($id, $_POST) : $auth->createUser($_POST);
            });
            flash('success', 'User saved.');
            return 'admin_dashboard.php?tab=users';
        case 'delete_user':
            $user = dbRow('SELECT * FROM users WHERE id = ?', [$id]);
            if (!$user || $id === currentUserId()) {
                throw new UserError($user ? 'You cannot delete your own account.' : 'User not found.');
            }
            if ((int)$user['role_id'] === 1 && !isAdmin()) {
                throw new UserError('Only an administrator can manage administrator accounts.');
            }
            transactional(function () use ($id, $user) {
                dbQuery('DELETE FROM users WHERE id = ?', [$id]);
                logAudit('delete_user', 'users', $id, $user);
            });
            flash('success', 'User deleted.');
            return 'admin_dashboard.php?tab=users';
        case 'save_role':
            saveRole($id, $_POST);
            flash('success', 'Role saved.');
            return 'admin_dashboard.php?tab=roles';
        case 'save_rule':
            saveRule($id, $_POST);
            flash('success', 'Approval rule saved.');
            return 'admin_dashboard.php?tab=rules';
    }
    throw new UserError('Unknown action.');
});

$roles = dbAll('SELECT * FROM roles ORDER BY id');
$roleNames = array_map('statusLabel', array_column($roles, 'name', 'id'));
pageHeader('Admin Panel');
?>
<h2 class="mb-3">Administration</h2>
<ul class="nav nav-tabs mb-4"><?php foreach (['dashboard' => 'Overview', 'users' => 'Users', 'roles' => 'Roles', 'rules' => 'Approval rules'] as $key => $label): ?>
    <li class="nav-item"><a class="nav-link<?= $tab === $key ? ' active' : '' ?>" href="?tab=<?= $key ?>"><?= $label ?></a></li><?php endforeach; ?></ul>
<?php if ($tab === 'users'):
    $users = dbAll('SELECT u.*, r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id ORDER BY u.username');
    $user = $id ? dbRow('SELECT * FROM users WHERE id = ?', [$id]) : null;
    $field = function ($name) use ($user) { return e(old($name, $user[$name] ?? '')); };
    ?>
    <div class="card mb-4"><div class="card-body table-responsive"><table class="table align-middle"><thead><tr><th>Username</th><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($users as $row): ?><tr><td><?= e($row['username']) ?></td><td><?= e($row['first_name'] . ' ' . $row['last_name']) ?></td><td><?= e($row['email']) ?></td><td><?= e(statusLabel($row['role_name'])) ?></td><td><?= statusBadge($row['is_active'] ? 'active' : 'inactive') ?></td>
        <td><a class="btn btn-sm btn-outline-primary" href="?tab=users&amp;id=<?= $row['id'] ?>">Edit</a> <?= (int)$row['id'] !== currentUserId() ? actionButton('delete_user', $row['id'], 'Delete', 'outline-danger', "Delete {$row['username']}?") : '' ?></td></tr><?php endforeach; ?></tbody></table></div></div>
    <div class="card"><div class="card-header"><h5 class="mb-0"><?= $user ? 'Edit ' . e($user['username']) : 'Add user' ?></h5></div><div class="card-body"><form method="POST" class="row g-3">
        <?= csrfField() ?><input type="hidden" name="action" value="save_user"><input type="hidden" name="id" value="<?= $user ? $id : '' ?>">
        <?php foreach (['username' => 'Username', 'email' => 'Email', 'first_name' => 'First name', 'last_name' => 'Last name'] as $name => $label): ?>
        <div class="col-md-6"><label class="form-label" for="<?= $name ?>"><?= $label ?> *</label><input <?= $name === 'email' ? 'type="email"' : '' ?> class="form-control" id="<?= $name ?>" name="<?= $name ?>" required autocomplete="off" value="<?= $field($name) ?>"></div><?php endforeach; ?>
        <div class="col-md-6"><label class="form-label" for="role_id">Role *</label><select class="form-select" id="role_id" name="role_id" required><?= options($roleNames, old('role_id', $user['role_id'] ?? ''), 'Choose a role...') ?></select></div>
        <div class="col-md-6"><label class="form-label" for="password"><?= $user ? 'New password (leave empty to keep the current one)' : 'Password *' ?></label><input type="password" class="form-control" id="password" name="password" minlength="<?= MIN_PASSWORD_LENGTH ?>" autocomplete="new-password" <?= $user ? '' : 'required' ?>></div>
        <div class="col-12 form-check ms-2"><input class="form-check-input" type="checkbox" id="is_active" name="is_active" value="1" <?= !$user || $user['is_active'] ? 'checked' : '' ?>><label class="form-check-label" for="is_active">Active</label></div>
        <div class="col-12"><button class="btn btn-primary">Save user</button> <?php if ($user): ?><a class="btn btn-outline-secondary" href="?tab=users">Back</a><?php endif; ?></div></form></div></div>
<?php elseif ($tab === 'roles'):
    $role = $id ? dbRow('SELECT * FROM roles WHERE id = ?', [$id]) : null;
    $granted = $role ? (json_decode((string)$role['permissions'], true) ?: []) : [];
    ?>
    <div class="card mb-4"><div class="card-body table-responsive"><table class="table"><thead><tr><th>Role</th><th>Description</th><th>Permissions</th><th></th></tr></thead><tbody>
    <?php foreach ($roles as $row): $names = array_intersect_key(permissionList(), array_filter(json_decode((string)$row['permissions'], true) ?: [])); ?>
        <tr><td><?= e(statusLabel($row['name'])) ?></td><td><?= e($row['description']) ?></td><td><?= $row['id'] == 1 ? 'Everything' : e(implode(', ', $names) ?: 'None') ?></td>
        <td><?php if ($row['id'] != 1): ?><a class="btn btn-sm btn-outline-primary" href="?tab=roles&amp;id=<?= $row['id'] ?>">Edit</a><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></div>
    <div class="card"><div class="card-header"><h5 class="mb-0"><?= $role ? 'Edit role' : 'Add role' ?></h5></div><div class="card-body"><form method="POST" class="row g-3">
        <?= csrfField() ?><input type="hidden" name="action" value="save_role"><input type="hidden" name="id" value="<?= $role ? $id : '' ?>">
        <div class="col-md-4"><label class="form-label" for="name">Name *</label><input class="form-control" id="name" name="name" maxlength="50" required value="<?= e(old('name', $role['name'] ?? '')) ?>"></div>
        <div class="col-md-8"><label class="form-label" for="description">Description</label><input class="form-control" id="description" name="description" value="<?= e(old('description', $role['description'] ?? '')) ?>"></div>
        <?php foreach (permissionList() as $key => $label): ?><div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" id="perm_<?= $key ?>" name="permissions[<?= $key ?>]" value="1" <?= !empty($granted[$key]) ? 'checked' : '' ?>><label class="form-check-label" for="perm_<?= $key ?>"><?= $label ?></label></div></div><?php endforeach; ?>
        <div class="col-12"><button class="btn btn-primary">Save role</button> <?php if ($role): ?><a class="btn btn-outline-secondary" href="?tab=roles">Back</a><?php endif; ?></div></form></div></div>
<?php elseif ($tab === 'rules'):
    $rules = dbAll('SELECT * FROM approval_rules ORDER BY min_amount, id');
    $rule = $id ? dbRow('SELECT * FROM approval_rules WHERE id = ?', [$id]) : null;
    $auto = function ($row) { return !empty(json_decode((string)($row['conditions'] ?? ''), true)['auto_approve']); };
    ?>
    <p class="text-muted">Every active rule that covers a requisition's total adds one approval level. The rule with the lowest minimum goes first.</p>
    <div class="card mb-4"><div class="card-body table-responsive"><table class="table"><thead><tr><th>Name</th><th>From</th><th>Up to</th><th>Approved by</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($rules as $row): ?><tr><td><?= e($row['rule_name']) ?></td><td><?= formatCurrency($row['min_amount']) ?></td><td><?= $row['max_amount'] === null ? 'No limit' : formatCurrency($row['max_amount']) ?></td><td><?= e($roleNames[$row['role_to_notify']]) ?><?= $auto($row) ? ' (automatic' . (ENABLE_AUTO_APPROVE ? '' : ', but switched off') . ')' : '' ?></td>
        <td><?= statusBadge($row['is_active'] ? 'active' : 'inactive') ?></td><td><a class="btn btn-sm btn-outline-primary" href="?tab=rules&amp;id=<?= $row['id'] ?>">Edit</a></td></tr><?php endforeach; ?></tbody></table></div></div>
    <div class="card"><div class="card-header"><h5 class="mb-0"><?= $rule ? 'Edit rule' : 'Add rule' ?></h5></div><div class="card-body"><form method="POST" class="row g-3">
        <?= csrfField() ?><input type="hidden" name="action" value="save_rule"><input type="hidden" name="id" value="<?= $rule ? $id : '' ?>">
        <div class="col-md-6"><label class="form-label" for="rule_name">Name *</label><input class="form-control" id="rule_name" name="rule_name" maxlength="100" required value="<?= e(old('rule_name', $rule['rule_name'] ?? '')) ?>"></div>
        <div class="col-md-6"><label class="form-label" for="role_to_notify">Approved by *</label><select class="form-select" id="role_to_notify" name="role_to_notify" required><?= options($roleNames, old('role_to_notify', $rule['role_to_notify'] ?? 2)) ?></select></div>
        <div class="col-md-6"><label class="form-label" for="min_amount">From amount *</label><input type="number" min="0" step="0.01" class="form-control" id="min_amount" name="min_amount" required value="<?= e(old('min_amount', $rule['min_amount'] ?? '0')) ?>"></div>
        <div class="col-md-6"><label class="form-label" for="max_amount">Up to amount (empty for no limit)</label><input type="number" min="0" step="0.01" class="form-control" id="max_amount" name="max_amount" value="<?= e(old('max_amount', $rule['max_amount'] ?? '')) ?>"></div>
        <div class="col-12 form-check ms-2"><input class="form-check-input" type="checkbox" id="auto_approve" name="auto_approve" value="1" <?= $rule && $auto($rule) ? 'checked' : '' ?>><label class="form-check-label" for="auto_approve">Approve automatically<?= ENABLE_AUTO_APPROVE ? '' : ' (has no effect until ENABLE_AUTO_APPROVE is on)' ?></label></div>
        <div class="col-12 form-check ms-2"><input class="form-check-input" type="checkbox" id="rule_active" name="is_active" value="1" <?= !$rule || $rule['is_active'] ? 'checked' : '' ?>><label class="form-check-label" for="rule_active">Active</label></div>
        <div class="col-12"><button class="btn btn-primary">Save rule</button> <?php if ($rule): ?><a class="btn btn-outline-secondary" href="?tab=rules">Back</a><?php endif; ?></div></form></div></div>
<?php else:
    $counts = [
        'Users' => 'SELECT COUNT(*) FROM users', 'Active users' => 'SELECT COUNT(*) FROM users WHERE is_active = 1',
        'Requisitions' => 'SELECT COUNT(*) FROM purchase_requisitions', 'Purchase orders' => 'SELECT COUNT(*) FROM purchase_orders',
    ];
    $activity = hasPermission('audit_logs') ? dbAll('SELECT al.*, u.username FROM audit_logs al LEFT JOIN users u ON u.id = al.user_id ORDER BY al.id DESC LIMIT 10') : [];
    ?>
    <div class="row mb-4"><?php foreach ($counts as $label => $sql): ?><div class="col-md-3"><div class="stat-card"><h6><?= $label ?></h6><h3 class="fw-bold mb-0"><?= number_format(dbValue($sql)) ?></h3></div></div><?php endforeach; ?></div>
    <div class="card"><div class="card-header"><h5 class="mb-0">Recent activity</h5></div><div class="card-body table-responsive"><?php if (!$activity): ?><p class="text-muted mb-0">Nothing to show.</p><?php else: ?><table class="table table-sm"><thead><tr><th>Date</th><th>User</th><th>Action</th><th>Table</th><th>Record</th><th>IP address</th></tr></thead><tbody>
    <?php foreach ($activity as $row): ?><tr><td><?= formatDate($row['created_at'], 'M d, Y H:i') ?></td><td><?= e($row['username'] ?? 'System') ?></td><td><?= e($row['action']) ?></td><td><?= e($row['table_name']) ?></td><td><?= e($row['record_id']) ?></td><td><?= e($row['ip_address']) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></div></div>
<?php endif;
pageFooter();

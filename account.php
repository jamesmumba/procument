<?php
/**
 * The current user's own account
 */
require_once 'config/config.php';
require_once 'auth/auth.php';
require_once 'includes/layout.php';

requireLogin();

handlePost(function ($action) {
    if (($_POST['new_password'] ?? '') !== ($_POST['confirm_password'] ?? null)) {
        throw new UserError('The new passwords do not match.');
    }
    (new Auth())->changePassword(currentUserId(), $_POST['current_password'] ?? '', $_POST['new_password']);
    flash('success', 'Password changed. Your other sessions have been signed out.');
    return 'account.php';
});

$user = getCurrentUser();
pageHeader('My Account');
?>
<h2 class="mb-4">My Account</h2>
<div class="card mb-4"><div class="card-body"><p><strong>Name:</strong> <?= e($user['first_name'] . ' ' . $user['last_name']) ?></p><p><strong>Username:</strong> <?= e($user['username']) ?></p><p><strong>Email:</strong> <?= e($user['email']) ?></p><p class="mb-0"><strong>Role:</strong> <?= e(statusLabel($user['role_name'])) ?></p></div></div>
<div class="card"><div class="card-header"><h5 class="mb-0">Change password</h5></div><div class="card-body"><form method="POST" class="row g-3">
    <?= csrfField() ?><input type="hidden" name="action" value="change_password">
    <div class="col-md-4"><label class="form-label" for="current_password">Current password</label><input type="password" class="form-control" id="current_password" name="current_password" required autocomplete="current-password"></div>
    <div class="col-md-4"><label class="form-label" for="new_password">New password</label><input type="password" class="form-control" id="new_password" name="new_password" minlength="<?= MIN_PASSWORD_LENGTH ?>" required autocomplete="new-password"></div>
    <div class="col-md-4"><label class="form-label" for="confirm_password">New password again</label><input type="password" class="form-control" id="confirm_password" name="confirm_password" required autocomplete="new-password"></div>
    <div class="col-12"><button class="btn btn-primary">Change password</button></div>
</form></div></div>
<?php pageFooter();

<?php
/**
 * The current user's notifications
 */
if (isset($_GET['count'])) {
    define('BACKGROUND_REQUEST', true); // polling must not keep an idle session alive
}
require_once 'config/config.php';
require_once 'includes/layout.php';

if (defined('BACKGROUND_REQUEST')) {
    header('Content-Type: application/json');
    if (!isLoggedIn()) {
        http_response_code(401);
        exit('{"error":"Not signed in"}');
    }
    exit(json_encode(['count' => (new NotificationSystem())->getUnreadCount(currentUserId())]));
}

requireLogin();
$notificationSystem = new NotificationSystem();

handlePost(function ($action) use ($notificationSystem) {
    if ($action === 'mark_all_read') {
        $notificationSystem->markAllAsRead(currentUserId());
        flash('success', 'All notifications marked as read.');
        return 'notification_center.php';
    }
    $id = (int)($_POST['id'] ?? 0);
    $notificationSystem->markAsRead($id, currentUserId());
    if ($action === 'open') {
        $url = dbValue('SELECT action_url FROM notifications WHERE id = ? AND user_id = ?', [$id, currentUserId()]);
        // Only links to pages of this application.
        if ($url && preg_match('/^[a-z_]+\.php(\?[\w=&]*)?$/', $url)) {
            return $url;
        }
    }
    return 'notification_center.php';
});

$notifications = $notificationSystem->getUserNotifications(currentUserId(), 50);
$unread = $notificationSystem->getUnreadCount(currentUserId());
$colors = ['error' => 'danger', 'warning' => 'warning', 'success' => 'success', 'info' => 'info'];
pageHeader('Notifications');
?>
<div class="d-flex justify-content-between align-items-center mb-4"><h2>Notifications</h2>
    <?php if ($unread): ?><form method="POST"><?= csrfField() ?><input type="hidden" name="action" value="mark_all_read"><button class="btn btn-outline-primary btn-sm">Mark all read</button></form><?php endif; ?></div>
<div class="card"><div class="card-body">
<?php if (!$notifications): ?><p class="text-muted mb-0">No notifications.</p><?php endif; ?>
<?php foreach ($notifications as $row): ?>
    <div class="d-flex justify-content-between align-items-start border-bottom py-3<?= $row['is_read'] ? ' opacity-75' : '' ?>"><div>
        <div class="<?= $row['is_read'] ? '' : 'fw-bold' ?>"><span class="badge bg-<?= $colors[$row['type']] ?> me-2"><?= e(statusLabel($row['category'])) ?></span><?= e($row['title']) ?></div>
        <div class="text-muted"><?= e($row['message']) ?></div><small class="text-muted"><?= formatDate($row['created_at'], 'M d, Y H:i') ?></small></div>
        <div class="text-nowrap ms-3"><?= $row['action_url'] ? actionButton('open', $row['id'], 'Open') : '' ?> <?= $row['is_read'] ? '' : actionButton('mark_read', $row['id'], 'Mark read', 'outline-secondary') ?></div></div>
<?php endforeach; ?></div></div>
<?php pageFooter();

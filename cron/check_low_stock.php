<?php
/**
 * Daily: low stock alerts and clean-up of old notifications.
 * Crontab: 0 9 * * * php /path/to/procurement/cron/check_low_stock.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../includes/notifications.php';

try {
    $notifications = new NotificationSystem();
    echo date('Y-m-d H:i:s') . ' Low stock notifications: ' . $notifications->checkLowStockNotifications() . "\n";
    echo date('Y-m-d H:i:s') . ' Old notifications deleted: ' . $notifications->deleteOldNotifications(30) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Low stock check failed: ' . $e->getMessage() . "\n");
    exit(1);
}

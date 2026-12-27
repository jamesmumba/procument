<?php
/**
 * Daily: expire past contracts and alert for upcoming renewals.
 * Crontab: 0 9 * * * php /path/to/procurement/cron/check_contract_renewals.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../includes/notifications.php';

try {
    echo date('Y-m-d H:i:s') . ' Contract renewal notifications: ' . (new NotificationSystem())->checkContractRenewalNotifications() . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Contract check failed: ' . $e->getMessage() . "\n");
    exit(1);
}

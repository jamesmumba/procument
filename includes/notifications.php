<?php
/**
 * In-app notifications, with optional email copies
 */

require_once __DIR__ . '/../config/config.php';

class NotificationSystem {
    /**
     * Notify one user. With a dedupe key, nothing is sent while the user
     * still has an unread notification for the same key from the last week.
     */
    public function createNotification($user_id, $title, $message, $type = 'info', $category = 'system', $action_url = null, $dedupe_key = null) {
        if ($dedupe_key !== null && dbValue(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND dedupe_key = ? AND is_read = 0
             AND created_at > DATE_SUB(NOW(), INTERVAL 7 DAY)',
            [$user_id, $dedupe_key]
        ) > 0) {
            return false;
        }
        dbInsert('notifications', [
            'user_id' => $user_id,
            'title' => mb_substr($title, 0, 255),
            'message' => $message,
            'type' => $type,
            'category' => $category,
            'action_url' => $action_url,
            'dedupe_key' => $dedupe_key,
        ]);
        if (appConfig('MAIL_TRANSPORT', 'off') !== 'off') {
            // Sent later by cron/send_emails.php, so a mail problem never blocks work.
            dbInsert('email_queue', [
                'user_id' => $user_id,
                'subject' => mb_substr($title, 0, 255),
                'body' => $message . ($action_url ? "\n\n" . APP_URL . '/' . $action_url : ''),
            ]);
        }
        return true;
    }

    /** Notify every active user whose role grants the permission. */
    public function notifyPermission($permission, $title, $message, $type, $category, $action_url, $dedupe_key = null, $exceptUserId = 0) {
        $sent = 0;
        foreach (usersWithPermission($permission) as $id) {
            if ($id !== (int)$exceptUserId && $this->createNotification($id, $title, $message, $type, $category, $action_url, $dedupe_key)) {
                $sent++;
            }
        }
        return $sent;
    }

    public function getUserNotifications($user_id, $limit = 50, $unread_only = false) {
        return dbAll(
            'SELECT * FROM notifications WHERE user_id = ?' . ($unread_only ? ' AND is_read = 0' : '')
            . ' ORDER BY created_at DESC, id DESC LIMIT ' . (int)$limit,
            [$user_id]
        );
    }

    public function markAsRead($notification_id, $user_id) {
        dbQuery('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ? AND user_id = ?', [$notification_id, $user_id]);
    }

    public function markAllAsRead($user_id) {
        dbQuery('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0', [$user_id]);
    }

    public function getUnreadCount($user_id) {
        return (int)dbValue('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$user_id]);
    }

    /** Delete read notifications older than $days; returns how many. */
    public function deleteOldNotifications($days = 30) {
        return dbQuery('DELETE FROM notifications WHERE is_read = 1 AND created_at < DATE_SUB(NOW(), INTERVAL ' . (int)$days . ' DAY)')->rowCount();
    }

    /** Alert for items at or below their reorder point. Pass ids to check only those items. */
    public function checkLowStockNotifications(?array $itemIds = null) {
        $sql = 'SELECT id, name, item_code, current_stock, reorder_point FROM inventory_items
                WHERE is_active = 1 AND current_stock <= reorder_point';
        if ($itemIds !== null) {
            $sql .= ' AND id IN (' . (implode(',', array_map('intval', $itemIds)) ?: '0') . ')';
        }
        $sent = 0;
        foreach (dbAll($sql) as $item) {
            $out = (int)$item['current_stock'] === 0;
            $sent += $this->notifyPermission(
                'view_inventory',
                ($out ? 'Out of Stock: ' : 'Low Stock Alert: ') . $item['name'],
                "{$item['name']} ({$item['item_code']}) has {$item['current_stock']} left. The reorder point is {$item['reorder_point']}.",
                $out ? 'error' : 'warning',
                'inventory',
                'inventory.php?action=view&id=' . $item['id'],
                ($out ? 'out_of_stock:' : 'low_stock:') . $item['id']
            );
        }
        return $sent;
    }

    /** Expire past contracts and alert for those inside their renewal notice period. */
    public function checkContractRenewalNotifications() {
        dbQuery("UPDATE vendor_contracts SET status = 'expired' WHERE status IN ('active', 'expiring') AND end_date < CURDATE()");
        $contracts = dbAll(
            "SELECT vc.*, v.name AS vendor_name, DATEDIFF(vc.end_date, CURDATE()) AS days_left
             FROM vendor_contracts vc JOIN vendors v ON v.id = vc.vendor_id
             WHERE vc.status IN ('active', 'expiring')
               AND DATEDIFF(vc.end_date, CURDATE()) <= vc.renewal_notification_days"
        );
        $sent = 0;
        foreach ($contracts as $contract) {
            $sent += $this->notifyPermission(
                'manage_vendors',
                'Contract Expiring: ' . $contract['contract_name'],
                "Contract {$contract['contract_number']} with {$contract['vendor_name']} ends on {$contract['end_date']} ({$contract['days_left']} days left).",
                $contract['days_left'] <= 30 ? 'error' : 'warning',
                'system',
                'vendor.php?action=view&id=' . $contract['vendor_id'],
                'contract:' . $contract['id']
            );
        }
        return $sent;
    }
}

/** Ids of active users whose role grants a permission. */
function usersWithPermission($permission) {
    $ids = [];
    foreach (dbAll('SELECT u.id, u.role_id, r.permissions FROM users u JOIN roles r ON r.id = u.role_id WHERE u.is_active = 1') as $row) {
        $permissions = json_decode((string)$row['permissions'], true) ?: [];
        if ((int)$row['role_id'] === 1 || !empty($permissions['all']) || !empty($permissions[$permission])) {
            $ids[] = (int)$row['id'];
        }
    }
    return $ids;
}

function notifyUser($user_id, $title, $message, $type, $category, $action_url) {
    return (new NotificationSystem())->createNotification($user_id, $title, $message, $type, $category, $action_url);
}

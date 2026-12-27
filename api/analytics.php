<?php
/** Analytics: summary */
if (!defined('API_ROUTER')) {
    http_response_code(404);
    exit;
}
apiRequire('view_analytics');

if ($method === 'GET' && $action === 'summary') {
    $placed = "status NOT IN ('draft', 'cancelled')";
    apiRespond(['summary' => [
        'spend_last_90_days' => (float)dbValue("SELECT COALESCE(SUM(total_amount), 0) FROM purchase_orders WHERE $placed AND created_at >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)"),
        'requisitions_by_status' => array_column(dbAll('SELECT status, COUNT(*) AS total FROM purchase_requisitions GROUP BY status'), 'total', 'status'),
        'low_stock_items' => (int)dbValue('SELECT COUNT(*) FROM inventory_items WHERE is_active = 1 AND current_stock <= reorder_point'),
    ]]);
}

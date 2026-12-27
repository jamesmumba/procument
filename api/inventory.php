<?php
/** Inventory: list, get */
if (!defined('API_ROUTER')) {
    http_response_code(404);
    exit;
}
apiRequire('view_inventory');

if ($method === 'GET' && $action === 'list') {
    $search = '%' . sanitizeInput($_GET['search'] ?? '') . '%';
    apiList('items', 'SELECT ii.*', 'FROM inventory_items ii WHERE ii.is_active = 1 AND (ii.name LIKE ? OR ii.item_code LIKE ?)'
        . (!empty($_GET['low_stock']) ? ' AND ii.current_stock <= ii.reorder_point' : ''), [$search, $search], 'ii.name');
}
if ($method === 'GET' && $action === 'get') {
    $item = dbRow('SELECT * FROM inventory_items WHERE id = ?', [$id]);
    if (!$item) {
        apiRespond(['error' => 'Item not found'], 404);
    }
    $item['locations'] = dbAll('SELECT l.id, l.location_name, s.quantity FROM item_location_stock s JOIN inventory_locations l ON l.id = s.location_id WHERE s.item_id = ? AND s.quantity > 0', [$id]);
    apiRespond(['item' => $item]);
}

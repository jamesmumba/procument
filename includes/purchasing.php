<?php
/**
 * Purchase orders, receiving, vendor performance and reorder suggestions
 */

require_once __DIR__ . '/requisitions.php';
require_once __DIR__ . '/stock.php';

function paymentTerms() {
    return ['Cash', 'Cheque', 'Bank Transfer', 'Mobile Money', 'Net 30', 'Net 60', 'COD', 'Debit Card', 'Credit Card'];
}

/** Turn an approved requisition into a draft purchase order. */
function createPurchaseOrder($requisitionId, array $input) {
    $deliveryDate = dateOrNull($input['delivery_date'] ?? '', 'Delivery date');
    if ($deliveryDate !== null && $deliveryDate < date('Y-m-d')) {
        throw new UserError('The delivery date cannot be in the past.');
    }
    return transactional(function () use ($requisitionId, $input, $deliveryDate) {
        changeStatus('purchase_requisitions', $requisitionId, 'converted_to_po');
        $vendor = dbRow('SELECT * FROM vendors WHERE id = ? AND is_active = 1', [(int)($input['vendor_id'] ?? 0)]);
        if (!$vendor) {
            throw new UserError('Choose an active vendor.');
        }
        $number = generateUniqueNumber('PO', 'purchase_orders', 'po_number');
        $id = dbInsert('purchase_orders', [
            'po_number' => $number,
            'requisition_id' => $requisitionId,
            'vendor_id' => $vendor['id'],
            'created_by' => currentUserId(),
            'delivery_date' => $deliveryDate,
            'payment_terms' => mb_substr(sanitizeInput($input['payment_terms'] ?? ''), 0, 100),
            'notes' => sanitizeInput($input['notes'] ?? ''),
        ]);
        dbQuery(
            'INSERT INTO po_items (po_id, item_id, quantity, unit_cost, total_cost)
             SELECT ?, item_id, quantity, unit_cost, total_cost FROM requisition_items WHERE requisition_id = ? ORDER BY id',
            [$id, $requisitionId]
        );
        moveBudget('purchase_requisition', $requisitionId, 'purchase_order', $id, 'Purchase order ' . $number);
        logAudit('create_po', 'purchase_orders', $id, null, ['po_number' => $number, 'requisition_id' => (int)$requisitionId, 'vendor_id' => (int)$vendor['id']]);
        return $id;
    });
}

function sendPurchaseOrder($id) {
    transactional(function () use ($id) {
        changeStatus('purchase_orders', $id, 'sent', ['sent_at' => date('Y-m-d H:i:s')]);
    });
}

/** Cancel an order nothing was received on; its requisition can be ordered again. */
function cancelPurchaseOrder($id) {
    transactional(function () use ($id) {
        $order = changeStatus('purchase_orders', $id, 'cancelled');
        if ($order['requisition_id']) {
            dbQuery("UPDATE purchase_requisitions SET status = 'approved' WHERE id = ? AND status = 'converted_to_po'", [$order['requisition_id']]);
            moveBudget('purchase_order', $id, 'purchase_requisition', $order['requisition_id'], 'Reopened after a cancelled order');
        } else {
            releaseBudget('purchase_order', $id);
        }
    });
}

/** Close an order. If goods are still outstanding, only what was received stays charged to the budget. */
function closePurchaseOrder($id) {
    transactional(function () use ($id) {
        changeStatus('purchase_orders', $id, 'closed');
        $received = dbValue('SELECT COALESCE(SUM(received_quantity * unit_cost), 0) FROM po_items WHERE po_id = ?', [$id]);
        dbQuery("UPDATE budget_spend SET amount = ? WHERE reference_type = 'purchase_order' AND reference_id = ?", [$received, $id]);
        $order = dbRow('SELECT vendor_id FROM purchase_orders WHERE id = ?', [$id]);
        updateVendorPerformance($order['vendor_id']);
    });
}

/**
 * Receive goods. $received maps PO line ids to ['accepted' => n, 'rejected' => n].
 * Rejected goods count against the vendor and stay outstanding.
 */
function receivePurchaseOrder($id, $locationId, array $received, $notes = '') {
    if (!hasAnyPermission(['create_po', 'manage_inventory'])) {
        throw new UserError('You do not have permission to do that.');
    }
    transactional(function () use ($id, $locationId, $received, $notes) {
        $order = lockRecord('purchase_orders', $id);
        if (!in_array($order['status'], ['sent', 'acknowledged', 'partially_received'], true)) {
            throw new UserError('Goods can only be received on an open order that has been sent.');
        }
        $locationId = activeLocation($locationId);
        $lines = dbAll('SELECT pi.*, ii.name FROM po_items pi JOIN inventory_items ii ON ii.id = pi.item_id WHERE po_id = ? ORDER BY pi.item_id, pi.id', [$id]);
        $count = 0;
        $outstanding = 0;
        $anyReceived = false;
        foreach ($lines as $line) {
            $entry = (array)($received[$line['id']] ?? []);
            $accepted = wholeNumber(($entry['accepted'] ?? '') === '' ? 0 : $entry['accepted'], 'Received quantity', 0);
            $rejected = wholeNumber(($entry['rejected'] ?? '') === '' ? 0 : $entry['rejected'], 'Rejected quantity', 0);
            $remaining = $line['quantity'] - $line['received_quantity'];
            if ($accepted > $remaining) {
                throw new UserError("{$line['name']}: only $remaining still to be received.");
            }
            $outstanding += $remaining - $accepted;
            $anyReceived = $anyReceived || $accepted > 0 || $line['received_quantity'] > 0;
            if ($accepted + $rejected === 0) {
                continue;
            }
            $count++;
            dbInsert('po_receipts', [
                'po_id' => $id, 'po_item_id' => $line['id'], 'location_id' => $locationId,
                'quantity_accepted' => $accepted, 'quantity_rejected' => $rejected,
                'notes' => sanitizeInput($notes), 'received_by' => currentUserId(),
            ]);
            dbQuery('UPDATE po_items SET received_quantity = received_quantity + ? WHERE id = ?', [$accepted, $line['id']]);
            moveStock((int)$line['item_id'], $locationId, $accepted, 'purchase', 'purchase_order', $id, 'Received on ' . $order['po_number'], $line['unit_cost']);
        }
        if ($count === 0) {
            throw new UserError('Enter a quantity for at least one item.');
        }
        $status = $outstanding === 0 ? 'fully_received' : ($anyReceived ? 'partially_received' : $order['status']);
        dbUpdate('purchase_orders', $id, ['status' => $status]);
        logAudit('receive_stock', 'purchase_orders', $id, ['status' => $order['status']], ['status' => $status, 'received' => $received]);
        updateVendorPerformance($order['vendor_id']);
        if ((int)$order['created_by'] !== currentUserId()) {
            notifyUser($order['created_by'], 'Goods Received', "Goods were received on {$order['po_number']} (" . str_replace('_', ' ', $status) . ').',
                'success', 'purchase_order', 'purchase_order.php?action=view&id=' . $id);
        }
    });
}


/**
 * Work out a vendor's figures from actual deliveries.
 * Score out of 10: 60% on-time delivery, 40% accepted goods. With no delivery
 * date to compare against, only accepted goods count. Vendors with no
 * receipts keep the figures entered by hand.
 */
function updateVendorPerformance($vendorId) {
    $quality = dbRow(
        'SELECT SUM(r.quantity_accepted) AS accepted, SUM(r.quantity_rejected) AS rejected
         FROM po_receipts r JOIN purchase_orders po ON po.id = r.po_id WHERE po.vendor_id = ?', [$vendorId]
    );
    $total = $quality['accepted'] + $quality['rejected'];
    if (!$total) {
        return;
    }
    $delivery = dbRow(
        "SELECT AVG(DATEDIFF(d.last_receipt, d.sent_at)) AS days,
                AVG(CASE WHEN d.delivery_date IS NULL THEN NULL WHEN DATE(d.last_receipt) <= d.delivery_date THEN 100 ELSE 0 END) AS on_time
         FROM (SELECT po.id, po.sent_at, po.delivery_date, MAX(r.received_at) AS last_receipt
               FROM purchase_orders po JOIN po_receipts r ON r.po_id = po.id AND r.quantity_accepted > 0
               WHERE po.vendor_id = ? AND po.status IN ('fully_received', 'closed')
               GROUP BY po.id, po.sent_at, po.delivery_date) d", [$vendorId]
    );
    $defectRate = 100 * $quality['rejected'] / $total;
    $data = ['defect_rate' => round($defectRate, 2)];
    if ($delivery['days'] !== null) {
        $data['delivery_time_avg'] = max(0, (int)round($delivery['days']));
    }
    $accepted = 100 - $defectRate;
    if ($delivery['on_time'] !== null) {
        $data['on_time_percentage'] = round($delivery['on_time'], 2);
        $data['vendor_score'] = round((0.6 * $delivery['on_time'] + 0.4 * $accepted) / 10, 1);
    } else {
        $data['vendor_score'] = round($accepted / 10, 1);
    }
    dbUpdate('vendors', $vendorId, $data);
}

/**
 * Items whose stock plus incoming quantity is at or below the reorder point.
 * Incoming covers open requisitions and undelivered purchase orders.
 */
function reorderSuggestions() {
    $items = dbAll(
        "SELECT ii.*, v.name AS supplier_name,
                COALESCE((SELECT SUM(ri.quantity) FROM requisition_items ri JOIN purchase_requisitions pr ON pr.id = ri.requisition_id
                          WHERE ri.item_id = ii.id AND pr.status IN ('draft', 'submitted', 'approved')), 0)
              + COALESCE((SELECT SUM(pi.quantity - pi.received_quantity) FROM po_items pi JOIN purchase_orders po ON po.id = pi.po_id
                          WHERE pi.item_id = ii.id AND po.status IN ('draft', 'sent', 'acknowledged', 'partially_received')), 0) AS incoming
         FROM inventory_items ii LEFT JOIN vendors v ON v.id = ii.supplier_id
         WHERE ii.is_active = 1 AND ii.current_stock <= ii.reorder_point ORDER BY v.name, ii.name"
    );
    $suggestions = [];
    foreach ($items as $item) {
        $projected = $item['current_stock'] + $item['incoming'];
        if ($projected <= $item['reorder_point']) {
            // At least the usual order size, and enough to end above the reorder point.
            $item['suggested'] = max((int)$item['reorder_quantity'], (int)$item['reorder_point'] - $projected + 1);
            $suggestions[(int)$item['id']] = $item;
        }
    }
    return $suggestions;
}

function getPurchaseOrder($id) {
    $order = dbRow(
        'SELECT po.*, pr.requisition_number, pr.department, v.name AS vendor_name, v.contact_person, v.email, v.phone, v.address, v.tax_id,
                u.first_name, u.last_name
         FROM purchase_orders po LEFT JOIN purchase_requisitions pr ON pr.id = po.requisition_id
         JOIN vendors v ON v.id = po.vendor_id JOIN users u ON u.id = po.created_by WHERE po.id = ?', [$id]
    );
    if (!$order) {
        return null;
    }
    $order['items'] = dbAll(
        'SELECT pi.*, ii.item_code, ii.name AS item_name, ii.unit_of_measure FROM po_items pi
         JOIN inventory_items ii ON ii.id = pi.item_id WHERE pi.po_id = ? ORDER BY pi.id', [$id]
    );
    return $order;
}

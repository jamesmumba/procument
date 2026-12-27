<?php
/**
 * Purchase order as a PDF
 */
require_once 'config/config.php';
require_once 'includes/purchasing.php';
require_once 'includes/pdf.php';

requirePermission(['create_po', 'manage_inventory']);

$order = getPurchaseOrder((int)($_GET['id'] ?? 0));
if (!$order) {
    http_response_code(404);
    die('Purchase order not found.');
}

/** Break text into lines that fit a column. */
function pdfLines($text, $length) {
    $lines = [];
    foreach (preg_split('/\R/', trim((string)$text)) as $line) {
        $lines = array_merge($lines, explode("\n", wordwrap($line, $length, "\n", true)));
    }
    return $lines;
}

$pdf = new SimplePdf();
$pdf->addPage();
$pdf->text(40, 55, APP_NAME, 11);
$pdf->text(40, 80, 'Purchase Order ' . $order['po_number'], 18, true);
if (in_array($order['status'], ['draft', 'cancelled'], true)) {
    $pdf->text(430, 80, strtoupper($order['status']), 18, true);
}

$y = 110;
$pdf->text(40, $y, 'Vendor', 10, true);
$left = $y;
$vendor = array_filter([$order['vendor_name'], $order['contact_person'], $order['email'], $order['phone'], $order['tax_id'] ? 'Tax ID: ' . $order['tax_id'] : '']);
foreach (array_merge($vendor, pdfLines($order['address'], 50)) as $line) {
    $pdf->text(40, $left += 14, $line);
}
$right = $y - 14;
foreach ([
    'Date' => formatDate($order['created_at']), 'Delivery date' => formatDate($order['delivery_date']),
    'Payment terms' => $order['payment_terms'] ?: '-', 'Requisition' => $order['requisition_number'] ?: '-',
    'Ordered by' => $order['first_name'] . ' ' . $order['last_name'],
] as $label => $value) {
    $pdf->text(330, $right += 14, $label, 10, true);
    $pdf->text(420, $right, $value);
}

$y = max($left, $right) + 35;
$heading = function () use ($pdf, &$y) {
    foreach ([40 => 'Item', 330 => 'Quantity', 400 => 'Unit cost', 485 => 'Total'] as $x => $label) {
        $pdf->text($x, $y, $label, 10, true);
    }
    $pdf->line(40, $y + 5, 555);
    $y += 20;
};
$needSpace = function ($height) use ($pdf, &$y) {
    if ($y + $height > 790) {
        $pdf->addPage();
        $y = 60;
        return true;
    }
    return false;
};
$heading();
foreach ($order['items'] as $line) {
    $name = pdfLines($line['item_code'] . ' - ' . $line['item_name'], 52);
    if ($needSpace(count($name) * 13 + 5)) {
        $heading();
    }
    $pdf->text(330, $y, number_format($line['quantity']) . ' ' . $line['unit_of_measure']);
    $pdf->text(400, $y, formatCurrency($line['unit_cost']));
    $pdf->text(485, $y, formatCurrency($line['total_cost']));
    foreach ($name as $part) {
        $pdf->text(40, $y, $part);
        $y += 13;
    }
    $y += 5;
}
$needSpace(20);
$pdf->line(40, $y - 6, 555);
$pdf->text(400, $y + 10, 'Total', 11, true);
$pdf->text(485, $y + 10, formatCurrency($order['total_amount']), 11, true);
$y += 45;
if ($order['notes']) {
    $needSpace(30);
    $pdf->text(40, $y, 'Notes', 10, true);
    foreach (pdfLines($order['notes'], 95) as $line) {
        $needSpace(14);
        $pdf->text(40, $y += 14, $line);
    }
}

header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9_-]/', '', $order['po_number']) . '.pdf"');
header('X-Content-Type-Options: nosniff');
echo $pdf->output();

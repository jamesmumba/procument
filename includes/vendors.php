<?php
/**
 * Saving vendors and contracts
 */

require_once __DIR__ . '/purchasing.php';

function numberInRange($value, $label, $max) {
    if ($value === null || $value === '') {
        return 0;
    }
    if (!is_numeric($value) || $value < 0 || $value > $max) {
        throw new UserError("$label must be between 0 and $max.");
    }
    return (float)$value;
}

function saveVendor($id, array $input) {
    $email = mb_substr(sanitizeInput($input['email'] ?? ''), 0, 100);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new UserError('Enter a valid email address.');
    }
    $data = [
        'name' => requiredText($input['name'] ?? '', 'Name', 100),
        'contact_person' => mb_substr(sanitizeInput($input['contact_person'] ?? ''), 0, 100),
        'email' => $email,
        'phone' => mb_substr(sanitizeInput($input['phone'] ?? ''), 0, 20),
        'address' => sanitizeInput($input['address'] ?? ''),
        'tax_id' => mb_substr(sanitizeInput($input['tax_id'] ?? ''), 0, 50),
        'payment_terms' => mb_substr(sanitizeInput($input['payment_terms'] ?? ''), 0, 100),
        'is_active' => empty($input['is_active']) ? 0 : 1,
        'vendor_score' => numberInRange($input['vendor_score'] ?? null, 'Vendor score', 10),
        'delivery_time_avg' => (int)numberInRange($input['delivery_time_avg'] ?? null, 'Delivery time', 3650),
        'defect_rate' => numberInRange($input['defect_rate'] ?? null, 'Defect rate', 100),
        'on_time_percentage' => numberInRange($input['on_time_percentage'] ?? null, 'On-time percentage', 100),
    ];
    return transactional(function () use ($id, $data) {
        if ($id) {
            $old = lockRecord('vendors', $id);
            dbUpdate('vendors', $id, $data);
            logAudit('update_vendor', 'vendors', $id, $old, $data);
        } else {
            $id = dbInsert('vendors', $data);
            logAudit('create_vendor', 'vendors', $id, null, $data);
        }
        updateVendorPerformance($id); // recorded deliveries take priority over typed figures
        return $id;
    });
}

function saveContract($id, $vendorId, array $input) {
    $data = [
        'contract_number' => requiredText($input['contract_number'] ?? '', 'Contract number', 50),
        'contract_name' => requiredText($input['contract_name'] ?? '', 'Contract name'),
        'contract_type' => oneOf($input['contract_type'] ?? '', ['framework', 'blanket', 'standing', 'service', 'goods'], 'contract type'),
        'start_date' => dateOrNull($input['start_date'] ?? '', 'Start date'),
        'end_date' => dateOrNull($input['end_date'] ?? '', 'End date'),
        'total_value' => numberInRange($input['total_value'] ?? null, 'Total value', 9999999999999),
        'currency' => strtoupper(mb_substr(sanitizeInput($input['currency'] ?? ''), 0, 3)) ?: 'ZMW',
        'status' => oneOf($input['status'] ?? '', ['draft', 'active', 'expiring', 'expired', 'terminated'], 'status'),
        'terms_and_conditions' => sanitizeInput($input['terms_and_conditions'] ?? ''),
        'renewal_notification_days' => (int)numberInRange($input['renewal_notification_days'] ?? 60, 'Renewal notice', 3650),
    ];
    if (!$data['start_date'] || !$data['end_date'] || $data['end_date'] < $data['start_date']) {
        throw new UserError('Enter a start date, and an end date that is not before it.');
    }
    transactional(function () use ($id, $vendorId, $data) {
        lockRecord('vendors', $vendorId);
        if ($id) {
            $old = lockRecord('vendor_contracts', $id);
            dbUpdate('vendor_contracts', $id, $data);
            logAudit('update_contract', 'vendor_contracts', $id, $old, $data);
        } else {
            $id = dbInsert('vendor_contracts', $data + ['vendor_id' => $vendorId, 'created_by' => currentUserId()]);
            logAudit('create_contract', 'vendor_contracts', $id, null, $data);
        }
        (new NotificationSystem())->checkContractRenewalNotifications();
    });
}

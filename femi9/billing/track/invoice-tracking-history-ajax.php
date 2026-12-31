<?php
include("checksession.php");
include("config.php");
require_once __DIR__ . '/include/InvoiceTracking.php';
require_once __DIR__ . '/include/CpInvoiceTracking.php';
header('Content-Type: application/json');
error_reporting(0);

$trackingId = (int)($_GET['tracking_id'] ?? 0);
$entityType = ($_GET['entity_type'] ?? 'tp') === 'cp' ? 'cp' : 'tp';
if (!$trackingId) {
    echo json_encode(['success' => false]); exit;
}

$labels = $entityType === 'cp' ? cpInvoiceTrackingFieldLabels() : invoiceTrackingFieldLabels();
$rows = $entityType === 'cp' ? getCpInvoiceTrackingHistory($db_conn, $trackingId) : getInvoiceTrackingHistory($db_conn, $trackingId);
foreach ($rows as &$r) {
    $r['field_label'] = $labels[$r['field_name']] ?? $r['field_name'];
    $r['changed_at'] = date('d-M-Y h:i A', strtotime($r['changed_at']));
    if ($r['field_name'] === 'expected_delivery_date') {
        $r['old_value'] = $r['old_value'] ? date('d-M-Y', strtotime($r['old_value'])) : null;
        $r['new_value'] = $r['new_value'] ? date('d-M-Y', strtotime($r['new_value'])) : null;
    }
    // Escaped here, not re-escaped client-side — the history modal inserts
    // these via jQuery .html(), and this is free text a Track user typed.
    $r['old_value'] = $r['old_value'] !== null ? htmlspecialchars($r['old_value'], ENT_QUOTES) : null;
    $r['new_value'] = $r['new_value'] !== null ? htmlspecialchars($r['new_value'], ENT_QUOTES) : null;
    $r['changed_by'] = $r['changed_by'] !== null ? htmlspecialchars($r['changed_by'], ENT_QUOTES) : null;
}
unset($r);

echo json_encode(['success' => true, 'history' => $rows]);

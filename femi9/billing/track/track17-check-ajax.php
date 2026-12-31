<?php
// "Check Status" button inside the Update Tracking modal — looks up whatever
// tracking/AWB number the Track user has typed via 17Track and returns its
// current courier status + event history as JSON.
include("checksession.php");
include("config.php");
require_once __DIR__ . '/../shared/Track17Service.php';
require_once __DIR__ . '/include/InvoiceTracking.php';
require_once __DIR__ . '/include/CpInvoiceTracking.php';
header('Content-Type: application/json');
error_reporting(0);

$trackingNumber = trim($_POST['tracking_number'] ?? '');
$courierName = trim($_POST['courier_name'] ?? '');
$carrierCode = trim($_POST['carrier_code'] ?? '');
$tag = trim($_POST['tag'] ?? '');
$carrierParam = trim($_POST['carrier_param'] ?? '');
$entityType = ($_POST['entity_type'] ?? 'tp') === 'cp' ? 'cp' : 'tp';
$tpInvoiceId = (int)($_POST['tp_invoice_id'] ?? 0);
$cpInvoiceId = (int)($_POST['cp_invoice_id'] ?? 0);
if ($trackingNumber === '') {
    echo json_encode(['success' => false, 'message' => 'Enter a tracking number first.']);
    exit;
}

try {
    $service = new Track17Service();
    $result = $service->checkTracking($trackingNumber, $courierName ?: null, $carrierCode !== '' ? (int)$carrierCode : null, $tag ?: null, $carrierParam ?: null);
} catch (\Throwable $e) {
    $result = ['success' => false, 'message' => $e->getMessage()];
}

if ($entityType === 'cp' && $cpInvoiceId) {
    recordCpTrackingCheckResult($db_conn, $cpInvoiceId, $result['status'] ?? null, $result['status_label'] ?? null);
} elseif ($tpInvoiceId) {
    recordTrackingCheckResult($db_conn, $tpInvoiceId, $result['status'] ?? null, $result['status_label'] ?? null);
}

echo json_encode($result);

<?php
include("checksession.php");
include("config.php");
require_once __DIR__ . '/include/InvoiceTracking.php';
require_once __DIR__ . '/include/CpInvoiceTracking.php';
header('Content-Type: application/json');
error_reporting(0);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request.']); exit;
}

$entityType = ($_POST['entity_type'] ?? 'tp') === 'cp' ? 'cp' : 'tp';

$fields = [
    'courier_name'           => $_POST['courier_name'] ?? '',
    'carrier_code'           => $_POST['carrier_code'] ?? '',
    'carrier_param'          => $_POST['carrier_param'] ?? '',
    'tracking_number'        => $_POST['tracking_number'] ?? '',
    'expected_delivery_date' => $_POST['expected_delivery_date'] ?? '',
    'remarks'                => $_POST['remarks'] ?? '',
];
$actorName = $result_LoGuserDtails['name'] ?? 'Track';

if ($entityType === 'cp') {
    $cpInvoiceId = (int)($_POST['cp_invoice_id'] ?? 0);
    if (!$cpInvoiceId) {
        echo json_encode(['success' => false, 'message' => 'Missing invoice.']); exit;
    }
    $chkStmt = $db_conn->prepare("SELECT id FROM cp_invoices WHERE id = ?");
    $chkStmt->bind_param('i', $cpInvoiceId);
    $chkStmt->execute();
    if (!$chkStmt->get_result()->fetch_assoc()) {
        echo json_encode(['success' => false, 'message' => 'Invoice not found.']); exit;
    }
    $chkStmt->close();

    $trackingId = saveCpInvoiceTracking($db_conn, $cpInvoiceId, $fields, $actorName);
    echo json_encode(['success' => true, 'tracking_id' => $trackingId]);
    exit;
}

$tpInvoiceId = (int)($_POST['tp_invoice_id'] ?? 0);
if (!$tpInvoiceId) {
    echo json_encode(['success' => false, 'message' => 'Missing invoice.']); exit;
}

$chkStmt = $db_conn->prepare("SELECT id FROM tp_invoices WHERE id = ?");
$chkStmt->bind_param('i', $tpInvoiceId);
$chkStmt->execute();
if (!$chkStmt->get_result()->fetch_assoc()) {
    echo json_encode(['success' => false, 'message' => 'Invoice not found.']); exit;
}
$chkStmt->close();

$trackingId = saveInvoiceTracking($db_conn, $tpInvoiceId, $fields, $actorName);

echo json_encode(['success' => true, 'tracking_id' => $trackingId]);

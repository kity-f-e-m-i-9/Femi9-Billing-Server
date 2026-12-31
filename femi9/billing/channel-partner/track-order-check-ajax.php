<?php
// "Track Your Order" button on channel-partner/manage-purchase-orders.php —
// mirrors territory-partner/track-order-check-ajax.php exactly, but scoped
// to cp_invoices / cp_invoice_tracking instead of tp_invoices / tp_invoice_
// tracking (see track/include/CpInvoiceTracking.php). Simpler than the TP
// version since cp_invoices only ever ships from a company godown — no CP
// or partner_location_nodes source variant to resolve.
include("checksession.php");
include("config.php");
require_once __DIR__ . '/../shared/Track17Service.php';
require_once __DIR__ . '/../track/include/CpInvoiceTracking.php';
header('Content-Type: application/json');
error_reporting(0);

ensureCpInvoiceTrackingTables($db_conn);

function cpResolveShipFrom($db, array $inv): ?array {
    if (!empty($inv['source_godown_id'])) {
        $stmt = $db->prepare("SELECT gname, address_line1, address_line2 FROM company_godown WHERE id = ?");
        $stmt->bind_param('i', $inv['source_godown_id']);
        $stmt->execute();
        $gd = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($gd) {
            return [
                'type'     => 'Company Godown',
                'name'     => $gd['gname'],
                'district' => null,
                'address'  => trim(implode(', ', array_filter([$gd['address_line1'], $gd['address_line2']]))),
            ];
        }
    }
    return null;
}

$cpInvoiceId = (int)($_POST['cp_invoice_id'] ?? 0);
if (!$cpInvoiceId) {
    echo json_encode(['success' => false, 'message' => 'Missing invoice.']);
    exit;
}

$stmt = $db_conn->prepare("SELECT channel_partner_id, source_godown_id, invoice_number FROM cp_invoices WHERE id = ?");
$stmt->bind_param('i', $cpInvoiceId);
$stmt->execute();
$inv = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$inv || (int)$inv['channel_partner_id'] !== (int)$Login_user_IDvl) {
    echo json_encode(['success' => false, 'message' => 'Invoice not found.']);
    exit;
}

$shipFrom = cpResolveShipFrom($db_conn, $inv);

$trkStmt = $db_conn->prepare("SELECT tracking_number, courier_name, carrier_code, carrier_param FROM cp_invoice_tracking WHERE cp_invoice_id = ?");
$trkStmt->bind_param('i', $cpInvoiceId);
$trkStmt->execute();
$trk = $trkStmt->get_result()->fetch_assoc();
$trkStmt->close();

$trackingNumber = trim($trk['tracking_number'] ?? '');
if ($trackingNumber === '') {
    echo json_encode(['success' => false, 'message' => 'Tracking details not available yet for this order.', 'ship_from' => $shipFrom]);
    exit;
}

try {
    $service = new Track17Service();
    $carrierCode = isset($trk['carrier_code']) && $trk['carrier_code'] !== null ? (int)$trk['carrier_code'] : null;
    $result = $service->checkTracking($trackingNumber, $trk['courier_name'] ?? null, $carrierCode, $inv['invoice_number'] ?? null, $trk['carrier_param'] ?? null);
} catch (\Throwable $e) {
    $result = ['success' => false, 'message' => $e->getMessage()];
}
recordCpTrackingCheckResult($db_conn, $cpInvoiceId, $result['status'] ?? null, $result['status_label'] ?? null);
$result['ship_from'] = $shipFrom;

echo json_encode($result);

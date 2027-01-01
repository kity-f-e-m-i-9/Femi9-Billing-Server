<?php
// Company-side "Track Order" button on manage-tp-invoices.php — same lookup
// as the TP's own territory-partner/track-order-check-ajax.php, but scoped
// to any TP invoice the company can see (not restricted to one TP's own
// invoices) since this is viewed from the Company login.
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('territory_partner_edit');
include("config.php");
require_once __DIR__ . '/../shared/Track17Service.php';
require_once __DIR__ . '/../track/include/InvoiceTracking.php';
header('Content-Type: application/json');
error_reporting(0);

ensureInvoiceTrackingTables($db_conn);

// Walks partner_location_nodes up from $locationId to find the DISTRICT-depth
// ancestor's name (or the node's own name if it's already at that depth).
function tpaResolveLocationDistrict($db, int $locationId): ?string {
    $depthRow = $db->query("SELECT depth FROM partner_location_layers WHERE UPPER(layer_name) LIKE 'DISTRICT%' ORDER BY depth ASC LIMIT 1")->fetch_assoc();
    $districtDepth = $depthRow ? (int)$depthRow['depth'] : 3;

    $stmt = $db->prepare("
        WITH RECURSIVE anc AS (
            SELECT id, parent_id, depth, name FROM partner_location_nodes WHERE id = ?
            UNION ALL
            SELECT p.id, p.parent_id, p.depth, p.name FROM partner_location_nodes p
            INNER JOIN anc a ON p.id = a.parent_id
        )
        SELECT name FROM anc WHERE depth = ? LIMIT 1
    ");
    $stmt->bind_param('ii', $locationId, $districtDepth);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row['name'] ?? null;
}

// Returns ['type','name','district','address'] describing where the
// invoice actually shipped from, or null if the source can't be resolved.
function tpaResolveShipFrom($db, array $inv): ?array {
    if (!empty($inv['source_cp_id'])) {
        $stmt = $db->prepare("SELECT name, branch_city, branch_district, branch_state FROM channel_partners WHERE id = ?");
        $stmt->bind_param('i', $inv['source_cp_id']);
        $stmt->execute();
        $cp = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($cp) {
            return [
                'type'     => 'Channel Partner',
                'name'     => $cp['name'],
                'district' => $cp['branch_district'] ?: null,
                'address'  => trim(implode(', ', array_filter([$cp['branch_city'], $cp['branch_district'], $cp['branch_state']]))),
            ];
        }
    }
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
    if (!empty($inv['source_location_id'])) {
        $stmt = $db->prepare("SELECT name FROM partner_location_nodes WHERE id = ?");
        $stmt->bind_param('i', $inv['source_location_id']);
        $stmt->execute();
        $loc = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($loc) {
            return [
                'type'     => 'Location',
                'name'     => $loc['name'],
                'district' => tpaResolveLocationDistrict($db, (int)$inv['source_location_id']),
                'address'  => null,
            ];
        }
    }
    return null;
}

$tpInvoiceId = (int)($_POST['tp_invoice_id'] ?? 0);
if (!$tpInvoiceId) {
    echo json_encode(['success' => false, 'message' => 'Missing invoice.']);
    exit;
}

$stmt = $db_conn->prepare("SELECT source_cp_id, source_godown_id, source_location_id, invoice_number FROM tp_invoices WHERE id = ?");
$stmt->bind_param('i', $tpInvoiceId);
$stmt->execute();
$inv = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$inv) {
    echo json_encode(['success' => false, 'message' => 'Invoice not found.']);
    exit;
}

$shipFrom = tpaResolveShipFrom($db_conn, $inv);

$trkStmt = $db_conn->prepare("SELECT tracking_number, courier_name, carrier_code, carrier_param FROM tp_invoice_tracking WHERE tp_invoice_id = ?");
$trkStmt->bind_param('i', $tpInvoiceId);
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
recordTrackingCheckResult($db_conn, $tpInvoiceId, $result['status'] ?? null, $result['status_label'] ?? null);
$result['ship_from'] = $shipFrom;

echo json_encode($result);

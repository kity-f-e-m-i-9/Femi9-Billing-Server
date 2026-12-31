<?php
include("checksession.php");
include("config.php");
error_reporting(0);

date_default_timezone_set("Asia/Kolkata");

// Self-migrating guards — if a live DB copy is missing either of these
// (older schema snapshot than local), create them instead of this page
// throwing a fatal error on the query just below.
$_tpoColCheck = $db_conn->query("SHOW COLUMNS FROM tp_purchase_orders LIKE 'tp_invoice_id'");
if ($_tpoColCheck && $_tpoColCheck->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_purchase_orders ADD COLUMN tp_invoice_id INT(10) UNSIGNED NULL DEFAULT NULL, ADD KEY idx_tpo_invoice (tp_invoice_id)");
}
$_crmColCheck = $db_conn->query("SHOW COLUMNS FROM tp_purchase_orders LIKE 'courier_resolution_method'");
if ($_crmColCheck && $_crmColCheck->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_purchase_orders ADD COLUMN manual_courier_note_amount DECIMAL(12,2) NULL DEFAULT NULL, ADD COLUMN courier_resolution_method ENUM('auto_later_pay','pickup_later') NULL DEFAULT NULL");
}
$db_conn->query("CREATE TABLE IF NOT EXISTS tp_courier_payments (
    id INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    territory_partner_id INT(10) UNSIGNED NOT NULL,
    product_type ENUM('napkin','diaper') NOT NULL,
    total_boxes INT(10) UNSIGNED NOT NULL,
    total_covers INT(10) UNSIGNED NOT NULL DEFAULT 0,
    required_amount DECIMAL(10,2) NOT NULL,
    detected_amount DECIMAL(10,2) DEFAULT NULL,
    reference_number VARCHAR(100) DEFAULT NULL,
    ocr_raw_text TEXT DEFAULT NULL,
    image_hash CHAR(64) DEFAULT NULL,
    payment_date DATE DEFAULT NULL,
    file_path VARCHAR(255) NOT NULL,
    status ENUM('pending_review','accepted','rejected') NOT NULL DEFAULT 'pending_review',
    rejection_reason VARCHAR(500) DEFAULT NULL,
    po_id INT(10) UNSIGNED DEFAULT NULL,
    reviewed_by VARCHAR(100) DEFAULT NULL,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_tcp_pool (territory_partner_id, product_type, po_id),
    KEY idx_tcp_po (po_id),
    KEY idx_tcp_hash (image_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$title = "Dashboard";
$today = date("Y-m-d");
$from_date = $_GET['from_date'] ?? $today;
$to_date   = $_GET['to_date']   ?? $today;
if (strtotime($from_date) > strtotime($to_date)) { [$from_date, $to_date] = [$to_date, $from_date]; }

// Every PO placed in range, with the TP's own code/name/assigned district —
// the base set every stat card below is derived from.
$poStmt = $db_conn->prepare("
    SELECT po.id, po.order_date, po.territory_partner_id, po.tp_invoice_id, po.courier_resolution_method,
           tp.tp_id AS tp_code, tp.name AS tp_name, tp.assigned_district
    FROM tp_purchase_orders po
    JOIN territory_partners tp ON tp.id = po.territory_partner_id
    WHERE po.order_date BETWEEN ? AND ?
");
$poStmt->bind_param('ss', $from_date, $to_date);
$poStmt->execute();
$rangePos = $poStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$poStmt->close();

// Purchase Order Count = every PO placed in range, regardless of status.
// Invoice Convert Order Count = the subset of those already converted to a
// TP invoice (tp_invoice_id set). Split into two separate cards, per
// 2026-12-02 user request (the single combined "Order Count" card from
// 2026-12-01 is now two cards instead of one).
$purchaseOrderCount = count($rangePos);
$invoiceConvertOrderCount = 0;
$convertedPoIds = [];
$pendingPoIds = [];
foreach ($rangePos as $p) {
    if (!empty($p['tp_invoice_id'])) {
        $invoiceConvertOrderCount++;
        $convertedPoIds[] = (int)$p['id'];
    } else {
        $pendingPoIds[] = (int)$p['id'];
    }
}
$poIds = array_column($rangePos, 'id');

// Invoice Convert Amount / Pending Accept PO Amount — both read from the SAME
// accepted-courier money as "Total Received Amount" below (detected_amount
// WHERE status='accepted'), just partitioned by whether that PO has been
// converted to an invoice yet or not — so these two always add up to exactly
// Total Received Amount. 2026-12-02 user correction: these are NOT the
// invoice's own total_amount or the order's line-item value — only the
// courier-accepted money itself, split two ways. Pending Accept PO Count
// stays scoped to the same "has an accepted courier payment" set (a po_id
// present in $acceptedAmtByPoId), not every not-yet-invoiced PO — matching
// the card's own "Courier accepted, invoice not yet converted" sub-label.
$invoiceConvertAmount = 0.0;
$pendingAcceptPoAmount = 0.0;
$pendingAcceptPoCount = 0;
if (!empty($poIds)) {
    $acceptedAmtPlaceholders = implode(',', array_fill(0, count($poIds), '?'));
    $acceptedAmtTypes = str_repeat('i', count($poIds));
    $acceptedAmtStmt = $db_conn->prepare("
        SELECT po_id, COALESCE(SUM(detected_amount), 0) AS total FROM tp_courier_payments
        WHERE po_id IN ($acceptedAmtPlaceholders) AND status = 'accepted'
        GROUP BY po_id
    ");
    $acceptedAmtStmt->bind_param($acceptedAmtTypes, ...$poIds);
    $acceptedAmtStmt->execute();
    $acceptedAmtByPoId = [];
    foreach ($acceptedAmtStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $a) {
        $acceptedAmtByPoId[(int)$a['po_id']] = (float)$a['total'];
    }
    $acceptedAmtStmt->close();

    $pendingAcceptPoIds = [];
    foreach ($convertedPoIds as $poId) { $invoiceConvertAmount += $acceptedAmtByPoId[$poId] ?? 0.0; }
    foreach ($pendingPoIds as $poId) {
        if (isset($acceptedAmtByPoId[$poId])) {
            $pendingAcceptPoAmount += $acceptedAmtByPoId[$poId];
            $pendingAcceptPoCount++;
            $pendingAcceptPoIds[] = $poId;
        }
    }
} else {
    $pendingAcceptPoIds = [];
}

$receivedAmt = 0.0;
$tpLocationRows = []; // territory_partner_id => [tp_code, tp_name, district, box_count]

foreach ($rangePos as $p) {
    $tpId = (int)$p['territory_partner_id'];
    if (!isset($tpLocationRows[$tpId])) {
        $tpLocationRows[$tpId] = [
            'tp_code'        => $p['tp_code'],
            'tp_name'        => $p['tp_name'],
            'district'       => $p['assigned_district'] ?: 'Unknown',
            'box_count'      => 0,
            'received_amount'=> 0.0,
        ];
    }
}

if (!empty($poIds)) {
    $placeholders = implode(',', array_fill(0, count($poIds), '?'));
    $types = str_repeat('i', count($poIds));

    // One box-count reading per PO (not per screenshot attempt) — a PO can
    // carry more than one tp_courier_payments row across retries, all with
    // the same total_boxes for the same cart, so this takes one row per po_id
    // rather than summing every attempt. Kept per-PO here (not just a grand
    // total) so it can be attributed back to that PO's own delivery location.
    $boxStmt = $db_conn->prepare("
        SELECT po_id, MIN(total_boxes) AS total_boxes FROM tp_courier_payments
        WHERE po_id IN ($placeholders)
        GROUP BY po_id
    ");
    $boxStmt->bind_param($types, ...$poIds);
    $boxStmt->execute();
    $boxesByPoId = [];
    foreach ($boxStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $b) {
        $boxesByPoId[(int)$b['po_id']] = (int)$b['total_boxes'];
    }
    $boxStmt->close();

    foreach ($rangePos as $p) {
        $tpId = (int)$p['territory_partner_id'];
        $poId = (int)$p['id'];
        $tpLocationRows[$tpId]['box_count'] += $boxesByPoId[$poId] ?? 0;
        $tpLocationRows[$tpId]['received_amount'] += $acceptedAmtByPoId[$poId] ?? 0.0;
    }
    $totalBoxes = array_sum($boxesByPoId);

    $recvStmt = $db_conn->prepare("
        SELECT COALESCE(SUM(detected_amount), 0) AS total FROM tp_courier_payments
        WHERE po_id IN ($placeholders) AND status = 'accepted'
    ");
    $recvStmt->bind_param($types, ...$poIds);
    $recvStmt->execute();
    $receivedAmt = (float)$recvStmt->get_result()->fetch_assoc()['total'];
    $recvStmt->close();
} else {
    $totalBoxes = 0;
}

uasort($tpLocationRows, function ($a, $b) {
    return [$a['district'], $a['tp_name']] <=> [$b['district'], $b['tp_name']];
});
$distinctLocationCount = count(array_unique(array_column($tpLocationRows, 'district')));

// Per-PO detail, keyed by po_id — the source every "which PO" drill-down
// modal below reads from, so each stat card's number can be clicked to see
// exactly which TP/PO/date/box it's made of. 2026-12-02, user request.
$poDetails = [];
foreach ($rangePos as $p) {
    $poId = (int)$p['id'];
    $poDetails[$poId] = [
        'tp_code'    => $p['tp_code'],
        'tp_name'    => $p['tp_name'],
        'order_date' => $p['order_date'],
        'box_count'  => $boxesByPoId[$poId] ?? 0,
        'amount'     => $acceptedAmtByPoId[$poId] ?? 0.0,
    ];
}

// Courier-resolution split-up of every PO in range, per 2026-12-31 user
// request ("ethana pickup, ethana courier amount pay panni irukku, ethana
// auto pay later nu split-up pottu kattu") — four mutually exclusive
// buckets per PO:
//   - Pickup:          courier_resolution_method = 'pickup_later' (TP
//                       collects the stock themselves, no courier involved)
//   - Courier Paid:     a tp_courier_payments row for this po_id was
//                       accepted (real courier money already collected)
//   - Auto Pay Later:   courier_resolution_method = 'auto_later_pay'
//                       (invoiced already, courier amount still pending —
//                       same set the "Auto Later Pay" table below tracks)
//   - Not Yet Invoiced: none of the above — still an open PO, courier
//                       resolution doesn't apply yet (not yet converted)
$crsPickupIds = [];
$crsCourierPaidIds = [];
$crsAutoLaterIds = [];
$crsNotInvoicedIds = [];
foreach ($rangePos as $p) {
    $poId = (int)$p['id'];
    $method = $p['courier_resolution_method'] ?? null;
    if ($method === 'pickup_later') {
        $crsPickupIds[] = $poId;
    } elseif ($method === 'auto_later_pay') {
        $crsAutoLaterIds[] = $poId;
    } elseif (isset($acceptedAmtByPoId[$poId])) {
        $crsCourierPaidIds[] = $poId;
    } else {
        $crsNotInvoicedIds[] = $poId;
    }
}

// "Auto Later Pay" orders — company staff chose, on tp-today-orders.php's
// courier-payment confirm modal, to invoice now and collect the courier
// money later rather than wait on a courier payment submission. Tracked via
// tp_purchase_orders.courier_resolution_method (same self-migrating column
// add-tp-invoice.php writes). This section is Track's own worklist for
// collecting/recording that pending courier amount. 2026-12-02, user request.
$_alpMnCheck = $db_conn->query("SHOW COLUMNS FROM tp_purchase_orders LIKE 'manual_courier_note_amount'");
if ($_alpMnCheck && $_alpMnCheck->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_purchase_orders ADD COLUMN manual_courier_note_amount DECIMAL(12,2) NULL DEFAULT NULL");
}
$_alpColCheck = $db_conn->query("SHOW COLUMNS FROM tp_purchase_orders LIKE 'courier_resolution_method'");
if ($_alpColCheck && $_alpColCheck->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_purchase_orders ADD COLUMN courier_resolution_method ENUM('auto_later_pay','pickup_later') NULL DEFAULT NULL");
}
require_once __DIR__ . '/../shared/TpCourierPayment.php';

$alpStmt = $db_conn->prepare("
    SELECT po.id, po.product_type, po.manual_courier_note_amount, tp.tp_id AS tp_code, tp.name AS tp_name
    FROM tp_purchase_orders po
    JOIN territory_partners tp ON tp.id = po.territory_partner_id
    WHERE po.courier_resolution_method = 'auto_later_pay'
      AND po.order_date BETWEEN ? AND ?
    ORDER BY po.id DESC
");
$alpStmt->bind_param('ss', $from_date, $to_date);
$alpStmt->execute();
$alpOrders = $alpStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$alpStmt->close();

$alpLinesByPo = [];
$alpBoxesByPo = [];
// Expected courier amount for a PO with no courier_payments row at all is
// computed fresh from its own items (same box/cover math the TP's own
// pay-courier-payment.php quotes), not left blank — pre-fills the editable
// input so staff only need to override it, not calculate it by hand.
// 2026-12-02, user request ("evvalavu courier amount pay pannanumo athu
// kattanum").
$alpExpectedAmountByPo = [];
$alpPoIds = array_column($alpOrders, 'id');
if (!empty($alpPoIds)) {
    $alpPlaceholders = implode(',', array_fill(0, count($alpPoIds), '?'));
    $alpTypes = str_repeat('i', count($alpPoIds));
    $alpItemStmt = $db_conn->prepare("
        SELECT i.po_id, i.product_id, i.qty, i.delivery_method, p.productName
        FROM tp_purchase_order_items i JOIN products p ON p.id = i.product_id
        WHERE i.po_id IN ($alpPlaceholders)
    ");
    $alpItemStmt->bind_param($alpTypes, ...$alpPoIds);
    $alpItemStmt->execute();
    $alpItemsByPo = [];
    foreach ($alpItemStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $_ln) {
        $poId = (int)$_ln['po_id'];
        $alpLinesByPo[$poId][] = $_ln;
        $alpItemsByPo[$poId][] = $_ln;
    }
    $alpItemStmt->close();

    $alpProductTypeByPo = array_column($alpOrders, 'product_type', 'id');
    foreach ($alpItemsByPo as $poId => $_lines) {
        $courierLines = array_values(array_filter($_lines, fn($l) => ($l['delivery_method'] ?? 'courier') !== 'pickup'));
        $courierItems = array_map(fn($l) => ['pid' => (int)$l['product_id'], 'qty' => (int)$l['qty']], $courierLines);
        $shipment = tpCourierComputeShipmentForItems($db_conn, $courierItems);
        $alpBoxesByPo[$poId] = $shipment['boxes'];
        $alpExpectedAmountByPo[$poId] = tpCourierComputeAmount($db_conn, $alpProductTypeByPo[$poId] ?? 'napkin', $shipment['boxes'], $shipment['covers']);
    }
}
$alpTotal = 0.0;
foreach ($alpOrders as $_alp) {
    $alpTotal += $_alp['manual_courier_note_amount'] !== null ? (float)$_alp['manual_courier_note_amount'] : ($alpExpectedAmountByPo[(int)$_alp['id']] ?? 0.0);
}

// Renders one "which PO" drill-down modal: S.No/TP ID/TP Name/Date/Box
// Count[/Amount] + a Total row, for an arbitrary subset of po ids.
function trkBuildPoModal(string $modalId, string $title, string $iconColor, array $poIds, array $poDetails, bool $showAmount): string {
    $html = '<div class="modal fade" id="' . $modalId . '" tabindex="-1" aria-hidden="true">';
    $html .= '<div class="modal-dialog modal-dialog-scrollable modal-lg"><div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;">';
    $html .= '<div class="modal-header" style="border-bottom:1px solid #e9ecef;">';
    $html .= '<h6 class="modal-title" style="font-weight:700;color:#1f2937;"><i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:' . $iconColor . ';">receipt_long</i> ' . htmlspecialchars($title) . '</h6>';
    $html .= '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>';
    $html .= '<div class="modal-body" style="padding:18px 22px;">';
    if (empty($poIds)) {
        $html .= '<div class="text-muted" style="font-size:13px;">No orders in this range.</div>';
    } else {
        $html .= '<table class="table table-sm"><thead><tr><th>S.No</th><th>TP ID</th><th>TP Name</th><th>Date</th><th class="text-end">Box Count</th>';
        if ($showAmount) { $html .= '<th class="text-end">Amount</th>'; }
        $html .= '</tr></thead><tbody>';
        $sno = 1;
        $totalBoxesM = 0;
        $totalAmountM = 0.0;
        foreach ($poIds as $poId) {
            $d = $poDetails[$poId] ?? null;
            if (!$d) { continue; }
            $totalBoxesM += $d['box_count'];
            $totalAmountM += $d['amount'];
            $html .= '<tr><td>' . $sno++ . '</td><td>' . htmlspecialchars($d['tp_code']) . '</td><td>' . htmlspecialchars($d['tp_name']) . '</td>';
            $html .= '<td>' . htmlspecialchars(date('d-M-Y', strtotime($d['order_date']))) . '</td>';
            $html .= '<td class="text-end">' . $d['box_count'] . '</td>';
            if ($showAmount) { $html .= '<td class="text-end">&#8377;' . number_format($d['amount'], 2) . '</td>'; }
            $html .= '</tr>';
        }
        $html .= '<tr style="font-weight:700;background:#f9fafb;"><td colspan="4" style="text-align:right;">Total</td><td class="text-end">' . $totalBoxesM . '</td>';
        if ($showAmount) { $html .= '<td class="text-end">&#8377;' . number_format($totalAmountM, 2) . '</td>'; }
        $html .= '</tr></tbody></table>';
    }
    $html .= '</div><div class="modal-footer" style="border-top:1px solid #e9ecef;"><button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button></div>';
    $html .= '</div></div></div>';
    return $html;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title><?php echo $title;?> : <?php echo $business_name;?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .trk-filter-card { background: #fff; border-radius: 14px; padding: 16px 20px; margin-bottom: 18px; box-shadow: 0 1px 3px rgba(16,24,40,.06); }
        .trk-card {
            background: #fff; border-radius: 14px; padding: 20px; height: 100%;
            box-shadow: 0 1px 3px rgba(16,24,40,.06); cursor: default;
        }
        .trk-card.clickable { cursor: pointer; transition: box-shadow .15s, transform .15s; }
        .trk-card.clickable:hover { box-shadow: 0 4px 14px rgba(16,24,40,.14); transform: translateY(-2px); }
        .trk-card { border-top: 3px solid transparent; }
        .trk-card i { font-size: 26px; color: #667eea; margin-bottom: 8px; }
        .trk-card .label { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; color: #6b7280; }
        .trk-card .value { font-size: 26px; font-weight: 700; color: #1f2937; margin-top: 4px; }
        .trk-card .sub { font-size: 11.5px; color: #9ca3af; margin-top: 4px; }
        .trk-card.c-blue   { border-top-color: #2563eb; } .trk-card.c-blue i   { color: #2563eb; }
        .trk-card.c-green  { border-top-color: #16a34a; } .trk-card.c-green i  { color: #16a34a; }
        .trk-card.c-purple { border-top-color: #7c3aed; } .trk-card.c-purple i { color: #7c3aed; }
        .trk-card.c-teal   { border-top-color: #0891b2; } .trk-card.c-teal i   { color: #0891b2; }
        .trk-card.c-emerald{ border-top-color: #059669; } .trk-card.c-emerald i{ color: #059669; }
        .trk-card.c-amber  { border-top-color: #d97706; } .trk-card.c-amber i  { color: #d97706; }
        .trk-card.c-red    { border-top-color: #dc2626; } .trk-card.c-red i    { color: #dc2626; }
    </style>
</head>
<body>
    <div class="app align-content-stretch d-flex flex-wrap">
        <div class="app-sidebar">
            <?php include("logo.php");?>
            <?php include("femi_menu.php");?>
        </div>
        <div class="app-container">
            <?php include("app-header.php");?>
            <div class="app-content">
                <div class="content-wrapper">
                    <div class="container-fluid">
                        <h1 style="font-size:26px;font-weight:700;color:#1f2937;margin-bottom:16px;"><?php echo $title;?></h1>

                        <div class="trk-filter-card">
                            <form method="get" class="row g-2 align-items-end">
                                <div class="col-md-4 col-6">
                                    <label class="form-label" style="font-size:11.5px;font-weight:600;color:#6b7280;">From Date</label>
                                    <input type="date" name="from_date" value="<?=htmlspecialchars($from_date)?>" class="form-control" max="<?=htmlspecialchars($today)?>">
                                </div>
                                <div class="col-md-4 col-6">
                                    <label class="form-label" style="font-size:11.5px;font-weight:600;color:#6b7280;">To Date</label>
                                    <input type="date" name="to_date" value="<?=htmlspecialchars($to_date)?>" class="form-control" max="<?=htmlspecialchars($today)?>">
                                </div>
                                <div class="col-md-4 col-12 d-flex gap-2">
                                    <button type="submit" class="btn btn-primary">Filter</button>
                                    <a href="dashboard.php" class="btn btn-outline-secondary">Today</a>
                                </div>
                            </form>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-3 col-sm-6">
                                <div class="trk-card c-blue clickable" data-bs-toggle="modal" data-bs-target="#purchaseOrderModal">
                                    <i class="material-icons-outlined">receipt_long</i>
                                    <div class="label">Purchase Order Count</div>
                                    <div class="value"><?=$purchaseOrderCount?></div>
                                    <div class="sub">Click to view PO-wise details</div>
                                </div>
                            </div>
                            <div class="col-md-3 col-sm-6">
                                <div class="trk-card c-green clickable" data-bs-toggle="modal" data-bs-target="#invoiceConvertModal">
                                    <i class="material-icons-outlined">fact_check</i>
                                    <div class="label">Invoice Convert Order Count</div>
                                    <div class="value"><?=$invoiceConvertOrderCount?></div>
                                    <div class="sub">Click to view PO-wise details</div>
                                </div>
                            </div>
                            <div class="col-md-3 col-sm-6">
                                <div class="trk-card c-purple clickable" data-bs-toggle="modal" data-bs-target="#locationModal">
                                    <i class="material-icons-outlined">location_on</i>
                                    <div class="label">Convert Order Location Count</div>
                                    <div class="value"><?=$distinctLocationCount?></div>
                                    <div class="sub">Click to view locations &amp; box count</div>
                                </div>
                            </div>
                            <div class="col-md-3 col-sm-6">
                                <div class="trk-card c-teal clickable" data-bs-toggle="modal" data-bs-target="#totalReceivedModal">
                                    <i class="material-icons-outlined">account_balance_wallet</i>
                                    <div class="label">Total Received Amount</div>
                                    <div class="value">&#8377;<?=number_format($receivedAmt, 2)?></div>
                                    <div class="sub">Click to view PO-wise details</div>
                                </div>
                            </div>
                        </div>

                        <div class="row g-3" style="margin-top:2px;">
                            <div class="col-md-4 col-sm-6">
                                <div class="trk-card c-emerald clickable" data-bs-toggle="modal" data-bs-target="#invoiceConvertModal">
                                    <i class="material-icons-outlined">task_alt</i>
                                    <div class="label">Invoice Convert Amount</div>
                                    <div class="value">&#8377;<?=number_format($invoiceConvertAmount, 2)?></div>
                                    <div class="sub">Click to view PO-wise details</div>
                                </div>
                            </div>
                            <div class="col-md-4 col-sm-6">
                                <div class="trk-card c-amber clickable" data-bs-toggle="modal" data-bs-target="#pendingAcceptModal">
                                    <i class="material-icons-outlined">pending_actions</i>
                                    <div class="label">Pending Accept PO Count</div>
                                    <div class="value"><?=$pendingAcceptPoCount?></div>
                                    <div class="sub">Courier accepted, invoice not yet converted</div>
                                </div>
                            </div>
                            <div class="col-md-4 col-sm-6">
                                <div class="trk-card c-red clickable" data-bs-toggle="modal" data-bs-target="#pendingAcceptModal">
                                    <i class="material-icons-outlined">hourglass_empty</i>
                                    <div class="label">Pending Accept PO Amount</div>
                                    <div class="value">&#8377;<?=number_format($pendingAcceptPoAmount, 2)?></div>
                                    <div class="sub">Courier accepted, invoice not yet converted</div>
                                </div>
                            </div>
                        </div>

                        <!-- Courier Resolution Split-up — 2026-12-31 user request -->
                        <div class="trk-filter-card" style="margin-top:14px;">
                            <h6 style="font-weight:700;color:#1f2937;margin-bottom:14px;">
                                <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#667eea;">call_split</i>
                                Courier Resolution Split-up — <?=$purchaseOrderCount?> Purchase Orders
                            </h6>
                            <div class="row g-3">
                                <div class="col-md col-sm-6">
                                    <div class="trk-card c-blue clickable" data-bs-toggle="modal" data-bs-target="#purchaseOrderModal">
                                        <i class="material-icons-outlined">receipt_long</i>
                                        <div class="label">Total</div>
                                        <div class="value"><?=$purchaseOrderCount?></div>
                                        <div class="sub">Every PO in this date range</div>
                                    </div>
                                </div>
                                <div class="col-md col-sm-6">
                                    <div class="trk-card c-green clickable" data-bs-toggle="modal" data-bs-target="#crsPickupModal">
                                        <i class="material-icons-outlined">directions_walk</i>
                                        <div class="label">Pickup</div>
                                        <div class="value"><?=count($crsPickupIds)?></div>
                                        <div class="sub">TP collects stock themselves — no courier</div>
                                    </div>
                                </div>
                                <div class="col-md col-sm-6">
                                    <div class="trk-card c-teal clickable" data-bs-toggle="modal" data-bs-target="#crsCourierPaidModal">
                                        <i class="material-icons-outlined">local_shipping</i>
                                        <div class="label">Courier Amount Paid</div>
                                        <div class="value"><?=count($crsCourierPaidIds)?></div>
                                        <div class="sub">Courier payment already collected &amp; accepted</div>
                                    </div>
                                </div>
                                <div class="col-md col-sm-6">
                                    <div class="trk-card c-amber clickable" data-bs-toggle="modal" data-bs-target="#crsAutoLaterModal">
                                        <i class="material-icons-outlined">hourglass_empty</i>
                                        <div class="label">Auto Pay Later</div>
                                        <div class="value"><?=count($crsAutoLaterIds)?></div>
                                        <div class="sub">Invoiced already, courier amount pending collection</div>
                                    </div>
                                </div>
                                <div class="col-md col-sm-6">
                                    <div class="trk-card c-red clickable" data-bs-toggle="modal" data-bs-target="#crsNotInvoicedModal">
                                        <i class="material-icons-outlined">pending</i>
                                        <div class="label">Not Yet Invoiced</div>
                                        <div class="value"><?=count($crsNotInvoicedIds)?></div>
                                        <div class="sub">Still an open PO — courier resolution N/A yet</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Auto Later Pay — courier amount pending collection -->
                        <div class="trk-filter-card" style="margin-top:14px;">
        <h6 style="font-weight:700;color:#1f2937;margin-bottom:14px;">
            <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#d97706;">hourglass_empty</i>
            Auto Later Pay — Courier Amount Pending Collection
        </h6>
        <?php if (empty($alpOrders)): ?>
        <div class="text-muted" style="font-size:13px;">No "Auto Later Pay" orders in this date range.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm" id="alpTable">
                <thead>
                    <tr><th>S.No</th><th>PO</th><th>TP ID</th><th>TP Name</th><th>Products × Qty</th><th>Box Count</th><th class="text-end">Courier Amount (editable)</th></tr>
                </thead>
                <tbody>
                    <?php $_sno = 1; foreach ($alpOrders as $_alp): $_poId = (int)$_alp['id']; ?>
                    <tr>
                        <td><?=$_sno++?></td>
                        <td>#<?=$_poId?></td>
                        <td><code style="font-size:12px;background:#f3f4f6;padding:2px 7px;border-radius:4px;"><?=htmlspecialchars($_alp['tp_code'])?></code></td>
                        <td><?=htmlspecialchars($_alp['tp_name'])?></td>
                        <td>
                            <?php foreach ($alpLinesByPo[$_poId] ?? [] as $_ln): ?>
                            <div style="font-size:12.5px;"><?=htmlspecialchars($_ln['productName'])?> × <?=(int)$_ln['qty']?></div>
                            <?php endforeach; ?>
                        </td>
                        <td><?=$alpBoxesByPo[$_poId] ?? 0?></td>
                        <td class="text-end">
                            <?php $_alpAmtVal = $_alp['manual_courier_note_amount'] !== null ? (float)$_alp['manual_courier_note_amount'] : ($alpExpectedAmountByPo[$_poId] ?? 0.0); ?>
                            <input type="number" step="0.01" min="0" class="form-control form-control-sm alp-amount-input"
                                   style="max-width:130px;display:inline-block;" data-po-id="<?=$_poId?>"
                                   value="<?=htmlspecialchars(number_format($_alpAmtVal, 2, '.', ''))?>"
                                   placeholder="0.00">
                            <span class="alp-saved-badge" style="font-size:10px;color:#16a34a;display:none;margin-left:4px;">Saved</span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr style="font-weight:700;background:#f9fafb;">
                        <td colspan="6" style="text-align:right;">Total</td>
                        <td class="text-end" id="alpTotalCell">&#8377;<?=number_format($alpTotal, 2)?></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <?php endif; ?>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Location List Modal -->
    <div class="modal fade" id="locationModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable modal-lg">
            <div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;">
                <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                    <h6 class="modal-title" style="font-weight:700;color:#1f2937;">
                        <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#667eea;">location_on</i>
                        Locations — <?=htmlspecialchars(date('d-M-Y', strtotime($from_date)))?><?php if ($from_date !== $to_date): ?> to <?=htmlspecialchars(date('d-M-Y', strtotime($to_date)))?><?php endif; ?>
                    </h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" style="padding:18px 22px;">
                    <?php if (empty($tpLocationRows)): ?>
                    <div class="text-muted" style="font-size:13px;">No orders in this range.</div>
                    <?php else: ?>
                    <table class="table table-sm">
                        <thead><tr><th>S.No</th><th>TP ID</th><th>TP Name</th><th>Location</th><th class="text-end">Box Count</th><th class="text-end">Received Amount</th></tr></thead>
                        <tbody>
                        <?php $sno = 1; foreach ($tpLocationRows as $row): ?>
                            <tr>
                                <td><?=$sno++?></td>
                                <td><?=htmlspecialchars($row['tp_code'])?></td>
                                <td><?=htmlspecialchars($row['tp_name'])?></td>
                                <td><?=htmlspecialchars($row['district'])?></td>
                                <td class="text-end"><?=$row['box_count']?></td>
                                <td class="text-end">&#8377;<?=number_format($row['received_amount'], 2)?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php endif; ?>
                </div>
                <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                    <?php if (!empty($tpLocationRows)): ?>
                    <a class="btn btn-outline-primary btn-sm" href="export-locations-xlsx.php?from_date=<?=urlencode($from_date)?>&to_date=<?=urlencode($to_date)?>">
                        <i class="material-icons-outlined" style="font-size:15px;vertical-align:middle;">download</i> Export Excel
                    </a>
                    <?php endif; ?>
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <?php
    echo trkBuildPoModal('purchaseOrderModal', 'Purchase Orders — ' . date('d-M-Y', strtotime($from_date)) . ($from_date !== $to_date ? ' to ' . date('d-M-Y', strtotime($to_date)) : ''), '#2563eb', $poIds, $poDetails, true);
    echo trkBuildPoModal('invoiceConvertModal', 'Invoice Converted POs — ' . date('d-M-Y', strtotime($from_date)) . ($from_date !== $to_date ? ' to ' . date('d-M-Y', strtotime($to_date)) : ''), '#16a34a', $convertedPoIds, $poDetails, true);
    echo trkBuildPoModal('totalReceivedModal', 'Received POs — ' . date('d-M-Y', strtotime($from_date)) . ($from_date !== $to_date ? ' to ' . date('d-M-Y', strtotime($to_date)) : ''), '#0891b2', array_keys($acceptedAmtByPoId ?? []), $poDetails, true);
    echo trkBuildPoModal('pendingAcceptModal', 'Pending Accept POs — ' . date('d-M-Y', strtotime($from_date)) . ($from_date !== $to_date ? ' to ' . date('d-M-Y', strtotime($to_date)) : ''), '#d97706', $pendingAcceptPoIds, $poDetails, true);
    echo trkBuildPoModal('crsPickupModal', 'Pickup POs — ' . date('d-M-Y', strtotime($from_date)) . ($from_date !== $to_date ? ' to ' . date('d-M-Y', strtotime($to_date)) : ''), '#16a34a', $crsPickupIds, $poDetails, false);
    echo trkBuildPoModal('crsCourierPaidModal', 'Courier Amount Paid POs — ' . date('d-M-Y', strtotime($from_date)) . ($from_date !== $to_date ? ' to ' . date('d-M-Y', strtotime($to_date)) : ''), '#0891b2', $crsCourierPaidIds, $poDetails, true);
    echo trkBuildPoModal('crsAutoLaterModal', 'Auto Pay Later POs — ' . date('d-M-Y', strtotime($from_date)) . ($from_date !== $to_date ? ' to ' . date('d-M-Y', strtotime($to_date)) : ''), '#d97706', $crsAutoLaterIds, $poDetails, false);
    echo trkBuildPoModal('crsNotInvoicedModal', 'Not Yet Invoiced POs — ' . date('d-M-Y', strtotime($from_date)) . ($from_date !== $to_date ? ' to ' . date('d-M-Y', strtotime($to_date)) : ''), '#dc2626', $crsNotInvoicedIds, $poDetails, false);
    ?>

    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script>
    $(document).on('change', '.alp-amount-input', function () {
        var $input = $(this);
        var poId = $input.data('po-id');
        var amount = $input.val();
        $.post('save-courier-note-ajax.php', { po_id: poId, amount: amount }, function (resp) {
            if (resp && resp.success) {
                var $badge = $input.closest('td').find('.alp-saved-badge');
                $badge.show().fadeOut(1500);
                var total = 0;
                $('.alp-amount-input').each(function () { total += parseFloat($(this).val()) || 0; });
                $('#alpTotalCell').text('₹' + total.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','));
            }
        }, 'json');
    });
    </script>
</body>
</html>

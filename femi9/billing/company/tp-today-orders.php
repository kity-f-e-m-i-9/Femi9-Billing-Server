<?php
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('territory_partner_edit');
require_once("include/GodownAccess.php");
require_once __DIR__ . '/../shared/TpProductType.php';
require_once __DIR__ . '/../shared/TpCourierPayment.php';
error_reporting(0);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

date_default_timezone_set("Asia/Kolkata");
$today = date("Y-m-d");

// The date range only applies once the Filter button is actually submitted
// (any of these three fields present in the query string). A fresh, un-
// filtered page load instead shows every still-waiting order regardless of
// date — that's the actionable "things to process" queue.
$filterSubmitted = isset($_GET['from_date']) || isset($_GET['to_date']) || isset($_GET['status_filter']);

if ($filterSubmitted) {
    $from_date = $_GET['from_date'] ?? $today;
    $to_date   = $_GET['to_date']   ?? $today;
    if (strtotime($from_date) > strtotime($to_date)) { [$from_date, $to_date] = [$to_date, $from_date]; }

    // Default view (once filtering) hides cancelled orders so they don't
    // clutter the daily work queue; the status filter lets company
    // specifically pull them up.
    $statusFilter = $_GET['status_filter'] ?? 'active';
    // 'courier_pending' and 'pickup' aren't real tp_purchase_orders.status
    // values — they're derived (linked courier payment still pending_review;
    // at least one line marked delivery_method='pickup') and filtered in PHP
    // further down, once that data is loaded, rather than at the SQL WHERE
    // clause below like the real status values.
    $allowedStatusFilters = ['active', 'waiting', 'completed', 'cancelled', 'all', 'courier_pending', 'pickup', 'completed_no_courier'];
    if (!in_array($statusFilter, $allowedStatusFilters, true)) $statusFilter = 'active';
} else {
    $from_date = '';
    $to_date = '';
    $statusFilter = 'waiting';
}

// Napkin/Diaper filter — independent of status/date, applies either way.
$typeFilter = $_GET['type_filter'] ?? '';
if (!in_array($typeFilter, ['napkin', 'diaper'], true)) $typeFilter = '';

// SS-routed orders belong exclusively to that SS's own queue
// (super-stockist/tp-today-orders.php) — excluded here so they never appear
// twice or get double-approved.
$whereSql = "WHERE o.approver_type = 'company'";
$bindTypes = '';
$bindValues = [];
if ($filterSubmitted) {
    $whereSql .= ' AND o.order_date BETWEEN ? AND ?';
    $bindTypes .= 'ss';
    $bindValues[] = $from_date;
    $bindValues[] = $to_date;
}
if ($statusFilter === 'active') {
    $whereSql .= " AND o.status != 'cancelled'";
} elseif (in_array($statusFilter, ['waiting', 'completed', 'cancelled'], true)) {
    $whereSql .= ' AND o.status = ?';
    $bindTypes .= 's';
    $bindValues[] = $statusFilter;
} elseif ($statusFilter === 'completed_no_courier') {
    // Narrowed further (no accepted courier_payments row) in PHP below, once
    // courier_payments is actually loaded — same two-pass pattern as
    // 'courier_pending'. Scoped to completed=status here at the SQL level
    // since that part IS a real column value, unlike the "no accepted
    // courier payment" condition.
    $whereSql .= " AND o.status = 'completed'";
}
if ($typeFilter !== '') {
    $whereSql .= ' AND o.product_type = ?';
    $bindTypes .= 's';
    $bindValues[] = $typeFilter;
}

// Self-migrating: see db_migrations/2026_08_18_tp_napkin_diaper_purchase_order_type.sql
// for the full rationale. The territory-partner PO submission path
// (purchase-order-action.php) already self-heals this column, but this
// company-side listing queries o.product_type unconditionally too, so it
// needs the same guard — otherwise a DB that never ran that migration
// hits an uncaught mysqli_sql_exception here and renders a blank page.
$_productTypeCol = $db_conn->query("SHOW COLUMNS FROM tp_purchase_orders LIKE 'product_type'");
if ($_productTypeCol && $_productTypeCol->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_purchase_orders ADD COLUMN product_type ENUM('napkin','diaper') NOT NULL DEFAULT 'napkin' AFTER territory_partner_id");
}
tpEnsurePickupColumn($db_conn);

$stmt = $db_conn->prepare(
    "SELECT o.id, o.order_date, o.created_at, o.status, o.tp_invoice_id, o.excess_amount, o.product_type,
            o.cancelled_at, o.cancelled_by, o.cancel_reason, o.preferred_cp_id,
            o.use_default_delivery_address, o.custom_delivery_line1, o.custom_delivery_line2,
            o.custom_delivery_city, o.custom_delivery_district, o.custom_delivery_state,
            o.custom_delivery_country, o.custom_delivery_pincode,
            tp.id AS tp_db_id, tp.name AS tp_name, tp.tp_id AS tp_code,
            tp.delivery_line1 AS tp_delivery_line1, tp.delivery_line2 AS tp_delivery_line2,
            tp.delivery_city AS tp_delivery_city, tp.delivery_district AS tp_delivery_district,
            tp.delivery_state AS tp_delivery_state, tp.delivery_country AS tp_delivery_country,
            tp.delivery_pincode AS tp_delivery_pincode,
            cp.name AS source_cp_name,
            i.product_id, i.qty, i.price, i.amount, i.delivery_method, p.productName
     FROM tp_purchase_orders o
     JOIN territory_partners tp ON tp.id = o.territory_partner_id
     LEFT JOIN channel_partners cp ON cp.id = o.preferred_cp_id
     LEFT JOIN tp_purchase_order_items i ON i.po_id = o.id
     LEFT JOIN products p ON p.id = i.product_id
     $whereSql
     ORDER BY o.id DESC, i.id ASC"
);
if ($bindTypes !== '') {
    $stmt->bind_param($bindTypes, ...$bindValues);
}
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$orders = [];
$productTotals = []; // productName => qty
foreach ($rows as $r) {
    $oid = $r['id'];
    if (!isset($orders[$oid])) {
        // Effective delivery address: the PO's own one-off address if the TP
        // typed one at submission time, otherwise the TP's registered
        // default — same use_default_delivery_address / custom_delivery_*
        // fields add-purchase-order.php already writes at submit time.
        $useDefault = (int)$r['use_default_delivery_address'] === 1;
        $deliveryParts = $useDefault
            ? [
                'line1'    => $r['tp_delivery_line1'],
                'line2'    => $r['tp_delivery_line2'],
                'city'     => $r['tp_delivery_city'],
                'district' => $r['tp_delivery_district'],
                'state'    => $r['tp_delivery_state'],
                'country'  => $r['tp_delivery_country'],
                'pincode'  => $r['tp_delivery_pincode'],
              ]
            : [
                'line1'    => $r['custom_delivery_line1'],
                'line2'    => $r['custom_delivery_line2'],
                'city'     => $r['custom_delivery_city'],
                'district' => $r['custom_delivery_district'],
                'state'    => $r['custom_delivery_state'],
                'country'  => $r['custom_delivery_country'],
                'pincode'  => $r['custom_delivery_pincode'],
              ];

        $orders[$oid] = [
            'tp_db_id'      => $r['tp_db_id'],
            'tp_name'       => $r['tp_name'],
            'tp_code'       => $r['tp_code'],
            'created_at'    => $r['created_at'],
            'status'        => $r['status'],
            'product_type'  => $r['product_type'],
            'tp_invoice_id' => $r['tp_invoice_id'],
            'excess_amount' => (float)$r['excess_amount'],
            'cancelled_at'  => $r['cancelled_at'],
            'cancelled_by'  => $r['cancelled_by'],
            'cancel_reason' => $r['cancel_reason'],
            // The TP's own "Submit To" choice on add-purchase-order.php —
            // preferred_cp_id empty means they chose Company directly.
            'source_label'  => $r['preferred_cp_id'] ? ($r['source_cp_name'] ?: 'Channel Partner') : 'Company',
            'delivery'      => $deliveryParts,
            'lines'         => [],
            'total'         => 0,
            'screenshots'   => [],
            'courier_payments' => [],
            'has_pickup'    => false,
        ];
    }
    if ($r['product_id']) {
        $orders[$oid]['lines'][] = ['pid' => $r['product_id'], 'product' => $r['productName'], 'qty' => $r['qty'], 'price' => (float)$r['price'], 'amount' => (float)$r['amount']];
        $orders[$oid]['total'] += (float)$r['amount'];
        $pname = $r['productName'] ?? 'Unknown';
        $productTotals[$pname] = ($productTotals[$pname] ?? 0) + (int)$r['qty'];
        if (($r['delivery_method'] ?? 'courier') === 'pickup') {
            $orders[$oid]['has_pickup'] = true;
        }
    }
}

// 'pickup' is derived (has_pickup, already known from the lines just walked
// above), not a real o.status the SQL WHERE clause could filter by — narrow
// down here, before any of the stat cards below are computed from $orders.
if ($statusFilter === 'pickup') {
    $orders = array_filter($orders, fn($o) => !empty($o['has_pickup']));
}

$totalOrders    = count($orders);
$totalAmount    = array_sum(array_column($orders, 'total'));
$totalProductQty = array_sum($productTotals);
$totalProductCount = count($productTotals);
$completedCount = count(array_filter($orders, fn($o) => $o['status'] === 'completed'));

arsort($productTotals);

$invNumbers = [];
$invIds = array_values(array_unique(array_filter(array_column($orders, 'tp_invoice_id'))));
if (!empty($invIds)) {
    $placeholders = implode(',', array_fill(0, count($invIds), '?'));
    $types = str_repeat('i', count($invIds));
    $stmtI = $db_conn->prepare("SELECT id, invoice_number FROM tp_invoices WHERE id IN ($placeholders)");
    $stmtI->bind_param($types, ...$invIds);
    $stmtI->execute();
    $resI = $stmtI->get_result();
    while ($ir = $resI->fetch_assoc()) { $invNumbers[$ir['id']] = $ir['invoice_number']; }
    $stmtI->close();
}

// Payment-proof screenshots linked to the orders in view — only orders with
// excess_amount > 0 ever required these, but it's simplest to just fetch by
// order id set and let ones with none come back empty.
$orderIds = array_keys($orders);
if (!empty($orderIds)) {
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $types = str_repeat('i', count($orderIds));
    $stmtS = $db_conn->prepare(
        "SELECT id, po_id, file_path, detected_amount, reference_number, status, rejection_reason, advance_payment_id
         FROM tp_purchase_order_screenshots WHERE po_id IN ($placeholders) ORDER BY id ASC"
    );
    $stmtS->bind_param($types, ...$orderIds);
    $stmtS->execute();
    $resS = $stmtS->get_result();
    while ($sr = $resS->fetch_assoc()) {
        $orders[$sr['po_id']]['screenshots'][] = $sr;
    }
    $stmtS->close();

    tpEnsureCourierPaymentTables($db_conn);
    $stmtC = $db_conn->prepare(
        "SELECT id, po_id, file_path, total_boxes, total_covers, required_amount, detected_amount, reference_number, status, rejection_reason
         FROM tp_courier_payments WHERE po_id IN ($placeholders) ORDER BY id ASC"
    );
    $stmtC->bind_param($types, ...$orderIds);
    $stmtC->execute();
    $resC = $stmtC->get_result();
    while ($cr = $resC->fetch_assoc()) {
        $orders[$cr['po_id']]['courier_payments'][] = $cr;
    }
    $stmtC->close();
}

// 'courier_pending' is derived too — narrow down now that courier_payments
// is actually populated (couldn't check this any earlier), then recompute
// every stat card above so they reflect the filtered set, not the full
// pre-filter one those were originally calculated from.
if ($statusFilter === 'courier_pending') {
    $orders = array_filter($orders, function ($o) {
        foreach ($o['courier_payments'] as $c) {
            if ($c['status'] === 'pending_review') return true;
        }
        return false;
    });
    $totalOrders    = count($orders);
    $totalAmount    = array_sum(array_column($orders, 'total'));
    $completedCount = count(array_filter($orders, fn($o) => $o['status'] === 'completed'));
}

// 'completed_no_courier' — invoiced orders (tp_invoice_id set, status already
// narrowed to 'completed' in SQL above) that have NO courier_payments row at
// all with status='accepted'. Typically pickup-only orders (never needed
// courier payment) plus any genuine anomaly worth a manual review. 2026-12-02,
// user request — a dedicated place to track/record these, separate from the
// normal courier accept/reject flow.
if ($statusFilter === 'completed_no_courier') {
    $orders = array_filter($orders, function ($o) {
        foreach ($o['courier_payments'] as $c) {
            if ($c['status'] === 'accepted') return false;
        }
        return true;
    });
    $totalOrders    = count($orders);
    $totalAmount    = array_sum(array_column($orders, 'total'));
    $completedCount = count($orders);

    // Manual note column -- company staff's own record of "how much courier
    // amount actually came in for this one", never fed into any official
    // Received Amount total (Track dashboard, courier_payments, etc). Purely
    // a bookkeeping field for this view. Self-migrating column.
    $_manualColCheck = $db_conn->query("SHOW COLUMNS FROM tp_purchase_orders LIKE 'manual_courier_note_amount'");
    if ($_manualColCheck && $_manualColCheck->num_rows === 0) {
        $db_conn->query("ALTER TABLE tp_purchase_orders ADD COLUMN manual_courier_note_amount DECIMAL(12,2) NULL DEFAULT NULL AFTER excess_amount");
    }
    $manualNoteIds = array_keys($orders);
    if (!empty($manualNoteIds)) {
        $mnPlaceholders = implode(',', array_fill(0, count($manualNoteIds), '?'));
        $mnTypes = str_repeat('i', count($manualNoteIds));
        $mnStmt = $db_conn->prepare("SELECT id, manual_courier_note_amount FROM tp_purchase_orders WHERE id IN ($mnPlaceholders)");
        $mnStmt->bind_param($mnTypes, ...$manualNoteIds);
        $mnStmt->execute();
        foreach ($mnStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $mn) {
            $orders[$mn['id']]['manual_courier_note_amount'] = $mn['manual_courier_note_amount'];
        }
        $mnStmt->close();
    }
}

// Each TP's current advance balance, batched for every TP appearing in this
// result set — same three-condition filter used everywhere else this figure
// is shown (add-purchase-order.php, dashboard.php, mis-report.php).
$tpBalances = [];
$tpPendingSubmissions = []; // territory_partner_id => count of pending_review submissions only
$tpApprovedSubmissions = []; // territory_partner_id => count of accepted (already reviewed) submissions
$tpDbIds = array_values(array_unique(array_column($orders, 'tp_db_id')));
if (!empty($tpDbIds)) {
    $placeholders = implode(',', array_fill(0, count($tpDbIds), '?'));
    $types = str_repeat('i', count($tpDbIds));

    $stmtB = $db_conn->prepare(
        "SELECT territory_partner_id, COALESCE(SUM(balance_amount), 0) AS bal
         FROM tp_advance_payments
         WHERE territory_partner_id IN ($placeholders) AND balance_amount > 0 AND status != 'fully_adjusted' AND deleted_at IS NULL
           AND approver_type = 'company'
         GROUP BY territory_partner_id"
    );
    $stmtB->bind_param($types, ...$tpDbIds);
    $stmtB->execute();
    $resB = $stmtB->get_result();
    while ($br = $resB->fetch_assoc()) { $tpBalances[(int)$br['territory_partner_id']] = (float)$br['bal']; }
    $stmtB->close();

    // Whether the TP has a live advance-payment submission at all (any
    // status other than draft) — shown as a nudge to check for it, since
    // there's no direct FK from an order to a specific submission. Pending
    // and accepted are counted separately (not combined into one bucket)
    // so the button below can tell "still needs review" (blue, unchanged)
    // apart from "already reviewed/approved" (orange) instead of showing
    // the same blue for both.
    $stmtP = $db_conn->prepare(
        "SELECT territory_partner_id,
                SUM(status = 'pending_review') AS pending_cnt,
                SUM(status = 'accepted') AS approved_cnt
         FROM tp_advance_payment_submissions
         WHERE territory_partner_id IN ($placeholders) AND status IN ('pending_review', 'accepted')
           AND approver_type = 'company'
         GROUP BY territory_partner_id"
    );
    $stmtP->bind_param($types, ...$tpDbIds);
    $stmtP->execute();
    $resP = $stmtP->get_result();
    while ($pr = $resP->fetch_assoc()) {
        $tpPendingSubmissions[(int)$pr['territory_partner_id']]  = (int)$pr['pending_cnt'];
        $tpApprovedSubmissions[(int)$pr['territory_partner_id']] = (int)$pr['approved_cnt'];
    }
    $stmtP->close();
}

// Company profiles for the "Add to TP Payment Entry" form — same source/filter
// as add-tp-advance-payment.php's Company Profile dropdown.
$companyProfiles = $db_conn->query(
    "SELECT id, gname FROM company_godown WHERE gname LIKE '%Femi%' AND " . godown_finance_filter_sql($db_conn) . " ORDER BY id ASC"
)->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Today Order : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/plugins/datatables/datatables.min.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        body { font-family: 'Poppins', sans-serif; }

        .filter-card { background: linear-gradient(135deg,#667eea 0%,#764ba2 100%); color:#fff; border-radius:10px; padding:20px; margin-bottom:20px; }
        .filter-card .form-label { color:#fff; font-weight:500; margin-bottom:5px; }
        .filter-card .form-control { background:rgba(255,255,255,0.95); border:none; border-radius:6px; }

        .stat-card {
            background: #fff;
            border-radius: 10px;
            padding: 18px 20px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.07);
            border-left: 4px solid;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: relative;
        }
        .stat-card.purple { border-color: #667eea; }
        .stat-card.orange { border-color: #f59e0b; }
        .stat-card.blue   { border-color: #3b82f6; }
        .stat-card.green  { border-color: #10b981; }
        .stat-card h3 { font-size: 26px; font-weight: 700; margin: 0 0 2px 0; color: #1f2937; }
        .stat-card p  { margin: 0; font-size: 11.5px; font-weight: 600; color: #6b7280; text-transform: uppercase; letter-spacing: .5px; }
        .stat-card .stat-sub { font-size: 12.5px; color: #9ca3af; font-weight: 500; }
        .stat-icon { font-size: 36px; opacity: .12; }
        .stat-card.purple .stat-icon { color: #667eea; }
        .stat-card.orange .stat-icon { color: #f59e0b; }
        .stat-card.blue   .stat-icon { color: #3b82f6; }
        .stat-card.green  .stat-icon { color: #10b981; }

        .stat-card.hoverable { cursor: pointer; }
        .stat-tooltip {
            display: none; position: absolute; top: 100%; left: 0; right: 0; z-index: 20;
            background: #fff; border-radius: 10px; padding: 12px 16px;
            box-shadow: 0 8px 24px rgba(0,0,0,0.15); margin-top: 6px; max-height: 260px; overflow-y: auto;
        }
        .stat-card.hoverable:hover .stat-tooltip { display: block; }
        .stat-tooltip-row { display: flex; justify-content: space-between; gap: 12px; font-size: 13px; padding: 5px 0; border-bottom: 1px dotted #f3f4f6; color: #374151; }
        .stat-tooltip-row:last-child { border-bottom: none; }
        .stat-tooltip-row strong { color: #1f2937; }

        .card { border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.07); border: none; margin-bottom: 20px; }
        .card-header {
            background: #fff;
            border-bottom: 1px solid #f0f0f0;
            border-radius: 10px 10px 0 0 !important;
            padding: 14px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .card-header-title { font-size: 14px; font-weight: 600; color: #2c3e50; margin: 0; display: flex; align-items: center; gap: 8px; }
        .card-header-title i { font-size: 18px; color: #667eea; }

        table#datatable1 thead th { font-size: 11.5px !important; font-weight: 600 !important; color: #6b7280 !important; text-transform: uppercase; letter-spacing: .5px; white-space: nowrap; }
        table#datatable1 tbody td { font-size: 13.5px; vertical-align: middle; }

        .badge-waiting   { background: #fef3c7; color: #92400e; padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 600; }
        .badge-completed { background: #d1fae5; color: #065f46; padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 600; }
        .badge-cancelled { background: #fee2e2; color: #991b1b; padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 600; }
        .btn-cancel-order {
            border: none; cursor: pointer; background: #fee2e2; color: #991b1b;
            font-size: 11px; font-weight: 600; padding: 4px 10px; border-radius: 20px; white-space: nowrap; margin-left: 6px;
        }
        .btn-cancel-order:hover { background: #fecaca; }

        .btn-invoice {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 6px 14px; border-radius: 7px; font-size: 12.5px; font-weight: 500;
            border: none; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: #fff; transition: all .2s; text-decoration: none;
        }
        .btn-invoice:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(102,126,234,.4); color: #fff; }

        .items-view-trigger {
            border: none; cursor: pointer; background: #667eea; color: #fff;
            font-size: 11px; font-weight: 600; padding: 3px 10px; border-radius: 20px; white-space: nowrap;
        }

        /* Payment Proof modal */
        #proofViewModal .modal-header { padding: 20px 24px; }
        #proofViewModal .modal-body { padding: 22px 24px; background: #f8f9fb; }
        #proofViewModal .modal-footer { padding: 14px 24px; }
        #proofViewModalLabel { font-size: 15px; }
        #proofViewModalSubtitle { font-size: 12.5px; color: #6b7280; margin-top: 2px; }

        .proof-card {
            background: #fff; border: 1px solid #edeef1; border-radius: 14px;
            padding: 20px; margin-bottom: 16px; box-shadow: 0 1px 3px rgba(16,24,40,.04);
        }
        .proof-card:last-child { margin-bottom: 0; }
        .proof-card-body { display: flex; gap: 22px; align-items: flex-start; }
        .proof-media { flex: 0 0 150px; }
        .proof-media img {
            width: 150px; height: 150px; object-fit: cover; border-radius: 10px;
            border: 1px solid #e5e7eb; display: block; transition: box-shadow .15s;
        }
        .proof-media a:hover img { box-shadow: 0 4px 14px rgba(16,24,40,.12); }
        .proof-download-link {
            display: block; text-align: center; margin-top: 6px; font-size: 11.5px; font-weight: 600;
            color: #667eea; text-decoration: none;
        }
        .proof-download-link:hover { color: #4f46e5; text-decoration: underline; }
        .proof-main { flex: 1; min-width: 0; }
        .proof-card-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; }
        .proof-badge {
            font-size: 11px; font-weight: 700; padding: 4px 12px; border-radius: 20px;
            letter-spacing: .3px; text-transform: uppercase;
        }
        .proof-badge.is-accepted { background: #d1fae5; color: #065f46; }
        .proof-badge.is-rejected { background: #fee2e2; color: #991b1b; }
        .proof-badge.is-pending  { background: #fef3c7; color: #92400e; }

        /* Small "alive" feel on the compact table-cell trigger buttons
           (Payment Proof and Courier Payment) — a gentle lift + shadow on
           hover, a quick press-down on click, so it reads as tappable
           before the modal itself even opens. */
        .proof-view-trigger, .courier-view-trigger {
            transition: transform .12s ease, box-shadow .12s ease;
        }
        .proof-view-trigger:hover, .courier-view-trigger:hover {
            transform: translateY(-1px);
            box-shadow: 0 3px 10px rgba(16,24,40,.14);
        }
        .proof-view-trigger:active, .courier-view-trigger:active {
            transform: translateY(0) scale(.97);
        }
        /* Bootstrap's modal fade is opacity-only by default — adding a
           slight scale-up makes the open feel less like a flat swap and
           more like the modal is actually emerging from that button. */
        #courierProofViewModal .modal-dialog, #proofViewModal .modal-dialog {
            transition: transform .2s ease-out, opacity .2s ease-out;
            transform: scale(.96);
        }
        #courierProofViewModal.show .modal-dialog, #proofViewModal.show .modal-dialog {
            transform: scale(1);
        }

        .proof-info-grid { display: grid; grid-template-columns: repeat(2, minmax(0,1fr)); gap: 14px 24px; }
        .proof-info-label { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .5px; color: #9ca3af; margin-bottom: 3px; }
        .proof-info-value { font-size: 14.5px; font-weight: 600; color: #1f2937; }
        .proof-info-value.muted { font-weight: 500; color: #9ca3af; font-style: italic; }
        .proof-reason { grid-column: 1 / -1; font-size: 12.5px; color: #92400e; background: #fffbeb; border-radius: 8px; padding: 8px 12px; margin-top: 2px; }

        .proof-action-panel { margin-top: 16px; padding-top: 16px; border-top: 1px dashed #e5e7eb; }
        .proof-field-row { display: flex; gap: 14px; align-items: flex-end; flex-wrap: wrap; }
        .proof-field { display: flex; flex-direction: column; gap: 4px; }
        .proof-field label { font-size: 11px; font-weight: 600; color: #6b7280; margin: 0; }
        .proof-field .form-control, .proof-field .form-select { font-size: 13px; }
        .proof-confirmed-badge {
            display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; font-weight: 600;
            color: #065f46; background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 8px; padding: 8px 14px;
        }
        .proof-empty { text-align: center; padding: 48px 20px; color: #9ca3af; }
        .proof-empty .material-icons-outlined { font-size: 40px; opacity: .4; display: block; margin-bottom: 8px; }
    </style>
</head>
<body>
<div class="app align-content-stretch d-flex flex-wrap">
    <div class="app-sidebar">
        <?php include("logo.php"); ?>
        <?php include("femi_menu.php"); ?>
    </div>
    <div class="app-container">
        <?php include("app-header.php"); ?>
        <div class="app-content">
            <div class="content-wrapper">
                <div class="container-fluid">

                    <?php if (isset($_SESSION['errorMessage'])): $tpoErrorMsg = $_SESSION['errorMessage']; unset($_SESSION['errorMessage']); ?>
                    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11.10.1/dist/sweetalert2.min.css">
                    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11.10.1"></script>
                    <script>
                    document.addEventListener('DOMContentLoaded', function() {
                        Swal.fire({
                            title: 'Error',
                            html: '<div style="font-size:16px;color:#374151;"><?=addslashes(htmlspecialchars($tpoErrorMsg))?></div>',
                            icon: 'error',
                            confirmButtonText: 'OK',
                            confirmButtonColor: '#dc2626'
                        });
                    });
                    </script>
                    <?php endif; ?>

                    <!-- Page Header -->
                    <div class="row">
                        <div class="col">
                            <div class="page-description">
                                <h1>
                                    <table class="headertble"><tr>
                                        <td>Purchase Order</td>
                                    </tr></table>
                                </h1>
                            </div>
                        </div>
                    </div>

                    <!-- Filters -->
                    <div class="row">
                        <div class="col-12">
                            <div class="filter-card">
                                <form method="GET" action="">
                                    <div class="row g-2 align-items-end">
                                        <div class="col-md-2">
                                            <label class="form-label">From Date</label>
                                            <input type="date" name="from_date" class="form-control" value="<?=htmlspecialchars($from_date)?>" max="<?=date('Y-m-d')?>">
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label">To Date</label>
                                            <input type="date" name="to_date" class="form-control" value="<?=htmlspecialchars($to_date)?>" max="<?=date('Y-m-d')?>">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label">Status</label>
                                            <select name="status_filter" class="form-control">
                                                <option value="active" <?=$statusFilter === 'active' ? 'selected' : ''?>>All (except cancelled)</option>
                                                <option value="waiting" <?=$statusFilter === 'waiting' ? 'selected' : ''?>>Waiting</option>
                                                <option value="completed" <?=$statusFilter === 'completed' ? 'selected' : ''?>>Completed</option>
                                                <option value="cancelled" <?=$statusFilter === 'cancelled' ? 'selected' : ''?>>Cancelled</option>
                                                <option value="all" <?=$statusFilter === 'all' ? 'selected' : ''?>>All (including cancelled)</option>
                                                <option value="courier_pending" <?=$statusFilter === 'courier_pending' ? 'selected' : ''?>>Courier Pending</option>
                                                <option value="pickup" <?=$statusFilter === 'pickup' ? 'selected' : ''?>>Pickup</option>
                                                <option value="completed_no_courier" <?=$statusFilter === 'completed_no_courier' ? 'selected' : ''?>>Converted — No Courier Accepted</option>
                                            </select>
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label">Type</label>
                                            <select name="type_filter" class="form-control">
                                                <option value="" <?=$typeFilter === '' ? 'selected' : ''?>>Napkin + Diaper</option>
                                                <option value="napkin" <?=$typeFilter === 'napkin' ? 'selected' : ''?>>Napkin only</option>
                                                <option value="diaper" <?=$typeFilter === 'diaper' ? 'selected' : ''?>>Lumi Diaper only</option>
                                            </select>
                                        </div>
                                        <div class="col-md-3 d-flex gap-2">
                                            <button type="submit" class="btn btn-light font-weight-bold">
                                                <i class="material-icons" style="vertical-align:middle;font-size:17px;">filter_list</i> Filter
                                            </button>
                                            <a href="tp-today-orders" class="btn" style="background:rgba(255,255,255,0.2);color:#fff;border:1px solid rgba(255,255,255,0.5);">
                                                <i class="material-icons" style="vertical-align:middle;font-size:17px;">refresh</i> Reset
                                            </a>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>

                    <!-- Stats -->
                    <div class="row">
                        <div class="col-lg-3 col-sm-6">
                            <div class="stat-card purple">
                                <div>
                                    <h3><?php echo $totalOrders; ?></h3>
                                    <p><?=$filterSubmitted ? 'Orders in Range' : 'Orders Waiting'?></p>
                                </div>
                                <i class="material-icons-outlined stat-icon">receipt_long</i>
                            </div>
                        </div>
                        <div class="col-lg-3 col-sm-6">
                            <div class="stat-card orange">
                                <div>
                                    <h3 style="font-size:20px;">₹<?php echo number_format($totalAmount, 2); ?></h3>
                                    <p>Total Amount</p>
                                </div>
                                <i class="material-icons-outlined stat-icon">currency_rupee</i>
                            </div>
                        </div>
                        <div class="col-lg-3 col-sm-6">
                            <div class="stat-card blue hoverable">
                                <div>
                                    <h3><?php echo $totalProductQty; ?> <span class="stat-sub">(<?php echo $totalProductCount; ?> items)</span></h3>
                                    <p>Total Products</p>
                                </div>
                                <i class="material-icons-outlined stat-icon">inventory_2</i>
                                <div class="stat-tooltip">
                                    <?php if (empty($productTotals)): ?>
                                    <div class="stat-tooltip-row">No products in this view.</div>
                                    <?php else: foreach ($productTotals as $pname => $pqty): ?>
                                    <div class="stat-tooltip-row"><span><?=htmlspecialchars($pname)?></span><strong><?=$pqty?></strong></div>
                                    <?php endforeach; endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-3 col-sm-6">
                            <div class="stat-card green">
                                <div>
                                    <h3><?php echo $completedCount; ?></h3>
                                    <p>Completed</p>
                                </div>
                                <i class="material-icons-outlined stat-icon">check_circle</i>
                            </div>
                        </div>
                    </div>

                    <?php if ($statusFilter === 'completed_no_courier'): ?>
                    <!-- Converted — No Courier Accepted: dedicated simple table, 2026-12-02 -->
                    <div class="card">
                        <div class="card-header">
                            <span class="card-header-title">
                                <i class="material-icons-outlined">list_alt</i>
                                Converted — No Courier Accepted
                            </span>
                        </div>
                        <div class="card-body">
                            <div style="overflow-x:auto;">
                                <table id="datatable1" style="width:100%;">
                                    <thead>
                                        <tr>
                                            <th>#</th>
                                            <th>TP ID</th>
                                            <th>TP Name</th>
                                            <th>Invoice</th>
                                            <th>Boxes</th>
                                            <th>Courier Amount (manual note)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php $i = 0; $manualTotal = 0.0; foreach ($orders as $oid => $o):
                                            $boxes = 0;
                                            foreach ($o['courier_payments'] as $cp) { $boxes = max($boxes, (int)$cp['total_boxes']); }
                                            $manualAmt = $o['manual_courier_note_amount'] ?? null;
                                            $manualTotal += (float)($manualAmt ?? 0);
                                        ?>
                                        <tr>
                                            <td style="color:#9ca3af;font-size:13px;"><?php echo ++$i; ?></td>
                                            <td><code style="font-size:12px;background:#f3f4f6;padding:2px 7px;border-radius:4px;"><?=htmlspecialchars($o['tp_code'])?></code></td>
                                            <td><?=htmlspecialchars($o['tp_name'])?></td>
                                            <td>
                                                <?php if ($o['tp_invoice_id'] && isset($invNumbers[$o['tp_invoice_id']])): ?>
                                                <a href="tp-invoice-print.php?id=<?=urlencode(base64_encode($o['tp_invoice_id']))?>" target="_blank">
                                                    <code style="font-size:12px;background:#f3f4f6;padding:2px 7px;border-radius:4px;color:#667eea;"><?=htmlspecialchars($invNumbers[$o['tp_invoice_id']])?></code>
                                                </a>
                                                <?php else: ?>&mdash;<?php endif; ?>
                                            </td>
                                            <td><?=$boxes?></td>
                                            <td>
                                                <input type="number" step="0.01" min="0" class="form-control manual-courier-note"
                                                       data-po-id="<?=(int)$oid?>"
                                                       value="<?=$manualAmt !== null ? htmlspecialchars((string)$manualAmt) : ''?>"
                                                       style="max-width:150px;display:inline-block;" placeholder="0.00">
                                                <span class="manual-note-saved" style="font-size:11px;color:#16a34a;display:none;margin-left:6px;">Saved</span>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                        <tr style="font-weight:700;background:#f9fafb;">
                                            <td colspan="5" style="text-align:right;">Total</td>
                                            <td>&#8377;<?=number_format($manualTotal, 2)?></td>
                                        </tr>
                                    </tbody>
                                </table>
                                <p class="text-muted" style="font-size:11.5px;margin-top:8px;">
                                    This is a manual note for company's own record only — it does not affect Track's
                                    Received Amount or any official courier-payment total.
                                </p>
                            </div>
                        </div>
                    </div>
                    <script>
                    document.querySelectorAll('.manual-courier-note').forEach(function (inp) {
                        var t;
                        inp.addEventListener('change', function () {
                            var el = this;
                            clearTimeout(t);
                            $.post('save-manual-courier-note-ajax.php', { po_id: el.dataset.poId, amount: el.value })
                                .done(function (data) {
                                    if (data.success) {
                                        var badge = el.parentElement.querySelector('.manual-note-saved');
                                        badge.style.display = 'inline';
                                        setTimeout(function () { badge.style.display = 'none'; }, 1500);
                                    } else {
                                        alert(data.message || 'Could not save.');
                                    }
                                })
                                .fail(function () { alert('Could not reach the server.'); });
                        });
                    });
                    </script>
                    <?php else: ?>
                    <!-- Table Card -->
                    <div class="card">
                        <div class="card-header">
                            <span class="card-header-title">
                                <i class="material-icons-outlined">list_alt</i>
                                Territory Partner Orders
                            </span>
                        </div>
                        <div class="card-body">
                            <div style="overflow-x:auto;">
                                <table id="datatable1" style="width:100%;">
                                    <thead>
                                        <tr>
                                            <th>#</th>
                                            <th>TP ID</th>
                                            <th>TP Name</th>
                                            <th>Type</th>
                                            <th>Source</th>
                                            <th>Invoice</th>
                                            <th>Products</th>
                                            <th>Total</th>
                                            <th>Delivery Address</th>
                                            <th>Payment Proof</th>
                                            <th>Courier Payment</th>
                                            <th>Order Time</th>
                                            <th>Status</th>
                                            <th>Dispatch Slip</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php $i = 0; foreach ($orders as $oid => $o):
                                            $items_json = htmlspecialchars(json_encode($o['lines'], JSON_UNESCAPED_UNICODE), ENT_QUOTES);
                                        ?>
                                        <tr>
                                            <td style="color:#9ca3af;font-size:13px;"><?php echo ++$i; ?></td>
                                            <td><code style="font-size:12px;background:#f3f4f6;padding:2px 7px;border-radius:4px;"><?=htmlspecialchars($o['tp_code'])?></code></td>
                                            <td><span style="font-weight:600;font-size:13.5px;color:#1f2937;"><?=htmlspecialchars($o['tp_name'])?></span></td>
                                            <td>
                                                <?php $_poType = tpResolveProductType($o['product_type'] ?? null); [$_tBg, $_tFg] = tpProductTypeBadgeColors($_poType); ?>
                                                <span style="font-size:10px;font-weight:700;padding:2px 7px;border-radius:9px;background:<?=$_tBg?>;color:<?=$_tFg?>;"><?=htmlspecialchars(tpProductTypeLabel($_poType))?></span>
                                            </td>
                                            <td>
                                                <?php $_isCpSource = ($o['source_label'] !== 'Company'); ?>
                                                <span style="font-size:10px;font-weight:700;padding:2px 7px;border-radius:9px;background:<?= $_isCpSource ? '#ede9fe' : '#e0f2fe' ?>;color:<?= $_isCpSource ? '#5b21b6' : '#0369a1' ?>;"><?=htmlspecialchars($o['source_label'])?></span>
                                            </td>
                                            <td>
                                                <?php if ($o['status'] === 'completed'): ?>
                                                    <?php if ($o['tp_invoice_id'] && isset($invNumbers[$o['tp_invoice_id']])): ?>
                                                    <a href="tp-invoice-print.php?id=<?=urlencode(base64_encode($o['tp_invoice_id']))?>" target="_blank" title="View Invoice">
                                                        <code style="font-size:12px;background:#f3f4f6;padding:2px 7px;border-radius:4px;color:#667eea;"><?=htmlspecialchars($invNumbers[$o['tp_invoice_id']])?></code>
                                                    </a>
                                                    <?php else: ?>
                                                    Completed
                                                    <?php endif; ?>
                                                <?php else:
                                                    $_hasAcceptedCourier = false;
                                                    $_hasPendingCourier = false;
                                                    $_courierAmt = 0.0;
                                                    foreach ($o['courier_payments'] as $_cp) {
                                                        if ($_cp['status'] === 'accepted') { $_hasAcceptedCourier = true; }
                                                        if ($_cp['status'] === 'pending_review') {
                                                            $_hasPendingCourier = true;
                                                            $_courierAmt += (float)($_cp['detected_amount'] ?? $_cp['required_amount']);
                                                        }
                                                    }
                                                    $_confirmModalId = 'invoiceConfirmModal-' . (int)$oid;
                                                ?>
                                                    <?php if ($_hasAcceptedCourier): ?>
                                                    <a href="add-tp-invoice.php?po_id=<?=urlencode($oid)?>" class="btn-invoice">
                                                        <i class="material-icons" style="font-size:15px;">receipt_long</i> Invoice
                                                    </a>
                                                    <?php else: ?>
                                                    <button type="button" class="btn-invoice" style="border:none;" data-bs-toggle="modal" data-bs-target="#<?=$_confirmModalId?>">
                                                        <i class="material-icons" style="font-size:15px;">receipt_long</i> Invoice
                                                    </button>
                                                    <?php endif; ?>

                                                    <?php if (!$_hasAcceptedCourier): ?>
                                                    <div class="modal fade" id="<?=$_confirmModalId?>" tabindex="-1" aria-hidden="true">
                                                      <div class="modal-dialog modal-dialog-centered">
                                                        <div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;">
                                                          <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                                                            <h6 class="modal-title" style="font-weight:700;color:#1f2937;">
                                                              <?php if ($_hasPendingCourier): ?>
                                                              <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#b45309;">warning_amber</i> Courier Payment Pending Review
                                                              <?php elseif (!empty($o['has_pickup'])): ?>
                                                              <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#16a34a;">local_shipping</i> TP Pickup Order
                                                              <?php else: ?>
                                                              <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#d97706;">hourglass_empty</i> Courier Payment Not Submitted Yet
                                                              <?php endif; ?>
                                                            </h6>
                                                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                          </div>
                                                          <div class="modal-body" style="padding:18px 22px;font-size:13px;">
                                                            <?php if ($_hasPendingCourier): ?>
                                                            <p style="color:#6b7280;margin-bottom:0;">Courier payment for this order (₹<?=number_format($_courierAmt, 2)?>) is still pending review. Please accept it first on the Received page before invoicing this order.</p>
                                                            <?php else: ?>
                                                            <p style="color:#6b7280;margin-bottom:12px;">
                                                                <?php if (!empty($o['has_pickup'])): ?>
                                                                This TP marked this order for self-pickup — no courier payment is expected. Choose how to proceed:
                                                                <?php else: ?>
                                                                This TP has not submitted a courier payment for this order yet. Choose how to proceed:
                                                                <?php endif; ?>
                                                            </p>
                                                            <table class="table table-sm" style="margin-bottom:0;">
                                                              <tr><td style="color:#6b7280;">PO</td><td style="font-weight:600;">#<?=(int)$oid?></td></tr>
                                                              <tr><td style="color:#6b7280;">TP</td><td style="font-weight:600;"><?=htmlspecialchars($o['tp_code'])?> — <?=htmlspecialchars($o['tp_name'])?></td></tr>
                                                              <tr><td style="color:#6b7280;vertical-align:top;">Products</td><td>
                                                                <?php foreach ($o['lines'] as $_ln): ?>
                                                                <div><?=htmlspecialchars($_ln['product'])?> × <?=(int)$_ln['qty']?></div>
                                                                <?php endforeach; ?>
                                                              </td></tr>
                                                              <tr><td style="color:#6b7280;">Courier Amount</td><td style="font-weight:700;color:#9ca3af;">Not submitted</td></tr>
                                                            </table>
                                                            <?php endif; ?>
                                                          </div>
                                                          <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                                                            <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                                                            <?php if (!$_hasPendingCourier): ?>
                                                            <a href="add-tp-invoice.php?po_id=<?=urlencode($oid)?>&resolution=pickup_later" class="btn btn-sm" style="background:#16a34a;color:#fff;">
                                                                <i class="material-icons" style="font-size:13px;vertical-align:-2px;">local_shipping</i> Pickup
                                                            </a>
                                                            <a href="add-tp-invoice.php?po_id=<?=urlencode($oid)?>&resolution=auto_later_pay" class="btn btn-sm" style="background:#d97706;color:#fff;">
                                                                <i class="material-icons" style="font-size:13px;vertical-align:-2px;">hourglass_empty</i> Auto Later Pay
                                                            </a>
                                                            <?php endif; ?>
                                                          </div>
                                                        </div>
                                                      </div>
                                                    </div>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <button type="button" class="items-view-trigger"
                                                        data-partner="<?php echo htmlspecialchars($o['tp_name'], ENT_QUOTES); ?>"
                                                        data-items="<?php echo $items_json; ?>">
                                                    <?php echo count($o['lines']); ?> item<?php echo count($o['lines']) !== 1 ? 's' : ''; ?>
                                                </button>
                                            </td>
                                            <td><span style="font-weight:700;color:#10b981;font-size:13.5px;">₹<?=number_format($o['total'], 2)?></span></td>
                                            <td>
                                                <?php
                                                $d = $o['delivery'];
                                                $hasAddress = trim(($d['line1'] ?? '') . ($d['city'] ?? '') . ($d['pincode'] ?? '')) !== '';
                                                $addressLines = array_values(array_filter([
                                                    $d['line1'] ?? '',
                                                    $d['line2'] ?? '',
                                                    implode(', ', array_filter([$d['city'] ?? '', $d['district'] ?? ''])),
                                                    implode(', ', array_filter([$d['state'] ?? '', $d['country'] ?? ''])),
                                                    !empty($d['pincode']) ? 'Pincode: ' . $d['pincode'] : '',
                                                ]));
                                                $addressText = implode("\n", $addressLines);
                                                ?>
                                                <?php if ($hasAddress): ?>
                                                <button type="button" class="delivery-address-trigger"
                                                        style="border:none;cursor:pointer;font-size:11px;font-weight:600;padding:3px 10px;border-radius:20px;white-space:nowrap;background:#eef2ff;color:#4338ca;"
                                                        data-partner="<?php echo htmlspecialchars($o['tp_name'], ENT_QUOTES); ?>"
                                                        data-address="<?php echo htmlspecialchars($addressText, ENT_QUOTES); ?>">
                                                    <i class="material-icons-outlined" style="font-size:13px;vertical-align:-2px;">location_on</i> View Address
                                                </button>
                                                <?php else: ?>
                                                <span style="color:#9ca3af;font-size:11px;">No address on file</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="min-width:190px;">
                                                <?php
                                                $tpBal = $tpBalances[$o['tp_db_id']] ?? 0.0;
                                                $coveredByBalance = min($o['total'], max(0, $o['total'] - $o['excess_amount']));
                                                $pendingSubCount = $tpPendingSubmissions[$o['tp_db_id']] ?? 0;
                                                $approvedSubCount = $tpApprovedSubmissions[$o['tp_db_id']] ?? 0;
                                                if ($pendingSubCount > 0) {
                                                    $subBtnStyle = 'background:#dbeafe;color:#1e40af;';
                                                } elseif ($approvedSubCount > 0) {
                                                    $subBtnStyle = 'background:#ffedd5;color:#9a3412;';
                                                } else {
                                                    $subBtnStyle = 'background:#f3f4f6;color:#6b7280;';
                                                }
                                                ?>
                                                <div style="font-size:11px;color:#6b7280;line-height:1.6;margin-bottom:4px;">
                                                    From balance: <b style="color:#1f2937;">₹<?=number_format($coveredByBalance, 2)?></b>
                                                    <span title="This TP's current available advance balance (all orders/purposes, not reserved for this one specifically).">
                                                        <i class="material-icons-outlined" style="font-size:12px;vertical-align:-2px;color:#9ca3af;">info</i>
                                                    </span>
                                                    <br>Balance now: ₹<?=number_format($tpBal, 2)?>
                                                </div>
                                                <?php if ($o['excess_amount'] <= 0): ?>
                                                <span style="background:#d1fae5;color:#065f46;font-size:11px;font-weight:600;padding:3px 10px;border-radius:20px;">Fully within balance</span>
                                                <?php else: ?>
                                                <div style="font-size:11px;color:#b45309;font-weight:600;margin-bottom:6px;">
                                                    Excess needing proof: ₹<?=number_format($o['excess_amount'], 2)?>
                                                </div>
                                                <?php if (!empty($o['screenshots'])):
                                                    $pendingCount = count(array_filter($o['screenshots'], fn($s) => $s['status'] === 'pending_review'));
                                                    $proof_json = htmlspecialchars(json_encode($o['screenshots'], JSON_UNESCAPED_UNICODE), ENT_QUOTES);
                                                ?>
                                                <button type="button" class="proof-view-trigger"
                                                        style="border:none;cursor:pointer;font-size:11px;font-weight:600;padding:3px 10px;border-radius:20px;white-space:nowrap;margin-bottom:4px;<?= $pendingCount > 0 ? 'background:#fef3c7;color:#92400e;' : 'background:#d1fae5;color:#065f46;' ?>"
                                                        data-partner="<?php echo htmlspecialchars($o['tp_name'], ENT_QUOTES); ?>"
                                                        data-tp-db-id="<?php echo (int)$o['tp_db_id']; ?>"
                                                        data-excess="<?php echo (float)$o['excess_amount']; ?>"
                                                        data-screenshots="<?php echo $proof_json; ?>">
                                                    <?php if ($pendingCount > 0): ?>
                                                    Screenshot: Pending Review (<?=$pendingCount?>)
                                                    <?php else: ?>
                                                    Screenshot: Verified ₹<?=number_format($o['excess_amount'], 2)?>
                                                    <?php endif; ?>
                                                </button>
                                                <br>
                                                <?php else: ?>
                                                <div style="font-size:10.5px;color:#9ca3af;margin-bottom:4px;">No screenshot on file for this order.</div>
                                                <?php endif; ?>
                                                <a href="manage-tp-advance-submissions.php?tp_id=<?php echo (int)$o['tp_db_id']; ?>&from=po"
                                                   style="display:inline-block;font-size:11px;font-weight:600;padding:3px 10px;border-radius:20px;text-decoration:none;<?= $subBtnStyle ?>">
                                                    <?php if ($pendingSubCount > 0): ?>
                                                    <?=$pendingSubCount?> Advance Submission<?=$pendingSubCount !== 1 ? 's' : ''?> →
                                                    <?php else: ?>
                                                    View Advance Submissions →
                                                    <?php endif; ?>
                                                </a>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (empty($o['courier_payments'])): ?>
                                                <span style="font-size:10.5px;color:#9ca3af;">No courier payment on file.</span>
                                                <?php else:
                                                    $courierPaidTotal = array_sum(array_map(fn($c) => in_array($c['status'], ['pending_review', 'accepted'], true) ? (float)($c['detected_amount'] ?? $c['required_amount']) : 0, $o['courier_payments']));
                                                    $courierRequired = (float)$o['courier_payments'][0]['required_amount'];
                                                    $courierPendingCount = count(array_filter($o['courier_payments'], fn($c) => $c['status'] === 'pending_review'));
                                                    $courierCovered = $courierPaidTotal >= $courierRequired;
                                                    $courier_json = htmlspecialchars(json_encode([
                                                        'required' => $courierRequired,
                                                        'boxes' => (int)$o['courier_payments'][0]['total_boxes'],
                                                        'covers' => (int)$o['courier_payments'][0]['total_covers'],
                                                        'shots' => $o['courier_payments'],
                                                    ], JSON_UNESCAPED_UNICODE), ENT_QUOTES);
                                                ?>
                                                <button type="button" class="courier-view-trigger"
                                                        style="border:none;cursor:pointer;font-size:11px;font-weight:600;padding:3px 10px;border-radius:20px;white-space:nowrap;<?= $courierPendingCount > 0 ? 'background:#fef3c7;color:#92400e;' : ($courierCovered ? 'background:#d1fae5;color:#065f46;' : 'background:#fee2e2;color:#991b1b;') ?>"
                                                        data-partner="<?php echo htmlspecialchars($o['tp_name'], ENT_QUOTES); ?>"
                                                        data-courier="<?php echo $courier_json; ?>">
                                                    <?php if ($courierPendingCount > 0): ?>
                                                    Courier: Pending Review (<?=$courierPendingCount?>)
                                                    <?php elseif ($courierCovered): ?>
                                                    Courier: Verified ₹<?=number_format($courierRequired, 2)?>
                                                    <?php else: ?>
                                                    Courier: Short by ₹<?=number_format($courierRequired - $courierPaidTotal, 2)?>
                                                    <?php endif; ?>
                                                </button>
                                                <?php endif; ?>
                                            </td>
                                            <td style="white-space:nowrap;font-size:12.5px;color:#4b5563;">
                                                <?php if (!empty($o['created_at'])): ?>
                                                <?=date('d M Y', strtotime($o['created_at']))?><br>
                                                <span style="color:#9ca3af;"><?=date('h:i A', strtotime($o['created_at']))?></span>
                                                <?php else: ?>
                                                —
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($o['status'] === 'completed'): ?>
                                                <span class="badge-completed">Completed</span>
                                                <?php elseif ($o['status'] === 'cancelled'): ?>
                                                <span class="badge-cancelled" <?=$o['cancel_reason'] ? 'title="' . htmlspecialchars($o['cancel_reason'], ENT_QUOTES) . '"' : ''?>>Cancelled</span>
                                                <?php else: ?>
                                                <span class="badge-waiting">Waiting</span>
                                                <button type="button" class="btn-cancel-order cancel-order-trigger" data-po-id="<?=(int)$oid?>">Cancel</button>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <a href="dispatch-slip-print.php?po_id=<?=urlencode($oid)?>" target="_blank" title="Print Dispatch Slip" style="display:inline-block;font-size:11px;font-weight:600;padding:3px 10px;border-radius:20px;text-decoration:none;background:#eef2ff;color:#4338ca;white-space:nowrap;margin-bottom:4px;">
                                                    <i class="material-icons-outlined" style="font-size:13px;vertical-align:-2px;">local_shipping</i> Dispatch Slip
                                                </a><br>
                                                <a href="shipping-label-print.php?po_id=<?=urlencode($oid)?>" target="_blank" title="Shipping Labels" style="display:inline-block;font-size:11px;font-weight:600;padding:3px 10px;border-radius:20px;text-decoration:none;background:#fef3c7;color:#92400e;white-space:nowrap;">
                                                    <i class="material-icons-outlined" style="font-size:13px;vertical-align:-2px;">label</i> Shipping Label
                                                </a>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                </div>
            </div>
        </div>
    </div>
</div>

<!-- Order Items Modal -->
<div class="modal fade" id="itemsViewModal" tabindex="-1" aria-labelledby="itemsViewModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-md">
        <div class="modal-content">
            <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                <h6 class="modal-title" id="itemsViewModalLabel" style="font-weight:600;color:#1f2937;">
                    <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#667eea;">inventory_2</i>
                    Order Items
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="itemsViewModalBody" style="padding:16px 20px;">
            </div>
            <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Delivery Address Modal -->
<div class="modal fade" id="deliveryAddressModal" tabindex="-1" aria-labelledby="deliveryAddressModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-md">
        <div class="modal-content">
            <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                <h6 class="modal-title" id="deliveryAddressModalLabel" style="font-weight:600;color:#1f2937;">
                    <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#4338ca;">location_on</i>
                    Delivery Address
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" style="padding:18px 20px;">
                <div id="deliveryAddressPartner" style="font-size:12.5px;color:#6b7280;margin-bottom:10px;"></div>
                <div id="deliveryAddressText" style="font-size:13.5px;color:#1f2937;line-height:1.7;background:#f8f9fb;border:1px solid #e9ecef;border-radius:10px;padding:14px 16px;white-space:pre-line;"></div>
                <div id="deliveryAddressCopyStatus" style="font-size:12px;color:#059669;margin-top:8px;display:none;">
                    <i class="material-icons-outlined" style="font-size:14px;vertical-align:-2px;">check_circle</i> Copied to clipboard
                </div>
            </div>
            <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-sm" id="deliveryAddressCopyBtn"
                        style="background:#4338ca;color:#fff;font-weight:600;">
                    <i class="material-icons-outlined" style="font-size:15px;vertical-align:-3px;">content_copy</i> Copy Address
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Payment Proof Modal -->
<div class="modal fade" id="proofViewModal" tabindex="-1" aria-labelledby="proofViewModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-xl">
        <div class="modal-content" style="border:none;border-radius:16px;overflow:hidden;">
            <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                <div>
                    <h6 class="modal-title mb-0" id="proofViewModalLabel" style="font-weight:700;color:#1f2937;">
                        <i class="material-icons-outlined" style="font-size:19px;vertical-align:middle;margin-right:6px;color:#667eea;">receipt_long</i>
                        Payment Proof
                    </h6>
                    <div id="proofViewModalSubtitle"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="proofViewModalBody">
            </div>
            <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Courier Payment Modal -->
<div class="modal fade" id="courierProofViewModal" tabindex="-1" aria-labelledby="courierProofViewModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-xl">
        <div class="modal-content" style="border:none;border-radius:16px;overflow:hidden;">
            <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                <div>
                    <h6 class="modal-title mb-0" id="courierProofViewModalLabel" style="font-weight:700;color:#1f2937;">
                        <i class="material-icons-outlined" style="font-size:19px;vertical-align:middle;margin-right:6px;color:#667eea;">local_shipping</i>
                        Courier Payment
                    </h6>
                    <div id="courierProofViewModalSubtitle"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="courierProofViewModalBody">
            </div>
            <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
<script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
<script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
<script src="../../assets/plugins/pace/pace.min.js"></script>
<script src="../../assets/plugins/datatables/datatables.min.js"></script>
<script src="../../assets/js/main.min.js"></script>
<script src="../../assets/js/pages/datatables.js"></script>
<script>
var CSRF_TOKEN = <?=json_encode($_SESSION['csrf_token'])?>;
var COMPANY_PROFILES = <?=json_encode($companyProfiles, JSON_UNESCAPED_UNICODE)?>;

$(document).on('click', '.cancel-order-trigger', function () {
    var $btn = $(this);
    var poId = $btn.data('po-id');
    if (!confirm('Cancel this purchase order? This cannot be undone.')) return;
    var reason = prompt('Reason for cancellation (optional):', '') || '';

    $btn.prop('disabled', true).text('Cancelling…');

    $.post('cancel-tp-purchase-order.php', { csrf_token: CSRF_TOKEN, po_id: poId, reason: reason })
        .done(function (data) {
            if (!data.success) {
                alert(data.message || 'Could not cancel this order.');
                $btn.prop('disabled', false).text('Cancel');
                return;
            }
            location.reload();
        })
        .fail(function () {
            alert('Could not reach the server. Please try again.');
            $btn.prop('disabled', false).text('Cancel');
        });
});

$(document).on('click', '.items-view-trigger', function () {
    var partner = $(this).data('partner');
    var items   = $(this).data('items');
    $('#itemsViewModalLabel').html(
        '<i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#667eea;">inventory_2</i>' +
        $('<span>').text(partner).html()
    );
    var html = '';
    var grandTotal = 0;
    if (items.length) {
        html += '<table style="width:100%;font-size:13.5px;border-collapse:collapse;">' +
                '<thead><tr style="color:#6b7280;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.4px;">' +
                '<th style="text-align:left;padding:6px 12px 6px 0;">Product</th>' +
                '<th style="text-align:right;padding:6px 12px;width:50px;">Qty</th>' +
                '<th style="text-align:right;padding:6px 12px;width:90px;">Price</th>' +
                '<th style="text-align:right;padding:6px 0;width:100px;">Total</th>' +
                '</tr></thead><tbody>';
        $.each(items, function (_, item) {
            var price = parseFloat(item.price) || 0;
            var amount = parseFloat(item.amount) || 0;
            grandTotal += amount;
            html += '<tr style="border-bottom:1px dotted #f3f4f6;color:#1f2937;">' +
                    '<td style="padding:8px 12px 8px 0;">' + $('<div>').text(item.product || '-').html() + '</td>' +
                    '<td style="text-align:right;padding:8px 12px;">' + $('<div>').text(item.qty).html() + '</td>' +
                    '<td style="text-align:right;padding:8px 12px;white-space:nowrap;">₹' + price.toFixed(2) + '</td>' +
                    '<td style="text-align:right;padding:8px 0;white-space:nowrap;"><strong>₹' + amount.toFixed(2) + '</strong></td>' +
                    '</tr>';
        });
        html += '</tbody><tfoot><tr>' +
                '<td colspan="3" style="text-align:right;padding:12px 12px 0 0;font-weight:700;color:#374151;">Grand Total</td>' +
                '<td style="text-align:right;padding:12px 0 0;font-weight:700;color:#10b981;white-space:nowrap;">₹' + grandTotal.toFixed(2) + '</td>' +
                '</tr></tfoot></table>';
    }
    $('#itemsViewModalBody').html(html || '<div style="color:#9ca3af;">No items.</div>');
    $('#itemsViewModal').modal('show');
});

var currentDeliveryAddress = '';

$(document).on('click', '.delivery-address-trigger', function () {
    var partner = $(this).data('partner');
    var address = $(this).data('address');

    currentDeliveryAddress = address || '';
    $('#deliveryAddressPartner').text(partner || '');
    $('#deliveryAddressText').text(currentDeliveryAddress);
    $('#deliveryAddressCopyStatus').hide();
    $('#deliveryAddressModal').modal('show');
});

$('#deliveryAddressCopyBtn').on('click', function () {
    if (!currentDeliveryAddress) return;

    function showCopied() {
        $('#deliveryAddressCopyStatus').stop(true, true).show().delay(1800).fadeOut(200);
    }

    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(currentDeliveryAddress).then(showCopied).catch(function () {
            fallbackCopyDeliveryAddress();
        });
    } else {
        fallbackCopyDeliveryAddress();
    }

    // Fallback for browsers/contexts without the async Clipboard API
    // (e.g. non-HTTPS) — a temporary offscreen textarea + execCommand.
    function fallbackCopyDeliveryAddress() {
        var ta = document.createElement('textarea');
        ta.value = currentDeliveryAddress;
        ta.style.position = 'fixed';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.focus();
        ta.select();
        try {
            document.execCommand('copy');
            showCopied();
        } catch (e) {
            alert('Could not copy automatically — please select and copy the address manually.');
        }
        document.body.removeChild(ta);
    }
});

var currentProofButton = null;
var currentProofScreenshots = null;

function renderProofModal() {
    if (!currentProofScreenshots.length) {
        $('#proofViewModalBody').html(
            '<div class="proof-empty">' +
            '<i class="material-icons-outlined">image_not_supported</i>' +
            'No screenshots have been uploaded for this order.' +
            '</div>'
        );
        return;
    }

    var html = '';
    currentProofScreenshots.forEach(function (s) {
        var badgeClass = s.status === 'accepted' ? 'is-accepted' : (s.status === 'rejected' ? 'is-rejected' : 'is-pending');
        var badgeText = s.status === 'accepted' ? 'Accepted' : (s.status === 'rejected' ? 'Rejected' : 'Pending Review');

        var isHeic = /\.hei[cf]$/i.test(s.file_path);
        var fileUrl = '../territory-partner/po_screenshots/' + encodeURIComponent(s.file_path);
        var mediaHtml = isHeic
            ? '<div class="proof-media d-flex align-items-center justify-content-center" style="height:150px;background:#f3f4f6;border-radius:10px;">' +
              '<a href="' + fileUrl + '" target="_blank" class="btn btn-sm btn-outline-secondary">Download HEIC</a></div>'
            : '<div class="proof-media"><a href="' + fileUrl + '" target="_blank"><img src="' + fileUrl + '" alt="Payment screenshot"></a></div>';

        var amountValue = s.detected_amount !== null
            ? '<span class="proof-info-value">₹' + parseFloat(s.detected_amount).toFixed(2) + '</span>'
            : '<span class="proof-info-value muted">Not detected</span>';
        var refValue = s.reference_number
            ? '<span class="proof-info-value">' + $('<div>').text(s.reference_number).html() + '</span>'
            : '<span class="proof-info-value muted">Not detected</span>';

        var infoGrid = '<div class="proof-info-grid">' +
            '<div><div class="proof-info-label">Amount</div>' + amountValue + '</div>' +
            '<div><div class="proof-info-label">Reference Number</div>' + refValue + '</div>' +
            (s.rejection_reason ? '<div class="proof-reason">' + $('<div>').text(s.rejection_reason).html() + '</div>' : '') +
            '</div>';

        var actionsHtml = '';
        if (s.status === 'pending_review') {
            actionsHtml = '<div class="proof-action-panel" data-screenshot-id="' + s.id + '">' +
                '<div class="proof-field-row">' +
                    '<div class="proof-field"><label>Confirmed Amount</label>' +
                    '<input type="number" step="0.01" min="0" class="form-control proof-amount-input" style="width:120px;" value="' + (s.detected_amount !== null ? s.detected_amount : '') + '"></div>' +
                    '<div class="proof-field"><label>Confirmed Reference</label>' +
                    '<input type="text" class="form-control proof-ref-input" style="width:180px;" value="' + (s.reference_number ? $('<div>').text(s.reference_number).html() : '') + '"></div>' +
                    '<button type="button" class="btn btn-success proof-approve-btn">Approve</button>' +
                    '<button type="button" class="btn btn-outline-danger proof-reject-btn">Reject</button>' +
                '</div>' +
            '</div>';
        } else if (s.status === 'accepted') {
            if (s.advance_payment_id) {
                actionsHtml = '<div class="proof-action-panel">' +
                    '<span class="proof-confirmed-badge"><i class="material-icons-outlined" style="font-size:16px;">check_circle</i>Added as Advance Payment #' + s.advance_payment_id + '</span>' +
                    '</div>';
            } else {
                var companyOptions = '<option value="">Select company profile…</option>';
                COMPANY_PROFILES.forEach(function (cp) {
                    companyOptions += '<option value="' + cp.id + '">' + $('<div>').text(cp.gname).html() + '</option>';
                });
                var today = new Date().toISOString().slice(0, 10);
                actionsHtml = '<div class="proof-action-panel" data-screenshot-id="' + s.id + '">' +
                    '<button type="button" class="btn btn-outline-primary add-advance-toggle-btn">' +
                    '<i class="material-icons-outlined" style="font-size:16px;vertical-align:middle;margin-right:4px;">add_card</i>Add to TP Payment Entry</button>' +
                    '<div class="advance-form proof-field-row mt-3" style="display:none;">' +
                        '<div class="proof-field"><label>Company Profile</label>' +
                        '<select class="form-select advance-company-select" style="width:180px;">' + companyOptions + '</select></div>' +
                        '<div class="proof-field"><label>Amount</label>' +
                        '<input type="number" step="0.01" min="0" class="form-control advance-amount-input" style="width:110px;" value="' + (s.detected_amount !== null ? s.detected_amount : '') + '"></div>' +
                        '<div class="proof-field"><label>Reference</label>' +
                        '<input type="text" class="form-control advance-ref-input" style="width:170px;" value="' + (s.reference_number ? $('<div>').text(s.reference_number).html() : '') + '"></div>' +
                        '<div class="proof-field"><label>Payment Mode</label>' +
                        '<select class="form-select advance-mode-select" style="width:120px;">' +
                            ['UPI', 'NEFT', 'RTGS', 'IMPS', 'Bank Transfer', 'Cash', 'Cheque', 'Demand Draft', 'Other'].map(function (m) {
                                return '<option value="' + m + '">' + m + '</option>';
                            }).join('') +
                        '</select></div>' +
                        '<div class="proof-field"><label>Date</label>' +
                        '<input type="date" class="form-control advance-date-input" style="width:140px;" max="' + today + '" value="' + today + '"></div>' +
                        '<button type="button" class="btn btn-primary advance-save-btn">Save</button>' +
                    '</div>' +
                '</div>';
            }
        }

        html += '<div class="proof-card">' +
                '<div class="proof-card-top"><span class="proof-badge ' + badgeClass + '">' + badgeText + '</span></div>' +
                '<div class="proof-card-body">' + mediaHtml +
                '<div class="proof-main">' + infoGrid + actionsHtml + '</div>' +
                '</div>' +
                '</div>';
    });
    $('#proofViewModalBody').html(html);
}

function updateProofButton() {
    if (!currentProofButton) return;
    var pendingCount = currentProofScreenshots.filter(function (s) { return s.status === 'pending_review'; }).length;
    var excess = parseFloat(currentProofButton.data('excess')) || 0;
    currentProofButton.attr('data-screenshots', JSON.stringify(currentProofScreenshots));
    if (pendingCount > 0) {
        currentProofButton.css({ background: '#fef3c7', color: '#92400e' }).text('Pending Review (' + pendingCount + ')');
    } else {
        currentProofButton.css({ background: '#d1fae5', color: '#065f46' }).text('Verified ₹' + excess.toFixed(2));
    }
}

function updateProofSubtitle() {
    if (!currentProofButton) return;
    var excess = parseFloat(currentProofButton.data('excess')) || 0;
    var acceptedTotal = currentProofScreenshots
        .filter(function (s) { return s.status === 'accepted'; })
        .reduce(function (sum, s) { return sum + (parseFloat(s.detected_amount) || 0); }, 0);
    var count = currentProofScreenshots.length;
    $('#proofViewModalSubtitle').text(
        count + ' screenshot' + (count !== 1 ? 's' : '') + ' · Excess required ₹' + excess.toFixed(2) +
        ' · Verified so far ₹' + acceptedTotal.toFixed(2)
    );
}

// Courier Payment modal — same trigger→modal pattern as Payment Proof
// above, kept as its own set of variables/functions (not shared state) so
// opening one modal never clobbers the other's in-progress data.
var currentCourierButton = null;
var currentCourierData = null;

function statusBadgeHtml(status) {
    var cls = status === 'accepted' ? 'is-accepted' : (status === 'rejected' ? 'is-rejected' : 'is-pending');
    var text = status === 'accepted' ? 'Accepted' : (status === 'rejected' ? 'Rejected' : 'Pending Review');
    return '<span class="proof-badge ' + cls + '">' + text + '</span>';
}

function renderCourierModal() {
    if (!currentCourierData) return;
    var d = currentCourierData;
    var parts = [];
    if (d.boxes > 0) parts.push(d.boxes + ' box' + (d.boxes !== 1 ? 'es' : ''));
    if (d.covers > 0) parts.push(d.covers + ' cover' + (d.covers !== 1 ? 's' : ''));

    var html = '<div style="font-size:12.5px;color:#4b5563;margin-bottom:14px;">' +
        'Required: <b style="color:#1f2937;">₹' + parseFloat(d.required).toFixed(2) + '</b>' +
        (parts.length ? ' (' + parts.join(' + ') + ')' : '') +
        '</div>';

    if (!d.shots || !d.shots.length) {
        html += '<div class="text-muted" style="font-size:13px;">No screenshots uploaded for this order.</div>';
    } else {
        d.shots.forEach(function (s) {
            var fileUrl = '../territory-partner/courier_payment_screenshots/' + encodeURIComponent(s.file_path);
            var mediaHtml = '<div class="proof-media"><a href="' + fileUrl + '" target="_blank"><img src="' + fileUrl + '" alt="Courier payment screenshot"></a>' +
                '<a href="' + fileUrl + '" download class="proof-download-link"><i class="material-icons-outlined" style="font-size:14px;vertical-align:middle;">download</i> Download</a></div>';

            var amountValue = s.detected_amount !== null
                ? '<span class="proof-info-value">₹' + parseFloat(s.detected_amount).toFixed(2) + '</span>'
                : '<span class="proof-info-value muted">Not detected</span>';
            var refValue = s.reference_number
                ? '<span class="proof-info-value">' + $('<div>').text(s.reference_number).html() + '</span>'
                : '<span class="proof-info-value muted">Not detected</span>';

            var infoGrid = '<div class="proof-info-grid">' +
                '<div><div class="proof-info-label">Amount</div>' + amountValue + '</div>' +
                '<div><div class="proof-info-label">Reference Number</div>' + refValue + '</div>' +
                (s.rejection_reason ? '<div class="proof-reason">' + $('<div>').text(s.rejection_reason).html() + '</div>' : '') +
                '</div>';

            var actionsHtml = '';
            if (s.status === 'pending_review') {
                actionsHtml = '<div class="proof-action-panel" data-courier-id="' + s.id + '">' +
                    '<div class="proof-field-row">' +
                        '<div class="proof-field"><label>Confirmed Amount</label>' +
                        '<input type="number" step="0.01" min="0" class="form-control courier-amount-input" style="width:120px;" value="' + (s.detected_amount !== null ? s.detected_amount : d.required) + '"></div>' +
                        '<button type="button" class="btn btn-success courier-approve-btn">Approve</button>' +
                        '<button type="button" class="btn btn-outline-danger courier-reject-btn">Reject</button>' +
                    '</div>' +
                '</div>';
            }

            html += '<div class="proof-card">' +
                    '<div class="proof-card-top">' + statusBadgeHtml(s.status) + '</div>' +
                    '<div class="proof-card-body">' + mediaHtml +
                    '<div class="proof-main">' + infoGrid + actionsHtml + '</div>' +
                    '</div>' +
                    '</div>';
        });
    }

    $('#courierProofViewModalBody').html(html);
}

function updateCourierSubtitle() {
    if (!currentCourierData) return;
    var d = currentCourierData;
    var coveredTotal = (d.shots || [])
        .filter(function (s) { return s.status === 'pending_review' || s.status === 'accepted'; })
        .reduce(function (sum, s) { return sum + (s.detected_amount !== null ? parseFloat(s.detected_amount) : parseFloat(d.required)); }, 0);
    var count = (d.shots || []).length;
    $('#courierProofViewModalSubtitle').text(
        count + ' screenshot' + (count !== 1 ? 's' : '') + ' · Required ₹' + parseFloat(d.required).toFixed(2) +
        ' · Covered so far ₹' + coveredTotal.toFixed(2)
    );
}

$(document).on('click', '.courier-view-trigger', function () {
    currentCourierButton = $(this);
    currentCourierData = currentCourierButton.data('courier') || null;

    $('#courierProofViewModalLabel').html(
        '<i class="material-icons-outlined" style="font-size:19px;vertical-align:middle;margin-right:6px;color:#667eea;">local_shipping</i>' +
        $('<span>').text(currentCourierButton.data('partner')).html()
    );
    updateCourierSubtitle();
    renderCourierModal();
    $('#courierProofViewModal').modal('show');
});

$(document).on('click', '.courier-approve-btn, .courier-reject-btn', function () {
    var $btn = $(this);
    var $panel = $btn.closest('.proof-action-panel');
    var id = parseInt($panel.data('courier-id'), 10);
    var isApprove = $btn.hasClass('courier-approve-btn');
    var payload = { courier_payment_id: id, action: isApprove ? 'approve' : 'reject' };

    if (!isApprove) {
        if (!confirm('Reject this courier payment screenshot?')) return;
    } else {
        payload.confirmed_amount = $panel.find('.courier-amount-input').val();
    }

    $panel.find('button, input').prop('disabled', true);
    $.post('courier-payment-review-action-ajax.php', payload)
        .done(function (data) {
            if (data.success) {
                var shot = (currentCourierData.shots || []).find(function (s) { return parseInt(s.id, 10) === id; });
                if (shot) {
                    shot.status = isApprove ? 'accepted' : 'rejected';
                    if (isApprove) shot.detected_amount = parseFloat(payload.confirmed_amount);
                }
                if (currentCourierButton) currentCourierButton.attr('data-courier', JSON.stringify(currentCourierData));
                updateCourierSubtitle();
                renderCourierModal();
                // The trigger button's own summary badge (pending/verified/short)
                // only fully re-derives on a fresh page load — reload once the
                // modal is closed so the table row reflects the new status too.
                $('#courierProofViewModal').one('hidden.bs.modal', function () { window.location.reload(); });
            } else {
                alert(data.message || 'Action failed.');
                $panel.find('button, input').prop('disabled', false);
            }
        })
        .fail(function () {
            alert('Could not reach the server.');
            $panel.find('button, input').prop('disabled', false);
        });
});

$(document).on('click', '.proof-view-trigger', function () {
    currentProofButton = $(this);
    currentProofScreenshots = currentProofButton.data('screenshots') || [];

    $('#proofViewModalLabel').html(
        '<i class="material-icons-outlined" style="font-size:19px;vertical-align:middle;margin-right:6px;color:#667eea;">receipt_long</i>' +
        $('<span>').text(currentProofButton.data('partner')).html()
    );
    updateProofSubtitle();
    renderProofModal();
    $('#proofViewModal').modal('show');
});

$(document).on('click', '.proof-approve-btn, .proof-reject-btn', function () {
    var $btn = $(this);
    var $row = $btn.closest('[data-screenshot-id]');
    var screenshotId = parseInt($row.data('screenshot-id'), 10);
    var isApprove = $btn.hasClass('proof-approve-btn');
    var payload = {
        screenshot_id: screenshotId,
        action: isApprove ? 'approve' : 'reject'
    };
    if (isApprove) {
        payload.confirmed_amount = $row.find('.proof-amount-input').val();
        payload.confirmed_reference = $row.find('.proof-ref-input').val();
    }
    $row.find('button').prop('disabled', true);

    $.post('tp-po-screenshot-review-action-ajax.php', payload)
        .done(function (data) {
            if (!data.success) {
                alert(data.message || 'Action failed.');
                $row.find('button').prop('disabled', false);
                return;
            }
            var screenshot = currentProofScreenshots.find(function (s) { return parseInt(s.id, 10) === screenshotId; });
            if (screenshot) {
                screenshot.status = isApprove ? 'accepted' : 'rejected';
                if (isApprove) {
                    screenshot.detected_amount = parseFloat(payload.confirmed_amount);
                    screenshot.reference_number = payload.confirmed_reference;
                    screenshot.rejection_reason = null;
                }
            }
            renderProofModal();
            updateProofButton();
            updateProofSubtitle();
        })
        .fail(function () {
            alert('Could not reach the server. Please try again.');
            $row.find('button').prop('disabled', false);
        });
});

$(document).on('click', '.add-advance-toggle-btn', function () {
    $(this).hide().siblings('.advance-form').show();
});

$(document).on('click', '.advance-save-btn', function () {
    var $btn = $(this);
    var $row = $btn.closest('[data-screenshot-id]');
    var screenshotId = parseInt($row.data('screenshot-id'), 10);
    var companyId = $row.find('.advance-company-select').val();

    if (!companyId) { alert('Please select a company profile.'); return; }

    var payload = {
        csrf_token: CSRF_TOKEN,
        screenshot_id: screenshotId,
        company_id: companyId,
        amount: $row.find('.advance-amount-input').val(),
        reference_number: $row.find('.advance-ref-input').val(),
        payment_mode: $row.find('.advance-mode-select').val(),
        payment_date: $row.find('.advance-date-input').val()
    };
    $row.find('button, select, input').prop('disabled', true);

    $.post('tp-screenshot-to-advance-payment.php', payload)
        .done(function (data) {
            if (!data.success) {
                alert(data.message || 'Could not add this as a payment entry.');
                $row.find('button, select, input').prop('disabled', false);
                return;
            }
            var screenshot = currentProofScreenshots.find(function (s) { return parseInt(s.id, 10) === screenshotId; });
            if (screenshot) screenshot.advance_payment_id = data.advance_payment_id;
            if (currentProofButton) currentProofButton.attr('data-screenshots', JSON.stringify(currentProofScreenshots));
            renderProofModal();

            // Land the reviewer directly on the new advance payment entry
            // instead of leaving them to search the full list for it.
            var tpDbId = currentProofButton ? currentProofButton.data('tp-db-id') : '';
            alert('Added to TP advance payments. Taking you to the entry now…');
            window.location.href = 'manage-tp-advance-payments.php?highlight=' + encodeURIComponent(data.advance_payment_id)
                + (tpDbId ? '&tp_id=' + encodeURIComponent(tpDbId) : '');
        })
        .fail(function () {
            alert('Could not reach the server. Please try again.');
            $row.find('button, select, input').prop('disabled', false);
        });
});
</script>
</body>
</html>

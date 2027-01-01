<?php
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "tp", (int)$Login_user_IDvl, "purchase_order_manage", "view");
include("config.php");
require_once __DIR__ . '/../shared/TpProductType.php';
error_reporting(0);

date_default_timezone_set("Asia/Kolkata");
$today     = date("Y-m-d");
$from_date = $_REQUEST['frdate'] ?? date("Y-m-d", strtotime("-6 days"));
$to_date   = $_REQUEST['todate'] ?? $today;

$statusFilter = $_REQUEST['status_filter'] ?? 'all';
// 'courier_rejected' isn't a real tp_purchase_orders.status value — it's
// derived from the linked courier payment's latest status (computed below,
// once courier_needs_retry exists per order) — so it needs its own filter
// pass after that, not the SQL-level status match every other option uses.
$allowedStatusFilters = ['all', 'waiting', 'completed', 'cancelled', 'courier_rejected'];
if (!in_array($statusFilter, $allowedStatusFilters, true)) $statusFilter = 'all';
// A courier-rejected order is always still 'waiting' at the order-status
// level (rejection only ever happens before the order is fulfilled) — reuse
// that SQL-level scope so the query stays a normal single-status match.
$sqlStatusFilter = $statusFilter === 'courier_rejected' ? 'waiting' : $statusFilter;

$productFilter = $_REQUEST['product_filter'] ?? 'all';
$allowedProductFilters = ['all', 'napkin', 'diaper'];
if (!in_array($productFilter, $allowedProductFilters, true)) $productFilter = 'all';

// Computes the same subtotal/discount/payment-status breakdown that used to
// live only on the separate "Purchased Bill Copy" page — merged in here so
// there's one page for both purchase-order requests and their resulting
// bills, instead of two.
function tpBillInfo($db_conn, array $invRow): array {
    $courier = (float)($invRow['courier_charges'] ?? 0);
    $discount = (float)($invRow['discount_amount'] ?? 0);
    $totalAmount = (float)$invRow['total_amount'];
    $netAmount = round($totalAmount - $courier, 2);

    $stmt = $db_conn->prepare("SELECT COALESCE(SUM(deducted_amount),0) AS paid FROM tp_invoice_advance_log WHERE tp_invoice_id=?");
    $stmt->bind_param('i', $invRow['id']);
    $stmt->execute();
    $paid = (float)($stmt->get_result()->fetch_assoc()['paid'] ?? 0);
    $stmt->close();

    if ($paid <= 0) {
        $paymentStatus = 'not_paid';
    } elseif ($netAmount > 0 && ($paid + 0.01) >= $netAmount) {
        $paymentStatus = 'fully_paid';
    } else {
        $paymentStatus = 'partially_paid';
    }

    return [
        'subtotal' => $netAmount,
        'discount' => $discount,
        'payment_status' => $paymentStatus,
        'invoice_number' => $invRow['invoice_number'],
        'total' => $totalAmount,
    ];
}

function tpInvoiceItemLines($db_conn, int $invoiceId): array {
    $stmt = $db_conn->prepare(
        "SELECT ii.quantity, ii.rate, ii.amount, p.productName
         FROM tp_invoice_items ii LEFT JOIN products p ON p.id = ii.product_id
         WHERE ii.tp_invoice_id = ? ORDER BY ii.id ASC"
    );
    $stmt->bind_param('i', $invoiceId);
    $stmt->execute();
    $lines = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $lines[] = ['product' => $r['productName'], 'qty' => (int)$r['quantity'], 'price' => (float)$r['rate'], 'amount' => (float)$r['amount']];
    }
    $stmt->close();
    return $lines;
}

// 1) Purchase-order requests (the original "waiting → completed/cancelled"
// list). For ones still waiting/cancelled, the PO's own requested items are
// the only record. For completed ones, items/total get replaced below with
// the actual invoice — the company may have adjusted qty/price when billing.
$stmt = mysqli_prepare($db_conn,
    "SELECT o.id, o.order_date, o.status, o.tp_invoice_id, o.cancel_reason, o.approver_type, o.approver_ss_id, o.product_type,
            ss.name AS approver_ss_name,
            i.product_id, i.qty, i.price, i.amount, p.productName
     FROM tp_purchase_orders o
     LEFT JOIN tp_purchase_order_items i ON i.po_id = o.id
     LEFT JOIN products p ON p.id = i.product_id
     LEFT JOIN super_stockiest ss ON ss.id = o.approver_ss_id
     WHERE o.territory_partner_id=? AND o.order_date BETWEEN ? AND ?"
    . ($sqlStatusFilter !== 'all' ? " AND o.status = ?" : '')
    . "\n     ORDER BY o.order_date DESC, o.id DESC, i.id ASC"
);
if ($sqlStatusFilter !== 'all') {
    mysqli_stmt_bind_param($stmt, "isss", $Login_user_IDvl, $from_date, $to_date, $sqlStatusFilter);
} else {
    mysqli_stmt_bind_param($stmt, "iss", $Login_user_IDvl, $from_date, $to_date);
}
mysqli_stmt_execute($stmt);
$rows = mysqli_stmt_get_result($stmt)->fetch_all(MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

$orders = [];
foreach ($rows as $r) {
    $key = 'po_' . $r['id'];
    if (!isset($orders[$key])) {
        $orders[$key] = [
            'kind'          => 'po',
            'po_id'         => (int)$r['id'],
            'display_date'  => $r['order_date'],
            'status'        => $r['status'],
            'tp_invoice_id' => $r['tp_invoice_id'],
            'cancel_reason' => $r['cancel_reason'],
            'approver_label' => $r['approver_type'] === 'ss' ? ($r['approver_ss_name'] ?? 'Super Stockist') : 'Company',
            'product_type'  => $r['product_type'] ?? 'napkin',
            'lines'         => [],
            'total'         => 0,
            'bill'          => null,
        ];
    }
    if ($r['product_id']) {
        $orders[$key]['lines'][] = ['product' => $r['productName'], 'qty' => (int)$r['qty'], 'price' => (float)$r['price'], 'amount' => (float)$r['amount']];
        $orders[$key]['total'] += (float)$r['amount'];
    }
}

// 2) Attach real bill info (and swap in the actual billed items) for every
// completed PO-linked order.
$invIds = array_values(array_unique(array_filter(array_column($orders, 'tp_invoice_id'))));
$invNumbers = [];
if (!empty($invIds)) {
    $placeholders = implode(',', array_fill(0, count($invIds), '?'));
    $types = str_repeat('i', count($invIds));
    $stmtI = $db_conn->prepare("SELECT * FROM tp_invoices WHERE id IN ($placeholders)");
    $stmtI->bind_param($types, ...$invIds);
    $stmtI->execute();
    $invRows = $stmtI->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtI->close();

    $invById = [];
    foreach ($invRows as $ir) { $invById[$ir['id']] = $ir; $invNumbers[$ir['id']] = $ir['invoice_number']; }

    // Once a PO is actually invoiced, "who approved the request" (approver_type
    // at submission time) is no longer the useful answer — the TP wants to
    // know who the stock actually moved FROM. That's the invoice's own
    // source_cp_id (a real Channel Partner) or, failing that, whether Company
    // or a Super Stockist created the bill (created_by_user_type).
    $cpIds = array_values(array_unique(array_filter(array_map(fn($ir) => (int)($ir['source_cp_id'] ?? 0), $invRows))));
    $cpNameById = [];
    if (!empty($cpIds)) {
        $cpPh = implode(',', array_fill(0, count($cpIds), '?'));
        $cpTypes = str_repeat('i', count($cpIds));
        $cpStmt2 = $db_conn->prepare("SELECT id, name FROM channel_partners WHERE id IN ($cpPh)");
        $cpStmt2->bind_param($cpTypes, ...$cpIds);
        $cpStmt2->execute();
        foreach ($cpStmt2->get_result()->fetch_all(MYSQLI_ASSOC) as $cr) {
            $cpNameById[(int)$cr['id']] = $cr['name'];
        }
        $cpStmt2->close();
    }

    foreach ($orders as $key => $o) {
        if ($o['tp_invoice_id'] && isset($invById[$o['tp_invoice_id']])) {
            $orders[$key]['bill'] = tpBillInfo($db_conn, $invById[$o['tp_invoice_id']]);
            $orders[$key]['lines'] = tpInvoiceItemLines($db_conn, (int)$o['tp_invoice_id']);
            $orders[$key]['total'] = $orders[$key]['bill']['total'];

            $invRow = $invById[$o['tp_invoice_id']];
            $fulfillCpId = (int)($invRow['source_cp_id'] ?? 0);
            if ($fulfillCpId > 0 && isset($cpNameById[$fulfillCpId])) {
                $orders[$key]['approver_label'] = $cpNameById[$fulfillCpId] . ' (CP)';
            } elseif (($invRow['created_by_user_type'] ?? '') === 'super_stockiest') {
                $orders[$key]['approver_label'] = 'Super Stockist';
            } else {
                $orders[$key]['approver_label'] = 'Company';
            }
        }
    }
}

// 3) Invoices the company created directly, with no originating purchase
// order — these used to only be visible on "Purchased Bill Copy". Only
// relevant when the status filter isn't narrowed to waiting/cancelled.
if ($statusFilter === 'all' || $statusFilter === 'completed') {
    $stmtD = mysqli_prepare($db_conn,
        "SELECT * FROM tp_invoices
         WHERE territory_partner_id = ? AND invoice_date BETWEEN ? AND ?
           AND id NOT IN (SELECT tp_invoice_id FROM tp_purchase_orders WHERE tp_invoice_id IS NOT NULL)
         ORDER BY invoice_date DESC, id DESC"
    );
    mysqli_stmt_bind_param($stmtD, "iss", $Login_user_IDvl, $from_date, $to_date);
    mysqli_stmt_execute($stmtD);
    $directInvoices = mysqli_stmt_get_result($stmtD)->fetch_all(MYSQLI_ASSOC);
    mysqli_stmt_close($stmtD);

    // Resolve any real Channel Partner these direct invoices actually drew
    // stock from, same as the PO-linked branch above.
    $directCpIds = array_values(array_unique(array_filter(array_map(fn($inv) => (int)($inv['source_cp_id'] ?? 0), $directInvoices))));
    $directCpNameById = [];
    if (!empty($directCpIds)) {
        $dcpPh = implode(',', array_fill(0, count($directCpIds), '?'));
        $dcpTypes = str_repeat('i', count($directCpIds));
        $dcpStmt = $db_conn->prepare("SELECT id, name FROM channel_partners WHERE id IN ($dcpPh)");
        $dcpStmt->bind_param($dcpTypes, ...$directCpIds);
        $dcpStmt->execute();
        foreach ($dcpStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $cr) {
            $directCpNameById[(int)$cr['id']] = $cr['name'];
        }
        $dcpStmt->close();
    }

    foreach ($directInvoices as $inv) {
        $key = 'inv_' . $inv['id'];
        $directFulfillCpId = (int)($inv['source_cp_id'] ?? 0);
        if ($directFulfillCpId > 0 && isset($directCpNameById[$directFulfillCpId])) {
            $directApproverLabel = $directCpNameById[$directFulfillCpId] . ' (CP)';
        } elseif (($inv['created_by_user_type'] ?? '') === 'super_stockiest') {
            $directApproverLabel = 'Super Stockist';
        } else {
            $directApproverLabel = 'Company';
        }
        $orders[$key] = [
            'kind'          => 'invoice',
            'po_id'         => null,
            'display_date'  => $inv['invoice_date'],
            'status'        => 'completed',
            'tp_invoice_id' => $inv['id'],
            'cancel_reason' => null,
            // Direct invoices (no originating PO) are created either by
            // Company, a CP-sourced Company bill, or (for TPs assigned to an
            // SS) by that SS directly from their own stock
            // (super-stockist/tp-invoice-action.php) — labeled by who the
            // stock actually moved from, same convention as the PO branch.
            'approver_label' => $directApproverLabel,
            // No originating PO to carry a type from — Phase 2 adds
            // product_type directly to tp_invoices; until then this is left
            // null (badge omitted) rather than guessed from line items here.
            'product_type'  => $inv['product_type'] ?? null,
            'lines'         => tpInvoiceItemLines($db_conn, (int)$inv['id']),
            'total'         => (float)$inv['total_amount'],
            'bill'          => tpBillInfo($db_conn, $inv),
        ];
        $invNumbers[$inv['id']] = $inv['invoice_number'];
    }
}

// Shipment-tracking details the Track login has entered for these invoices
// (courier name/AWB number) — only show the "Track Your Order" button where
// one actually exists with a real tracking/AWB number to look up.
$trackingByInvoice = [];
if (!empty($invNumbers)) {
    $trkIds = array_keys($invNumbers);
    $trkPh = implode(',', array_fill(0, count($trkIds), '?'));
    $trkTypes = str_repeat('i', count($trkIds));
    $trkStmt = $db_conn->query("SHOW TABLES LIKE 'tp_invoice_tracking'");
    if ($trkStmt && $trkStmt->num_rows > 0) {
        $trkStmt2 = $db_conn->prepare("SELECT tp_invoice_id, courier_name, tracking_number, expected_delivery_date FROM tp_invoice_tracking WHERE tp_invoice_id IN ($trkPh)");
        $trkStmt2->bind_param($trkTypes, ...$trkIds);
        $trkStmt2->execute();
        foreach ($trkStmt2->get_result()->fetch_all(MYSQLI_ASSOC) as $tr) {
            if (trim((string)$tr['tracking_number']) !== '') {
                $trackingByInvoice[(int)$tr['tp_invoice_id']] = $tr;
            }
        }
        $trkStmt2->close();
    }
}

// Courier payment retry — a waiting order whose most recent linked courier
// payment attempt was rejected has no way forward otherwise (the order is
// already submitted; pay-courier-payment.php's normal pre-submission flow
// needs a session cart draft that no longer exists). "Most recent" matters:
// an order can carry an earlier rejected attempt followed by a newer
// pending/accepted retry, which must NOT still show the retry button.
require_once __DIR__ . '/../shared/TpCourierPayment.php';
tpEnsureCourierPaymentTables($db_conn);
$waitingPoIds = array_values(array_filter(array_map(
    fn($o) => ($o['kind'] === 'po' && $o['status'] === 'waiting') ? $o['po_id'] : null,
    $orders
)));
if (!empty($waitingPoIds)) {
    $placeholders = implode(',', array_fill(0, count($waitingPoIds), '?'));
    $types = str_repeat('i', count($waitingPoIds));
    $cpStmt = $db_conn->prepare(
        "SELECT c1.po_id, c1.status FROM tp_courier_payments c1
         INNER JOIN (SELECT po_id, MAX(id) AS max_id FROM tp_courier_payments WHERE po_id IN ($placeholders) GROUP BY po_id) c2
           ON c2.po_id = c1.po_id AND c2.max_id = c1.id"
    );
    $cpStmt->bind_param($types, ...$waitingPoIds);
    $cpStmt->execute();
    $latestCourierStatusByPoId = [];
    foreach ($cpStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $cr) {
        $latestCourierStatusByPoId[(int)$cr['po_id']] = $cr['status'];
    }
    $cpStmt->close();

    foreach ($orders as $key => $o) {
        if ($o['kind'] === 'po' && $o['status'] === 'waiting') {
            $orders[$key]['courier_needs_retry'] = ($latestCourierStatusByPoId[$o['po_id']] ?? null) === 'rejected';
        }
    }
}

// The one filter option that isn't a real order-status match — narrows down
// to just the orders courier_needs_retry flagged above, after the SQL query
// already scoped everything to 'waiting'.
if ($statusFilter === 'courier_rejected') {
    $orders = array_filter($orders, fn($o) => !empty($o['courier_needs_retry']));
}

// Product filter — applied in PHP (not SQL) since product_type is resolved
// from two different sources above (tp_purchase_orders.product_type for PO
// rows, tp_invoices.product_type for direct invoices, the latter sometimes
// still null for pre-Phase-2 rows) rather than one column the query can match.
if ($productFilter !== 'all') {
    $orders = array_filter($orders, fn($o) => ($o['product_type'] ?? null) === $productFilter);
}

uasort($orders, function ($a, $b) {
    $cmp = strtotime($b['display_date']) <=> strtotime($a['display_date']);
    if ($cmp !== 0) return $cmp;
    return ($b['tp_invoice_id'] ?? $b['po_id']) <=> ($a['tp_invoice_id'] ?? $a['po_id']);
});

$totalOrders     = count($orders);
$totalAmount     = array_sum(array_column($orders, 'total'));
$waitingCount    = count(array_filter($orders, fn($o) => $o['status'] === 'waiting'));
$completedCount  = count(array_filter($orders, fn($o) => $o['status'] === 'completed'));
$cancelledCount  = count(array_filter($orders, fn($o) => $o['status'] === 'cancelled'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>My Purchase Orders : <?php echo $business_name;?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        body { font-family: 'Poppins', sans-serif; }

        .btn-new-order {
            display: inline-flex; align-items: center; gap: 6px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: #fff;
            padding: 8px 18px; border-radius: 8px; font-weight: 600; font-size: 13.5px;
            text-decoration: none; transition: all .2s;
        }
        .btn-new-order:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(102,126,234,.35); color: #fff; }

        .po-stat-card {
            background: #fff; border-radius: 12px; padding: 16px 20px; margin-bottom: 20px;
            box-shadow: 0 1px 3px rgba(0,0,0,.06); border-left: 4px solid;
            display: flex; align-items: center; justify-content: space-between;
        }
        .po-stat-card h3 { font-size: 22px; font-weight: 700; margin: 0; color: #1f2937; }
        .po-stat-card p { margin: 2px 0 0; font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .4px; color: #6b7280; }
        .po-stat-card .material-icons-outlined { font-size: 32px; opacity: .15; }
        .po-stat-card.purple { border-color: #667eea; } .po-stat-card.purple .material-icons-outlined { color: #667eea; }
        .po-stat-card.orange { border-color: #f59e0b; } .po-stat-card.orange .material-icons-outlined { color: #f59e0b; }
        .po-stat-card.amber  { border-color: #f59e0b; } .po-stat-card.amber  .material-icons-outlined { color: #f59e0b; }
        .po-stat-card.green  { border-color: #10b981; } .po-stat-card.green  .material-icons-outlined { color: #10b981; }
        .po-stat-card.red    { border-color: #ef4444; } .po-stat-card.red    .material-icons-outlined { color: #ef4444; }

        .po-filter-card { background: #fff; border-radius: 12px; padding: 18px 20px; margin-bottom: 20px; box-shadow: 0 1px 3px rgba(0,0,0,.06); }
        .po-filter-card .form-label { font-size: 12px; font-weight: 600; color: #6b7280; margin-bottom: 4px; }

        .po-table-card { background: #fff; border-radius: 12px; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,.06); }
        .po-table { width: 100%; margin: 0; }
        .po-table thead th {
            background: #f8fafc; color: #64748b; font-size: 11px; font-weight: 700;
            text-transform: uppercase; letter-spacing: .4px; padding: 12px 16px;
            border-bottom: 2px solid #e5e7eb; white-space: nowrap;
        }
        .po-table tbody td { padding: 13px 16px; vertical-align: middle; font-size: 13.5px; color: #1e293b; border-bottom: 1px solid #f1f5f9; }
        .po-table tbody tr:last-child td { border-bottom: none; }
        .po-table tbody tr:hover { background: #f8fafc; }

        .po-status-pill { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 700; letter-spacing: .3px; text-transform: uppercase; display: inline-block; }
        .po-status-pill.waiting   { background: #fef3c7; color: #92400e; }
        .po-status-pill.completed { background: #d1fae5; color: #065f46; }
        .po-status-pill.cancelled { background: #fee2e2; color: #991b1b; }

        .po-items-trigger {
            border: none; cursor: pointer; background: #667eea; color: #fff;
            font-size: 11px; font-weight: 600; padding: 4px 12px; border-radius: 20px; white-space: nowrap;
        }
        .po-invoice-chip { font-size: 12px; background: #f3f4f6; padding: 3px 9px; border-radius: 5px; color: #667eea; font-weight: 600; text-decoration: none; }

        .po-delete-btn {
            border: none; cursor: pointer; background: #fee2e2; color: #991b1b;
            font-size: 11.5px; font-weight: 600; padding: 5px 12px; border-radius: 7px;
            display: inline-flex; align-items: center; gap: 4px; transition: all .15s;
        }
        .po-delete-btn:hover { background: #fecaca; }

        .po-actions { display: flex; flex-wrap: wrap; gap: 6px; }
        .po-view-btn, .po-print-btn {
            border: none; cursor: pointer; font-size: 11.5px; font-weight: 600;
            padding: 5px 12px; border-radius: 7px; display: inline-flex; align-items: center;
            gap: 4px; transition: all .15s; text-decoration: none; white-space: nowrap;
        }
        .po-view-btn { background: #ede9fe; color: #5b21b6; }
        .po-view-btn:hover { background: #ddd6fe; color: #5b21b6; }
        .po-print-btn { background: #d1fae5; color: #065f46; }
        .po-print-btn:hover { background: #a7f3d0; color: #065f46; }

        .po-empty { text-align: center; padding: 50px 20px; color: #9ca3af; }
        .po-empty .material-icons-outlined { font-size: 40px; display: block; margin: 0 auto 10px; opacity: .4; }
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

                        <div class="row">
                            <div class="col d-flex align-items-center justify-content-between flex-wrap" style="gap:10px;">
                                <div class="page-description">
                                    <h1 style="margin:0;">My Purchase Orders</h1>
                                </div>
                                <?php require_once __DIR__ . '/include/PurchaseOrderBlock.php'; if (!tpPurchaseOrderBlocked()): ?>
                                <a href="add-purchase-order.php" class="btn-new-order">
                                    <i class="material-icons" style="font-size:17px;">add</i> New Purchase Order
                                </a>
                                <?php endif; ?>
                            </div>
                        </div>
                        <br/>

                        <?php
                            $_poJustSubmitted = isset($_SESSION['successMessage']) && $_SESSION['successMessage'] === 'Purchase order submitted successfully.';
                        ?>
                        <?php if (isset($_SESSION['successMessage'])): ?>
                        <div class="alert alert-success"><?=htmlspecialchars($_SESSION['successMessage']); unset($_SESSION['successMessage']);?></div>
                        <?php endif; ?>
                        <?php if ($_poJustSubmitted): ?>
                        <div class="po-eta-banner">
                            <div class="po-eta-banner-track">
                                <span><i class="material-icons-outlined">local_shipping</i> Your purchase order will reach you within 3 to 5 working days.</span>
                            </div>
                        </div>
                        <?php include __DIR__ . '/include/po-eta-banner-style.php'; ?>
                        <?php endif; ?>
                        <?php if (isset($_SESSION['errorMessage'])): ?>
                        <div class="alert alert-danger"><?=htmlspecialchars($_SESSION['errorMessage']); unset($_SESSION['errorMessage']);?></div>
                        <?php endif; ?>

                        <!-- Stats -->
                        <div class="row">
                            <div class="col-lg-3 col-sm-6">
                                <div class="po-stat-card purple">
                                    <div><h3><?=$totalOrders?></h3><p>Total Orders</p></div>
                                    <i class="material-icons-outlined">receipt_long</i>
                                </div>
                            </div>
                            <div class="col-lg-3 col-sm-6">
                                <div class="po-stat-card orange">
                                    <div><h3 style="font-size:18px;">₹<?=number_format($totalAmount, 2)?></h3><p>Total Amount</p></div>
                                    <i class="material-icons-outlined">currency_rupee</i>
                                </div>
                            </div>
                            <div class="col-lg-3 col-sm-6">
                                <div class="po-stat-card amber">
                                    <div><h3><?=$waitingCount?></h3><p>Waiting</p></div>
                                    <i class="material-icons-outlined">hourglass_top</i>
                                </div>
                            </div>
                            <div class="col-lg-3 col-sm-6">
                                <div class="po-stat-card green">
                                    <div><h3><?=$completedCount?></h3><p>Completed</p></div>
                                    <i class="material-icons-outlined">check_circle</i>
                                </div>
                            </div>
                        </div>

                        <!-- Filters -->
                        <div class="po-filter-card">
                            <form method="get" class="row g-2 align-items-end">
                                <div class="col-md-2">
                                    <label class="form-label">From Date</label>
                                    <input type="date" name="frdate" value="<?=htmlspecialchars($from_date)?>" class="form-control">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">To Date</label>
                                    <input type="date" name="todate" value="<?=htmlspecialchars($to_date)?>" class="form-control">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Status</label>
                                    <select name="status_filter" class="form-control">
                                        <option value="all" <?=$statusFilter === 'all' ? 'selected' : ''?>>All</option>
                                        <option value="waiting" <?=$statusFilter === 'waiting' ? 'selected' : ''?>>Waiting</option>
                                        <option value="completed" <?=$statusFilter === 'completed' ? 'selected' : ''?>>Completed</option>
                                        <option value="cancelled" <?=$statusFilter === 'cancelled' ? 'selected' : ''?>>Cancelled<?=$cancelledCount ? ' (' . $cancelledCount . ')' : ''?></option>
                                        <option value="courier_rejected" <?=$statusFilter === 'courier_rejected' ? 'selected' : ''?>>Courier Payment Rejected</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Product</label>
                                    <select name="product_filter" class="form-control">
                                        <option value="all" <?=$productFilter === 'all' ? 'selected' : ''?>>All</option>
                                        <option value="napkin" <?=$productFilter === 'napkin' ? 'selected' : ''?>>Napkin</option>
                                        <option value="diaper" <?=$productFilter === 'diaper' ? 'selected' : ''?>>Diaper</option>
                                    </select>
                                </div>
                                <div class="col-md-4 d-flex gap-2">
                                    <button type="submit" class="btn btn-primary"><i class="material-icons" style="vertical-align:middle;font-size:17px;">filter_list</i> Filter</button>
                                    <a href="manage-purchase-orders.php" class="btn btn-outline-secondary"><i class="material-icons" style="vertical-align:middle;font-size:17px;">refresh</i> Reset</a>
                                </div>
                            </form>
                        </div>

                        <!-- Table -->
                        <div class="po-table-card">
                            <div style="overflow-x:auto;">
                                <table class="po-table">
                                    <thead>
                                        <tr>
                                            <th>Date</th>
                                            <th>Invoice No.</th>
                                            <th>Approver</th>
                                            <th>Type</th>
                                            <th>Products</th>
                                            <th>Total</th>
                                            <th>Status</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($orders)): ?>
                                        <tr><td colspan="8">
                                            <div class="po-empty">
                                                <i class="material-icons-outlined">inbox</i>
                                                No purchase orders in this date range.
                                            </div>
                                        </td></tr>
                                        <?php else: foreach ($orders as $o):
                                            $items_json = htmlspecialchars(json_encode($o['lines'], JSON_UNESCAPED_UNICODE), ENT_QUOTES);
                                            $bill_json  = htmlspecialchars(json_encode($o['bill'], JSON_UNESCAPED_UNICODE), ENT_QUOTES);
                                        ?>
                                        <tr>
                                            <td><?=htmlspecialchars(date("d-m-Y", strtotime($o['display_date'])))?></td>
                                            <td>
                                                <?php if ($o['status'] === 'completed' && $o['tp_invoice_id'] && isset($invNumbers[$o['tp_invoice_id']])): ?>
                                                <a href="purchased-bill-print.php?id=<?=urlencode(base64_encode($o['tp_invoice_id']))?>" target="_blank" title="Open Invoice" class="po-invoice-chip">
                                                    <?=htmlspecialchars($invNumbers[$o['tp_invoice_id']])?>
                                                </a>
                                                <?php if ($o['bill']): ?>
                                                <div class="mt-1">
                                                    <?php if ($o['bill']['payment_status'] === 'fully_paid'): ?>
                                                    <span class="po-status-pill completed" style="font-size:9.5px;">Fully Paid</span>
                                                    <?php elseif ($o['bill']['payment_status'] === 'partially_paid'): ?>
                                                    <span class="po-status-pill waiting" style="font-size:9.5px;">Partially Paid</span>
                                                    <?php else: ?>
                                                    <span class="po-status-pill cancelled" style="font-size:9.5px;">Not Paid</span>
                                                    <?php endif; ?>
                                                </div>
                                                <?php endif; ?>
                                                <?php else: ?>
                                                <span class="text-muted">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><span class="text-muted" style="font-size:12.5px;"><?=htmlspecialchars($o['approver_label'])?></span></td>
                                            <td>
                                                <?php if ($o['product_type']): [$tBg, $tFg] = tpProductTypeBadgeColors($o['product_type']); ?>
                                                <span style="font-size:10.5px;font-weight:700;padding:3px 9px;border-radius:12px;background:<?=$tBg?>;color:<?=$tFg?>;"><?=htmlspecialchars(tpProductTypeLabel($o['product_type']))?></span>
                                                <?php else: ?>
                                                <span class="text-muted" style="font-size:11px;">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <button type="button" class="po-items-trigger items-view-trigger" data-items="<?=$items_json?>" data-bill="<?=$bill_json?>">
                                                    <?=count($o['lines'])?> item<?=count($o['lines']) !== 1 ? 's' : ''?>
                                                </button>
                                            </td>
                                            <td><strong>₹<?=number_format($o['total'], 2)?></strong></td>
                                            <td>
                                                <?php if ($o['status'] === 'completed'): ?>
                                                <span class="po-status-pill completed">Completed</span>
                                                <?php elseif ($o['status'] === 'cancelled'): ?>
                                                <span class="po-status-pill cancelled" <?=$o['cancel_reason'] ? 'title="' . htmlspecialchars($o['cancel_reason'], ENT_QUOTES) . '"' : ''?>>Cancelled</span>
                                                <?php if ($o['cancel_reason']): ?>
                                                <div class="text-muted" style="font-size:11.5px;margin-top:3px;"><?=htmlspecialchars($o['cancel_reason'])?></div>
                                                <?php endif; ?>
                                                <?php else: ?>
                                                <span class="po-status-pill waiting">Waiting</span>
                                                <?php if (!empty($o['courier_needs_retry'])): ?>
                                                <div style="margin-top:4px;">
                                                    <span class="po-status-pill cancelled" style="font-size:9.5px;" title="The company rejected the courier payment screenshot for this order">Courier Payment Rejected</span>
                                                </div>
                                                <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="po-actions">
                                                    <button type="button" class="po-view-btn items-view-trigger" data-items="<?=$items_json?>" data-bill="<?=$bill_json?>" title="View order in detail">
                                                        <i class="material-icons" style="font-size:14px;">visibility</i> View
                                                    </button>
                                                    <?php if ($o['status'] === 'completed' && $o['tp_invoice_id'] && isset($invNumbers[$o['tp_invoice_id']])): ?>
                                                    <a href="purchased-bill-print.php?id=<?=urlencode(base64_encode($o['tp_invoice_id']))?>" target="_blank" class="po-print-btn" title="Print purchased bill copy">
                                                        <i class="material-icons" style="font-size:14px;">print</i> Print
                                                    </a>
                                                    <?php endif; ?>
                                                    <?php if ($o['tp_invoice_id'] && isset($trackingByInvoice[$o['tp_invoice_id']])): $trk = $trackingByInvoice[$o['tp_invoice_id']]; ?>
                                                    <button type="button" class="po-print-btn track-order-trigger" style="background:#eff6ff;color:#1d4ed8;border-color:#bfdbfe;"
                                                        data-invoice-id="<?=(int)$o['tp_invoice_id']?>"
                                                        data-invoice-number="<?=htmlspecialchars($invNumbers[$o['tp_invoice_id']], ENT_QUOTES)?>"
                                                        data-courier="<?=htmlspecialchars($trk['courier_name'] ?: '-', ENT_QUOTES)?>"
                                                        data-tracking-no="<?=htmlspecialchars($trk['tracking_number'], ENT_QUOTES)?>"
                                                        data-expected="<?=htmlspecialchars($trk['expected_delivery_date'] ? date('d-M-Y', strtotime($trk['expected_delivery_date'])) : '-', ENT_QUOTES)?>"
                                                        title="Track your order's live courier status">
                                                        <i class="material-icons" style="font-size:14px;">local_shipping</i> Track Your Order
                                                    </button>
                                                    <?php endif; ?>
                                                    <?php if (!empty($o['courier_needs_retry'])): ?>
                                                    <a href="pay-courier-payment.php?po_id=<?=(int)$o['po_id']?>" class="po-print-btn" style="background:#fffbeb;color:#92400e;border-color:#fde68a;" title="Pay the courier amount again">
                                                        <i class="material-icons" style="font-size:14px;">qr_code_2</i> Pay Courier Amount
                                                    </a>
                                                    <?php endif; ?>
                                                    <?php if ($o['kind'] === 'po' && $o['status'] === 'waiting'): ?>
                                                    <form method="post" action="delete-purchase-order.php" onsubmit="return confirm('Delete this purchase order? This cannot be undone.');">
                                                        <input type="hidden" name="po_id" value="<?=(int)$o['po_id']?>">
                                                        <button type="submit" class="po-delete-btn"><i class="material-icons" style="font-size:14px;">delete</i> Delete</button>
                                                    </form>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php endforeach; endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Order Items Modal -->
    <div class="modal fade" id="itemsViewModal" tabindex="-1" aria-labelledby="itemsViewModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable modal-md">
            <div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;">
                <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                    <h6 class="modal-title" id="itemsViewModalLabel" style="font-weight:700;color:#1f2937;">
                        <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#667eea;">inventory_2</i>
                        Order Items
                    </h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="itemsViewModalBody" style="padding:18px 22px;">
                </div>
                <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Track Your Order Modal -->
    <div class="modal fade" id="trackOrderModal" tabindex="-1" aria-labelledby="trackOrderModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable modal-md">
            <div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;">
                <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                    <h6 class="modal-title" id="trackOrderModalLabel" style="font-weight:700;color:#1f2937;">
                        <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#1d4ed8;">local_shipping</i>
                        Track Your Order — <span id="trackOrderInvoiceNumber"></span>
                    </h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="trackOrderModalBody" style="padding:18px 22px;font-size:13px;">
                </div>
                <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/popper.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script>
    $(document).on('click', '.items-view-trigger', function () {
        var items = $(this).data('items');
        var bill = $(this).data('bill');
        var html = '';
        var grandTotal = 0;

        $('#itemsViewModalLabel').html(
            '<i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#667eea;">' +
            (bill ? 'receipt_long' : 'inventory_2') + '</i>' + (bill ? 'Bill Copy' : 'Order Items')
        );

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

        if (bill) {
            var statusLabel = bill.payment_status === 'fully_paid' ? 'Fully Paid'
                : (bill.payment_status === 'partially_paid' ? 'Partially Paid' : 'Not Paid');
            var statusColor = bill.payment_status === 'fully_paid' ? '#065f46'
                : (bill.payment_status === 'partially_paid' ? '#92400e' : '#991b1b');
            var statusBg = bill.payment_status === 'fully_paid' ? '#d1fae5'
                : (bill.payment_status === 'partially_paid' ? '#fef3c7' : '#fee2e2');

            html = '<div style="background:#f8fafc;border-radius:10px;padding:14px 16px;margin-bottom:16px;font-size:13.5px;">' +
                '<div class="d-flex justify-content-between mb-1"><span style="color:#6b7280;">Sub Total</span><strong>₹' + parseFloat(bill.subtotal).toFixed(2) + '</strong></div>' +
                '<div class="d-flex justify-content-between mb-1"><span style="color:#6b7280;">Discount</span><strong>₹' + parseFloat(bill.discount).toFixed(2) + '</strong></div>' +
                '<div class="d-flex justify-content-between mb-1"><span style="color:#6b7280;">Total</span><strong>₹' + parseFloat(bill.total).toFixed(2) + '</strong></div>' +
                '<div class="d-flex justify-content-between align-items-center"><span style="color:#6b7280;">Payment Status</span>' +
                '<span style="background:' + statusBg + ';color:' + statusColor + ';padding:3px 10px;border-radius:20px;font-size:10.5px;font-weight:700;text-transform:uppercase;">' + statusLabel + '</span></div>' +
                '</div>' + html;
        }

        $('#itemsViewModalBody').html(html || '<div style="color:#9ca3af;">No items.</div>');
        $('#itemsViewModal').modal('show');
    });

    function trkEsc(s) {
        return $('<div>').text(s == null ? '' : String(s)).html();
    }

    // 17Track's own location text sometimes embeds the literal characters
    // "&nbsp;" as plain text (not a real HTML entity) around a "-to-"
    // transfer arrow — clean that up before display, purely cosmetic.
    function trkCleanLocation(s) {
        return s == null ? '' : String(s).replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();
    }

    // 17Track's event timestamps already carry a +05:30 offset (IST) — read
    // the literal date/time digits out of the string instead of handing it
    // to `new Date()`, which would re-interpret it in the browser's own
    // timezone and could shift the displayed time on a non-IST machine.
    function trkFmtTime(iso) {
        if (!iso) return '';
        var m = String(iso).match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/);
        if (!m) return iso;
        var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        var day = m[3], mon = months[parseInt(m[2], 10) - 1], year = m[1];
        var hour = parseInt(m[4], 10), min = m[5];
        var ampm = hour >= 12 ? 'PM' : 'AM';
        var hour12 = hour % 12 || 12;
        return day + '-' + mon + '-' + year + ', ' + hour12 + ':' + min + ' ' + ampm + ' IST';
    }

    // Colour + icon per 17Track status code, for the Amazon/Flipkart-style
    // status pill and timeline dots.
    function trkStatusMeta(status) {
        var map = {
            'Delivered':          { bg: '#dcfce7', text: '#15803d', icon: '✅' },
            'OutForDelivery':     { bg: '#ffedd5', text: '#ea580c', icon: '🚚' },
            'InTransit':          { bg: '#dbeafe', text: '#1d4ed8', icon: '📦' },
            'AvailableForPickup': { bg: '#ede9fe', text: '#7c3aed', icon: '📍' },
            'InfoReceived':       { bg: '#f1f5f9', text: '#475569', icon: '🧾' },
            'NotFound':           { bg: '#f3f4f6', text: '#6b7280', icon: '❓' },
            'Expired':            { bg: '#fef3c7', text: '#b45309', icon: '⏳' },
            'DeliveryFailure':    { bg: '#fee2e2', text: '#dc2626', icon: '⚠️' },
            'Exception':          { bg: '#fee2e2', text: '#dc2626', icon: '⚠️' }
        };
        return map[status] || { bg: '#f1f5f9', text: '#475569', icon: '📦' };
    }

    $(document).on('click', '.track-order-trigger', function () {
        var $btn = $(this);
        var invoiceId = $btn.data('invoice-id');
        $('#trackOrderInvoiceNumber').text($btn.data('invoice-number'));

        var staticHtml = '<div style="background:#f8fafc;border-radius:10px;padding:12px 14px;margin-bottom:14px;">' +
            '<div class="d-flex justify-content-between mb-1"><span style="color:#6b7280;">Courier</span><strong>' + trkEsc($btn.data('courier')) + '</strong></div>' +
            '<div class="d-flex justify-content-between mb-1"><span style="color:#6b7280;">Tracking / AWB No.</span><strong>' + trkEsc($btn.data('tracking-no')) + '</strong></div>' +
            '<div class="d-flex justify-content-between"><span style="color:#6b7280;">Expected Delivery</span><strong>' + trkEsc($btn.data('expected')) + '</strong></div>' +
            '</div>';

        $('#trackOrderModalBody').html(staticHtml + '<div id="trackOrderLiveStatus" style="color:#6b7280;">Checking live status with courier…</div>');
        $('#trackOrderModal').modal('show');

        $.post('track-order-check-ajax.php', { tp_invoice_id: invoiceId })
            .done(function (res) {
                var $out = $('#trackOrderLiveStatus');

                var shipFromHtml = '';
                if (res.ship_from) {
                    var sf = res.ship_from;
                    var sfLine = trkEsc(sf.name);
                    if (sf.district) { sfLine += ' — ' + trkEsc(sf.district) + ' District'; }
                    shipFromHtml = '<div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;padding:10px 12px;margin-bottom:12px;">' +
                        '<span style="color:#15803d;font-size:10.5px;font-weight:700;text-transform:uppercase;">Shipped From</span><br>' +
                        '<strong>' + sfLine + '</strong>' +
                        (sf.address ? '<br><span style="color:#6b7280;font-size:11.5px;">' + trkEsc(sf.address) + '</span>' : '') +
                        '</div>';
                }

                if (!res.success) {
                    $out.html(shipFromHtml + '<span class="text-danger">' + trkEsc(res.message || 'Could not fetch live status right now.') + '</span>');
                    return;
                }
                var meta = trkStatusMeta(res.status);
                var html = shipFromHtml +
                    '<div style="text-align:center;padding:4px 0 6px;">' +
                        '<div style="display:inline-flex;align-items:center;gap:8px;background:' + meta.bg + ';color:' + meta.text + ';padding:8px 20px;border-radius:999px;font-weight:700;font-size:14px;">' +
                            '<span>' + meta.icon + '</span><span>' + trkEsc(res.status_label) + '</span>' +
                        '</div>' +
                        (res.carrier_name ? '<div style="color:#9ca3af;font-size:11.5px;margin-top:6px;">via ' + trkEsc(res.carrier_name) + '</div>' : '') +
                    '</div>';

                // 17Track returns events newest-first; flip to oldest-first
                // (top-to-bottom journey order, current/latest step last at
                // the bottom) per explicit user request.
                var events = (res.events && res.events.length) ? res.events.slice().reverse() : (res.latest_event ? [res.latest_event] : []);
                if (events.length) {
                    html += '<div style="margin-top:14px;padding-top:12px;border-top:1px solid #e9ecef;">';
                    events.forEach(function (ev, idx) {
                        var isLast = idx === events.length - 1;
                        var isCurrent = isLast;
                        var dotColor = isCurrent ? '#16a34a' : '#d1d5db';
                        html += '<div style="position:relative;padding:0 0 ' + (isLast ? '0' : '18px') + ' 22px;margin-left:5px;' +
                                (isLast ? '' : 'border-left:2px solid #e5e7eb;') + '">' +
                            '<span style="position:absolute;left:-6px;top:2px;width:11px;height:11px;border-radius:50%;background:' + dotColor + ';box-shadow:0 0 0 3px #fff;"></span>' +
                            '<div style="' + (isCurrent ? 'font-weight:700;color:#111827;' : 'color:#4b5563;') + 'font-size:13px;line-height:1.4;">' + trkEsc(ev.description) + '</div>' +
                            (ev.location ? '<div style="color:#6b7280;font-size:12px;">' + trkEsc(trkCleanLocation(ev.location)) + '</div>' : '') +
                            (ev.time ? '<div style="color:#9ca3af;font-size:11px;margin-top:1px;">' + trkEsc(trkFmtTime(ev.time)) + '</div>' : '') +
                            '</div>';
                    });
                    html += '</div>';
                }

                // 2026-12-30, user-requested: Customer Care numbers shown at
                // the bottom of every tracking result, regardless of status.
                html += '<div style="margin-top:14px;padding-top:12px;border-top:1px solid #e9ecef;text-align:center;">' +
                    '<div style="color:#6b7280;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;margin-bottom:6px;">Customer Care</div>' +
                    '<div style="font-size:13px;color:#1f2937;">' +
                        '<a href="tel:9790824241" style="color:#1d4ed8;text-decoration:none;font-weight:600;">Deepan: 9790824241</a>' +
                        '&nbsp;&nbsp;|&nbsp;&nbsp;' +
                        '<a href="tel:9843147440" style="color:#1d4ed8;text-decoration:none;font-weight:600;">Rajesh: 9843147440</a>' +
                    '</div>' +
                    '</div>';

                $out.replaceWith(html);
            })
            .fail(function () {
                $('#trackOrderLiveStatus').html('<span class="text-danger">Could not reach the server.</span>');
            });
    });
    </script>
</body>
</html>

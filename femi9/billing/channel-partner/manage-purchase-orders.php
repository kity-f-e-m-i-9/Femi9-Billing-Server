<?php
include("checksession.php");
include("config.php");
require_once __DIR__ . '/../shared/TpProductType.php';
require_once __DIR__ . '/../shared/CpPurchaseOrderBalance.php';
error_reporting(0);

date_default_timezone_set("Asia/Kolkata");
$today     = date("Y-m-d");
$from_date = $_REQUEST['frdate'] ?? date("Y-m-d", strtotime("-6 days"));
$to_date   = $_REQUEST['todate'] ?? $today;

$statusFilter = $_REQUEST['status_filter'] ?? 'all';
$allowedStatusFilters = ['all', 'waiting', 'completed', 'cancelled'];
if (!in_array($statusFilter, $allowedStatusFilters, true)) $statusFilter = 'all';

cpEnsurePurchaseOrderTables($db_conn);

$stmt = mysqli_prepare($db_conn,
    "SELECT o.id, o.order_date, o.status, o.transfer_id, o.cancel_reason, o.product_type, o.cp_invoice_id,
            i.product_id, i.qty, i.price, i.amount, p.productName
     FROM channel_partner_purchase_orders o
     LEFT JOIN channel_partner_purchase_order_items i ON i.po_id = o.id
     LEFT JOIN products p ON p.id = i.product_id
     WHERE o.channel_partner_id=? AND o.order_date BETWEEN ? AND ?"
    . ($statusFilter !== 'all' ? " AND o.status = ?" : '')
    . "\n     ORDER BY o.order_date DESC, o.id DESC, i.id ASC"
);
if ($statusFilter !== 'all') {
    mysqli_stmt_bind_param($stmt, "isss", $Login_user_IDvl, $from_date, $to_date, $statusFilter);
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
            'po_id'         => (int)$r['id'],
            'display_date'  => $r['order_date'],
            'status'        => $r['status'],
            'transfer_id'   => $r['transfer_id'],
            'cancel_reason' => $r['cancel_reason'],
            'product_type'  => $r['product_type'] ?? 'napkin',
            'cp_invoice_id' => $r['cp_invoice_id'],
            'lines'         => [],
            'total'         => 0,
        ];
    }
    if ($r['product_id']) {
        $orders[$key]['lines'][] = ['product' => $r['productName'], 'qty' => (int)$r['qty'], 'price' => (float)$r['price'], 'amount' => (float)$r['amount']];
        $orders[$key]['total'] += (float)$r['amount'];
    }
}
uasort($orders, fn($a, $b) => strtotime($b['display_date']) <=> strtotime($a['display_date']) ?: $b['po_id'] <=> $a['po_id']);

// Shipment-tracking details the Track login has entered for these invoices —
// mirrors territory-partner/manage-purchase-orders.php's trackingByInvoice,
// just against cp_invoice_tracking (see track/include/CpInvoiceTracking.php).
$cpInvNumbers = [];
$trackingByCpInvoice = [];
$cpInvIds = array_values(array_unique(array_filter(array_column($orders, 'cp_invoice_id'))));
if (!empty($cpInvIds)) {
    $cpPh = implode(',', array_fill(0, count($cpInvIds), '?'));
    $cpTypes = str_repeat('i', count($cpInvIds));
    $cpInvStmt = $db_conn->prepare("SELECT id, invoice_number FROM cp_invoices WHERE id IN ($cpPh)");
    $cpInvStmt->bind_param($cpTypes, ...$cpInvIds);
    $cpInvStmt->execute();
    foreach ($cpInvStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $ir) {
        $cpInvNumbers[(int)$ir['id']] = $ir['invoice_number'];
    }
    $cpInvStmt->close();

    $cpTrkStmt = $db_conn->query("SHOW TABLES LIKE 'cp_invoice_tracking'");
    if ($cpTrkStmt && $cpTrkStmt->num_rows > 0) {
        $cpTrkStmt2 = $db_conn->prepare("SELECT cp_invoice_id, courier_name, tracking_number, expected_delivery_date FROM cp_invoice_tracking WHERE cp_invoice_id IN ($cpPh)");
        $cpTrkStmt2->bind_param($cpTypes, ...$cpInvIds);
        $cpTrkStmt2->execute();
        foreach ($cpTrkStmt2->get_result()->fetch_all(MYSQLI_ASSOC) as $tr) {
            if (trim((string)$tr['tracking_number']) !== '') {
                $trackingByCpInvoice[(int)$tr['cp_invoice_id']] = $tr;
            }
        }
        $cpTrkStmt2->close();
    }
}

$totalOrders    = count($orders);
$totalAmount    = array_sum(array_column($orders, 'total'));
$waitingCount   = count(array_filter($orders, fn($o) => $o['status'] === 'waiting'));
$completedCount = count(array_filter($orders, fn($o) => $o['status'] === 'completed'));
$cancelledCount = count(array_filter($orders, fn($o) => $o['status'] === 'cancelled'));
$headroom       = cpAvailableHeadroom($db_conn, (int)$Login_user_IDvl);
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
        .po-stat-card.teal    { border-color: #0d9488; } .po-stat-card.teal    .material-icons-outlined { color: #0d9488; }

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

        .po-delete-btn {
            border: none; cursor: pointer; background: #fee2e2; color: #991b1b;
            font-size: 11.5px; font-weight: 600; padding: 5px 12px; border-radius: 7px;
            display: inline-flex; align-items: center; gap: 4px; transition: all .15s;
        }
        .po-delete-btn:hover { background: #fecaca; }

        .po-actions { display: flex; flex-wrap: wrap; gap: 6px; }
        .po-view-btn {
            border: none; cursor: pointer; font-size: 11.5px; font-weight: 600;
            padding: 5px 12px; border-radius: 7px; display: inline-flex; align-items: center;
            gap: 4px; transition: all .15s; text-decoration: none; white-space: nowrap;
        }
        .po-view-btn { background: #ede9fe; color: #5b21b6; }
        .po-view-btn:hover { background: #ddd6fe; color: #5b21b6; }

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
                                <a href="add-purchase-order.php" class="btn-new-order">
                                    <i class="material-icons" style="font-size:17px;">add</i> New Purchase Order
                                </a>
                            </div>
                        </div>
                        <br/>

                        <?php if (isset($_SESSION['successMessage'])): ?>
                        <div class="alert alert-success"><?=htmlspecialchars($_SESSION['successMessage']); unset($_SESSION['successMessage']);?></div>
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
                        <div class="row">
                            <div class="col-lg-3 col-sm-6">
                                <div class="po-stat-card teal">
                                    <div><h3 style="font-size:18px;">₹<?=number_format($headroom, 2)?></h3><p>Available Headroom</p></div>
                                    <i class="material-icons-outlined">account_balance_wallet</i>
                                </div>
                            </div>
                        </div>

                        <!-- Filters -->
                        <div class="po-filter-card">
                            <form method="get" class="row g-2 align-items-end">
                                <div class="col-md-3">
                                    <label class="form-label">From Date</label>
                                    <input type="date" name="frdate" value="<?=htmlspecialchars($from_date)?>" class="form-control">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">To Date</label>
                                    <input type="date" name="todate" value="<?=htmlspecialchars($to_date)?>" class="form-control">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Status</label>
                                    <select name="status_filter" class="form-control">
                                        <option value="all" <?=$statusFilter === 'all' ? 'selected' : ''?>>All</option>
                                        <option value="waiting" <?=$statusFilter === 'waiting' ? 'selected' : ''?>>Waiting</option>
                                        <option value="completed" <?=$statusFilter === 'completed' ? 'selected' : ''?>>Completed</option>
                                        <option value="cancelled" <?=$statusFilter === 'cancelled' ? 'selected' : ''?>>Cancelled<?=$cancelledCount ? ' (' . $cancelledCount . ')' : ''?></option>
                                    </select>
                                </div>
                                <div class="col-md-3 d-flex gap-2">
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
                                        <tr><td colspan="7">
                                            <div class="po-empty">
                                                <i class="material-icons-outlined">inbox</i>
                                                No purchase orders in this date range.
                                            </div>
                                        </td></tr>
                                        <?php else: foreach ($orders as $o):
                                            $items_json = htmlspecialchars(json_encode($o['lines'], JSON_UNESCAPED_UNICODE), ENT_QUOTES);
                                        ?>
                                        <tr>
                                            <td><?=htmlspecialchars(date("d-m-Y", strtotime($o['display_date'])))?></td>
                                            <td><span class="text-muted" style="font-size:12.5px;">Company</span></td>
                                            <td>
                                                <?php if ($o['product_type']): [$tBg, $tFg] = tpProductTypeBadgeColors($o['product_type']); ?>
                                                <span style="font-size:10.5px;font-weight:700;padding:3px 9px;border-radius:12px;background:<?=$tBg?>;color:<?=$tFg?>;"><?=htmlspecialchars(tpProductTypeLabel($o['product_type']))?></span>
                                                <?php else: ?>
                                                <span class="text-muted" style="font-size:11px;">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <button type="button" class="po-items-trigger items-view-trigger" data-items="<?=$items_json?>">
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
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="po-actions">
                                                    <button type="button" class="po-view-btn items-view-trigger" data-items="<?=$items_json?>" title="View order in detail">
                                                        <i class="material-icons" style="font-size:14px;">visibility</i> View
                                                    </button>
                                                    <?php if ($o['cp_invoice_id'] && isset($trackingByCpInvoice[$o['cp_invoice_id']])): $cpTrk = $trackingByCpInvoice[$o['cp_invoice_id']]; ?>
                                                    <button type="button" class="po-view-btn track-order-trigger" style="background:#eff6ff;color:#1d4ed8;"
                                                        data-invoice-id="<?=(int)$o['cp_invoice_id']?>"
                                                        data-invoice-number="<?=htmlspecialchars($cpInvNumbers[$o['cp_invoice_id']] ?? '', ENT_QUOTES)?>"
                                                        data-courier="<?=htmlspecialchars($cpTrk['courier_name'] ?: '-', ENT_QUOTES)?>"
                                                        data-tracking-no="<?=htmlspecialchars($cpTrk['tracking_number'], ENT_QUOTES)?>"
                                                        data-expected="<?=htmlspecialchars($cpTrk['expected_delivery_date'] ? date('d-M-Y', strtotime($cpTrk['expected_delivery_date'])) : '-', ENT_QUOTES)?>"
                                                        title="Track your order's live courier status">
                                                        <i class="material-icons" style="font-size:14px;">local_shipping</i> Track Your Order
                                                    </button>
                                                    <?php endif; ?>
                                                    <?php if ($o['status'] === 'waiting'): ?>
                                                    <a href="edit-purchase-order.php?po_id=<?=(int)$o['po_id']?>" class="po-view-btn" style="background:#dbeafe;color:#1e40af;" title="Edit this order">
                                                        <i class="material-icons" style="font-size:14px;">edit</i> Edit
                                                    </a>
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
        var html = '';
        var grandTotal = 0;

        $('#itemsViewModalLabel').html(
            '<i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#667eea;">inventory_2</i>Order Items'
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

        $.post('track-order-check-ajax.php', { cp_invoice_id: invoiceId })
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
                // the bottom) to match territory-partner/manage-purchase-orders.php.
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

                // Customer Care numbers shown at the bottom of every tracking
                // result, regardless of status — matches the TP page.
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

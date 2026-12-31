<?php
include("checksession.php");
include("config.php");
require_once __DIR__ . '/include/InvoiceTracking.php';
require_once __DIR__ . '/include/CpInvoiceTracking.php';
require_once __DIR__ . '/../shared/TpProductType.php';
error_reporting(0);

ensureInvoiceTrackingTables($db_conn);
ensureCpInvoiceTrackingTables($db_conn);

date_default_timezone_set("Asia/Kolkata");
$title = "Updated Tracking Details";
$today = date("Y-m-d");
$from_date = $_GET['from_date'] ?? $today;
$to_date   = $_GET['to_date']   ?? $today;
if (strtotime($from_date) > strtotime($to_date)) { [$from_date, $to_date] = [$to_date, $from_date]; }

// Every TP invoice (in range) that already has tracking details — split into
// "In Progress" (last known courier status isn't Delivered yet, including
// never-checked) and "Delivered", using the status cached by
// recordTrackingCheckResult() the last time Check Status / Track Your Order
// ran successfully — NOT a live 17Track call on every page load.
$stmt = $db_conn->prepare("
    SELECT inv.id, inv.invoice_number, inv.product_type, inv.total_amount, inv.invoice_date,
           tp.tp_id AS tp_code, tp.name AS tp_name, tp.assigned_district,
           COALESCE(NULLIF(tp.delivery_pincode, ''), tp.branch_pincode) AS tp_pincode,
           trk.id AS tracking_id, trk.courier_name, trk.carrier_code, trk.carrier_param, trk.tracking_number, trk.expected_delivery_date,
           trk.remarks, trk.updated_by, trk.updated_at, trk.last_status, trk.last_status_label
    FROM tp_invoices inv
    JOIN territory_partners tp ON tp.id = inv.territory_partner_id
    JOIN tp_invoice_tracking trk ON trk.tp_invoice_id = inv.id
    WHERE inv.invoice_date BETWEEN ? AND ?
    ORDER BY trk.updated_at DESC
");
$stmt->bind_param('ss', $from_date, $to_date);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
foreach ($rows as &$r) { $r['entity_type'] = 'tp'; }
unset($r);

// Same two queries, for CP (Channel Partner) invoices — mirrors the TP
// queries above but against cp_invoices/cp_invoice_tracking (see
// CpInvoiceTracking.php); merged into the same three tabs, tagged
// entity_type so each card's Edit/History buttons route to the right table.
$cpStmt = $db_conn->prepare("
    SELECT inv.id, inv.invoice_number, inv.product_type, inv.total_amount, inv.invoice_date,
           cp.cp_id AS tp_code, cp.name AS tp_name, cp.branch_district AS assigned_district,
           COALESCE(NULLIF(cp.delivery_pincode, ''), cp.branch_pincode) AS tp_pincode,
           trk.id AS tracking_id, trk.courier_name, trk.carrier_code, trk.carrier_param, trk.tracking_number, trk.expected_delivery_date,
           trk.remarks, trk.updated_by, trk.updated_at, trk.last_status, trk.last_status_label
    FROM cp_invoices inv
    JOIN channel_partners cp ON cp.id = inv.channel_partner_id
    JOIN cp_invoice_tracking trk ON trk.cp_invoice_id = inv.id
    WHERE inv.invoice_date BETWEEN ? AND ?
    ORDER BY trk.updated_at DESC
");
$cpStmt->bind_param('ss', $from_date, $to_date);
$cpStmt->execute();
$cpRows = $cpStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$cpStmt->close();
foreach ($cpRows as &$r) { $r['entity_type'] = 'cp'; }
unset($r);

$rows = array_merge($rows, $cpRows);

$inProgressRows = [];
$deliveredRows = [];
foreach ($rows as $r) {
    if (($r['last_status'] ?? null) === 'Delivered') { $deliveredRows[] = $r; }
    else { $inProgressRows[] = $r; }
}

// Counterpart list: invoices in range with NO tracking entry at all yet.
$pendingStmt = $db_conn->prepare("
    SELECT inv.id, inv.invoice_number, inv.product_type, inv.total_amount, inv.invoice_date,
           tp.tp_id AS tp_code, tp.name AS tp_name, tp.assigned_district,
           COALESCE(NULLIF(tp.delivery_pincode, ''), tp.branch_pincode) AS tp_pincode
    FROM tp_invoices inv
    JOIN territory_partners tp ON tp.id = inv.territory_partner_id
    LEFT JOIN tp_invoice_tracking trk ON trk.tp_invoice_id = inv.id
    WHERE inv.invoice_date BETWEEN ? AND ? AND trk.id IS NULL
    ORDER BY inv.invoice_date DESC, inv.id DESC
");
$pendingStmt->bind_param('ss', $from_date, $to_date);
$pendingStmt->execute();
$pendingRows = $pendingStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$pendingStmt->close();
foreach ($pendingRows as &$r) { $r['entity_type'] = 'tp'; }
unset($r);

$cpPendingStmt = $db_conn->prepare("
    SELECT inv.id, inv.invoice_number, inv.product_type, inv.total_amount, inv.invoice_date,
           cp.cp_id AS tp_code, cp.name AS tp_name, cp.branch_district AS assigned_district,
           COALESCE(NULLIF(cp.delivery_pincode, ''), cp.branch_pincode) AS tp_pincode
    FROM cp_invoices inv
    JOIN channel_partners cp ON cp.id = inv.channel_partner_id
    LEFT JOIN cp_invoice_tracking trk ON trk.cp_invoice_id = inv.id
    WHERE inv.invoice_date BETWEEN ? AND ? AND trk.id IS NULL
    ORDER BY inv.invoice_date DESC, inv.id DESC
");
$cpPendingStmt->bind_param('ss', $from_date, $to_date);
$cpPendingStmt->execute();
$cpPendingRows = $cpPendingStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$cpPendingStmt->close();
foreach ($cpPendingRows as &$r) { $r['entity_type'] = 'cp'; }
unset($r);

$pendingRows = array_merge($pendingRows, $cpPendingRows);

// tp and cp invoice ids can collide (each table auto-increments from 1), so
// product summaries are kept as two separate id-keyed maps and picked per
// row by entity_type, same as invoice-tracking.php.
$tpInvoiceIds = array_column(array_filter($rows, fn($r) => $r['entity_type'] === 'tp'), 'id');
$tpInvoiceIds = array_merge($tpInvoiceIds, array_column(array_filter($pendingRows, fn($r) => $r['entity_type'] === 'tp'), 'id'));
$cpInvoiceIds = array_column(array_filter($rows, fn($r) => $r['entity_type'] === 'cp'), 'id');
$cpInvoiceIds = array_merge($cpInvoiceIds, array_column(array_filter($pendingRows, fn($r) => $r['entity_type'] === 'cp'), 'id'));
$productSummaries = getInvoiceProductSummaries($db_conn, $tpInvoiceIds);
$cpProductSummaries = getCpInvoiceProductSummaries($db_conn, $cpInvoiceIds);

// Same colour/icon convention as territory-partner/manage-purchase-orders.php's
// trkStatusMeta() JS helper, so the status chip here and the TP's own
// "Track Your Order" badge always agree on what each status looks like.
function trkStatusChipMeta($status) {
    $map = [
        'Delivered'          => ['bg' => '#dcfce7', 'text' => '#15803d', 'icon' => '✅'],
        'OutForDelivery'     => ['bg' => '#ffedd5', 'text' => '#ea580c', 'icon' => '🚚'],
        'InTransit'          => ['bg' => '#dbeafe', 'text' => '#1d4ed8', 'icon' => '📦'],
        'AvailableForPickup' => ['bg' => '#ede9fe', 'text' => '#7c3aed', 'icon' => '📍'],
        'InfoReceived'       => ['bg' => '#f1f5f9', 'text' => '#475569', 'icon' => '🧾'],
        'NotFound'           => ['bg' => '#f3f4f6', 'text' => '#6b7280', 'icon' => '❓'],
        'Expired'            => ['bg' => '#fef3c7', 'text' => '#b45309', 'icon' => '⏳'],
        'DeliveryFailure'    => ['bg' => '#fee2e2', 'text' => '#dc2626', 'icon' => '⚠️'],
        'Exception'          => ['bg' => '#fee2e2', 'text' => '#dc2626', 'icon' => '⚠️'],
    ];
    return $map[$status] ?? ['bg' => '#f3f4f6', 'text' => '#6b7280', 'icon' => '⏳'];
}

// Renders one "already tracked" card — shared between the In Progress and
// Delivered tabs so the markup stays identical, only the data differs.
function trkRenderTrackedCard($r, $productSummaries, $cpProductSummaries) {
    $statusLabel = $r['last_status_label'] ?: 'Not checked yet';
    $meta = trkStatusChipMeta($r['last_status'] ?? null);
    $ps = $r['entity_type'] === 'cp' ? ($cpProductSummaries[$r['id']] ?? null) : ($productSummaries[$r['id']] ?? null);
    ?>
    <div class="trk-card">
        <div class="info">
            <b><?=htmlspecialchars($r['tp_code'])?></b> — <?=htmlspecialchars($r['tp_name'])?>
            <span class="trk-badge" style="background:<?=$r['entity_type'] === 'cp' ? '#dbeafe' : '#f1f5f9'?>;color:<?=$r['entity_type'] === 'cp' ? '#1d4ed8' : '#475569'?>;"><?=$r['entity_type'] === 'cp' ? 'Channel Partner' : 'Territory Partner'?></span>
            <span class="trk-badge <?=htmlspecialchars((string)($r['product_type']), ENT_QUOTES, 'ISO-8859-1', false)?>"><?=htmlspecialchars(tpProductTypeLabel($r['product_type']))?></span>
            <br>
            Invoice: <b><?=htmlspecialchars($r['invoice_number'])?></b>
            — ₹<?=number_format($r['total_amount'], 2)?>
            <br>
            <span class="text-muted" style="font-size:11.5px;">
                <?=date('d-M-Y', strtotime($r['invoice_date']))?>
                <?php if ($r['assigned_district']): ?> · <?=htmlspecialchars($r['assigned_district'])?><?php endif; ?>
            </span>
            <br>
            <span class="trk-status-chip" style="background:<?=$meta['bg']?>;color:<?=$meta['text']?>;"><?=$meta['icon']?> <?=htmlspecialchars($statusLabel)?></span>

            <div class="trk-tracking-box">
                <span class="lbl">Courier</span> <?=htmlspecialchars($r['courier_name'] ?: '—')?>
                &nbsp;·&nbsp;
                <span class="lbl">Tracking No.</span> <?=htmlspecialchars($r['tracking_number'] ?: '—')?>
                &nbsp;·&nbsp;
                <span class="lbl">Expected Delivery</span> <?=$r['expected_delivery_date'] ? date('d-M-Y', strtotime($r['expected_delivery_date'])) : '—'?>
                <?php if ($r['remarks']): ?><br><span class="lbl">Remarks</span> <?=htmlspecialchars($r['remarks'])?><?php endif; ?>
                <br>
                <span class="text-muted" style="font-size:11px;">Last updated by <?=htmlspecialchars($r['updated_by'] ?: '—')?> on <?=date('d-M-Y h:i A', strtotime($r['updated_at']))?></span>
            </div>
        </div>
        <div class="trk-actions">
            <button type="button" class="trk-details-btn" onclick='openProductDetailsModal(<?=htmlspecialchars(json_encode($r['invoice_number']), ENT_QUOTES)?>, <?=htmlspecialchars(json_encode($ps), ENT_QUOTES)?>)'>Product Details</button>
            <button type="button" class="trk-edit-btn" onclick="openTrackingModal(<?=(int)$r['id']?>, '<?=htmlspecialchars($r['invoice_number'], ENT_QUOTES)?>', <?=htmlspecialchars(json_encode($r), ENT_QUOTES)?>, '<?=$r['entity_type']?>')">Edit</button>
            <button type="button" class="trk-history-btn" onclick="openHistoryModal(<?=(int)$r['tracking_id']?>, '<?=htmlspecialchars($r['invoice_number'], ENT_QUOTES)?>', '<?=$r['entity_type']?>')">History</button>
        </div>
    </div>
    <?php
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
    <link href="../../assets/plugins/select2/css/select2.min.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .trk-card { background: #fff; border: 1px solid #eef0f2; border-radius: 12px; padding: 16px 18px; margin-bottom: 14px; display: flex; gap: 14px; align-items: flex-start; flex-wrap: wrap; }
        .trk-card .info { flex: 1; min-width: 220px; font-size: 13px; color: #374151; }
        .trk-card .info b { color: #1f2937; }
        .trk-badge { font-size: 10.5px; font-weight: 700; padding: 2px 9px; border-radius: 20px; text-transform: uppercase; }
        .trk-badge.napkin { background: #dcfce7; color: #15803d; }
        .trk-badge.diaper { background: #ede9fe; color: #6d28d9; }
        .trk-tracking-box { background: #f8fafc; border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; font-size: 12.5px; color: #374151; margin-top: 8px; }
        .trk-tracking-box .lbl { color: #9ca3af; font-size: 10.5px; text-transform: uppercase; font-weight: 700; }
        .trk-actions { display: flex; flex-direction: column; gap: 6px; align-self: center; }
        .trk-actions button { border: none; font-weight: 700; font-size: 12px; padding: 7px 16px; border-radius: 8px; cursor: pointer; }
        .trk-edit-btn { background: #667eea; color: #fff; }
        .trk-edit-btn:hover { background: #5a67d8; }
        .trk-history-btn { background: #f3f4f6; color: #374151; }
        .trk-history-btn:hover { background: #e5e7eb; }
        .trk-details-btn { background: #fff; color: #667eea; border: 1px solid #667eea !important; }
        .trk-details-btn:hover { background: #f5f6ff; }
        .trk-update-btn { background: #16a34a; color: #fff; }
        .trk-update-btn:hover { background: #15803d; }
        .trk-tabs { display: flex; gap: 8px; margin-bottom: 16px; flex-wrap: wrap; }
        .trk-tab { background: #fff; border: 1px solid #e5e7eb; color: #6b7280; font-weight: 600; font-size: 13px; padding: 9px 18px; border-radius: 10px; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; }
        .trk-tab .trk-tab-count { background: #f1f5f9; color: #475569; font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 999px; }
        .trk-tab.active { background: #eef2ff; border-color: #667eea; color: #4338ca; }
        .trk-tab.active .trk-tab-count { background: #667eea; color: #fff; }
        .trk-status-chip { display: inline-flex; align-items: center; gap: 5px; font-size: 11px; font-weight: 700; padding: 3px 10px; border-radius: 999px; margin-top: 8px; }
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
                        <h1 style="font-size:26px;font-weight:700;color:#1f2937;margin-bottom:4px;"><?php echo $title;?></h1>
                        <p style="color:#6b7280;font-size:13px;margin-bottom:14px;">TP Invoices that already have tracking details. Edit to update, or view History for past changes.</p>

                        <div class="trk-filter-card" style="background:#fff;border-radius:14px;padding:16px 20px;margin-bottom:14px;box-shadow:0 1px 3px rgba(16,24,40,.06);">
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
                                    <a href="updated-tracking.php" class="btn btn-outline-secondary">Today</a>
                                </div>
                            </form>
                        </div>

                        <div class="trk-tabs">
                            <button type="button" class="trk-tab active" data-tab="pending" onclick="trkShowTab('pending')">Pending Entry <span class="trk-tab-count"><?=count($pendingRows)?></span></button>
                            <button type="button" class="trk-tab" data-tab="inprogress" onclick="trkShowTab('inprogress')">In Progress <span class="trk-tab-count"><?=count($inProgressRows)?></span></button>
                            <button type="button" class="trk-tab" data-tab="delivered" onclick="trkShowTab('delivered')">Delivered <span class="trk-tab-count"><?=count($deliveredRows)?></span></button>
                        </div>

                        <div data-tab-panel="pending">
                            <?php if (empty($pendingRows)): ?>
                            <div class="text-muted" style="font-size:13.5px;">No pending invoices — every invoice in this date range already has tracking details entered.</div>
                            <?php else: foreach ($pendingRows as $r): ?>
                            <div class="trk-card">
                                <div class="info">
                                    <b><?=htmlspecialchars($r['tp_code'])?></b> — <?=htmlspecialchars($r['tp_name'])?>
                                    <span class="trk-badge" style="background:<?=$r['entity_type'] === 'cp' ? '#dbeafe' : '#f1f5f9'?>;color:<?=$r['entity_type'] === 'cp' ? '#1d4ed8' : '#475569'?>;"><?=$r['entity_type'] === 'cp' ? 'Channel Partner' : 'Territory Partner'?></span>
                                    <span class="trk-badge <?=htmlspecialchars((string)($r['product_type']), ENT_QUOTES, 'ISO-8859-1', false)?>"><?=htmlspecialchars(tpProductTypeLabel($r['product_type']))?></span>
                                    <br>
                                    Invoice: <b><?=htmlspecialchars($r['invoice_number'])?></b>
                                    — ₹<?=number_format($r['total_amount'], 2)?>
                                    <br>
                                    <span class="text-muted" style="font-size:11.5px;">
                                        <?=date('d-M-Y', strtotime($r['invoice_date']))?>
                                        <?php if ($r['assigned_district']): ?> · <?=htmlspecialchars($r['assigned_district'])?><?php endif; ?>
                                    </span>
                                </div>
                                <?php $ps = $r['entity_type'] === 'cp' ? ($cpProductSummaries[$r['id']] ?? null) : ($productSummaries[$r['id']] ?? null); ?>
                                <div class="trk-actions">
                                    <button type="button" class="trk-details-btn" onclick='openProductDetailsModal(<?=htmlspecialchars(json_encode($r['invoice_number']), ENT_QUOTES)?>, <?=htmlspecialchars(json_encode($ps), ENT_QUOTES)?>)'>Product Details</button>
                                    <button type="button" class="trk-update-btn" onclick="openPendingTrackingModal(<?=(int)$r['id']?>, '<?=htmlspecialchars($r['invoice_number'], ENT_QUOTES)?>', '<?=htmlspecialchars($r['tp_pincode'] ?? '', ENT_QUOTES)?>', '<?=$r['entity_type']?>')">Update Tracking</button>
                                </div>
                            </div>
                            <?php endforeach; endif; ?>
                        </div>

                        <div data-tab-panel="inprogress" style="display:none;">
                            <?php if (empty($inProgressRows)): ?>
                            <div class="text-muted" style="font-size:13.5px;">No invoices in progress in this date range.</div>
                            <?php else: foreach ($inProgressRows as $r): trkRenderTrackedCard($r, $productSummaries, $cpProductSummaries); endforeach; endif; ?>
                        </div>

                        <div data-tab-panel="delivered" style="display:none;">
                            <?php if (empty($deliveredRows)): ?>
                            <div class="text-muted" style="font-size:13.5px;">No delivered invoices in this date range yet.</div>
                            <?php else: foreach ($deliveredRows as $r): trkRenderTrackedCard($r, $productSummaries, $cpProductSummaries); endforeach; endif; ?>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php include __DIR__ . '/include/tracking-modal.php'; ?>
    <?php include __DIR__ . '/include/product-details-modal.php'; ?>

    <!-- History modal -->
    <div class="modal fade" id="historyModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Tracking History — Invoice <span id="histModalInvoiceNumber"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="histModalBody" style="font-size:13px;">Loading…</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/select2/js/select2.full.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script>
    function trkShowTab(tab) {
        $('[data-tab-panel]').hide();
        $('[data-tab-panel="' + tab + '"]').show();
        $('.trk-tab').removeClass('active');
        $('.trk-tab[data-tab="' + tab + '"]').addClass('active');
    }

    // "Update Tracking" from the Pending Entry tab — a brand-new tracking
    // entry, so every field starts blank except the auto-filled Tag and the
    // TP's own pincode pre-filled into the Postal Code / Extra Param field.
    function openPendingTrackingModal(invoiceId, invoiceNumber, tpPincode, entityType) {
        $('#trkModalInvoiceId').val(invoiceId);
        $('#trkModalEntityType').val(entityType || 'tp');
        $('#trkModalInvoiceNumber').text(invoiceNumber);
        $('#trkModalTag').val(invoiceNumber);
        $('#trkModalCourier').val('');
        $('#trkModalTrackingNo').val('');
        $('#trkModalDeliveryDate').val('');
        $('#trkModalRemarks').val('');
        $('#trkModalCarrierParam').val(tpPincode || '');
        $('#trk17Result').hide().empty();
        // select2 must init (lazy, first-open-only) AFTER the modal is
        // visible — doing it while the modal is still display:none makes
        // select2 compute a zero width at init time, breaking its dropdown
        // permanently (it never re-measures on later opens).
        $('#trackingModal').modal('show');
        trkSetCarrierSelect(null, null);
    }

    function openTrackingModal(invoiceId, invoiceNumber, existing, entityType) {
        $('#trkModalInvoiceId').val(invoiceId);
        $('#trkModalEntityType').val(entityType || 'tp');
        $('#trkModalInvoiceNumber').text(invoiceNumber);
        $('#trkModalTag').val(invoiceNumber);
        existing = existing || {};
        $('#trkModalCourier').val(existing.courier_name || '');
        $('#trkModalTrackingNo').val(existing.tracking_number || '');
        $('#trkModalDeliveryDate').val(existing.expected_delivery_date || '');
        $('#trkModalRemarks').val(existing.remarks || '');
        $('#trkModalCarrierParam').val(existing.carrier_param || existing.tp_pincode || '');
        $('#trk17Result').hide().empty();
        $('#trackingModal').modal('show');
        trkSetCarrierSelect(existing.carrier_code || null, existing.courier_name || null);
    }

    function saveTrackingModal() {
        var entityType = $('#trkModalEntityType').val() || 'tp';
        var data = {
            entity_type: entityType,
            courier_name: $('#trkModalCourier').val(),
            carrier_code: $('#trkModalCarrierCode').val(),
            carrier_param: $('#trkModalCarrierParam').val(),
            tracking_number: $('#trkModalTrackingNo').val(),
            expected_delivery_date: $('#trkModalDeliveryDate').val(),
            remarks: $('#trkModalRemarks').val()
        };
        if (entityType === 'cp') { data.cp_invoice_id = $('#trkModalInvoiceId').val(); }
        else { data.tp_invoice_id = $('#trkModalInvoiceId').val(); }
        if (!data.courier_name && !data.tracking_number) {
            alert('Enter at least a courier name or tracking number.');
            return;
        }
        $.post('invoice-tracking-save-ajax.php', data)
            .done(function (res) {
                if (res.success) { window.location.reload(); }
                else { alert(res.message || 'Save failed.'); }
            })
            .fail(function () { alert('Could not reach the server.'); });
    }

    function openHistoryModal(trackingId, invoiceNumber, entityType) {
        $('#histModalInvoiceNumber').text(invoiceNumber);
        $('#histModalBody').html('Loading…');
        $('#historyModal').modal('show');
        $.get('invoice-tracking-history-ajax.php', { tracking_id: trackingId, entity_type: entityType || 'tp' })
            .done(function (res) {
                if (!res.success) { $('#histModalBody').html('<span class="text-danger">Could not load history.</span>'); return; }
                if (!res.history.length) { $('#histModalBody').html('<span class="text-muted">No changes recorded yet — this is still the original entry.</span>'); return; }
                var html = '<table class="table table-sm"><thead><tr><th>Field</th><th>Old Value</th><th>New Value</th><th>Changed By</th><th>Changed At</th></tr></thead><tbody>';
                res.history.forEach(function (h) {
                    html += '<tr><td>' + h.field_label + '</td><td>' + (h.old_value || '—') + '</td><td>' + (h.new_value || '—') + '</td><td>' + (h.changed_by || '—') + '</td><td>' + h.changed_at + '</td></tr>';
                });
                html += '</tbody></table>';
                $('#histModalBody').html(html);
            })
            .fail(function () { $('#histModalBody').html('<span class="text-danger">Could not reach the server.</span>'); });
    }
    </script>
</body>
</html>

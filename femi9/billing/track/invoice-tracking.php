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
$title = "Today Invoice Tracking Details";
$today = date("Y-m-d");
$from_date = $_GET['from_date'] ?? $today;
$to_date   = $_GET['to_date']   ?? $today;
if (strtotime($from_date) > strtotime($to_date)) { [$from_date, $to_date] = [$to_date, $from_date]; }

// Every TP invoice in range that has NOT been given tracking details yet —
// the moment "Update Tracking" is saved on one, it moves off this list and
// onto updated-tracking.php instead (see saveInvoiceTracking()).
$stmt = $db_conn->prepare("
    SELECT inv.id, inv.invoice_number, inv.product_type, inv.total_amount, inv.invoice_date,
           tp.tp_id AS tp_code, tp.name AS tp_name, tp.assigned_district,
           COALESCE(NULLIF(tp.delivery_pincode, ''), tp.branch_pincode) AS tp_pincode
    FROM tp_invoices inv
    JOIN territory_partners tp ON tp.id = inv.territory_partner_id
    LEFT JOIN tp_invoice_tracking trk ON trk.tp_invoice_id = inv.id
    WHERE inv.invoice_date BETWEEN ? AND ? AND trk.id IS NULL
    ORDER BY inv.invoice_date DESC, inv.id DESC
");
$stmt->bind_param('ss', $from_date, $to_date);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
foreach ($rows as &$r) { $r['entity_type'] = 'tp'; }
unset($r);

$productSummaries = getInvoiceProductSummaries($db_conn, array_column($rows, 'id'));

// Same list, for CP (Channel Partner) invoices — mirrors the TP query above
// but against cp_invoices/cp_invoice_tracking (see CpInvoiceTracking.php);
// shown interleaved below, tagged entity_type so each card's buttons post to
// the right ajax endpoints/table.
$cpStmt = $db_conn->prepare("
    SELECT inv.id, inv.invoice_number, inv.product_type, inv.total_amount, inv.invoice_date,
           cp.cp_id AS tp_code, cp.name AS tp_name, cp.branch_district AS assigned_district,
           COALESCE(NULLIF(cp.delivery_pincode, ''), cp.branch_pincode) AS tp_pincode
    FROM cp_invoices inv
    JOIN channel_partners cp ON cp.id = inv.channel_partner_id
    LEFT JOIN cp_invoice_tracking trk ON trk.cp_invoice_id = inv.id
    WHERE inv.invoice_date BETWEEN ? AND ? AND trk.id IS NULL
    ORDER BY inv.invoice_date DESC, inv.id DESC
");
$cpStmt->bind_param('ss', $from_date, $to_date);
$cpStmt->execute();
$cpRows = $cpStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$cpStmt->close();
foreach ($cpRows as &$r) { $r['entity_type'] = 'cp'; }
unset($r);

$cpProductSummaries = getCpInvoiceProductSummaries($db_conn, array_column($cpRows, 'id'));

$rows = array_merge($rows, $cpRows);
usort($rows, fn($a, $b) => strtotime($b['invoice_date']) <=> strtotime($a['invoice_date']));
// Kept as two separate id-keyed maps, not merged — a TP invoice id and a CP
// invoice id can collide (both auto-increment from 1 in their own tables),
// so each row below picks its summary via its own entity_type instead.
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
        .trk-update-btn { border: none; font-weight: 700; font-size: 12.5px; padding: 8px 18px; border-radius: 8px; cursor: pointer; background: #667eea; color: #fff; align-self: center; }
        .trk-update-btn:hover { background: #5a67d8; }
        .trk-details-btn { border: 1px solid #667eea; font-weight: 700; font-size: 12px; padding: 7px 16px; border-radius: 8px; cursor: pointer; background: #fff; color: #667eea; align-self: center; }
        .trk-details-btn:hover { background: #f5f6ff; }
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
                        <p style="color:#6b7280;font-size:13px;margin-bottom:14px;">TP Invoices that don't have tracking details yet. Once updated, an invoice moves to "Updated Tracking Details".</p>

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
                                    <a href="invoice-tracking.php" class="btn btn-outline-secondary">Today</a>
                                </div>
                            </form>
                        </div>

                        <?php if (empty($rows)): ?>
                        <div class="text-muted" style="font-size:13.5px;">No pending invoices to track in this date range.</div>
                        <?php else: foreach ($rows as $r): ?>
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
                            <?php $ps = ($r['entity_type'] === 'cp' ? ($cpProductSummaries[$r['id']] ?? null) : ($productSummaries[$r['id']] ?? null)); ?>
                            <button type="button" class="trk-details-btn" onclick='openProductDetailsModal(<?=htmlspecialchars(json_encode($r['invoice_number']), ENT_QUOTES)?>, <?=htmlspecialchars(json_encode($ps), ENT_QUOTES)?>)'>Product Details</button>
                            <button type="button" class="trk-update-btn" onclick="openTrackingModal(<?=(int)$r['id']?>, '<?=htmlspecialchars($r['invoice_number'], ENT_QUOTES)?>', '<?=htmlspecialchars($r['tp_pincode'] ?? '', ENT_QUOTES)?>', '<?=$r['entity_type']?>')">Update Tracking</button>
                        </div>
                        <?php endforeach; endif; ?>

                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php include __DIR__ . '/include/tracking-modal.php'; ?>
    <?php include __DIR__ . '/include/product-details-modal.php'; ?>

    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/select2/js/select2.full.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script>
    function openTrackingModal(invoiceId, invoiceNumber, tpPincode, entityType) {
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
    </script>
</body>
</html>

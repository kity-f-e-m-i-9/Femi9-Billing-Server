<?php
// Screen version of export-tp-paid-vs-billed-by-zone.php — user asked
// (2026-12-07) not to auto-download an Excel on click, but to see the
// zone-wise TP Paid/Billed/Balance data on screen first (same filter-card +
// DataTable look as gbc-qualifier.php, per explicit user ask), with an
// Export Excel button that still produces the same workbook (same
// from/to/zone passed through).
declare(strict_types=1);
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
include("config.php");
require_once __DIR__ . '/include/PartnerZones.php';
error_reporting(0);

$from = trim($_GET['from'] ?? '') ?: '2026-06-01';
$to   = trim($_GET['to']   ?? '') ?: '2026-11-30';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $from = '2026-06-01'; }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   { $to   = '2026-11-30'; }
$selectedZoneId = trim($_GET['zone_id'] ?? ''); // '' = All Zones, 'none' = No Zone Assigned, else a numeric zone id

ensurePartnerZonesTables($db_conn);

// 2026-12-26, user-reported perf bug ("5 zone irukkuna 5 times load
// aggudhu"): this used to call getZoneTpIds() once per zone (itself 2-3
// queries) via getAllZonesWithCounts() + the main loop below, PLUS 4 more
// queries per TP found inside it — hundreds of round-trips for a handful of
// zones/TPs. Replaced with exactly 3 queries total, regardless of how many
// zones or TPs exist: one to resolve every TP's zone (getAllTpZoneMap()),
// and one each to SUM paid/balance and billed for every TP in the date
// range in a single GROUP BY pass.
$tpZoneMap = getAllTpZoneMap($db_conn, false);

$paidByTp = [];
$paidStmt = $db_conn->prepare("
    SELECT territory_partner_id, COALESCE(SUM(amount), 0) AS paid, COALESCE(SUM(balance_amount), 0) AS balance
    FROM tp_advance_payments
    WHERE deleted_at IS NULL AND payment_date BETWEEN ? AND ?
    GROUP BY territory_partner_id
");
$paidStmt->bind_param('ss', $from, $to);
$paidStmt->execute();
foreach ($paidStmt->get_result() as $r) {
    $paidByTp[(int)$r['territory_partner_id']] = ['paid' => (float)$r['paid'], 'balance' => (float)$r['balance']];
}
$paidStmt->close();

$billedByTp = [];
$billedStmt = $db_conn->prepare("
    SELECT territory_partner_id, COALESCE(SUM(total_amount), 0) AS billed
    FROM tp_invoices
    WHERE invoice_date BETWEEN ? AND ?
    GROUP BY territory_partner_id
");
$billedStmt->bind_param('ss', $from, $to);
$billedStmt->execute();
foreach ($billedStmt->get_result() as $r) {
    $billedByTp[(int)$r['territory_partner_id']] = (float)$r['billed'];
}
$billedStmt->close();

// Build zones list + counts from the same single zone map instead of a
// separate getAllZonesWithCounts() call (which itself ran getZoneTpIds()
// again, per zone).
$zoneCounts = [];
foreach ($tpZoneMap as $tp) { $zoneCounts[$tp['zone_name']] = ($zoneCounts[$tp['zone_name']] ?? 0) + 1; }
$zones = [];
foreach ($db_conn->query("SELECT id, name FROM partner_zones ORDER BY name ASC") as $z) {
    $zones[] = ['id' => $z['id'], 'name' => $z['name'], 'tp_count' => $zoneCounts[$z['name']] ?? 0];
}

// Full exact dates (not just month names) so the column always reflects
// whatever From/To the user actually picked in the filter above, not a
// fixed "Jun to Nov" label. 2026-12-07, user-requested.
$paidHeaderLabel = ('Paid Amount (' . date('d-M-Y', strtotime($from)) . ' to ' . date('d-M-Y', strtotime($to)) . ')');

// Build one flat row-list, each row tagged with its own zone name, so it can
// render as a single searchable/sortable DataTable (gbc-qualifier.php style)
// instead of per-zone tabs.
$allRows = [];
$zoneOptions = []; // for the Zone filter dropdown: id => label
foreach ($zones as $z) { $zoneOptions[(string)$z['id']] = $z['name']; }
if (in_array('No Zone Assigned', $zoneCounts ? array_keys($zoneCounts) : [], true)) {
    $zoneOptions['none'] = 'No Zone Assigned';
}

foreach ($tpZoneMap as $tpId => $tp) {
    $zoneName = $tp['zone_name'];
    $isUnmapped = ($zoneName === 'No Zone Assigned');
    $matchesFilter = $selectedZoneId === ''
        || ($isUnmapped && $selectedZoneId === 'none')
        || (!$isUnmapped && isset($zoneOptions[$selectedZoneId]) && $zoneOptions[$selectedZoneId] === $zoneName);
    if (!$matchesFilter) { continue; }

    $allRows[] = [
        'name'     => $tp['name'] ?? ('TP #' . $tpId),
        'mobile'   => $tp['mobile'] ?? '',
        'district' => $tp['district'] ?? '',
        'paid'     => $paidByTp[$tpId]['paid'] ?? 0.0,
        'billed'   => $billedByTp[$tpId] ?? 0.0,
        'balance'  => $paidByTp[$tpId]['balance'] ?? 0.0,
        'zone'     => $zoneName,
    ];
}

usort($allRows, fn($a, $b) => strcmp($a['zone'], $b['zone']) ?: strcmp($a['name'], $b['name']));

$exportUrl = 'export-tp-paid-vs-billed-by-zone.php?from=' . urlencode($from) . '&to=' . urlencode($to);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TP Paid vs Billed by Zone | <?php echo $safe_business_name ?? 'Femi9'; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="../../assets/images/neptune.png" />
    <style>
        .tpvz-filter-card { background: linear-gradient(135deg,#667eea 0%,#764ba2 100%); color:#fff; border-radius:10px; padding:18px 20px; margin-bottom:20px; }
        .tpvz-filter-card .form-label { color:#fff; font-weight:500; margin-bottom:5px; }
        .tpvz-filter-card .form-control { background:rgba(255,255,255,0.95); border:none; border-radius:6px; }
        .tpvz-stat { border-radius:10px; padding:16px 18px; text-align:center; }
        .tpvz-stat h4 { margin:0 0 4px; font-weight:700; }
        .tpvz-stat span { font-size:12.5px; color:#555; }
        .tpvz-table-card { background:#fff; border:none; border-radius:12px; box-shadow:0 2px 12px rgba(0,0,0,0.08); padding:18px; }
        .tpvz-table { border-collapse:separate; border-spacing:0; }
        .tpvz-table th, .tpvz-table td { font-size:13px; vertical-align:middle; padding:10px 8px; border-color:#dee2e6; }
        .tpvz-table thead th { background:linear-gradient(135deg,#f8f9fa 0%,#e9ecef 100%); font-weight:600; color:#495057; white-space:nowrap; border-bottom:2px solid #dee2e6; }
        .tpvz-table tbody tr:hover { background-color:rgba(0,123,255,0.05); }
        .tpvz-table td.num { text-align:right; }
        .tpvz-table td.balance-col { background:linear-gradient(135deg,#e8f9ee 0%,#f0fff4 100%); font-weight:600; }
        .tpvz-table tfoot th { background:#e9ecef; font-weight:700; color:#212529; border-top:2px solid #dee2e6; }
        .tpvz-table tfoot th.num { text-align:right; }
        .zone-badge { display:inline-block; font-size:11px; font-weight:700; padding:3px 10px; border-radius:12px; background:#667eea; color:#fff; white-space:nowrap; }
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

                    <div class="row">
                        <div class="col">
                            <div class="page-description">
                                <h1>
                                    <table class="headertble" style="width:100%">
                                        <tr><td>TP Paid vs Billed by Zone</td></tr>
                                    </table>
                                </h1>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-12">
                            <div class="tpvz-filter-card">
                                <form method="GET" action="">
                                    <div class="row g-2 align-items-end">
                                        <div class="col-md-3">
                                            <label class="form-label">From Date</label>
                                            <input type="date" name="from" class="form-control" value="<?php echo htmlspecialchars($from); ?>">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label">To Date</label>
                                            <input type="date" name="to" class="form-control" value="<?php echo htmlspecialchars($to); ?>">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label">Zone</label>
                                            <select name="zone_id" class="form-control">
                                                <option value="">All Zones</option>
                                                <?php foreach ($zoneOptions as $zid => $zname): ?>
                                                <option value="<?php echo htmlspecialchars((string)$zid); ?>" <?php echo $selectedZoneId === (string)$zid ? 'selected' : ''; ?>><?php echo htmlspecialchars($zname); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-auto">
                                            <button type="submit" class="btn btn-light font-weight-bold">
                                                <i class="material-icons" style="vertical-align:middle;font-size:17px;">filter_list</i> Filter
                                            </button>
                                        </div>
                                        <div class="col-auto ms-auto">
                                            <a href="<?php echo htmlspecialchars($exportUrl); ?>" class="btn btn-success font-weight-bold">
                                                <i class="material-icons" style="vertical-align:middle;font-size:17px;">file_download</i> Export Excel
                                            </a>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>

                    <div class="tpvz-table-card">
                        <div style="overflow-x:auto;">
                            <table class="tpvz-table" id="tpvzTable" style="width:100%;">
                                <thead>
                                    <tr>
                                        <th>S.No</th>
                                        <th>Zone</th>
                                        <th>TP Name</th>
                                        <th>Number</th>
                                        <th>District</th>
                                        <th><?php echo htmlspecialchars($paidHeaderLabel); ?></th>
                                        <th>Billed Amount</th>
                                        <th>Balance Amount</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php $__sno = 0; foreach ($allRows as $row): $__sno++; ?>
                                    <tr>
                                        <td><?php echo $__sno; ?></td>
                                        <td><span class="zone-badge"><?php echo htmlspecialchars($row['zone']); ?></span></td>
                                        <td><b><?php echo htmlspecialchars($row['name']); ?></b></td>
                                        <td><?php echo htmlspecialchars($row['mobile']); ?></td>
                                        <td><?php echo htmlspecialchars($row['district']); ?></td>
                                        <td class="num"><?php echo number_format($row['paid'], 2); ?></td>
                                        <td class="num"><?php echo number_format($row['billed'], 2); ?></td>
                                        <td class="num balance-col"><?php echo number_format($row['balance'], 2); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <th colspan="5" style="text-align:right;">Page Total:</th>
                                        <th class="num" id="tpvzFootPaid"></th>
                                        <th class="num" id="tpvzFootBilled"></th>
                                        <th class="num" id="tpvzFootBalance"></th>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>

                </div>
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
<script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
<script>
$(function () {
    $('#tpvzTable').DataTable({
        order: [[1, 'asc'], [2, 'asc']],
        columnDefs: [{ targets: [0], orderable: false }],
        paging: true,
        pageLength: 25,
        lengthMenu: [10, 25, 50, 100],
        info: true,
        searching: true,
        language: { emptyTable: 'No Territory Partners match this filter.' },
        dom: '<"d-flex flex-wrap justify-content-between align-items-center mb-2"lf>rt<"d-flex flex-wrap justify-content-between align-items-center mt-2"ip>',
        footerCallback: function (row, data, start, end, display) {
            var api = this.api();
            var toNum = function (v) {
                if (typeof v !== 'string') { return 0; }
                var n = parseFloat(v.replace(/[^0-9.\-]/g, ''));
                return isNaN(n) ? 0 : n;
            };
            var fmt = function (n) {
                return n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            };
            var colTotal = function (colIdx) {
                return api.column(colIdx, { page: 'current' }).data().reduce(function (a, b) { return a + toNum(b); }, 0);
            };
            $('#tpvzFootPaid').html(fmt(colTotal(5)));
            $('#tpvzFootBilled').html(fmt(colTotal(6)));
            $('#tpvzFootBalance').html(fmt(colTotal(7)));
        }
    });
});
</script>
</body>
</html>

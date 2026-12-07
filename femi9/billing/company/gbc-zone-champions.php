<?php
// GBC Chapter 5 — "Three Special Awards, Zone Wise" leaderboard (per the
// user's own GBC Chapter 5 graphic): for each Recognition Zone, which
// Territory Partner has the highest Femi9 (Napkin) Shop Sales Points, and
// which has the highest Lumi9 (Diaper) Shop Sales Points. User-requested
// 2026-12-07, scope confirmed via AskUserQuestion:
//   - Points formula = the same one territory-partner/reward-points-sls.php
//     and company/include/TpRewardPointsData.php already use for "Sales
//     Points": shop invoice total / 100, gated by rwpoints_enable=1 and
//     sub_total>0 — split per product category (napkin=Femi9, diaper=Lumi9)
//     via a join to products.category, which neither of those two existing
//     files needed (they only compute a combined total).
//   - Winner unit = per Territory Partner (not per DM/Division).
//   - "Brand Awareness Champion" has no data source anywhere in this system
//     (same gap already flagged for the KPI scorecard's Promotional
//     Activities column) — deliberately left out of this report entirely,
//     same convention as that KPI column being dropped rather than faked.
declare(strict_types=1);
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
include("config.php");
require_once __DIR__ . '/include/PartnerZones.php';
require_once __DIR__ . '/../shared/GbcQualifier.php';
error_reporting(0);

$from = validateDate_gbc($_GET['from_date'] ?? null, GBC_PROGRAM_FROM);
$to   = validateDate_gbc($_GET['to_date'] ?? null, GBC_PROGRAM_TO);

ensurePartnerZonesTables($db_conn);
$zones = getAllZonesWithCounts($db_conn);

// One batched query for every active TP's own Femi9/Lumi9 Sales Points over
// the span — avoids an N+1 per-zone/per-TP query loop.
function gbcZonePointsMap(mysqli $db_conn, string $from, string $to): array {
    $map = []; // tp_id => ['femi9_value' => float, 'femi9_pts' => float, 'lumi9_value' => float, 'lumi9_pts' => float]
    $stmt = $db_conn->prepare("
        SELECT ui.from_user_id AS tp_id, p.category AS cat, COALESCE(SUM(uii.total), 0) AS amt
        FROM user_invoice ui
        STRAIGHT_JOIN user_invoice_items uii ON uii.inv_id = ui.inv_id
        STRAIGHT_JOIN products p ON p.id = uii.pr_id
        WHERE ui.from_user_type = 'territory_partner' AND ui.to_user_type = 'shop'
          AND ui.sub_total > 0 AND ui.rwpoints_enable = 1
          AND ui.date BETWEEN ? AND ?
          AND p.category IN ('napkin', 'diaper')
        GROUP BY ui.from_user_id, p.category
    ");
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $tpId = (int)$row['tp_id'];
        if (!isset($map[$tpId])) { $map[$tpId] = ['femi9_value' => 0.0, 'femi9_pts' => 0.0, 'lumi9_value' => 0.0, 'lumi9_pts' => 0.0]; }
        $amt = (float)$row['amt'];
        if ($row['cat'] === 'napkin') { $map[$tpId]['femi9_value'] = $amt; $map[$tpId]['femi9_pts'] = round($amt / 100, 2); }
        if ($row['cat'] === 'diaper') { $map[$tpId]['lumi9_value'] = $amt; $map[$tpId]['lumi9_pts'] = round($amt / 100, 2); }
    }
    $stmt->close();
    return $map;
}

$pointsMap = gbcZonePointsMap($db_conn, $from, $to);

$tpIdsAll = array_keys($pointsMap);
$tpDetails = [];
if (!empty($tpIdsAll)) {
    $idList = implode(',', array_map('intval', $tpIdsAll));
    $res = $db_conn->query("SELECT id, tp_id, name, mobile FROM territory_partners WHERE id IN ($idList)");
    while ($row = $res->fetch_assoc()) { $tpDetails[(int)$row['id']] = $row; }
}

$zoneRows = [];
$seenTpIds = [];
foreach ($zones as $z) {
    $zoneId = (int)$z['id'];
    $tpIds = getZoneTpIds($db_conn, $zoneId, false);
    $members = [];
    foreach ($tpIds as $tpId) {
        $tpId = (int)$tpId;
        $seenTpIds[$tpId] = true;
        if (!isset($pointsMap[$tpId])) { continue; } // no qualifying shop invoices in span
        $tp = $tpDetails[$tpId] ?? null;
        if (!$tp) { continue; }
        $members[] = [
            'tp_id'       => $tpId,
            'code'        => $tp['tp_id'],
            'name'        => $tp['name'],
            'mobile'      => $tp['mobile'],
            'femi9_value' => $pointsMap[$tpId]['femi9_value'],
            'femi9'       => $pointsMap[$tpId]['femi9_pts'],
            'lumi9_value' => $pointsMap[$tpId]['lumi9_value'],
            'lumi9'       => $pointsMap[$tpId]['lumi9_pts'],
        ];
    }
    $femi9Champion = null; $lumi9Champion = null;
    foreach ($members as $m) {
        if ($m['femi9'] > 0 && ($femi9Champion === null || $m['femi9'] > $femi9Champion['femi9'])) { $femi9Champion = $m; }
        if ($m['lumi9'] > 0 && ($lumi9Champion === null || $m['lumi9'] > $lumi9Champion['lumi9'])) { $lumi9Champion = $m; }
    }
    usort($members, fn($a, $b) => ($b['femi9'] + $b['lumi9']) <=> ($a['femi9'] + $a['lumi9']));
    $zoneRows[] = [
        'name' => $z['name'],
        'femi9_champion' => $femi9Champion,
        'lumi9_champion' => $lumi9Champion,
        'members' => $members,
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>GBC Zone Champions | <?php echo $safe_business_name ?? 'Femi9'; ?></title>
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
        .gzc-filter-card { background: linear-gradient(135deg,#667eea 0%,#764ba2 100%); color:#fff; border-radius:10px; padding:18px 20px; margin-bottom:20px; }
        .gzc-filter-card .form-label { color:#fff; font-weight:500; margin-bottom:5px; }
        .gzc-filter-card .form-control { background:rgba(255,255,255,0.95); border:none; border-radius:6px; }
        .gzc-zone-card { background:#fff; border:2px solid #E8D9A0; border-radius:16px; padding:20px; margin-bottom:22px; box-shadow:0 2px 12px rgba(0,0,0,0.06); }
        .gzc-zone-title { font-weight:800; font-size:18px; color:#4A1960; margin-bottom:14px; display:flex; align-items:center; gap:8px; }
        .gzc-champion-row { display:flex; gap:16px; flex-wrap:wrap; margin-bottom:16px; }
        .gzc-champion { flex:1; min-width:260px; border-radius:12px; padding:14px 16px; display:flex; align-items:center; gap:12px; }
        .gzc-champion.femi9 { background:linear-gradient(135deg,#fdf0f6 0%,#fbe4ef 100%); border:1px solid #f3c6dd; }
        .gzc-champion.lumi9 { background:linear-gradient(135deg,#eafaf0 0%,#dff5e8 100%); border:1px solid #bfe9cf; }
        .gzc-champion .medal { width:46px; height:46px; border-radius:50%; background:radial-gradient(circle at 35% 30%,#FFF6D8,#E8C25A 60%,#C79A2E 100%); border:3px solid #B8860B; display:flex; align-items:center; justify-content:center; flex:none; font-size:20px; }
        .gzc-champion .label { font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.4px; color:#777; }
        .gzc-champion .name { font-weight:800; font-size:15px; color:#2b2b2b; }
        .gzc-champion .pts { font-weight:700; color:#b8860b; font-size:13px; }
        .gzc-champion.empty { background:#f7f7f6; color:#999; justify-content:center; font-size:13px; }
        .gzc-table { width:100%; border-collapse:separate; border-spacing:0; font-size:12.5px; }
        .gzc-table th, .gzc-table td { padding:8px 10px; border-bottom:1px solid #eee; }
        .gzc-table th { background:#f7f7f6; font-weight:600; color:#52514e; text-transform:uppercase; font-size:11px; letter-spacing:.3px; }
        .gzc-table td.num { text-align:right; }
        .gzc-rank-1 { background:#fff8e1; }
        .gzc-side-btn { position:fixed; top:50%; transform:translateY(-50%); z-index:1000; width:46px; height:46px; border-radius:50%; border:2px solid #764ba2; background:#fff; color:#764ba2; display:flex; align-items:center; justify-content:center; box-shadow:0 2px 10px rgba(0,0,0,0.15); cursor:pointer; }
        .gzc-side-btn:hover { background:#764ba2; color:#fff; }
        .gzc-side-btn:disabled { opacity:.35; cursor:default; }
        .gzc-side-btn:disabled:hover { background:#fff; color:#764ba2; }
        .gzc-side-left { left:14px; }
        .gzc-side-right { right:14px; }
        .gzc-nav-label-floating { position:fixed; bottom:18px; left:50%; transform:translateX(-50%); z-index:1000; background:#4A1960; color:#FFE9A8; font-weight:700; font-size:13px; padding:8px 20px; border-radius:999px; box-shadow:0 4px 14px rgba(0,0,0,0.25); white-space:nowrap; }
        .gzc-hoverable { cursor:pointer; }
        .gzc-hoverable:hover { background:#fff3cd; }
        .gzc-hoverable small { color:#777; font-weight:600; }
        .gzc-bd-table { width:100%; font-size:13px; border-collapse:collapse; }
        .gzc-bd-table th { text-align:left; padding:8px 8px; font-size:11px; text-transform:uppercase; letter-spacing:.3px; color:#6b7280; border-bottom:2px solid #f3f4f6; }
        .gzc-bd-table td { padding:8px 8px; border-bottom:1px dotted #f3f4f6; }
        .gzc-bd-table td.num, .gzc-bd-table th.num { text-align:right; }
        .gzc-bd-pagination { display:flex; align-items:center; justify-content:flex-end; gap:6px; padding:10px 0 0; }
        .gzc-bd-pagination button { padding:4px 11px; border-radius:6px; border:1px solid #e5e7eb; background:#fff; color:#374151; font-size:12.5px; font-weight:600; cursor:pointer; }
        .gzc-bd-pagination button.active { background:#667eea; border-color:#667eea; color:#fff; }
        .gzc-bd-pagination button:disabled { opacity:.4; cursor:default; }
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
                                        <tr><td>GBC Chapter 5 &mdash; Zone Champions</td></tr>
                                    </table>
                                </h1>
                            </div>
                        </div>
                    </div>
                    <p class="text-muted" style="font-size:12.5px;margin-top:-8px;">
                        Each zone's Femi9 (Napkin) and Lumi9 (Diaper) Retail Sales Champion = the Territory Partner with the highest Shop Sales Points in that zone over the selected span (same Sales Points formula as the TP's own Reward Points page: shop invoice value &divide; 100, reward-points-enabled invoices only). Brand Awareness Champion has no data source in this system yet, so it isn't shown here.
                    </p>

                    <div class="row">
                        <div class="col-12">
                            <div class="gzc-filter-card">
                                <form method="GET" action="">
                                    <div class="row g-2 align-items-end">
                                        <div class="col-md-3">
                                            <label class="form-label">From Date</label>
                                            <input type="date" name="from_date" class="form-control" value="<?php echo htmlspecialchars($from); ?>">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label">To Date</label>
                                            <input type="date" name="to_date" class="form-control" value="<?php echo htmlspecialchars($to); ?>">
                                        </div>
                                        <div class="col-auto">
                                            <button type="submit" class="btn btn-light font-weight-bold">
                                                <i class="material-icons" style="vertical-align:middle;font-size:17px;">filter_list</i> Filter
                                            </button>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>

                    <?php if (empty($zoneRows)): ?>
                    <div class="alert alert-info">No zones found.</div>
                    <?php else: ?>
                    <div id="gzcNavLabel" class="gzc-nav-label-floating"></div>
                    <button type="button" id="gzcPrevBtn" class="gzc-side-btn gzc-side-left"><i class="material-icons">chevron_left</i></button>
                    <button type="button" id="gzcNextBtn" class="gzc-side-btn gzc-side-right"><i class="material-icons">chevron_right</i></button>
                    <?php $__zi = -1; foreach ($zoneRows as $zr): $__zi++; ?>
                    <div class="gzc-zone-card gzc-zone-pane" data-zone-index="<?php echo $__zi; ?>" style="<?php echo $__zi === 0 ? '' : 'display:none;'; ?>">
                        <div class="gzc-zone-title"><i class="material-icons-two-tone">military_tech</i> <?php echo htmlspecialchars($zr['name']); ?></div>
                        <div class="gzc-champion-row">
                            <div class="gzc-champion femi9 <?php echo $zr['femi9_champion'] === null ? 'empty' : ''; ?>">
                                <?php if ($zr['femi9_champion'] !== null): ?>
                                <div class="medal">&#127942;</div>
                                <div>
                                    <div class="label">Femi9 Retail Sales Champion</div>
                                    <div class="name"><?php echo htmlspecialchars($zr['femi9_champion']['name']); ?> <small style="color:#999;">(<?php echo htmlspecialchars($zr['femi9_champion']['code']); ?>)</small></div>
                                    <div class="pts"><?php echo number_format($zr['femi9_champion']['femi9'], 2); ?> Napkin Sales Points</div>
                                </div>
                                <?php else: ?>
                                No qualifying Femi9 (Napkin) sales in this span.
                                <?php endif; ?>
                            </div>
                            <div class="gzc-champion lumi9 <?php echo $zr['lumi9_champion'] === null ? 'empty' : ''; ?>">
                                <?php if ($zr['lumi9_champion'] !== null): ?>
                                <div class="medal">&#127942;</div>
                                <div>
                                    <div class="label">Lumi9 Retail Sales Champion</div>
                                    <div class="name"><?php echo htmlspecialchars($zr['lumi9_champion']['name']); ?> <small style="color:#999;">(<?php echo htmlspecialchars($zr['lumi9_champion']['code']); ?>)</small></div>
                                    <div class="pts"><?php echo number_format($zr['lumi9_champion']['lumi9'], 2); ?> Diaper Sales Points</div>
                                </div>
                                <?php else: ?>
                                No qualifying Lumi9 (Diaper) sales in this span.
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if (!empty($zr['members'])): ?>
                        <div style="overflow-x:auto;">
                        <table class="gzc-table">
                            <thead>
                                <tr><th>#</th><th>TP Name</th><th>TP Code</th><th class="num">Femi9 (Napkin) Points</th><th class="num">Lumi9 (Diaper) Points</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($zr['members'] as $i => $m): ?>
                                <tr class="<?php echo $i === 0 ? 'gzc-rank-1' : ''; ?>">
                                    <td><?php echo $i + 1; ?></td>
                                    <td><?php echo htmlspecialchars($m['name']); ?></td>
                                    <td><?php echo htmlspecialchars($m['code']); ?></td>
                                    <td class="num gzc-hoverable" data-tp-id="<?php echo $m['tp_id']; ?>" data-tp-name="<?php echo htmlspecialchars($m['name'], ENT_QUOTES); ?>" data-category="napkin" data-from="<?php echo htmlspecialchars($from); ?>" data-to="<?php echo htmlspecialchars($to); ?>">
                                        &#8377;<?php echo number_format($m['femi9_value'], 2); ?><br/><small>(<?php echo number_format($m['femi9'], 2); ?> pts)</small>
                                    </td>
                                    <td class="num gzc-hoverable" data-tp-id="<?php echo $m['tp_id']; ?>" data-tp-name="<?php echo htmlspecialchars($m['name'], ENT_QUOTES); ?>" data-category="diaper" data-from="<?php echo htmlspecialchars($from); ?>" data-to="<?php echo htmlspecialchars($to); ?>">
                                        &#8377;<?php echo number_format($m['lumi9_value'], 2); ?><br/><small>(<?php echo number_format($m['lumi9'], 2); ?> pts)</small>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>
                        <?php else: ?>
                        <div class="text-muted" style="font-size:12.5px;">No Territory Partner in this zone has any qualifying shop sales in this span.</div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; endif; ?>

                </div>
            </div>
        </div>
    </div>
</div>

<!-- Shop Invoice Points Breakdown Modal -->
<div class="modal fade" id="gzcBreakdownModal" tabindex="-1" aria-labelledby="gzcBreakdownModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title" id="gzcBreakdownModalLabel" style="font-weight:700;">
                    <i class="material-icons" style="vertical-align:middle;font-size:19px;color:#764ba2;">receipt_long</i>
                    Shop Invoice Points Breakdown
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="gzcBreakdownModalBody" style="min-height:160px;">
            </div>
            <div class="modal-footer">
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
<script>
var GZC_BD_PAGE_SIZE = 10;
var gzcBdInvoices = [];
var gzcBdPage = 1;

function gzcBdRenderPage() {
    var totalPages = Math.max(1, Math.ceil(gzcBdInvoices.length / GZC_BD_PAGE_SIZE));
    if (gzcBdPage > totalPages) { gzcBdPage = totalPages; }
    var start = (gzcBdPage - 1) * GZC_BD_PAGE_SIZE;
    var pageRows = gzcBdInvoices.slice(start, start + GZC_BD_PAGE_SIZE);

    var totalAmount = 0, totalPoints = 0;
    gzcBdInvoices.forEach(function (inv) { totalAmount += parseFloat(inv.amount) || 0; totalPoints += parseFloat(inv.points) || 0; });

    var html = '<table class="gzc-bd-table"><thead><tr>' +
        '<th>S.No</th><th>Shop Name</th><th>Invoice Date</th><th>Invoice Number</th><th class="num">Value</th><th class="num">Points</th>' +
        '</tr></thead><tbody>';
    pageRows.forEach(function (inv, i) {
        var invUrl = 'shop-user-invoice-print?invoiceid=' + btoa(String(inv.inv_id));
        html += '<tr>' +
            '<td>' + (start + i + 1) + '</td>' +
            '<td>' + $('<span>').text(inv.shop_name || '–').html() + '</td>' +
            '<td>' + $('<span>').text(inv.inv_date || '').html() + '</td>' +
            '<td><a href="' + invUrl + '" target="_blank">' + $('<span>').text(inv.inv_number).html() + '</a></td>' +
            '<td class="num">₹' + (parseFloat(inv.amount) || 0).toFixed(2) + '</td>' +
            '<td class="num">' + (parseFloat(inv.points) || 0).toFixed(2) + '</td>' +
            '</tr>';
    });
    html += '</tbody><tfoot><tr>' +
        '<td colspan="4" style="text-align:right;font-weight:700;">Total</td>' +
        '<td class="num" style="font-weight:700;">₹' + totalAmount.toFixed(2) + '</td>' +
        '<td class="num" style="font-weight:700;">' + totalPoints.toFixed(2) + '</td>' +
        '</tr></tfoot></table>';

    if (totalPages > 1) {
        html += '<div class="gzc-bd-pagination">';
        html += '<button type="button" data-page="' + (gzcBdPage - 1) + '" ' + (gzcBdPage === 1 ? 'disabled' : '') + '>Prev</button>';
        for (var p = 1; p <= totalPages; p++) {
            html += '<button type="button" class="' + (p === gzcBdPage ? 'active' : '') + '" data-page="' + p + '">' + p + '</button>';
        }
        html += '<button type="button" data-page="' + (gzcBdPage + 1) + '" ' + (gzcBdPage === totalPages ? 'disabled' : '') + '>Next</button>';
        html += '</div>';
    }

    $('#gzcBreakdownModalBody').html(html);
}

$(document).on('click', '.gzc-bd-pagination button', function () {
    gzcBdPage = parseInt($(this).data('page'), 10);
    gzcBdRenderPage();
});

$(document).on('click', '.gzc-hoverable', function () {
    var tpId    = $(this).data('tp-id');
    var tpName  = $(this).data('tp-name');
    var category = $(this).data('category');
    var from    = $(this).data('from');
    var to      = $(this).data('to');
    var brandLabel = category === 'diaper' ? 'Lumi9 (Diaper)' : 'Femi9 (Napkin)';

    $('#gzcBreakdownModalLabel').html(
        '<i class="material-icons" style="vertical-align:middle;font-size:19px;color:#764ba2;">receipt_long</i> ' +
        brandLabel + ' Shop Invoice Points &mdash; ' + $('<span>').text(tpName).html()
    );
    $('#gzcBreakdownModalBody').html('<div style="text-align:center;padding:30px;color:#9ca3af;">Loading&hellip;</div>');
    $('#gzcBreakdownModal').modal('show');
    gzcBdPage = 1;

    $.get('get-gbc-zone-champion-invoice-breakdown.php', { tp_id: tpId, category: category, from: from, to: to })
        .done(function (data) {
            if (!data.success) {
                $('#gzcBreakdownModalBody').html('<div style="color:#dc2626;padding:20px;">' + (data.message || 'Could not load breakdown.') + '</div>');
                return;
            }
            if (!data.invoices.length) {
                $('#gzcBreakdownModalBody').html('<div style="text-align:center;padding:30px;color:#9ca3af;">No ' + brandLabel + ' shop invoices found for this span.</div>');
                return;
            }
            gzcBdInvoices = data.invoices;
            gzcBdRenderPage();
        })
        .fail(function () {
            $('#gzcBreakdownModalBody').html('<div style="color:#dc2626;padding:20px;">Could not reach the server. Please try again.</div>');
        });
});

(function () {
    var panes = Array.prototype.slice.call(document.querySelectorAll('.gzc-zone-pane'));
    if (!panes.length) { return; }
    var current = 0;
    var prevBtn = document.getElementById('gzcPrevBtn');
    var nextBtn = document.getElementById('gzcNextBtn');
    var label = document.getElementById('gzcNavLabel');

    function show(idx) {
        panes.forEach(function (p, i) { p.style.display = (i === idx) ? '' : 'none'; });
        var titleEl = panes[idx].querySelector('.gzc-zone-title');
        label.textContent = (titleEl ? titleEl.textContent.trim() : '') + ' (' + (idx + 1) + ' of ' + panes.length + ')';
        prevBtn.disabled = (idx === 0);
        nextBtn.disabled = (idx === panes.length - 1);
        window.scrollTo({ top: panes[idx].offsetTop - 20, behavior: 'smooth' });
    }

    prevBtn.addEventListener('click', function () { if (current > 0) { current--; show(current); } });
    nextBtn.addEventListener('click', function () { if (current < panes.length - 1) { current++; show(current); } });

    show(current);
})();
</script>
</body>
</html>

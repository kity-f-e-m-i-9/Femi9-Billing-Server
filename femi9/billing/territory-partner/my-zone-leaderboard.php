<?php
// "Your Zone — Competitor Points" — TP-side mirror of
// company/gbc-zone-champions.php, 2026-12-08 ask ("enakku Your zone Your
// competitor points list nu oru side bar menu vechu kuduthudu, company la
// iruka athey apdiyee vechu kudu" — give the TP their own zone's version of
// the company's Zone Champions page), scoped down per the same message's
// explicit corrections:
//   - Only the logged-in TP's OWN zone is shown — no Previous/Next Zone nav
//     across all 6 zones (that's the company-only view).
//   - No click-to-breakdown invoice drill-down ("intha points ahh click
//     panna invoice number la varrathu antha mathiri tp login la varra
//     koodathu" — clicking a points cell must NOT open the invoice list a
//     TP login can see for every other TP) — plain static numbers only,
//     "just yaaru yaaru evvalavu points" (just who has how many points).
declare(strict_types=1);
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "tp", (int)$Login_user_IDvl, "zone_leaderboard", "view");
include("config.php");
require_once __DIR__ . '/../company/include/PartnerZones.php';
require_once __DIR__ . '/../shared/GbcQualifier.php';
error_reporting(0);

$from = validateDate_gbc($_GET['from_date'] ?? null, GBC_PROGRAM_FROM);
$to   = validateDate_gbc($_GET['to_date'] ?? null, GBC_PROGRAM_TO);

$myTpId = (int)$Login_user_IDvl;

ensurePartnerZonesTables($db_conn);
$zones = getAllZonesWithCounts($db_conn);

// Same batched Sales Points query as company/gbc-zone-champions.php's own
// gbcZonePointsMap() — kept as its own copy (this codebase's established
// per-page convention for this kind of small, page-specific query) rather
// than a shared include, since the two pages' surrounding logic (zone scope,
// no drill-down) genuinely differs.
function gbcMyZonePointsMap(mysqli $db_conn, string $from, string $to): array {
    $map = [];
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
        if (!isset($map[$tpId])) { $map[$tpId] = ['femi9_pts' => 0.0, 'lumi9_pts' => 0.0, 'femi9_amt' => 0.0]; }
        $amt = (float)$row['amt'];
        if ($row['cat'] === 'napkin') { $map[$tpId]['femi9_pts'] = round($amt / 100, 2); $map[$tpId]['femi9_amt'] = $amt; }
        if ($row['cat'] === 'diaper') { $map[$tpId]['lumi9_pts'] = round($amt / 100, 2); }
    }
    $stmt->close();
    return $map;
}

// 2026-12-09 ask: Napkin ranking is by % of each TP's OWN target achieved
// via Napkin shop invoices (target 10,000 / Napkin invoice 5,000 -> 50%;
// target 30,000 / invoice 13,500 -> 45% — highest % is #1), not raw Sales
// Points — same formula added to the TP's own Top 5 Napkin card. Diaper
// ranking is explicitly untouched ("ithu napkin ku mattum thaan").
function gbcMyZoneTargetMap(mysqli $db_conn, array $tpIds, string $from, string $to): array {
    $map = [];
    $idList = implode(',', array_map('intval', $tpIds));
    if ($idList === '') { return $map; }
    $monthsCovered = gbcMonthsCovered($from, $to);
    $res = $db_conn->query("
        SELECT tpl.territory_partner_id AS tp_id, COALESCE(SUM(leaf.target_amount), 0) AS monthly_target
        FROM territory_partner_locations tpl
        JOIN partner_location_nodes leaf ON leaf.id = tpl.location_id
        WHERE tpl.territory_partner_id IN ($idList)
        GROUP BY tpl.territory_partner_id
    ");
    // % of Target must be measured against the TOTAL target for however many
    // months the selected date range spans, not just one month's target —
    // a 4-month filter needs 4x the monthly target, else % comes out wildly
    // inflated (e.g. 1,618% for a 4-month range against a 1-month target).
    while ($row = $res->fetch_assoc()) { $map[(int)$row['tp_id']] = (float)$row['monthly_target'] * $monthsCovered; }
    return $map;
}

$pointsMap = gbcMyZonePointsMap($db_conn, $from, $to);

// Find which zone the logged-in TP belongs to.
$myZoneId = null; $myZoneTpIds = [];
foreach ($zones as $z) {
    $zId = (int)$z['id'];
    $tpIds = getZoneTpIds($db_conn, $zId, false);
    if (in_array($myTpId, $tpIds, true)) { $myZoneId = $zId; $myZoneTpIds = $tpIds; break; }
}

$zoneName = null; $districts = []; $members = []; $femi9Champion = null; $lumi9Champion = null;
if ($myZoneId !== null) {
    foreach ($zones as $z) { if ((int)$z['id'] === $myZoneId) { $zoneName = $z['name']; break; } }
    $districts = getZoneDistrictNames($db_conn, $myZoneId);

    $idList = implode(',', array_map('intval', $myZoneTpIds));
    $tpDetails = [];
    if ($idList !== '') {
        $res = $db_conn->query("SELECT id, tp_id, name FROM territory_partners WHERE id IN ($idList)");
        while ($row = $res->fetch_assoc()) { $tpDetails[(int)$row['id']] = $row; }
    }

    $targetMap = gbcMyZoneTargetMap($db_conn, $myZoneTpIds, $from, $to);

    foreach ($myZoneTpIds as $tpId) {
        $tpId = (int)$tpId;
        if (!isset($pointsMap[$tpId])) { continue; }
        $tp = $tpDetails[$tpId] ?? null;
        if (!$tp) { continue; }
        $tgt = $targetMap[$tpId] ?? 0.0;
        $femi9Amt = $pointsMap[$tpId]['femi9_amt'] ?? 0.0;
        $members[] = [
            'tp_id'      => $tpId,
            'code'       => $tp['tp_id'],
            'name'       => $tp['name'],
            'femi9'      => $pointsMap[$tpId]['femi9_pts'],
            'femi9_amt'  => $femi9Amt,
            'femi9_pct'  => ($tgt > 0) ? round($femi9Amt / $tgt * 100, 2) : null,
            'target'     => $tgt,
            'lumi9'      => $pointsMap[$tpId]['lumi9_pts'],
            'is_me'      => $tpId === $myTpId,
        ];
    }
    foreach ($members as $m) {
        if ($m['femi9_pct'] !== null && ($femi9Champion === null || $m['femi9_pct'] > $femi9Champion['femi9_pct'])) { $femi9Champion = $m; }
        if ($m['lumi9'] > 0 && ($lumi9Champion === null || $m['lumi9'] > $lumi9Champion['lumi9'])) { $lumi9Champion = $m; }
    }
}

// 2026-12-09 ask: the single combined table only ranked by combined
// (Napkin+Diaper) total, so Diaper's own 1st/2nd/... order was never shown
// ("napkin oda first yaaru second yaaru apdi kattuthu diaper ku kattala") —
// split into two independent rankings, each under its own champion card,
// each with its own pagination. Napkin side then switched (same day,
// follow-up ask) from raw points to % of each TP's own target — members
// with no assigned target (pct === null) still appear, just sort to the
// bottom (nothing to rank them against).
$napkinMembers = $members;
usort($napkinMembers, fn($a, $b) => ($b['femi9_pct'] ?? -1) <=> ($a['femi9_pct'] ?? -1));
$diaperMembers = $members;
usort($diaperMembers, fn($a, $b) => $b['lumi9'] <=> $a['lumi9']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Your Zone — Competitor Points | <?php echo $safe_business_name ?? 'Femi9'; ?></title>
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
        .gzc-split-row { display:flex; gap:16px; flex-wrap:wrap; align-items:flex-start; }
        .gzc-split-col { flex:1; min-width:280px; }
        .gzc-split-col .gzc-champion { margin-bottom:12px; }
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
        .gzc-row-me { background:#eef2ff; }
        .gzc-row-pagination { display:flex; align-items:center; justify-content:flex-end; gap:6px; padding:10px 2px 0; flex-wrap:wrap; }
        .gzc-row-pagination button { padding:4px 11px; border-radius:6px; border:1px solid #e5e7eb; background:#fff; color:#374151; font-size:12.5px; font-weight:600; cursor:pointer; }
        .gzc-row-pagination button.active { background:#667eea; border-color:#667eea; color:#fff; }
        .gzc-row-pagination button:disabled { opacity:.4; cursor:default; }
        .gzc-district-chips { display:flex; flex-wrap:wrap; gap:6px; margin:-6px 0 14px; }
        .gzc-district-chip { background:#f1ecf9; color:#5a3d82; font-size:10.5px; font-weight:600; padding:3px 9px; border-radius:999px; border:1px solid #e0d3f0; white-space:nowrap; }

        @media (max-width: 575.98px) {
            .gzc-filter-card { padding:14px 14px; }
            .gzc-zone-card { padding:14px 12px; }
            .gzc-zone-title { font-size:15px; flex-wrap:wrap; }
            .gzc-champion-row { gap:10px; }
            .gzc-champion { min-width:100%; padding:12px; }
            .gzc-split-col { min-width:100%; }
            .gzc-table { font-size:11px; }
            .gzc-table th, .gzc-table td { padding:6px 6px; }
            .gzc-district-chip { font-size:9.5px; padding:2px 7px; }
        }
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
                                        <tr><td>Your Zone &mdash; Competitor Points</td></tr>
                                    </table>
                                </h1>
                            </div>
                        </div>
                    </div>
                    <p class="text-muted" style="font-size:12.5px;margin-top:-8px;">
                        Femi9 (Napkin) and Lumi9 (Diaper) Shop Sales Points for every Territory Partner in your own zone over the selected span (shop invoice value &divide; 100, reward-points-enabled invoices only) &mdash; same Sales Points formula as your own Reward Points: Sls page.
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

                    <?php if ($myZoneId === null): ?>
                    <div class="alert alert-info">You aren't currently assigned to any zone.</div>
                    <?php else: ?>
                    <div class="gzc-zone-card">
                        <div class="gzc-zone-title">
                            <i class="material-icons-two-tone">military_tech</i> <?php echo htmlspecialchars($zoneName); ?>
                        </div>
                        <?php if (!empty($districts)): ?>
                        <div class="gzc-district-chips">
                            <?php foreach ($districts as $dn): ?>
                            <span class="gzc-district-chip"><?php echo htmlspecialchars($dn); ?></span>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <?php if (empty($members)): ?>
                        <div class="text-muted" style="font-size:12.5px;">No Territory Partner in your zone has any qualifying shop sales in this span.</div>
                        <?php else: ?>
                        <div class="gzc-split-row">
                            <div class="gzc-split-col">
                                <div class="gzc-champion femi9 <?php echo $femi9Champion === null ? 'empty' : ''; ?>">
                                    <?php if ($femi9Champion !== null): ?>
                                    <div class="medal">&#127942;</div>
                                    <div>
                                        <div class="label">Femi9 Retail Sales Champion</div>
                                        <div class="name"><?php echo htmlspecialchars($femi9Champion['name']); ?> <small style="color:#999;">(<?php echo htmlspecialchars($femi9Champion['code']); ?>)</small><?php echo $femi9Champion['is_me'] ? ' <b>(You)</b>' : ''; ?></div>
                                        <div class="pts"><?php echo number_format($femi9Champion['femi9_pct'], 2); ?>% of Target <small style="opacity:.8;">(&#8377;<?php echo number_format($femi9Champion['femi9_amt'], 0); ?> Napkin Invoice Value &mdash; <?php echo number_format($femi9Champion['femi9'], 2); ?> pts)</small></div>
                                    </div>
                                    <?php else: ?>
                                    No qualifying Femi9 (Napkin) sales in this span.
                                    <?php endif; ?>
                                </div>
                                <div style="overflow-x:auto;">
                                <table class="gzc-table">
                                    <thead>
                                        <tr><th>#</th><th>TP Name</th><th>TP Code</th><th class="num">Napkin Invoice Value</th><th class="num">% of Target (Napkin)</th><th class="num">Points</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($napkinMembers as $i => $m): ?>
                                        <tr class="gzc-mrow <?php echo $i === 0 ? 'gzc-rank-1' : ''; ?> <?php echo $m['is_me'] ? 'gzc-row-me' : ''; ?>" data-row-index="<?php echo $i; ?>" <?php echo $i >= 10 ? 'style="display:none;"' : ''; ?>>
                                            <td><?php echo $i + 1; ?></td>
                                            <td><?php echo htmlspecialchars($m['name']); ?><?php echo $m['is_me'] ? ' <b>(You)</b>' : ''; ?></td>
                                            <td><?php echo htmlspecialchars($m['code']); ?></td>
                                            <td class="num">&#8377;<?php echo number_format($m['femi9_amt'], 0); ?></td>
                                            <td class="num"><?php echo $m['femi9_pct'] === null ? 'No target' : number_format($m['femi9_pct'], 2) . '%'; ?></td>
                                            <td class="num"><?php echo number_format($m['femi9'], 2); ?> points</td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                                </div>
                                <?php if (count($napkinMembers) > 10): ?>
                                <div class="gzc-row-pagination" data-total-rows="<?php echo count($napkinMembers); ?>"></div>
                                <?php endif; ?>
                            </div>
                            <div class="gzc-split-col">
                                <div class="gzc-champion lumi9 <?php echo $lumi9Champion === null ? 'empty' : ''; ?>">
                                    <?php if ($lumi9Champion !== null): ?>
                                    <div class="medal">&#127942;</div>
                                    <div>
                                        <div class="label">Lumi9 Retail Sales Champion</div>
                                        <div class="name"><?php echo htmlspecialchars($lumi9Champion['name']); ?> <small style="color:#999;">(<?php echo htmlspecialchars($lumi9Champion['code']); ?>)</small><?php echo $lumi9Champion['is_me'] ? ' <b>(You)</b>' : ''; ?></div>
                                        <div class="pts"><?php echo number_format($lumi9Champion['lumi9'], 2); ?> Diaper Sales Points</div>
                                    </div>
                                    <?php else: ?>
                                    No qualifying Lumi9 (Diaper) sales in this span.
                                    <?php endif; ?>
                                </div>
                                <div style="overflow-x:auto;">
                                <table class="gzc-table">
                                    <thead>
                                        <tr><th>#</th><th>TP Name</th><th>TP Code</th><th class="num">Lumi9 (Diaper) Points</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($diaperMembers as $i => $m): ?>
                                        <tr class="gzc-mrow <?php echo $i === 0 ? 'gzc-rank-1' : ''; ?> <?php echo $m['is_me'] ? 'gzc-row-me' : ''; ?>" data-row-index="<?php echo $i; ?>" <?php echo $i >= 10 ? 'style="display:none;"' : ''; ?>>
                                            <td><?php echo $i + 1; ?></td>
                                            <td><?php echo htmlspecialchars($m['name']); ?><?php echo $m['is_me'] ? ' <b>(You)</b>' : ''; ?></td>
                                            <td><?php echo htmlspecialchars($m['code']); ?></td>
                                            <td class="num"><?php echo number_format($m['lumi9'], 2); ?> points</td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                                </div>
                                <?php if (count($diaperMembers) > 10): ?>
                                <div class="gzc-row-pagination" data-total-rows="<?php echo count($diaperMembers); ?>"></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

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
<script>
// Member-table pagination — 10 rows/page, same convention as company's own
// Zone Champions page, minus the breakdown-modal click handlers (no
// per-invoice drill-down on the TP's own login, by explicit design).
var GZC_ROW_PAGE_SIZE = 10;
$('.gzc-row-pagination').each(function () {
    var $container  = $(this);
    var totalRows   = parseInt($container.data('total-rows'), 10) || 0;
    var $rows       = $container.closest('.gzc-split-col').find('tr.gzc-mrow');
    var totalPages  = Math.max(1, Math.ceil(totalRows / GZC_ROW_PAGE_SIZE));
    var currentPage = 1;

    function renderRows() {
        var start = (currentPage - 1) * GZC_ROW_PAGE_SIZE;
        var end   = start + GZC_ROW_PAGE_SIZE;
        $rows.each(function () {
            var ri = parseInt($(this).data('row-index'), 10);
            $(this).toggle(ri >= start && ri < end);
        });
    }

    function renderPagination() {
        var html = '';
        html += '<button type="button" data-page="' + (currentPage - 1) + '" ' + (currentPage === 1 ? 'disabled' : '') + '>Prev</button>';
        for (var p = 1; p <= totalPages; p++) {
            html += '<button type="button" class="' + (p === currentPage ? 'active' : '') + '" data-page="' + p + '">' + p + '</button>';
        }
        html += '<button type="button" data-page="' + (currentPage + 1) + '" ' + (currentPage === totalPages ? 'disabled' : '') + '>Next</button>';
        $container.html(html);
    }

    $container.on('click', 'button', function () {
        var p = parseInt($(this).data('page'), 10);
        if (isNaN(p) || p < 1 || p > totalPages) { return; }
        currentPage = p;
        renderRows();
        renderPagination();
    });

    renderPagination();
});
</script>
</body>
</html>

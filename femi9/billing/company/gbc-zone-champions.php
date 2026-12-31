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

// 2026-12-09 ask ("company la um ithey mathiri kattanum with target amount
// oda kattanum" — show the same % of Target (Napkin) ranking already
// built for the TP's own Your Zone page here too, target amount visible
// since this is the company side): each TP's own fixed monthly target
// (same join territory-partner/my-zone-leaderboard.php's own copy uses),
// batched across every TP shown anywhere in this report.
function gbcZoneTargetMap(mysqli $db_conn, array $tpIds, string $from, string $to): array {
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
    // inflated.
    while ($row = $res->fetch_assoc()) { $map[(int)$row['tp_id']] = (float)$row['monthly_target'] * $monthsCovered; }
    return $map;
}
$targetMap = gbcZoneTargetMap($db_conn, $tpIdsAll, $from, $to);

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
        $tgt = $targetMap[$tpId] ?? 0.0;
        $members[] = [
            'tp_id'       => $tpId,
            'code'        => $tp['tp_id'],
            'name'        => $tp['name'],
            'mobile'      => $tp['mobile'],
            'target'      => $tgt,
            'femi9_value' => $pointsMap[$tpId]['femi9_value'],
            'femi9'       => $pointsMap[$tpId]['femi9_pts'],
            'femi9_pct'   => ($tgt > 0) ? round($pointsMap[$tpId]['femi9_value'] / $tgt * 100, 2) : null,
            'lumi9_value' => $pointsMap[$tpId]['lumi9_value'],
            'lumi9'       => $pointsMap[$tpId]['lumi9_pts'],
        ];
    }
    // Napkin/Femi9 champion+ranking is by % of each TP's own target achieved
    // (same formula as the TP's own Your Zone page) — Diaper/Lumi9 stays
    // raw Sales Points, untouched.
    $femi9Champion = null; $lumi9Champion = null;
    foreach ($members as $m) {
        if ($m['femi9_pct'] !== null && ($femi9Champion === null || $m['femi9_pct'] > $femi9Champion['femi9_pct'])) { $femi9Champion = $m; }
        if ($m['lumi9'] > 0 && ($lumi9Champion === null || $m['lumi9'] > $lumi9Champion['lumi9'])) { $lumi9Champion = $m; }
    }
    $napkinMembers = $members;
    usort($napkinMembers, fn($a, $b) => ($b['femi9_pct'] ?? -1) <=> ($a['femi9_pct'] ?? -1));
    $diaperMembers = $members;
    usort($diaperMembers, fn($a, $b) => $b['lumi9'] <=> $a['lumi9']);
    $zoneTotalPoints = 0.0;
    foreach ($members as $m) { $zoneTotalPoints += $m['femi9'] + $m['lumi9']; }
    $zoneRows[] = [
        'name' => $z['name'],
        'districts' => getZoneDistrictNames($db_conn, $zoneId),
        'total_points' => $zoneTotalPoints,
        'femi9_champion' => $femi9Champion,
        'lumi9_champion' => $lumi9Champion,
        'napkin_members' => $napkinMembers,
        'diaper_members' => $diaperMembers,
    ];
}

// Highest-combined-points zone shown first and flagged as the current
// overall leader — user-requested 2026-12-07 ("entha zone highest point
// iruka zone ahh ... top la irukunu kattanum"). Only a zone with real
// qualifying points (>0) can be the leader; ties keep getAllZonesWithCounts()'s
// original order (stable usort).
usort($zoneRows, fn($a, $b) => $b['total_points'] <=> $a['total_points']);
if (!empty($zoneRows) && $zoneRows[0]['total_points'] > 0) {
    $zoneRows[0]['is_top'] = true;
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
        .gzc-split-row { display:flex; gap:16px; flex-wrap:wrap; align-items:stretch; }
        .gzc-split-col { flex:1; min-width:320px; display:flex; flex-direction:column; }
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
        .gzc-zone-nav { display:flex; align-items:center; justify-content:center; gap:14px; margin-top:18px; padding-top:14px; border-top:1px solid #eee; flex-wrap:wrap; }
        .gzc-zone-nav-btn { display:inline-flex; align-items:center; gap:4px; border:2px solid #764ba2; background:#fff; color:#764ba2; border-radius:999px; padding:7px 16px; font-weight:700; font-size:12.5px; cursor:pointer; }
        .gzc-zone-nav-btn:hover:not(:disabled) { background:#764ba2; color:#fff; }
        .gzc-zone-nav-btn:disabled { opacity:.35; cursor:default; }
        .gzc-zone-nav-btn i { font-size:17px; }
        .gzc-zone-nav-label { background:#4A1960; color:#FFE9A8; font-weight:700; font-size:12.5px; padding:7px 18px; border-radius:999px; white-space:nowrap; }
        .gzc-row-pagination { display:flex; align-items:center; justify-content:flex-end; gap:6px; padding:10px 2px 0; flex-wrap:wrap; margin-top:auto; }
        .gzc-row-pagination button { padding:4px 11px; border-radius:6px; border:1px solid #e5e7eb; background:#fff; color:#374151; font-size:12.5px; font-weight:600; cursor:pointer; }
        .gzc-row-pagination button.active { background:#667eea; border-color:#667eea; color:#fff; }
        .gzc-row-pagination button:disabled { opacity:.4; cursor:default; }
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
        .gzc-top-badge { display:inline-flex; align-items:center; gap:4px; background:linear-gradient(135deg,#FFD873 0%,#E8B923 100%); color:#5c3d00; font-size:11px; font-weight:800; padding:4px 11px; border-radius:999px; vertical-align:middle; margin-left:8px; box-shadow:0 1px 4px rgba(0,0,0,0.15); }
        .gzc-top-badge i { font-size:14px; }
        .gzc-district-chips { display:flex; flex-wrap:wrap; gap:6px; margin:-6px 0 14px; }
        .gzc-district-chip { background:#f1ecf9; color:#5a3d82; font-size:10.5px; font-weight:600; padding:3px 9px; border-radius:999px; border:1px solid #e0d3f0; white-space:nowrap; }

        /* Mobile responsiveness — user-requested 2026-12-07 */
        @media (max-width: 575.98px) {
            .gzc-filter-card { padding:14px 14px; }
            .gzc-zone-card { padding:14px 12px; }
            .gzc-zone-title { font-size:15px; flex-wrap:wrap; }
            .gzc-champion-row { gap:10px; }
            .gzc-champion { min-width:100%; padding:12px; }
            .gzc-split-col { min-width:100%; }
            .gzc-table { font-size:11px; }
            .gzc-table th, .gzc-table td { padding:6px 6px; }
            .gzc-zone-nav { gap:8px; }
            .gzc-zone-nav-btn { padding:6px 11px; font-size:11px; }
            .gzc-zone-nav-label { padding:6px 12px; font-size:11px; }
            .gzc-top-badge { font-size:10px; padding:3px 8px; margin-left:0; }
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
                    <?php $__zoneCount = count($zoneRows); $__zi = -1; foreach ($zoneRows as $zr): $__zi++; ?>
                    <div class="gzc-zone-card gzc-zone-pane" data-zone-index="<?php echo $__zi; ?>" style="<?php echo $__zi === 0 ? '' : 'display:none;'; ?>">
                        <div class="gzc-zone-title">
                            <i class="material-icons-two-tone">military_tech</i> <?php echo htmlspecialchars($zr['name']); ?>
                            <?php if (!empty($zr['is_top'])): ?>
                            <span class="gzc-top-badge"><i class="material-icons">emoji_events</i> Top Zone</span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($zr['districts'])): ?>
                        <div class="gzc-district-chips">
                            <?php foreach ($zr['districts'] as $dn): ?>
                            <span class="gzc-district-chip"><?php echo htmlspecialchars($dn); ?></span>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <?php if (empty($zr['napkin_members'])): ?>
                        <div class="text-muted" style="font-size:12.5px;">No Territory Partner in this zone has any qualifying shop sales in this span.</div>
                        <?php else: ?>
                        <div class="gzc-split-row">
                            <div class="gzc-split-col">
                                <div class="gzc-champion femi9 <?php echo $zr['femi9_champion'] === null ? 'empty' : ''; ?>">
                                    <?php if ($zr['femi9_champion'] !== null): ?>
                                    <div class="medal">&#127942;</div>
                                    <div>
                                        <div class="label">Femi9 Retail Sales Champion</div>
                                        <div class="name"><?php echo htmlspecialchars($zr['femi9_champion']['name']); ?> <small style="color:#999;">(<?php echo htmlspecialchars($zr['femi9_champion']['code']); ?>)</small></div>
                                        <div class="pts"><?php echo number_format($zr['femi9_champion']['femi9_pct'], 2); ?>% of Target <small style="opacity:.8;">(&#8377;<?php echo number_format($zr['femi9_champion']['femi9_value'], 0); ?> of &#8377;<?php echo number_format($zr['femi9_champion']['target'], 0); ?> &mdash; <?php echo number_format($zr['femi9_champion']['femi9'], 2); ?> pts)</small></div>
                                    </div>
                                    <?php else: ?>
                                    No qualifying Femi9 (Napkin) sales in this span.
                                    <?php endif; ?>
                                </div>
                                <div style="overflow-x:auto;">
                                <table class="gzc-table">
                                    <thead>
                                        <tr><th>#</th><th>TP Name</th><th>TP Code</th><th class="num">Target Amount</th><th class="num">Napkin Invoice Value</th><th class="num">% of Target</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($zr['napkin_members'] as $i => $m): ?>
                                        <tr class="gzc-mrow <?php echo $i === 0 ? 'gzc-rank-1' : ''; ?>" data-row-index="<?php echo $i; ?>" <?php echo $i >= 10 ? 'style="display:none;"' : ''; ?>>
                                            <td><?php echo $i + 1; ?></td>
                                            <td><?php echo htmlspecialchars($m['name']); ?></td>
                                            <td><?php echo htmlspecialchars($m['code']); ?></td>
                                            <td class="num">&#8377;<?php echo number_format($m['target'], 0); ?></td>
                                            <td class="num gzc-hoverable" data-tp-id="<?php echo $m['tp_id']; ?>" data-tp-name="<?php echo htmlspecialchars($m['name'], ENT_QUOTES); ?>" data-category="napkin" data-from="<?php echo htmlspecialchars($from); ?>" data-to="<?php echo htmlspecialchars($to); ?>">
                                                &#8377;<?php echo number_format($m['femi9_value'], 2); ?><br/><small>(<?php echo number_format($m['femi9'], 2); ?> pts)</small>
                                            </td>
                                            <td class="num"><?php echo $m['femi9_pct'] === null ? 'No target' : number_format($m['femi9_pct'], 2) . '%'; ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                                </div>
                                <?php if (count($zr['napkin_members']) > 10): ?>
                                <div class="gzc-row-pagination" data-total-rows="<?php echo count($zr['napkin_members']); ?>"></div>
                                <?php endif; ?>
                            </div>
                            <div class="gzc-split-col">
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
                                <div style="overflow-x:auto;">
                                <table class="gzc-table">
                                    <thead>
                                        <tr><th>#</th><th>TP Name</th><th>TP Code</th><th class="num">Lumi9 (Diaper) Points</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($zr['diaper_members'] as $i => $m): ?>
                                        <tr class="gzc-mrow <?php echo $i === 0 ? 'gzc-rank-1' : ''; ?>" data-row-index="<?php echo $i; ?>" <?php echo $i >= 10 ? 'style="display:none;"' : ''; ?>>
                                            <td><?php echo $i + 1; ?></td>
                                            <td><?php echo htmlspecialchars($m['name']); ?></td>
                                            <td><?php echo htmlspecialchars($m['code']); ?></td>
                                            <td class="num gzc-hoverable" data-tp-id="<?php echo $m['tp_id']; ?>" data-tp-name="<?php echo htmlspecialchars($m['name'], ENT_QUOTES); ?>" data-category="diaper" data-from="<?php echo htmlspecialchars($from); ?>" data-to="<?php echo htmlspecialchars($to); ?>">
                                                &#8377;<?php echo number_format($m['lumi9_value'], 2); ?><br/><small>(<?php echo number_format($m['lumi9'], 2); ?> pts)</small>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                                </div>
                                <?php if (count($zr['diaper_members']) > 10): ?>
                                <div class="gzc-row-pagination" data-total-rows="<?php echo count($zr['diaper_members']); ?>"></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="gzc-zone-nav">
                            <button type="button" class="gzc-zone-nav-btn gzc-zone-prev" data-target-index="<?php echo $__zi - 1; ?>" <?php echo $__zi === 0 ? 'disabled' : ''; ?>>
                                <i class="material-icons">chevron_left</i> Previous Zone
                            </button>
                            <span class="gzc-zone-nav-label"><?php echo htmlspecialchars($zr['name']); ?> (<?php echo $__zi + 1; ?> of <?php echo $__zoneCount; ?>)</span>
                            <button type="button" class="gzc-zone-nav-btn gzc-zone-next" data-target-index="<?php echo $__zi + 1; ?>" <?php echo $__zi === $__zoneCount - 1 ? 'disabled' : ''; ?>>
                                Next Zone <i class="material-icons">chevron_right</i>
                            </button>
                        </div>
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

    function show(idx) {
        panes.forEach(function (p, i) { p.style.display = (i === idx) ? '' : 'none'; });
        window.scrollTo({ top: panes[idx].offsetTop - 20, behavior: 'smooth' });
    }

    $(document).on('click', '.gzc-zone-prev, .gzc-zone-next', function () {
        var idx = parseInt($(this).data('target-index'), 10);
        if (isNaN(idx) || idx < 0 || idx >= panes.length) { return; }
        show(idx);
    });

    show(0);
})();

// Per-zone member-table pagination — 10 rows/page, independent per zone
// (each table's own .gzc-row-pagination container only exists when that
// zone has more than 10 rows).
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

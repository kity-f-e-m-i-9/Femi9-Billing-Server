<?php
// GBC (Global Business Connect) Chapter 5 — Qualifier Report. User-requested
// (2026-12-03): a new "GBC" sidebar section, first module "Qualifier" — for
// every Territory Partner, over a chosen date span, show TP Target (their
// own Firka-assigned monthly target x months in span — same definition
// export-tp-cumulative-target-xlsx.php uses), Napkin Purchase (tp_invoices,
// product_type='napkin'), Diaper Purchase (same table, product_type=
// 'diaper'), and which GBC Achievement Level they fall into.
//
// Scheme (per the user's own GBC Chapter 5 graphic):
//   - Entry qualification (mandatory, BOTH required): Napkin Purchase >=
//     100% of Target, AND Diaper Purchase >= 50% of Target. A TP who misses
//     either is "Not Qualified" — no achievement level at all.
//   - Once qualified, the achievement level is read off Combined Purchase
//     (Napkin + Diaper) as a % of the Napkin Target alone, per the
//     published thresholds: Qualifier=100%, Rising Star=125%, Leader=150%,
//     Legend=180%, Elite=210%, Champion=250%, Royal Icon=300%+. (Note: since
//     the mandatory minimums alone already sum to 150% of Target, a TP who
//     only just clears the entry gate lands at "Leader", not "Qualifier" —
//     this matches the scheme's own published numbers, not a bug here.)
declare(strict_types=1);
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
include("config.php");
require_once(__DIR__ . "/../shared/GbcQualifier.php");
error_reporting(0);

// Default span = the GBC Chapter 5 program window itself.
$from_date = validateDate_gbc($_GET['from_date'] ?? null, GBC_PROGRAM_FROM);
$to_date   = validateDate_gbc($_GET['to_date'] ?? null, GBC_PROGRAM_TO);
if (strtotime($from_date) > strtotime($to_date)) {
    [$from_date, $to_date] = [$to_date, $from_date];
}

$selected_category = $_GET['category'] ?? '';
$validCategories = GBC_VALID_CATEGORIES;
if (!in_array($selected_category, $validCategories, true)) { $selected_category = ''; }

$categoryLabels = GBC_CATEGORY_LABELS;
$categoryBadgeClass = GBC_CATEGORY_BADGE_CLASS;
$categoryTheme = GBC_CATEGORY_THEME;

// Every TP's fixed monthly target — SUM of target_amount across every Firka
// assigned to them (same definition tp-target-achievers-report.php and
// export-tp-cumulative-target-xlsx.php both already use).
$tps = [];
$res = $db_conn->query("
    SELECT tp.id, tp.tp_id AS tp_code, tp.name, tp.mobile, tp.is_active, tp.created_at,
           GROUP_CONCAT(DISTINCT district.name ORDER BY district.name SEPARATOR ', ') AS district_names,
           COALESCE(SUM(leaf.target_amount), 0) AS monthly_target
    FROM territory_partners tp
    LEFT JOIN territory_partner_locations tpl ON tpl.territory_partner_id = tp.id
    LEFT JOIN partner_location_nodes leaf     ON leaf.id = tpl.location_id
    LEFT JOIN partner_location_nodes taluk    ON taluk.id = leaf.parent_id
    LEFT JOIN partner_location_nodes division ON division.id = taluk.parent_id
    LEFT JOIN partner_location_nodes district ON district.id = division.parent_id
    WHERE tp.deleted_at IS NULL
    GROUP BY tp.id
    HAVING monthly_target > 0
");
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $tps[(int)$r['id']] = [
            'name'           => $r['name'],
            'tp_code'        => $r['tp_code'],
            'mobile'         => $r['mobile'],
            'is_active'      => (int)$r['is_active'],
            'created_at'     => $r['created_at'],
            'district_names' => $r['district_names'] ?: '',
            'monthly_target' => (float)$r['monthly_target'],
        ];
    }
}

$months = gbcMonthsCovered($from_date, $to_date);
$rows = [];
$categoryCounts = array_fill_keys($validCategories, 0);

// Batch-fetch every TP's own Napkin/Diaper net purchase up front (6 GROUP
// BY queries total, across ALL TPs) instead of calling gbcComputeTpProgress()
// per TP in the loop below, which used to run those same 6 queries (3
// napkin + 3 diaper) separately FOR EACH TP — ~1500 round-trips for ~250
// TPs. See gbcComputeTpProgressFromPurchases()'s doc comment.
$__allTpIds = array_keys($tps);
$__napkinMap = gbcTpPurchaseByTypeBatchMap($db_conn, $__allTpIds, 'napkin', $from_date, $to_date);
$__diaperMap = gbcTpPurchaseByTypeBatchMap($db_conn, $__allTpIds, 'diaper', $from_date, $to_date);

// 2027-01-01: target is now the TP's real assignment-HISTORY-aware figure
// (shared/TpFirkaAssignmentLog.php's tpFirkaMonthlyBreakdown()) rather than
// a flat monthly_target x months — a Firka taken mid-program no longer
// inflates earlier months' target. Not batched (one small query set per TP,
// same cost already accepted on company/tp-monthwise-target-report.php) —
// acceptable alongside the batched purchase maps above.
foreach ($tps as $tpId => $t) {
    $napkinPurchase = $__napkinMap[$tpId]['net'] ?? 0.0;
    $diaperPurchase = $__diaperMap[$tpId]['net'] ?? 0.0;
    $target = gbcTpAssignmentAwareTarget($db_conn, $tpId, $from_date, $to_date);
    $p = gbcComputeTpProgressFromPurchases($napkinPurchase, $diaperPurchase, $target, $months);
    $categoryCounts[$p['category']]++;

    if ($selected_category !== '' && $p['category'] !== $selected_category) { continue; }

    $gbcEligible = gbcPointsEligiblePurchaseFromValues(
        $p['napkin_purchase'], $p['diaper_purchase'], $p['target'],
        $__napkinMap[$tpId]['disabled'] ?? 0.0, $__diaperMap[$tpId]['disabled'] ?? 0.0
    );

    $rows[] = array_merge($t, [
        'tp_id'           => $tpId,
        'months'          => $p['months'],
        'target'          => $p['target'],
        'napkin_purchase' => $p['napkin_purchase'],
        'diaper_purchase' => $p['diaper_purchase'],
        'combined'        => $p['combined'],
        'combined_pct'    => $p['combined_pct'],
        'level_pct'       => $p['level_pct'],
        'category'        => $p['category'],
        // 2026-12-08 correction: the Diaper amount used to satisfy the
        // mandatory 50%-of-target gate earns NO points — only Napkin's full
        // value, plus whatever Diaper was purchased above that floor,
        // actually counts (gbcPointsCountedPurchase(), shared/GbcQualifier.
        // php). Previously this used the raw $p['combined'] (napkin+diaper
        // with no floor exclusion), which over-counted the mandatory Diaper
        // floor as if it earned points too.
        // 2026-12-09 correction: an invoice Company has marked "Reward
        // Points: Disabled" (tp_invoices.rwpoints_enable=0) must earn ZERO
        // Points/Cash Back here too — gbcPointsEligiblePurchase() is the
        // single shared function the TP dashboard's own breakdown tooltip
        // also uses, so a disabled invoice is excluded identically on both
        // sides, never silently paid out here while the TP's own dashboard
        // shows 0.
        'points_counted_purchase' => $gbcEligible['points_counted'],
        'points'          => gbcCombinedPoints($gbcEligible['points_counted']),
        'cashback_rate'   => GBC_CASH_BACK_PER_POINT[$p['category']] ?? 0,
        'total_cashback'  => gbcTotalCashBack($gbcEligible['points_counted'], $p['category']),
        'stage_requirements' => gbcStageRequirements($p['target']),
    ]);
    $lastRow = &$rows[count($rows) - 1];
    $lastRow['stage_tip_html'] = '<div class="stage-tooltip-title">Stage Requirements (this TP\'s own Target)</div>';
    foreach ($lastRow['stage_requirements'] as $sr) {
        $isCurrent = $sr['key'] === $lastRow['category'];
        $theme = $categoryTheme[$sr['key']] ?? ['from' => '#9ca3af', 'icon' => 'radio_button_unchecked'];
        $rowStyle = $isCurrent ? 'background:' . $theme['from'] . ';' : '';
        $amtHtml = $sr['key'] === 'qualifier'
            ? 'Napkin &#8377;' . number_format($sr['napkin_required'], 0) . '<br>Diaper &#8377;' . number_format($sr['diaper_required'], 0)
            : '&#8377;' . number_format($sr['combined_required'], 0);
        $lastRow['stage_tip_html'] .= '<div class="stage-row' . ($isCurrent ? ' current-stage' : '') . '" style="' . $rowStyle . '">'
            . '<span class="stage-name"><i class="material-icons-outlined">' . $theme['icon'] . '</i>' . htmlspecialchars($sr['label']) . ($isCurrent ? ' (You are here)' : '') . '</span>'
            . '<span class="stage-amt">' . $amtHtml . '</span>'
            . '</div>';
    }
    unset($lastRow);
}

usort($rows, fn($a, $b) => $b['level_pct'] <=> $a['level_pct']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>GBC Qualifier Report : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link href="../../assets/plugins/select2/css/select2.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        .filter-card { background: linear-gradient(135deg,#667eea 0%,#764ba2 100%); color:#fff; border-radius:10px; padding:18px 20px; margin-bottom:20px; }
        .filter-card .form-label { color:#fff; font-weight:500; margin-bottom:5px; }
        .filter-card .form-control { background:rgba(255,255,255,0.95); border:none; border-radius:6px; }
        /* Category filter — replaced with select2 (2026-12-04 ask, "ithula
           colour vechuru") since the plain native <select>'s open dropdown
           list renders with the browser's own default highlight colours
           (ugly yellow/blue), which plain CSS can't restyle. */
        .filter-card .select2-container--default .select2-selection--single {
            background:rgba(255,255,255,0.95); border:none; border-radius:6px; height:38px;
        }
        .filter-card .select2-container--default .select2-selection--single .select2-selection__rendered { line-height:38px; color:#333; padding-left:12px; }
        .filter-card .select2-container--default .select2-selection--single .select2-selection__arrow { height:38px; }
        .select2-container--default .select2-results__option--highlighted[aria-selected] { background:#667eea; color:#fff; }
        .select2-container--default .select2-results__option[aria-selected=true] { background:#e9e6fb; color:#333; }
        /* Same table/card convention as Report-TP-Details.php / tp-shop-invoice-report.php — gradient header, boxed card, highlighted summary column, Page Total footer. */
        .gbc-table-card { background:#fff; border:none; border-radius:12px; box-shadow:0 2px 12px rgba(0,0,0,0.08); padding:18px; }
        .gbc-table { border-collapse:separate; border-spacing:0; }
        .gbc-table th, .gbc-table td { font-size:13px; vertical-align:middle; padding:10px 8px; border-color:#dee2e6; }
        .gbc-table thead th { background:linear-gradient(135deg,#f8f9fa 0%,#e9ecef 100%); font-weight:600; color:#495057; white-space:nowrap; border-bottom:2px solid #dee2e6; }
        .gbc-table tbody tr:hover { background-color:rgba(0,123,255,0.05); }
        .gbc-table td.num { text-align:right; }
        .gbc-table td.combined-col { background:linear-gradient(135deg,#e3f2fd 0%,#f0f8ff 100%); font-weight:600; }
        .gbc-table tfoot th { background:#e9ecef; font-weight:700; color:#212529; border-top:2px solid #dee2e6; }
        .gbc-table tfoot th.num { text-align:right; }
        .cat-badge { display:inline-block; font-size:11px; font-weight:700; padding:3px 10px; border-radius:12px; color:#fff; white-space:nowrap; }
        .badge-not-qualified { background:#9ca3af; }
        .badge-qualifier     { background:#16a34a; }
        .badge-rising-star   { background:#2563eb; }
        .badge-leader        { background:#15803d; }
        .badge-legend        { background:#92400e; }
        .badge-elite         { background:#db2777; }
        .badge-champion      { background:#7c3aed; }
        .badge-royal-icon    { background:#b91c1c; }

        /* Per-TP "what's needed for each stage" hover breakdown, based on their own Target.
           position:fixed JS-driven box (same convention as shared/TpInvoiceHtml.php's
           #gstTipBox) instead of a plain CSS :hover popup — avoids getting clipped by
           the table card's own overflow-x:auto wrapper. */
        .cat-hoverable { cursor:pointer; border-bottom:1px dotted #999; }
        #stageTipBox {
            position:fixed; z-index:9999; display:none; width:260px; background:#fff;
            border-radius:10px; box-shadow:0 6px 24px rgba(0,0,0,0.25); padding:10px; text-align:left;
        }
        #stageTipBox .stage-tooltip-title { font-size:11px; font-weight:700; color:#6c757d; text-transform:uppercase; letter-spacing:.5px; margin-bottom:6px; padding:0 2px; }
        #stageTipBox .stage-row {
            display:flex; justify-content:space-between; align-items:center; gap:8px;
            padding:6px 9px; border-radius:7px; font-size:11.5px; margin-bottom:4px; background:#f1f3f5; color:#495057;
        }
        #stageTipBox .stage-row .stage-amt { font-weight:700; text-align:right; white-space:nowrap; }
        #stageTipBox .stage-row.current-stage { color:#fff; box-shadow:0 0 0 2px rgba(0,0,0,0.15) inset; }
        #stageTipBox .stage-row .stage-name { display:flex; align-items:center; gap:4px; }
        #stageTipBox .stage-row .stage-name i { font-size:13px; }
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
                                    <h1><table class="headertble"><tr><td>GBC Chapter 5 — Qualifier Report</td></tr></table></h1>
                                </div>
                            </div>
                        </div>
                        <p class="text-muted" style="font-size:12.5px;margin-top:-8px;">
                            For every Territory Partner: Target = Monthly Target &times; months in the selected span. Entry qualification needs Napkin Purchase &ge; 100% of Target AND Diaper Purchase &ge; 50% of Target (combined baseline = 150% of Target) &mdash; meeting this exactly is the "Qualifier" level itself. Anything purchased above that 150% baseline (Napkin or Diaper, either counts) pushes the TP into Rising Star/Leader/Legend/Elite/Champion/Royal Icon.
                        </p>

                        <div class="row">
                            <div class="col-12">
                                <div class="filter-card">
                                    <form method="GET" action="">
                                        <div class="row g-2 align-items-end">
                                            <div class="col-md-3">
                                                <label class="form-label">From Date</label>
                                                <input type="date" name="from_date" class="form-control" value="<?=htmlspecialchars($from_date)?>">
                                            </div>
                                            <div class="col-md-3">
                                                <label class="form-label">To Date</label>
                                                <input type="date" name="to_date" class="form-control" value="<?=htmlspecialchars($to_date)?>">
                                            </div>
                                            <div class="col-md-3">
                                                <label class="form-label">Category</label>
                                                <select name="category" id="gbcCategorySelect" class="form-control">
                                                    <option value="" data-color="#495057">All Categories</option>
                                                    <?php foreach ($categoryLabels as $key => $label): ?>
                                                    <option value="<?=$key?>" data-color="<?=$categoryTheme[$key]['from']?>" <?=$selected_category === $key ? 'selected' : ''?>><?=$label?> (<?=$categoryCounts[$key]?>)</option>
                                                    <?php endforeach; ?>
                                                </select>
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

                        <div class="gbc-table-card">
                            <div style="overflow-x:auto;">
                                <table class="gbc-table" id="gbcTable" style="width:100%;">
                                    <thead>
                                        <tr>
                                            <th>S.No</th>
                                            <th>TP ID</th>
                                            <th>TP Name</th>
                                            <th>District(s)</th>
                                            <th>TP Target</th>
                                            <th>Napkin Purchase</th>
                                            <th>Diaper Purchase</th>
                                            <th>Combined Purchase</th>
                                            <th>Level % <small>(above baseline)</small></th>
                                            <th>Combined Points <small>(PP)</small></th>
                                            <th>Cash Back <small>(per point)</small></th>
                                            <th>Total Cash Back</th>
                                            <th>Category</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php $__sno = 0; foreach ($rows as $row): $__sno++; ?>
                                        <tr>
                                            <td><?=$__sno?></td>
                                            <td><?=htmlspecialchars($row['tp_code'])?></td>
                                            <td><?=htmlspecialchars($row['name'])?></td>
                                            <td><?=htmlspecialchars($row['district_names'])?></td>
                                            <td class="num"><?=number_format($row['target'], 2)?></td>
                                            <td class="num"><?=number_format($row['napkin_purchase'], 2)?></td>
                                            <td class="num"><?=number_format($row['diaper_purchase'], 2)?></td>
                                            <td class="num combined-col"><?=number_format($row['combined'], 2)?></td>
                                            <td class="num"><?=$row['category'] === 'not_qualified' ? '&mdash;' : number_format($row['level_pct'], 1) . '%'?></td>
                                            <td class="num"><?=number_format($row['points'], 2)?></td>
                                            <td class="num"><?=$row['cashback_rate'] > 0 ? '&#8377;' . number_format($row['cashback_rate'], 2) : '&mdash;'?></td>
                                            <td class="num"><?=$row['cashback_rate'] > 0 ? '&#8377;' . number_format($row['total_cashback'], 2) : '&mdash;'?></td>
                                            <td>
                                                <span class="cat-badge cat-hoverable <?=$categoryBadgeClass[$row['category']]?>" data-stage-tip="<?=htmlspecialchars($row['stage_tip_html'], ENT_QUOTES)?>"><?=$categoryLabels[$row['category']]?></span>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <th colspan="4" style="text-align:right;">Page Total:</th>
                                            <th class="num" id="gbcFootTarget"></th>
                                            <th class="num" id="gbcFootNapkin"></th>
                                            <th class="num" id="gbcFootDiaper"></th>
                                            <th class="num" id="gbcFootCombined"></th>
                                            <th></th>
                                            <th class="num" id="gbcFootPoints"></th>
                                            <th></th>
                                            <th class="num" id="gbcFootCashBack"></th>
                                            <th></th>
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

    <div id="stageTipBox"></div>
    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/popper.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
    <script src="../../assets/plugins/select2/js/select2.full.min.js"></script>
    <script>
    $(function () {
        // Colour each option by its own GBC level (2026-12-04 ask — "category
        // ku specific pannu colour vechu") — same GBC_CATEGORY_THEME colour
        // every badge/current-stage highlight on this page already uses,
        // carried over via each <option>'s own data-color attribute.
        function gbcColourOption(opt) {
            var color = opt.element ? opt.element.getAttribute('data-color') : null;
            if (!opt.id || !color) { return opt.text; }
            return $('<span><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:' + color + ';margin-right:8px;vertical-align:middle;"></span>' + opt.text + '</span>');
        }
        $('#gbcCategorySelect').select2({
            width: '100%',
            minimumResultsForSearch: Infinity,
            templateResult: gbcColourOption,
            templateSelection: gbcColourOption
        });

        $('#gbcTable').DataTable({
            order: [[8, 'desc']],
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
                $('#gbcFootTarget').html(fmt(colTotal(4)));
                $('#gbcFootNapkin').html(fmt(colTotal(5)));
                $('#gbcFootDiaper').html(fmt(colTotal(6)));
                $('#gbcFootCombined').html(fmt(colTotal(7)));
                $('#gbcFootPoints').html(fmt(colTotal(9)));
                $('#gbcFootCashBack').html('&#8377;' + fmt(colTotal(11)));
            }
        });

        // Event delegation (not per-element binding) since DataTables pages
        // rows in/out of the visible DOM — same position:fixed floating-box
        // convention as shared/TpInvoiceHtml.php's #gstTipBox.
        var stageBox = document.getElementById('stageTipBox');
        $(document).on('mouseenter', '.cat-hoverable', function () {
            stageBox.innerHTML = this.getAttribute('data-stage-tip');
            stageBox.style.display = 'block';
        });
        $(document).on('mousemove', '.cat-hoverable', function (e) {
            stageBox.style.left = (e.clientX + 14) + 'px';
            stageBox.style.top = (e.clientY + 14) + 'px';
        });
        $(document).on('mouseleave', '.cat-hoverable', function () {
            stageBox.style.display = 'none';
        });
    });
    </script>
</body>
</html>

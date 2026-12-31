<?php
// TP Month-wise Target report — see include/TpMonthwiseTarget.php's header
// comment for the exact bug this fixes (a newly-assigned Firka's target
// must not be counted retroactively into months before it was assigned).
//
// 2027-01-01 ask: shown period-by-period as 4-month "GBC event" blocks
// (anchored to GBC_PROGRAM_FROM, Dec 2026), with Prev/Next 4-month
// navigation. Each month's own column is that month's own ISOLATED target
// (whatever Firka(s) the TP actually held that month per Manage Territory
// Partner's Assign Location history) — NOT a running/cumulative total
// (tried once, explicitly rejected by the user: "cumulative target nu varra
// kudathu... pona month oru firka vechu irupanga, athukana target amount
// pona montha column la irukanum" — last month's column shows last month's
// own Firka(s)' target, this month's column shows this month's own, based
// on whatever was actually added/removed in Assign Location).
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
include("config.php");
error_reporting(0);
require_once __DIR__ . '/include/TpMonthwiseTarget.php';
require_once __DIR__ . '/../shared/GbcQualifier.php';

const TMT_BLOCK_MONTHS = 4;
$anchorYm = date('Y-m', strtotime(GBC_PROGRAM_FROM));

$period_start = tmtValidateMonth($_GET['period_start'] ?? null, $anchorYm);
$period_end   = date('Y-m', strtotime($period_start . '-01 +' . (TMT_BLOCK_MONTHS - 1) . ' months'));
$prevPeriodStart = date('Y-m', strtotime($period_start . '-01 -' . TMT_BLOCK_MONTHS . ' months'));
$nextPeriodStart = date('Y-m', strtotime($period_start . '-01 +' . TMT_BLOCK_MONTHS . ' months'));

$months = tmtBuildMonthRange($period_start, $period_end);
$report = tmtComputeReport($db_conn, $months);
$rows = $report['tps'];
$grandTotalsByMonth = $report['grandTotalsByMonth'];
$grandTotal = $report['grandTotal'];

// District filter (multi-select, by name — matches $r['districts']' own
// values, which are already plain district names, not ids).
$allDistricts = [];
$distRes = $db_conn->query("
    SELECT DISTINCT d.id, d.name
    FROM partner_location_nodes n
    JOIN partner_location_nodes taluk ON taluk.id = n.parent_id
    JOIN partner_location_nodes division ON division.id = taluk.parent_id
    JOIN partner_location_nodes d ON d.id = division.parent_id
    WHERE n.target_amount IS NOT NULL AND n.target_amount > 0
    ORDER BY d.name ASC
");
while ($d = $distRes->fetch_assoc()) { $allDistricts[] = $d['name']; }

$selectedDistricts = array_values(array_filter((array)($_GET['district'] ?? [])));

$search = trim($_GET['search'] ?? '');
if ($search !== '') {
    $needle = mb_strtolower($search);
    $rows = array_values(array_filter($rows, function ($r) use ($needle) {
        if (str_contains(mb_strtolower($r['name']), $needle)) return true;
        if (str_contains(mb_strtolower((string)$r['tp_code']), $needle)) return true;
        foreach ($r['districts'] as $d) { if (str_contains(mb_strtolower($d), $needle)) return true; }
        foreach ($r['firkas'] as $f) { if (str_contains(mb_strtolower($f['name']), $needle)) return true; }
        return false;
    }));
}

if (!empty($selectedDistricts)) {
    $rows = array_values(array_filter($rows, function ($r) use ($selectedDistricts) {
        return count(array_intersect($r['districts'], $selectedDistricts)) > 0;
    }));
}

// 2026-12-30 ask: 269 TPs on one page is unwieldy — paginate, with a
// "Show N entries" selector (2027-01-01 ask) instead of a fixed count.
$allowedPerPage = [10, 25, 50, 100];
$perPage = (int)($_GET['per_page'] ?? 10);
if (!in_array($perPage, $allowedPerPage, true)) { $perPage = 10; }
$totalFiltered = count($rows);
$totalPages = max(1, (int)ceil($totalFiltered / $perPage));
$page = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$pagedRows = array_slice($rows, ($page - 1) * $perPage, $perPage);

function tmtPageUrl(int $p, string $period_start, string $search, array $district = [], int $per_page = 10): string {
    return '?' . http_build_query(['period_start' => $period_start, 'search' => $search, 'district' => $district, 'per_page' => $per_page, 'page' => $p]);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TP Month-wise Target Report</title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/plugins/select2/css/select2.min.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        .tmt-summary-strip { display:flex; gap:14px; flex-wrap:wrap; margin-bottom:18px; }
        .tmt-summary-tile { background:#fff; border-radius:10px; padding:14px 18px; box-shadow:0 2px 8px rgba(0,0,0,0.08); flex:1; min-width:180px; }
        .tmt-summary-tile .label { font-size:12px; color:#64748b; text-transform:uppercase; letter-spacing:.3px; }
        .tmt-summary-tile .value { font-size:20px; font-weight:700; color:#1e293b; }
        #tmtOverflow { width: 100%; overflow-x: auto; }
        .tmt-table th {
            background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
            font-weight: 600; white-space: nowrap; font-size: 13px;
            padding: 12px 8px; border-color: #dee2e6; color: #495057;
        }
        .tmt-table td {
            white-space: nowrap; font-size: 13px; padding: 10px 8px;
            vertical-align: middle; border-color: #dee2e6;
        }
        .tmt-table td.firkas-cell { white-space:normal; max-width:260px; }
        .tmt-month-col {
            background: linear-gradient(135deg, #e3f2fd 0%, #f0f8ff 100%);
            text-align: right;
        }
        .table-bordered.tmt-table { border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden; }
        .table-hover.tmt-table tbody tr:hover { background-color: rgba(0,123,255,0.05); transition: background-color 0.2s ease; }
        .card { border: none; box-shadow: 0 2px 12px rgba(0,0,0,0.08); border-radius: 12px; }
        .card-header { background: linear-gradient(135deg, #ffffff 0%, #f8f9fa 100%); border-bottom: 1px solid #e9ecef; border-radius: 12px 12px 0 0; }
        .pagination .page-link { border-radius: 6px; margin: 0 2px; border: none; background: #f8f9fa; color: #495057; font-weight: 500; }
        .pagination .page-item.active .page-link { background: #0d6efd; color: white; box-shadow: 0 2px 4px rgba(13,110,253,0.3); }
        .pagination .page-link:hover { background: #e9ecef; color: #495057; }
        .form-select-sm { border-radius: 6px; border-color: #ced4da; font-size: 13px; }
        .tmt-firka-chip { display:inline-block; background:#eef2ff; color:#3730a3; border-radius:6px; padding:1px 6px; margin:1px 2px 1px 0; font-size:11.5px; white-space:normal; }
        .tmt-firka-chip.new { background:#dcfce7; color:#166534; }
        .tmt-new-badge { font-size:10px; background:#16a34a; color:#fff; border-radius:4px; padding:0 4px; margin-left:3px; }
        .tmt-month-link { color:#1e293b; text-decoration:none; border-bottom:1px dashed #94a3b8; font-weight:600; }
        .tmt-month-link:hover, .tmt-month-link:focus { color:#2563eb; border-bottom-color:#2563eb; }
        .tmt-period-box {
            background: linear-gradient(135deg, #eef2ff 0%, #f5f7ff 100%);
            border: 1px solid #e0e7ff; border-radius: 10px;
            padding: 12px 20px; margin-bottom: 20px;
            display: flex; align-items: center; justify-content: center; gap: 16px; flex-wrap: wrap;
        }
        .tmt-period-box .tmt-period-label {
            font-size: 11px; font-weight: 700; color: #6366f1;
            text-transform: uppercase; letter-spacing: .5px; margin-right: 4px;
        }
        .tmt-period-box .tmt-period-value { font-weight: 700; font-size: 16px; color: #312e81; white-space: nowrap; }
        @media (max-width: 768px) {
            .tmt-table th, .tmt-table td { font-size: 12px; padding: 8px 4px; }
            .card-header .d-flex { flex-direction: column; gap: 10px; }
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
                <div class="row">
                    <div class="col">
                        <div class="page-description">
                            <h1>TP Month-wise Target Report</h1>
                        </div>
                    </div>
                </div>
                <p class="text-muted" style="margin-top:-10px;">Each month's target only counts a Firka from the month it was actually assigned to the TP — a Firka taken next month is not counted back into this month.</p>

                <div class="row">
                    <div class="col">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">Advanced Filters</h5>
                            </div>
                            <div class="card-body">
                                <form method="GET" id="tmtFilterForm">
                                    <input type="hidden" name="page" value="1">
                                    <input type="hidden" name="period_start" value="<?=htmlspecialchars($period_start)?>">

                                    <div class="tmt-period-box">
                                        <span class="tmt-period-label">GBC Event Period</span>
                                        <a class="btn btn-outline-secondary btn-sm" href="<?=htmlspecialchars(tmtPageUrl(1, $prevPeriodStart, $search, $selectedDistricts, $perPage))?>">&laquo; Prev 4</a>
                                        <span class="tmt-period-value"><?=htmlspecialchars($months[0]['label'])?> - <?=htmlspecialchars($months[count($months)-1]['label'])?></span>
                                        <a class="btn btn-outline-secondary btn-sm" href="<?=htmlspecialchars(tmtPageUrl(1, $nextPeriodStart, $search, $selectedDistricts, $perPage))?>">Next 4 &raquo;</a>
                                    </div>

                                    <div class="row mb-3 align-items-end">
                                        <div class="col-md-6 col-sm-6 mb-2">
                                            <label class="form-label">District</label>
                                            <select name="district[]" id="district_filter" class="form-control" multiple="multiple" style="width:100%;">
                                                <?php foreach ($allDistricts as $d): ?>
                                                <option value="<?=htmlspecialchars($d)?>" <?=in_array($d, $selectedDistricts, true) ? 'selected' : ''?>><?=htmlspecialchars($d)?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-6 col-sm-6 mb-2">
                                            <label class="form-label">Search (Name / Code / District / Firka)</label>
                                            <input type="text" name="search" value="<?=htmlspecialchars($search)?>" class="form-control" placeholder="Search...">
                                        </div>
                                    </div>
                                    <div class="d-flex gap-2 flex-wrap">
                                        <button type="submit" class="btn btn-primary"><i class="material-icons">search</i> Apply Filters</button>
                                        <a href="?" class="btn btn-secondary"><i class="material-icons">refresh</i> Reset All</a>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="tmt-summary-strip">
                    <div class="tmt-summary-tile">
                        <div class="label">TPs Shown</div>
                        <div class="value"><?=$totalFiltered?></div>
                    </div>
                    <div class="tmt-summary-tile">
                        <div class="label">Months Covered</div>
                        <div class="value"><?=count($months)?></div>
                    </div>
                    <div class="tmt-summary-tile">
                        <div class="label">Grand Total (<?=htmlspecialchars($months[0]['label'])?> - <?=htmlspecialchars($months[count($months)-1]['label'])?>)</div>
                        <div class="value">&#8377;<?=number_format($grandTotal, 0)?></div>
                    </div>
                </div>

                <div class="row">
                    <div class="col">
                        <div class="card">
                            <div class="card-header py-3 bg-white border-0">
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                    <form method="GET" class="d-flex align-items-center gap-2">
                                        <input type="hidden" name="period_start" value="<?=htmlspecialchars($period_start)?>">
                                        <input type="hidden" name="search" value="<?=htmlspecialchars($search)?>">
                                        <?php foreach ($selectedDistricts as $d): ?>
                                        <input type="hidden" name="district[]" value="<?=htmlspecialchars($d)?>">
                                        <?php endforeach; ?>
                                        <input type="hidden" name="page" value="1">
                                        <label class="mb-0 text-muted">Show:</label>
                                        <select name="per_page" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                                            <?php foreach ($allowedPerPage as $pp): ?>
                                            <option value="<?=$pp?>" <?=$perPage === $pp ? 'selected' : ''?>><?=$pp?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <label class="mb-0 text-muted">entries</label>
                                    </form>
                                    <div class="text-muted small">
                                        Showing <?=count($pagedRows)?> of <?=$totalFiltered?> TPs — Page <?=$page?> of <?=$totalPages?>
                                    </div>
                                </div>
                            </div>
                            <div class="card-body">
                <?php if (empty($rows)): ?>
                    <div class="alert alert-warning mb-0">No Territory Partners with a target-bearing Firka found for this filter.</div>
                <?php else: ?>
                <div id="tmtOverflow">
                    <table class="table table-bordered table-hover table-sm tmt-table">
                        <thead>
                            <tr>
                                <th style="width:50px;">S.No</th>
                                <th style="min-width:170px;">TP Name</th>
                                <th>TP Code</th>
                                <th>District(s)</th>
                                <th style="min-width:220px;">Firka(s) Taken</th>
                                <th class="text-end">Current Monthly Target</th>
                                <?php foreach ($months as $m): ?>
                                <th class="text-end tmt-month-col"><?=htmlspecialchars($m['label'])?></th>
                                <?php endforeach; ?>
                                <th class="text-end">Period Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pagedRows as $i => $r): ?>
                            <tr>
                                <td><?=($page - 1) * $perPage + $i + 1?></td>
                                <td><?=htmlspecialchars($r['name'])?></td>
                                <td><?=htmlspecialchars((string)$r['tp_code'])?></td>
                                <td><?=htmlspecialchars(implode(', ', $r['districts']))?></td>
                                <td class="firkas-cell">
                                    <?php foreach ($r['firkas'] as $f):
                                        $assignedWithinRange = $f['assigned_ym'] >= $months[0]['ym'] && $f['assigned_ym'] <= $months[count($months)-1]['ym'];
                                    ?>
                                    <span class="tmt-firka-chip<?=$assignedWithinRange ? ' new' : ''?>" title="Assigned <?=htmlspecialchars(date('d-M-Y', strtotime($f['assigned_at'])))?> &#8377;<?=number_format($f['target'],0)?>/mo">
                                        <?=htmlspecialchars($f['name'])?>
                                        <?php if ($assignedWithinRange): ?><span class="tmt-new-badge">NEW <?=htmlspecialchars($f['assigned_ym'])?></span><?php endif; ?>
                                    </span>
                                    <?php endforeach; ?>
                                </td>
                                <td class="text-end"><b>&#8377;<?=number_format($r['current_target'], 0)?></b></td>
                                <?php foreach ($months as $m):
                                    $bd = $r['monthly_breakdown'][$m['ym']] ?? [];
                                    if (empty($bd)) {
                                        $popoverContent = 'No Firka held this month.';
                                    } else {
                                        $lines = array_map(fn($f) => htmlspecialchars($f['name']) . ': &#8377;' . number_format($f['target'], 0), $bd);
                                        $popoverContent = implode('<br>', $lines);
                                    }
                                ?>
                                <td class="text-end tmt-month-col">
                                    <a href="#" class="tmt-month-link" tabindex="0" role="button"
                                       data-bs-toggle="popover" data-bs-trigger="focus" data-bs-html="true"
                                       data-bs-title="<?=htmlspecialchars($m['label'])?> — Firka(s) counted"
                                       data-bs-content="<?=htmlspecialchars($popoverContent)?>">
                                        &#8377;<?=number_format($r['monthly'][$m['ym']], 0)?>
                                    </a>
                                </td>
                                <?php endforeach; ?>
                                <td class="text-end"><b>&#8377;<?=number_format($r['period_total'], 0)?></b></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr style="background:#e9ecef; font-weight:bold;">
                                <td colspan="5" class="text-end">Grand Total:</td>
                                <td class="text-end"></td>
                                <?php foreach ($months as $m): ?>
                                <td class="text-end tmt-month-col">&#8377;<?=number_format($grandTotalsByMonth[$m['ym']], 0)?></td>
                                <?php endforeach; ?>
                                <td class="text-end">&#8377;<?=number_format($grandTotal, 0)?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <?php if ($totalPages > 1): ?>
                <nav aria-label="TP target report pagination" style="margin-top:14px;">
                    <ul class="pagination justify-content-center">
                        <li class="page-item<?=$page <= 1 ? ' disabled' : ''?>">
                            <a class="page-link" href="<?=htmlspecialchars(tmtPageUrl($page - 1, $period_start, $search, $selectedDistricts, $perPage))?>">&laquo; Prev</a>
                        </li>
                        <?php
                        $windowStart = max(1, $page - 3);
                        $windowEnd = min($totalPages, $page + 3);
                        if ($windowStart > 1) { echo '<li class="page-item"><a class="page-link" href="' . htmlspecialchars(tmtPageUrl(1, $period_start, $search, $selectedDistricts, $perPage)) . '">1</a></li>'; if ($windowStart > 2) echo '<li class="page-item disabled"><span class="page-link">...</span></li>'; }
                        for ($p = $windowStart; $p <= $windowEnd; $p++):
                        ?>
                        <li class="page-item<?=$p === $page ? ' active' : ''?>">
                            <a class="page-link" href="<?=htmlspecialchars(tmtPageUrl($p, $period_start, $search, $selectedDistricts, $perPage))?>"><?=$p?></a>
                        </li>
                        <?php endfor;
                        if ($windowEnd < $totalPages) { if ($windowEnd < $totalPages - 1) echo '<li class="page-item disabled"><span class="page-link">...</span></li>'; echo '<li class="page-item"><a class="page-link" href="' . htmlspecialchars(tmtPageUrl($totalPages, $period_start, $search, $selectedDistricts, $perPage)) . '">' . $totalPages . '</a></li>'; }
                        ?>
                        <li class="page-item<?=$page >= $totalPages ? ' disabled' : ''?>">
                            <a class="page-link" href="<?=htmlspecialchars(tmtPageUrl($page + 1, $period_start, $search, $selectedDistricts, $perPage))?>">Next &raquo;</a>
                        </li>
                    </ul>
                </nav>
                <?php endif; ?>
                <?php endif; ?>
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
    <script src="../../assets/plugins/select2/js/select2.full.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('[data-bs-toggle="popover"]').forEach(function (el) {
                new bootstrap.Popover(el);
            });
        });
        $(function () {
            $('#district_filter').select2({
                placeholder: 'All Districts',
                allowClear: true,
                closeOnSelect: false,
                width: '100%'
            });
        });
    </script>
</body>
</html>

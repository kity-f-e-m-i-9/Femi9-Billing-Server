<?php
// District-wise Active TP Target report — user-requested (2026-12-09):
// for a given date range (default 01-11-2026 to 30-11-2026), per District
// show how many TPs were active in that period, list each TP's name, and
// their own target amount FOR THAT DISTRICT (not their whole combined
// target across every district they're assigned to — a Firka's
// target_amount lives on partner_location_nodes, so a multi-district TP's
// target is split correctly per district by only summing the Firka nodes
// that actually fall under each district).
//
// "Active at any point during that period" (2026-12-09, corrected twice —
// first to stop reading today's is_active snapshot and use real history
// instead; then further corrected per explicit user confirmation via
// AskUserQuestion: a TP who was Inactive on day 1 but switched Active
// partway through the range — e.g. turned active on the 15th — must still
// be INCLUDED with their FULL target amount, not excluded just because
// they weren't active for the whole range) — uses the real
// territory_partner_status_log table (id, territory_partner_id,
// old_is_active, new_is_active, changed_at), which logs every single
// active/inactive toggle with a timestamp. A TP qualifies if there is ANY
// moment within [period_start, period_end] (clipped to when they actually
// existed — created_at/deleted_at) where they were Active.
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
include("config.php");
error_reporting(0);
require_once __DIR__ . '/../shared/DistrictActiveTpTarget.php';

$from_date = datrValidateDate($_GET['from_date'] ?? null, '2026-11-01');
$to_date   = datrValidateDate($_GET['to_date'] ?? null, '2026-11-30');
if (strtotime($from_date) > strtotime($to_date)) {
    [$from_date, $to_date] = [$to_date, $from_date];
}
$period_start = $from_date . ' 00:00:00';
$period_end   = $to_date . ' 23:59:59';

$report = datrComputeReport($db_conn, $period_start, $period_end);
$byDistrict = $report['byDistrict'];
$grandTpCount = $report['grandTpCount'];
$grandTotalTarget = $report['grandTotalTarget'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>District-wise Active TP Target Report</title>
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        .datr-filter-card { background:#fff; border-radius:10px; padding:16px 18px; box-shadow:0 2px 8px rgba(0,0,0,0.08); margin-bottom:18px; }
        .datr-district-card { background:#fff; border-radius:10px; box-shadow:0 2px 8px rgba(0,0,0,0.08); margin-bottom:18px; overflow:hidden; }
        .datr-district-head { background:#2563eb; color:#fff; padding:12px 18px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; }
        .datr-district-head .name { font-size:16px; font-weight:700; }
        .datr-district-head .meta { font-size:13px; opacity:0.9; }
        .datr-table { width:100%; margin:0; }
        .datr-table th { background:#f1f5f9; font-size:12.5px; text-transform:uppercase; letter-spacing:.3px; }
        .datr-summary-strip { display:flex; gap:14px; flex-wrap:wrap; margin-bottom:18px; }
        .datr-summary-tile { background:#fff; border-radius:10px; padding:14px 18px; box-shadow:0 2px 8px rgba(0,0,0,0.08); flex:1; min-width:180px; }
        .datr-summary-tile .label { font-size:12px; color:#64748b; text-transform:uppercase; letter-spacing:.3px; }
        .datr-summary-tile .value { font-size:22px; font-weight:700; color:#1e293b; }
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
                <h4 class="m-b-lg">District-wise Active TP Target Report</h4>

                <form method="GET" class="datr-filter-card d-flex flex-wrap align-items-end" style="gap:14px;">
                    <div>
                        <label class="d-block">From Date</label>
                        <input type="date" name="from_date" value="<?=htmlspecialchars($from_date)?>" class="form-control">
                    </div>
                    <div>
                        <label class="d-block">To Date</label>
                        <input type="date" name="to_date" value="<?=htmlspecialchars($to_date)?>" class="form-control">
                    </div>
                    <div>
                        <button type="submit" class="btn btn-primary">Apply</button>
                    </div>
                    <div>
                        <a class="btn btn-success" href="export-district-active-tp-target-xlsx.php?from_date=<?=urlencode($from_date)?>&to_date=<?=urlencode($to_date)?>">
                            <i class="material-icons-outlined" style="font-size:16px;vertical-align:text-bottom;">file_download</i> Export Excel
                        </a>
                    </div>
                </form>

                <div class="datr-summary-strip">
                    <div class="datr-summary-tile">
                        <div class="label">Districts</div>
                        <div class="value"><?=count($byDistrict)?></div>
                    </div>
                    <div class="datr-summary-tile">
                        <div class="label">Active TPs (district rows)</div>
                        <div class="value"><?=$grandTpCount?></div>
                    </div>
                    <div class="datr-summary-tile">
                        <div class="label">Total Target Amount</div>
                        <div class="value">&#8377;<?=number_format($grandTotalTarget, 0)?></div>
                    </div>
                </div>

                <?php if (empty($byDistrict)): ?>
                    <div class="alert alert-info">No active Territory Partners with a district-assigned target found for <?=htmlspecialchars($from_date)?> to <?=htmlspecialchars($to_date)?>.</div>
                <?php endif; ?>

                <?php foreach ($byDistrict as $d): ?>
                <div class="datr-district-card">
                    <div class="datr-district-head">
                        <div class="name"><?=htmlspecialchars($d['name'])?></div>
                        <div class="meta"><?=count($d['tps'])?> Active TPs &middot; Total Target &#8377;<?=number_format($d['total_target'], 0)?></div>
                    </div>
                    <table class="table table-bordered datr-table">
                        <thead>
                            <tr>
                                <th style="width:60px;">S.No</th>
                                <th>TP Name</th>
                                <th>TP Code</th>
                                <th class="text-end" style="width:200px;">Target Amount (<?=htmlspecialchars($d['name'])?>)</th>
                                <th class="text-end" style="width:140px;">Active Days (in range)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($d['tps'] as $i => $t): ?>
                            <tr>
                                <td><?=$i + 1?></td>
                                <td><?=htmlspecialchars($t['tp_name'])?></td>
                                <td><?=htmlspecialchars($t['tp_code'])?></td>
                                <td class="text-end">&#8377;<?=number_format((float)$t['tp_district_target'], 2)?></td>
                                <td class="text-end"><?=(int)$t['active_days']?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="3" class="text-end"><b>Total</b></td>
                                <td class="text-end"><b>&#8377;<?=number_format($d['total_target'], 2)?></b></td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <?php endforeach; ?>

            </div>
        </div>
    </div>

    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/popper.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
</body>
</html>

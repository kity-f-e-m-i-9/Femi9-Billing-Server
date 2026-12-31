<?php
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "salesbdm", (int)$Login_user_IDvl, "kpi", "view");
include("config.php");
require_once __DIR__ . '/../shared/TpStaffFeedback.php';
error_reporting(0);
date_default_timezone_set("Asia/Kolkata");

// Date filter — URL-ல ?from_date=...&to_date=... வந்தா அதை எடுக்கும்,
// இல்லைனா இந்த மாதத்தின் 1st தேதி முதல் இன்னைக்கு வரைக்கும் default.
$fromDate = $_GET['from_date'] ?? date('Y-m-01');
$toDate   = $_GET['to_date']   ?? date('Y-m-d');

// $salesBdmID ஏற்கனவே config.php-ல set ஆகிடுச்சு (logged-in BDM-ஓட id) —
// company bridge view-ல bridged BDM-ஓட id-வே இதில் வரும்.
$myScore = getCumulativeTpFeedbackScore($db_conn, 'salesbdm', (int)$salesBdmID, $fromDate, $toDate);

// Per-TP breakdown (which TP gave how much) is shown ONLY when Company is
// viewing via the Login-as-SalesBDM bridge — never on the BDM's own direct
// login, by design (shared/TpStaffFeedback.php's own top comment).
$canSeeBreakdown = !empty($_SESSION['LOGGED_IN_VIA_COMPANY']) || !empty($_companyBridgeView);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sales KPI : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="../../assets/images/neptune.png">
    <style>
        .kpi-card { border-radius:10px; box-shadow:0 2px 8px rgba(0,0,0,.08); border:none; margin-bottom:20px; }
        .filter-bar { background:#fff; border-radius:10px; padding:18px 20px; box-shadow:0 1px 6px rgba(0,0,0,.07); margin-bottom:20px; }
        table.dataTable thead th { background:#f8f9fa; font-weight:600; }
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
                                        <tr><td>Sales BDM KPI<?php echo $canSeeBreakdown ? ' — ' . htmlspecialchars($result_LoGuserDtails['bdm_name'] ?? '', ENT_QUOTES, 'UTF-8') : ''; ?></td></tr>
                                    </table>
                                </h1>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($_companyBridgeView)): ?>
                        <div class="alert alert-info" style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;">
                            <span><i class="material-icons-outlined" style="vertical-align:middle;font-size:17px;">visibility</i> Viewing <b><?php echo htmlspecialchars($result_LoGuserDtails['bdm_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>'s</b> KPI (read-only).</span>
                        </div>
                    <?php endif; ?>

                    <div class="filter-bar">
                        <form method="GET">
                            <div class="row g-2 align-items-end">
                                <div class="col-auto">
                                    <label class="form-label mb-1">From Date</label>
                                    <input type="date" name="from_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars($fromDate, ENT_QUOTES, 'UTF-8'); ?>">
                                </div>
                                <div class="col-auto">
                                    <label class="form-label mb-1">To Date</label>
                                    <input type="date" name="to_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars($toDate, ENT_QUOTES, 'UTF-8'); ?>">
                                </div>
                                <div class="col-auto">
                                    <button type="submit" class="btn btn-primary btn-sm">
                                        <i class="material-icons" style="vertical-align:middle;font-size:16px">search</i> Filter
                                    </button>
                                    <a href="salesbdm-kpi" class="btn btn-secondary btn-sm ms-1">Reset</a>
                                </div>
                            </div>
                        </form>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="card kpi-card">
                                <div class="card-body">
                                    <h6>⭐ Your Total Score</h6>
                                    <p class="text-muted" style="font-size:12px;">
                                        Average TP feedback score for the selected date range (out of 5 per rating).
                                    </p>
                                    <div class="d-flex justify-content-between">
                                        <div>
                                            <small class="text-muted">AVERAGE SCORE</small><br>
                                            <strong style="font-size:18px;">
                                                <?php echo $myScore['count'] > 0 ? number_format($myScore['avg_score_5'], 1) . ' / 5' : 'No ratings yet'; ?>
                                            </strong>
                                        </div>
                                        <div>
                                            <small class="text-muted">RATINGS RECEIVED</small><br>
                                            <strong style="font-size:18px;"><?php echo (int)$myScore['count']; ?></strong>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if ($canSeeBreakdown): ?>
                    <div class="row">
                        <div class="col-12">
                            <div class="card kpi-card">
                                <div class="card-body">
                                    <h6>Per-TP Breakdown <small class="text-muted" style="font-size:11px;">(visible to Company only)</small></h6>
                                    <?php if ($myScore['count'] === 0): ?>
                                        <div class="alert alert-info mb-0">No ratings yet in this date range.</div>
                                    <?php else: ?>
                                    <div class="table-responsive">
                                        <table id="kpiTable" class="table table-striped" style="width:100%;">
                                            <thead>
                                                <tr>
                                                    <th>S.No</th>
                                                    <th>TP Name</th>
                                                    <th>TP Code</th>
                                                    <th>For Month</th>
                                                    <th>Given On (IST)</th>
                                                    <th>Score (/5)</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($myScore['rows'] as $_i => $_r): ?>
                                                <tr>
                                                    <td><?php echo $_i + 1; ?></td>
                                                    <td><?php echo htmlspecialchars($_r['tp_name'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                                    <td><?php echo htmlspecialchars($_r['tp_code'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                                    <td><?php echo htmlspecialchars($_r['period_month'], ENT_QUOTES, 'UTF-8'); ?></td>
                                                    <td><?php echo !empty($_r['submitted_at']) ? date('d-m-Y h:i A', strtotime($_r['submitted_at'])) : '-'; ?></td>
                                                    <td style="font-weight:600;"><?php echo number_format((float)$_r['score_5'], 1); ?></td>
                                                </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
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
<script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
<link href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<script src="../../assets/js/main.min.js"></script>
<script>
$(function(){
    $('#kpiTable').DataTable({
        order: [],
        pageLength: 25,
        language: { emptyTable: 'No data found' }
    });
});
</script>
</body>
</html>

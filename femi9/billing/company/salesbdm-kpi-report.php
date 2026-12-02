<?php
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('salesbdm_manage');
require_once __DIR__ . '/../shared/TpStaffFeedback.php';
error_reporting(0);

$fromDate = $_GET['from'] ?? date('Y-m-01');
$toDate   = $_GET['to']   ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) $fromDate = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate))   $toDate   = date('Y-m-d');

$staffRows = $db_conn->query("
    SELECT bs.id, bs.bdm_name, bs.zone, bs.account_status, mgr.bdm_name AS manager_name
    FROM sales_bdm_staff bs
    LEFT JOIN sales_bdm_staff mgr ON mgr.id = bs.manager_id
    ORDER BY bs.bdm_name ASC
")->fetch_all(MYSQLI_ASSOC);

$rows = [];
foreach ($staffRows as $r) {
    $score = getCumulativeTpFeedbackScore($db_conn, 'salesbdm', (int)$r['id'], $fromDate, $toDate);
    $rows[] = [
        'id' => (int)$r['id'], 'name' => $r['bdm_name'], 'zone' => $r['zone'] ?? '',
        'manager_name' => $r['manager_name'], 'status' => $r['account_status'],
        'count' => $score['count'], 'avg' => $score['avg_score_5'],
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sales BDM KPI : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        .mt { width:100%; border-collapse:collapse; font-size:13px; }
        .mt th { background:#f7f7f6; font-weight:600; color:#52514e; padding:8px 11px; text-align:left; border-bottom:1px solid #e1e0d9; white-space:nowrap; font-size:11.5px; text-transform:uppercase; letter-spacing:.3px; }
        .mt td { padding:8px 11px; border-bottom:1px solid #e1e0d9; vertical-align:middle; }
        .mis-filter { background:#fff; border:1px solid rgba(11,11,11,0.10); border-radius:10px; padding:14px 18px; margin-bottom:20px; }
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
                                <h1><table class="headertble"><tr><td>Sales BDM KPI</td></tr></table></h1>
                            </div>
                        </div>
                    </div>

                    <div class="mis-filter">
                        <form method="get" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">
                            <div>
                                <label style="font-size:12px;font-weight:600;display:block;margin-bottom:3px;">From</label>
                                <input type="date" name="from" value="<?php echo htmlspecialchars($fromDate); ?>" class="form-control form-control-sm">
                            </div>
                            <div>
                                <label style="font-size:12px;font-weight:600;display:block;margin-bottom:3px;">To</label>
                                <input type="date" name="to" value="<?php echo htmlspecialchars($toDate); ?>" class="form-control form-control-sm">
                            </div>
                            <div><button type="submit" class="btn btn-primary btn-sm">Apply</button></div>
                        </form>
                    </div>

                    <div class="card">
                        <div class="card-header"><h5 class="card-title" style="margin:0;font-size:14px;">TP Feedback Score — Sales BDM wise</h5></div>
                        <div class="card-body" style="overflow-x:auto;">
                            <p class="snote">Click "View Breakdown" to see exactly which TP gave what score, and when (IST).</p>
                            <table class="mt" id="bdmKpiTable">
                                <thead>
                                    <tr>
                                        <th>BDM</th>
                                        <th>Zone</th>
                                        <th>Reports To</th>
                                        <th>Status</th>
                                        <th>Ratings Received</th>
                                        <th>Average Score (/5)</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php if (empty($rows)): ?>
                                    <tr><td colspan="7" class="text-muted">No Sales BDM found.</td></tr>
                                <?php else: foreach ($rows as $r):
                                    $breakdownUrl = 'view-bdm-dashboard.php?bdm_id=' . $r['id'] . '&target=kpi&from_date=' . urlencode($fromDate) . '&to_date=' . urlencode($toDate);
                                ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($r['name']); ?></td>
                                        <td><?php echo $r['zone'] ? htmlspecialchars($r['zone']) : '<span class="text-muted">—</span>'; ?></td>
                                        <td><?php echo $r['manager_name'] ? htmlspecialchars($r['manager_name']) : '<span class="text-muted">—</span>'; ?></td>
                                        <td><?php echo $r['status'] === 'active' ? '<span style="color:#0ca30c;font-weight:600;">Active</span>' : '<span style="color:#d03b3b;font-weight:600;">Inactive</span>'; ?></td>
                                        <td><?php echo (int)$r['count']; ?></td>
                                        <td><?php echo $r['count'] > 0 ? number_format($r['avg'], 1) : '-'; ?></td>
                                        <td><a href="<?php echo $breakdownUrl; ?>" class="btn btn-sm btn-outline-primary">View Breakdown</a></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                                </tbody>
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
<script src="../../assets/js/custom.js"></script>
</body>
</html>

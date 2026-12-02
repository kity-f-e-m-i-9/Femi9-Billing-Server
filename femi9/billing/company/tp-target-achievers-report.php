<?php
// TP Target Achievers Report — user-requested: per calendar month, list
// every Territory Partner whose Shop Invoice amount for that month is >=
// their own monthly target amount (target = SUM(target_amount) across every
// Firka assigned to them, same definition tp-bonus-points-calculator.php and
// company/include/TpRewardPointsData.php already use — NOT date-scoped,
// since a TP's assigned-area target doesn't change month to month).
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
include("config.php");
error_reporting(0);

// Reuses the same 0.1% Napkin-only points rate as reward_points_tp.php's
// October/November Pts columns — user-requested, same formula here too.
require_once __DIR__ . '/include/TpRewardPointsData.php';

// User-requested (2026-11-30): From/To picked as real calendar DATES, not
// a month-picker — the underlying scoring is still per full calendar month
// (target is a monthly figure), so only the Y-m part of each picked date is
// actually used to build the month range below.
function validateDate_taa(?string $d, string $default): string {
    if (empty($d)) return $default;
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : $default;
}

$from_date = validateDate_taa($_GET['from_date'] ?? null, date('Y-m-01'));
$to_date   = validateDate_taa($_GET['to_date'] ?? null, date('Y-m-d'));
if (strtotime($from_date) > strtotime($to_date)) {
    [$from_date, $to_date] = [$to_date, $from_date];
}
$from_month = date('Y-m', strtotime($from_date));
$to_month   = date('Y-m', strtotime($to_date));

// Product Type filter (2026-11-30, user-requested: "napkin aprm diaper
// filter poda sonna") — when set, a TP is judged against their target using
// ONLY that category's invoiced amount (not Napkin+Diaper combined), and
// the Shop-wise modal narrows to only invoices that actually carry that
// category.
$selected_product_type = $_GET['product_type'] ?? '';
if (!in_array($selected_product_type, ['napkin', 'diaper'], true)) { $selected_product_type = ''; }

// Every calendar month in [$from_month, $to_month], inclusive.
$months = [];
$cursor = strtotime($from_month . '-01');
$endTs  = strtotime($to_month . '-01');
while ($cursor <= $endTs) {
    $months[] = date('Y-m', $cursor);
    $cursor = strtotime('+1 month', $cursor);
}

// TP target amount — fixed, same for every month (see file header comment).
$tpTargets = []; // tp_id => ['name','tp_code','mobile','district_names','target_amount']
$res = $db_conn->query("
    SELECT tp.id, tp.tp_id AS tp_code, tp.name, tp.mobile,
           GROUP_CONCAT(DISTINCT district.name ORDER BY district.name SEPARATOR ', ') AS district_names,
           COALESCE(SUM(leaf.target_amount), 0) AS target_amount
    FROM territory_partners tp
    LEFT JOIN territory_partner_locations tpl ON tpl.territory_partner_id = tp.id
    LEFT JOIN partner_location_nodes leaf     ON leaf.id = tpl.location_id
    LEFT JOIN partner_location_nodes taluk    ON taluk.id = leaf.parent_id
    LEFT JOIN partner_location_nodes division ON division.id = taluk.parent_id
    LEFT JOIN partner_location_nodes district ON district.id = division.parent_id
    WHERE tp.is_active = 1 AND tp.deleted_at IS NULL
    GROUP BY tp.id
    HAVING target_amount > 0
");
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $tpTargets[(int)$r['id']] = [
            'name'            => $r['name'],
            'tp_code'         => $r['tp_code'],
            'mobile'          => $r['mobile'],
            'district_names'  => $r['district_names'] ?: '',
            'target_amount'   => (float)$r['target_amount'],
        ];
    }
}

// Shop Invoice amount per TP, per calendar month in range — one query.
// Napkin/Diaper split added 2026-11-30 (user-requested), same correlated
// per-invoice subquery convention as tp-shop-invoice-report.php.
function tpShopInvoiceByMonth(mysqli $db_conn, string $monthStart, string $monthEnd): array {
    $stmt = $db_conn->prepare("
        SELECT ui.from_user_id AS tp_id,
               COALESCE(SUM(ui.total), 0) AS achieved,
               COALESCE(SUM((
                   SELECT SUM(uii.total) FROM user_invoice_items uii JOIN products p ON p.id = uii.pr_id
                   WHERE uii.inv_id = ui.inv_id AND p.category = 'napkin'
               )), 0) AS napkin_total,
               COALESCE(SUM((
                   SELECT SUM(uii.total) FROM user_invoice_items uii JOIN products p ON p.id = uii.pr_id
                   WHERE uii.inv_id = ui.inv_id AND p.category = 'diaper'
               )), 0) AS diaper_total
        FROM user_invoice ui
        WHERE ui.from_user_type = 'territory_partner' AND ui.to_user_type = 'shop'
          AND ui.sub_total > 0 AND ui.`date` BETWEEN ? AND ?
        GROUP BY ui.from_user_id
    ");
    $stmt->bind_param('ss', $monthStart, $monthEnd);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r['tp_id']] = [
            'achieved' => (float)$r['achieved'],
            'napkin'   => (float)$r['napkin_total'],
            'diaper'   => (float)$r['diaper_total'],
        ];
    }
    return $out;
}

// Invoice-wise split of one TP's Shop Invoice amount for one month —
// user-requested ("shop wise ahh also pakkanum"), rebuilt 2026-11-30 from
// shop-grouped to one-row-per-invoice (S.No + clickable Invoice Number +
// Napkin/Diaper split) so each contributing invoice can be opened directly.
function tpInvoiceWiseBreakdown(mysqli $db_conn, int $tpId, string $monthStart, string $monthEnd, string $productType = ''): array {
    $catFilter = '';
    if ($productType !== '') {
        $catFilter = " AND EXISTS (
            SELECT 1 FROM user_invoice_items uii2 JOIN products p2 ON p2.id = uii2.pr_id
            WHERE uii2.inv_id = ui.inv_id AND p2.category = '" . $db_conn->real_escape_string($productType) . "'
        )";
    }
    $stmt = $db_conn->prepare("
        SELECT ui.inv_id, ui.inv_number, COALESCE(s.name, '(unknown shop)') AS shop_name,
               COALESCE(s.mobile_number, '') AS shop_mobile, ui.total AS total_amount,
               COALESCE((
                   SELECT SUM(uii.total) FROM user_invoice_items uii JOIN products p ON p.id = uii.pr_id
                   WHERE uii.inv_id = ui.inv_id AND p.category = 'napkin'
               ), 0) AS napkin_amount,
               COALESCE((
                   SELECT SUM(uii.total) FROM user_invoice_items uii JOIN products p ON p.id = uii.pr_id
                   WHERE uii.inv_id = ui.inv_id AND p.category = 'diaper'
               ), 0) AS diaper_amount
        FROM user_invoice ui
        LEFT JOIN shop s ON s.temp_id = ui.to_user_id
        WHERE ui.from_user_type = 'territory_partner' AND ui.from_user_id = ? AND ui.to_user_type = 'shop'
          AND ui.sub_total > 0 AND ui.`date` BETWEEN ? AND ?" . $catFilter . "
        ORDER BY s.name ASC, ui.inv_number ASC
    ");
    $stmt->bind_param('iss', $tpId, $monthStart, $monthEnd);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

$monthSections = [];
foreach ($months as $ym) {
    $monthStart = $ym . '-01';
    $monthEnd   = date('Y-m-t', strtotime($monthStart));
    $achievedByTp = tpShopInvoiceByMonth($db_conn, $monthStart, $monthEnd);

    $rows = [];
    foreach ($tpTargets as $tpId => $t) {
        $tpStats = $achievedByTp[$tpId] ?? ['achieved' => 0.0, 'napkin' => 0.0, 'diaper' => 0.0];
        // When a Product Type is picked, a TP is judged (threshold + %
        // Achieved) on ONLY that category's amount against their (unchanged)
        // full target — "Total Invoiced" below still always shows the real
        // Napkin+Diaper combined figure.
        $judgedAchieved = $selected_product_type === 'napkin' ? $tpStats['napkin']
                         : ($selected_product_type === 'diaper' ? $tpStats['diaper']
                         : $tpStats['achieved']);
        if ($judgedAchieved >= $t['target_amount']) {
            $rows[] = array_merge($t, [
                'tp_id'    => $tpId,
                'achieved' => $tpStats['achieved'],
                'napkin'   => $tpStats['napkin'],
                'diaper'   => $tpStats['diaper'],
                'pct'      => round($judgedAchieved / $t['target_amount'] * 100, 1),
                'shops'    => tpInvoiceWiseBreakdown($db_conn, $tpId, $monthStart, $monthEnd, $selected_product_type),
            ]);
        }
    }
    usort($rows, fn($a, $b) => $b['achieved'] <=> $a['achieved']);

    $monthSections[] = [
        'ym'    => $ym,
        'label' => date('F Y', strtotime($monthStart)),
        'rows'  => $rows,
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TP Target Achievers Report : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        .filter-card { background: linear-gradient(135deg,#667eea 0%,#764ba2 100%); color:#fff; border-radius:10px; padding:18px 20px; margin-bottom:20px; }
        .filter-card .form-label { color:#fff; font-weight:500; margin-bottom:5px; }
        .filter-card .form-control { background:rgba(255,255,255,0.95); border:none; border-radius:6px; }
        .month-card { background:#fff; border-radius:10px; box-shadow:0 2px 10px rgba(0,0,0,0.06); margin-bottom:22px; overflow:hidden; }
        .month-card-header { background:#eef0ff; color:#374151; font-weight:700; font-size:15px; padding:12px 18px; display:flex; justify-content:space-between; align-items:center; }
        .month-table { width:100%; border-collapse:collapse; }
        .month-table th, .month-table td { padding:8px 12px; border:1px solid #e5e7eb; font-size:13px; }
        .month-table th { background:#f9fafb; font-weight:600; text-align:center; }
        .month-table td.num { text-align:right; }
        .pct-badge { background:#10b981; color:#fff; font-size:11px; padding:2px 8px; border-radius:10px; font-weight:600; }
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
                                    <h1><table class="headertble"><tr><td>TP Target Achievers Report</td></tr></table></h1>
                                </div>
                            </div>
                        </div>
                        <p class="text-muted" style="font-size:12.5px;margin-top:-8px;">
                            Lists every Territory Partner whose Shop Invoice amount for a month is equal to or more than their own monthly target amount. One section per month below; each month is scored independently.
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
                                            <div class="col-md-2">
                                                <label class="form-label">Product Type</label>
                                                <select name="product_type" class="form-control">
                                                    <option value="" <?=$selected_product_type === '' ? 'selected' : ''?>>All Products</option>
                                                    <option value="napkin" <?=$selected_product_type === 'napkin' ? 'selected' : ''?>>Napkin</option>
                                                    <option value="diaper" <?=$selected_product_type === 'diaper' ? 'selected' : ''?>>Diaper</option>
                                                </select>
                                            </div>
                                            <div class="col-auto">
                                                <button type="submit" class="btn btn-light font-weight-bold">
                                                    <i class="material-icons" style="vertical-align:middle;font-size:17px;">filter_list</i> Filter
                                                </button>
                                            </div>
                                            <div class="col-auto">
                                                <a href="export-tp-target-achievers-xlsx.php?from_month=<?=urlencode($from_month)?>&to_month=<?=urlencode($to_month)?>&product_type=<?=urlencode($selected_product_type)?>" class="btn btn-success font-weight-bold">
                                                    <i class="material-icons" style="vertical-align:middle;font-size:17px;">download</i> Export Excel (one sheet per month)
                                                </a>
                                            </div>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>

                        <?php foreach ($monthSections as $section): ?>
                        <div class="month-card">
                            <div class="month-card-header">
                                <span><?=htmlspecialchars($section['label'])?></span>
                                <span style="font-size:12px;font-weight:600;color:#6b7280;"><?=count($section['rows'])?> TP(s) met/exceeded target</span>
                            </div>
                            <?php if (empty($section['rows'])): ?>
                            <div style="padding:16px;color:#9ca3af;font-size:13px;">No TP met their target this month.</div>
                            <?php else: ?>
                            <div style="overflow-x:auto;">
                                <table class="month-table month-datatable" id="monthTable_<?=htmlspecialchars($section['ym'])?>" style="width:100%;">
                                    <thead>
                                        <tr>
                                            <th>S.No</th>
                                            <th>TP Name</th>
                                            <th>TP Code</th>
                                            <th>Mobile</th>
                                            <th>District(s)</th>
                                            <th>Target Amount</th>
                                            <th>Napkin Invoiced</th>
                                            <th>Napkin Points <small class="text-muted">(0.1%)</small></th>
                                            <th>Diaper Invoiced</th>
                                            <th>Total Invoiced</th>
                                            <th>% Achieved</th>
                                            <th>Shop-wise</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php $__sno = 0; foreach ($section['rows'] as $row): $modalId = 'shopModal_' . $section['ym'] . '_' . $row['tp_id']; $__sno++; ?>
                                        <tr>
                                            <td><?=$__sno?></td>
                                            <td><?=htmlspecialchars($row['name'])?></td>
                                            <td><?=htmlspecialchars($row['tp_code'])?></td>
                                            <td><?=htmlspecialchars($row['mobile'])?></td>
                                            <td><?=htmlspecialchars($row['district_names'])?></td>
                                            <td class="num"><?=number_format($row['target_amount'], 2)?></td>
                                            <td class="num"><?=number_format($row['napkin'], 2)?></td>
                                            <td class="num"><?=number_format(round($row['napkin'] * TP_MONTHLY_NAPKIN_POINT_RATE, 2), 2)?></td>
                                            <td class="num"><?=number_format($row['diaper'], 2)?></td>
                                            <td class="num"><?=number_format($row['achieved'], 2)?></td>
                                            <td class="num"><span class="pct-badge"><?=number_format($row['pct'], 1)?>%</span></td>
                                            <td style="text-align:center;">
                                                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#<?=$modalId?>">
                                                    <i class="material-icons" style="font-size:14px;vertical-align:middle;">store</i> View Shops
                                                </button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php endif; ?>
                        </div>

                        <?php foreach ($section['rows'] as $row): $modalId = 'shopModal_' . $section['ym'] . '_' . $row['tp_id']; ?>
                        <div class="modal fade" id="<?=$modalId?>" tabindex="-1" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-scrollable">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h6 class="modal-title" style="font-weight:700;"><?=htmlspecialchars($row['name'])?> (<?=htmlspecialchars($row['tp_code'])?>) &mdash; <?=htmlspecialchars($section['label'])?> &mdash; Shop-wise</h6>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body">
                                        <?php if (empty($row['shops'])): ?>
                                        <p class="text-muted mb-0">No shop invoices found.</p>
                                        <?php else: ?>
                                        <div style="overflow-x:auto;">
                                        <table class="table table-sm table-bordered mb-0">
                                            <thead>
                                                <?php if ($selected_product_type === ''): ?>
                                                <tr>
                                                    <th>S.No</th><th>Shop</th><th>Mobile</th><th>Invoice No</th>
                                                    <th class="text-end">Napkin Amount</th><th class="text-end">Diaper Amount</th><th class="text-end">Total Amount</th>
                                                </tr>
                                                <?php else: ?>
                                                <tr>
                                                    <th>S.No</th><th>Shop</th><th>Mobile</th><th>Invoice No</th>
                                                    <th class="text-end"><?=ucfirst($selected_product_type)?> Amount</th>
                                                </tr>
                                                <?php endif; ?>
                                            </thead>
                                            <tbody>
                                                <?php $__isno = 0; foreach ($row['shops'] as $sh): $__isno++;
                                                      $__catAmt = $selected_product_type === 'napkin' ? (float)$sh['napkin_amount']
                                                                : ($selected_product_type === 'diaper' ? (float)$sh['diaper_amount'] : 0.0); ?>
                                                <tr>
                                                    <td><?=$__isno?></td>
                                                    <td><?=htmlspecialchars($sh['shop_name'])?></td>
                                                    <td><?=htmlspecialchars($sh['shop_mobile'])?></td>
                                                    <td>
                                                        <a href="shop-user-invoice-print?invoiceid=<?=base64_encode($sh['inv_id'])?>" target="_blank">
                                                            <?=htmlspecialchars($sh['inv_number'])?>
                                                        </a>
                                                    </td>
                                                    <?php if ($selected_product_type === ''): ?>
                                                    <td class="text-end">&#8377;<?=number_format((float)$sh['napkin_amount'], 2)?></td>
                                                    <td class="text-end">&#8377;<?=number_format((float)$sh['diaper_amount'], 2)?></td>
                                                    <td class="text-end">&#8377;<?=number_format((float)$sh['total_amount'], 2)?></td>
                                                    <?php else: ?>
                                                    <td class="text-end">&#8377;<?=number_format($__catAmt, 2)?></td>
                                                    <?php endif; ?>
                                                </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                            <tfoot>
                                                <?php if ($selected_product_type === ''): ?>
                                                <tr style="font-weight:700;">
                                                    <td colspan="4">Total</td>
                                                    <td class="text-end">&#8377;<?=number_format($row['napkin'], 2)?></td>
                                                    <td class="text-end">&#8377;<?=number_format($row['diaper'], 2)?></td>
                                                    <td class="text-end">&#8377;<?=number_format($row['achieved'], 2)?></td>
                                                </tr>
                                                <?php else: ?>
                                                <tr style="font-weight:700;">
                                                    <td colspan="4">Total</td>
                                                    <td class="text-end">&#8377;<?=number_format($selected_product_type === 'napkin' ? $row['napkin'] : $row['diaper'], 2)?></td>
                                                </tr>
                                                <?php endif; ?>
                                            </tfoot>
                                        </table>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <?php endforeach; ?>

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
    <script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
    <script>
    $(function () {
        // Column header click -> asc/desc sort, per month's own table — the
        // "Shop-wise" button column is excluded from sorting (nothing to
        // compare there, it's just a modal trigger). Default order matches
        // what the server already sorted by (Invoiced, highest first).
        $('.month-datatable').each(function () {
            $(this).DataTable({
                order: [[9, 'desc']],
                columnDefs: [{ targets: [0, 11], orderable: false }],
                paging: true,
                pageLength: 25,
                lengthMenu: [10, 25, 50, 100],
                info: true,
                searching: true,
                dom: '<"d-flex flex-wrap justify-content-between align-items-center mb-2"lf>rt<"d-flex flex-wrap justify-content-between align-items-center mt-2"ip>'
            });
        });
    });
    </script>
</body>
</html>

<?php include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('territory_partner_edit');
require_once __DIR__ . '/../shared/TpStatusHistory.php';
error_reporting(0);
include("config.php");
ensureTpStatusLogTable($db_conn);

// Verification tool for the Active-TPs history fix — lets staff pick a
// From/To date range and see exactly which TPs the system considers
// active/inactive on any date in it, instead of just trusting the single
// rolled-up count on Our Team Report. Company-wide (all TPs); the
// salesbdm version of this same page (salesbdm/tp-active-status-check.php)
// scopes it to just that BDM's own assigned TPs.
$fromDate = $_GET['from_date'] ?? date('Y-m-01');
$toDate   = $_GET['to_date']   ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) $fromDate = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate))   $toDate   = date('Y-m-d');
if ($fromDate > $toDate) { [$fromDate, $toDate] = [$toDate, $fromDate]; }

// Capped so this doesn't run a day-by-day snapshot query for months at a
// time — 31 days covers "check this whole month" (the actual use case)
// without the page turning slow.
$rangeCapped = false;
$fromTs = strtotime($fromDate);
$toTs = strtotime($toDate);
if (($toTs - $fromTs) / 86400 > 31) {
    $toTs = strtotime('+31 days', $fromTs);
    $toDate = date('Y-m-d', $toTs);
    $rangeCapped = true;
}

$allTpIds = array_column(
    $db_conn->query("SELECT id FROM territory_partners")->fetch_all(MYSQLI_ASSOC),
    'id'
);
$allTpIds = array_map('intval', $allTpIds);

// Main summary + lists below — snapshot at the END of the selected range
// (the most recent date being checked).
$asOfDate = $toDate;
$rows = getTpStatusRowsAsOf($db_conn, $allTpIds, $asOfDate);
$activeRows = array_values(array_filter($rows, fn($r) => $r['status_as_of'] === 1));
$inactiveRows = array_values(array_filter($rows, fn($r) => $r['status_as_of'] === 0));

// "Total" card — a separate snapshot at the END OF THAT MONTH (whichever
// month the To-Date falls in) — e.g. bonus-calculator runs can flip a
// batch of TPs inactive mid-month and reactivate them again before month
// end, so the day-level check above doesn't reflect where things actually
// landed once the month closed out.
$monthEndDate = date('Y-m-t', $toTs);
$monthEndRows = getTpStatusRowsAsOf($db_conn, $allTpIds, $monthEndDate);
$monthEndActiveRows = array_values(array_filter($monthEndRows, fn($r) => $r['status_as_of'] === 1));
$monthEndInactiveRows = array_values(array_filter($monthEndRows, fn($r) => $r['status_as_of'] === 0));

// Day-by-day breakdown across the whole selected range — the trend table
// below, and the source for each date row's click-to-expand detail modal.
//
// Each day also diffs against the PREVIOUS calendar day (one extra anchor
// day fetched just before $fromTs, purely to diff Day 1 of the range
// against, never displayed itself) so a count change like 216 -> 218 can
// be explained instead of just shown: a TP whose status_as_of flipped
// since yesterday is "newly active"/"newly inactive"; a TP that simply
// didn't exist in yesterday's row set at all (created after that date, or
// — rare — un-deleted) is called out separately as "new_tp", since that
// explains a count change with NO matching flip on the other side (e.g.
// active 218->219 while inactive stays 62 — a brand new TP, not a flip).
function tms_row_fields($r) {
    return ['id' => (int)$r['id'], 'name' => $r['name'], 'tp_id' => $r['tp_id'], 'district' => $r['district']];
}
$prevAnchorDate = date('Y-m-d', strtotime('-1 day', $fromTs));
$prevStatusById = [];
foreach (getTpStatusRowsAsOf($db_conn, $allTpIds, $prevAnchorDate) as $r) {
    $prevStatusById[(int)$r['id']] = (int)$r['status_as_of'];
}

$dailySnapshots = [];
for ($cursorTs = $fromTs; $cursorTs <= $toTs; $cursorTs = strtotime('+1 day', $cursorTs)) {
    $d = date('Y-m-d', $cursorTs);
    $dayRows = getTpStatusRowsAsOf($db_conn, $allTpIds, $d);
    $dayActive = array_values(array_filter($dayRows, fn($r) => $r['status_as_of'] === 1));
    $dayInactive = array_values(array_filter($dayRows, fn($r) => $r['status_as_of'] === 0));

    $newlyActive = [];
    $newlyInactive = [];
    $newTp = [];
    $curStatusById = [];
    foreach ($dayRows as $r) {
        $id = (int)$r['id'];
        $status = (int)$r['status_as_of'];
        $curStatusById[$id] = $status;
        if (!array_key_exists($id, $prevStatusById)) {
            $newTp[] = tms_row_fields($r) + ['status' => $status];
        } elseif ($prevStatusById[$id] !== $status) {
            if ($status === 1) { $newlyActive[] = tms_row_fields($r); }
            else { $newlyInactive[] = tms_row_fields($r); }
        }
    }

    $dailySnapshots[$d] = [
        'active_count' => count($dayActive),
        'inactive_count' => count($dayInactive),
        'active' => array_map('tms_row_fields', $dayActive),
        'inactive' => array_map('tms_row_fields', $dayInactive),
        'newly_active' => $newlyActive,
        'newly_inactive' => $newlyInactive,
        'new_tp' => $newTp,
    ];

    $prevStatusById = $curStatusById;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Active TP Status Check : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .tms-subtitle { color:#6b7280; font-size:13px; margin-top:-6px; margin-bottom:18px; }
        .tms-section-title { font-size:12.5px; font-weight:700; color:#374151; text-transform:uppercase; letter-spacing:.04em; margin:0 0 10px; display:flex; align-items:center; gap:6px; }
        .tms-section-title .material-icons-outlined { font-size:16px; }
        .stat-card { background:#fff; border-radius:10px; padding:18px 18px; box-shadow:0 1px 4px rgba(0,0,0,0.06); text-align:center; }
        .stat-card .stat-icon { width:42px; height:42px; border-radius:50%; display:flex; align-items:center; justify-content:center; margin:0 auto 8px; }
        .stat-card.active .stat-icon { background:#d1fae5; color:#10b981; }
        .stat-card.inactive .stat-icon { background:#fee2e2; color:#d03b3b; }
        .stat-card .num { font-size:26px; font-weight:700; }
        .stat-card.active .num { color:#10b981; }
        .stat-card.inactive .num { color:#d03b3b; }
        .tp-balance-clickable { cursor:pointer; transition:box-shadow .15s, transform .15s; }
        .tp-balance-clickable:hover { box-shadow:0 4px 14px rgba(0,0,0,0.10); transform:translateY(-1px); }
        .tp-count-badge { display:inline-block; background:#eef0ff; color:#667eea; font-size:10px; font-weight:700; padding:1px 6px; border-radius:8px; margin-left:4px; vertical-align:middle; }
        .status-check-card-header { margin:0; font-weight:700; font-size:14px; color:#1f2937; }
        .status-check-card-header.active-heading { color:#0d9488; }
        .status-check-card-header.inactive-heading { color:#b91c1c; }
        .tp-check-table { width:100%; font-size:13px; }
        .tp-check-table th { background:#f7f7f6; font-weight:600; color:#52514e; padding:7px 10px; text-align:left; border-bottom:1px solid #e1e0d9; white-space:nowrap; font-size:11px; text-transform:uppercase; position:sticky; top:0; z-index:1; }
        .tp-check-table td { padding:6px 10px; border-bottom:1px solid #eee; }
        .tp-check-table tbody tr:nth-child(even) { background:#fafaf9; }
        .asof-note { background:#eaf2fc; border:1px solid #bcd6f5; border-radius:8px; padding:10px 14px; font-size:13px; color:#2a4d7a; margin-bottom:16px; }
        .daily-row:hover { background:#f7f9ff; }
        .tms-info-pill { display:inline-flex; align-items:center; gap:7px; background:#eef2ff; border:1px solid #c7d2fe; color:#3730a3; border-radius:20px; padding:7px 15px; font-size:12.5px; margin-bottom:14px; cursor:default; }
        .tms-info-pill .material-icons-outlined { font-size:16px; }
        .tms-warn-pill { background:#fef3c7; border-color:#fde68a; color:#92400e; }
        .tms-monthend-box { background:linear-gradient(135deg,#eef2ff,#f5f3ff); border:1px solid #ddd6fe; border-radius:12px; padding:18px 20px; }
        .tms-monthend-box .label { font-size:12px; font-weight:700; color:#5b21b6; text-transform:uppercase; letter-spacing:.03em; }
        .tp-chip { display:inline-block; min-width:30px; text-align:center; padding:2px 10px; border-radius:10px; font-weight:700; font-size:12px; }
        .tp-chip.active { background:#d1fae5; color:#065f46; }
        .tp-chip.inactive { background:#fee2e2; color:#991b1b; }
        .tms-search-wrap { position:relative; max-width:320px; margin-bottom:12px; }
        .tms-search-wrap input { padding-left:34px; }
        .tms-search-wrap .material-icons-outlined { position:absolute; left:10px; top:50%; transform:translateY(-50%); font-size:18px; color:#9ca3af; }
        .tp-quick-btn { background:#f3f4f6; border:1px solid #e5e7eb; border-radius:6px; padding:4px 11px; font-size:12px; color:#374151; cursor:pointer; }
        .tp-quick-btn:hover { background:#e5e7eb; }
        .tms-change-group { margin-bottom:10px; }
        .tms-change-group .tms-change-label { font-size:11.5px; font-weight:700; text-transform:uppercase; letter-spacing:.03em; margin-bottom:4px; display:flex; align-items:center; gap:5px; }
        .tms-change-group.newly-active .tms-change-label { color:#0d9488; }
        .tms-change-group.newly-inactive .tms-change-label { color:#b91c1c; }
        .tms-change-group.new-tp .tms-change-label { color:#5b21b6; }
        .tms-change-names { font-size:12.5px; color:#374151; line-height:1.7; }
        .tms-change-pill { display:inline-block; background:#f3f4f6; border-radius:6px; padding:2px 8px; margin:0 4px 4px 0; }
        .tms-change-group.newly-active .tms-change-pill { background:#d1fae5; color:#065f46; }
        .tms-change-group.newly-inactive .tms-change-pill { background:#fee2e2; color:#991b1b; }
        .tms-change-group.new-tp .tms-change-pill { background:#ede9fe; color:#5b21b6; }
        .tms-no-change { color:#6b7280; font-size:12.5px; }
        .tms-row-badge { font-size:9.5px; font-weight:700; text-transform:uppercase; padding:1px 6px; border-radius:7px; margin-left:6px; vertical-align:middle; }
        .tms-row-badge.na { background:#d1fae5; color:#065f46; }
        .tms-row-badge.ni { background:#fee2e2; color:#991b1b; }
        .tms-row-badge.nt { background:#ede9fe; color:#5b21b6; }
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

                        <div class="page-description">
                            <h1>Active TP Status Check</h1>
                        </div>
                        <p class="tms-subtitle">See exactly how many Territory Partners were <b>active or inactive on any past date</b> — not just today's live count. Pick a date range below.</p>

                        <div class="card mb-3">
                            <div class="card-body">
                                <form method="get" id="tmsFilterForm" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">
                                    <div>
                                        <label style="font-size:12px;font-weight:600;display:block;margin-bottom:3px;">From Date</label>
                                        <input type="date" id="tmsFromDate" name="from_date" value="<?php echo htmlspecialchars($fromDate); ?>" class="form-control form-control-sm">
                                    </div>
                                    <div>
                                        <label style="font-size:12px;font-weight:600;display:block;margin-bottom:3px;">To Date</label>
                                        <input type="date" id="tmsToDate" name="to_date" value="<?php echo htmlspecialchars($toDate); ?>" class="form-control form-control-sm">
                                    </div>
                                    <div><button type="submit" class="btn btn-primary btn-sm"><i class="material-icons-outlined" style="font-size:15px;vertical-align:-3px;">search</i> Check</button></div>
                                    <div style="display:flex;gap:6px;margin-left:6px;">
                                        <button type="button" class="tp-quick-btn" onclick="tmsQuickRange('this_month')">This Month</button>
                                        <button type="button" class="tp-quick-btn" onclick="tmsQuickRange('last_month')">Last Month</button>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <?php if ($rangeCapped): ?>
                        <div class="tms-info-pill tms-warn-pill">
                            <i class="material-icons-outlined">warning_amber</i>
                            Range was more than 31 days — capped to <b><?php echo htmlspecialchars($toDate); ?></b> so the day-by-day check stays fast.
                        </div>
                        <?php endif; ?>

                        <div class="tms-info-pill" title="A TP added after this date is left out entirely. One soft-deleted on/before this date is also left out. Status changes made before this tool existed fall back to the TP's current status.">
                            <i class="material-icons-outlined">info</i>
                            Showing status <b>as of <?php echo htmlspecialchars(date('d M Y', strtotime($asOfDate))); ?></b> (the To Date you picked) — hover for details
                        </div>

                        <h6 class="tms-section-title"><i class="material-icons-outlined">today</i>Status as of <?php echo htmlspecialchars(date('d M Y', strtotime($asOfDate))); ?></h6>
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <div class="stat-card active">
                                    <div class="stat-icon"><i class="material-icons-outlined">check_circle</i></div>
                                    <div class="num"><?php echo count($activeRows); ?></div>
                                    <div class="text-muted small">Active TPs</div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="stat-card inactive">
                                    <div class="stat-icon"><i class="material-icons-outlined">cancel</i></div>
                                    <div class="num"><?php echo count($inactiveRows); ?></div>
                                    <div class="text-muted small">Inactive TPs</div>
                                </div>
                            </div>
                        </div>

                        <div class="tms-monthend-box mb-3 tp-balance-clickable" onclick="openMonthEndModal()">
                            <div class="d-flex flex-wrap align-items-center justify-content-between" style="gap:14px;">
                                <div>
                                    <div class="label">Month-End Snapshot <i class="material-icons-outlined" style="font-size:14px;vertical-align:-2px;">open_in_new</i></div>
                                    <div style="font-size:12.5px;color:#4b5563;margin-top:2px;">A safer count for payroll/reports — catches TPs the Bonus Calculator deactivated and later reactivated mid-month.</div>
                                </div>
                                <div class="d-flex" style="gap:26px;">
                                    <div class="text-center">
                                        <div style="font-size:22px;font-weight:700;color:#10b981;"><?php echo count($monthEndActiveRows); ?></div>
                                        <div class="text-muted" style="font-size:11px;">Active</div>
                                    </div>
                                    <div class="text-center">
                                        <div style="font-size:22px;font-weight:700;color:#d03b3b;"><?php echo count($monthEndInactiveRows); ?></div>
                                        <div class="text-muted" style="font-size:11px;">Inactive</div>
                                    </div>
                                    <div class="text-center">
                                        <div style="font-size:22px;font-weight:700;color:#5b21b6;"><?php echo count($monthEndRows); ?></div>
                                        <div class="text-muted" style="font-size:11px;">Total</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Total card's modal — a separate snapshot at the To-Date's own month's
                             last day, since a batch process (e.g. TP Bonus Calculator) can flip a
                             lot of TPs inactive mid-month and reactivate them again before the
                             month closes, which the day-level check above wouldn't reflect. -->
                        <div class="modal fade" id="monthEndModal" tabindex="-1" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-scrollable modal-lg">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h6 class="modal-title" style="font-weight:700;">Status as of month end — <?php echo htmlspecialchars(date('d M Y', strtotime($monthEndDate))); ?></h6>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body">
                                        <div class="row mb-3">
                                            <div class="col-md-6">
                                                <div class="stat-card active">
                                                    <div class="num"><?php echo count($monthEndActiveRows); ?></div>
                                                    <div class="text-muted small">Active TPs</div>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="stat-card inactive">
                                                    <div class="num"><?php echo count($monthEndInactiveRows); ?></div>
                                                    <div class="text-muted small">Inactive TPs</div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="row">
                                            <div class="col-md-6">
                                                <h6 class="status-check-card-header active-heading mb-2">Active (<?php echo count($monthEndActiveRows); ?>)</h6>
                                                <div style="max-height:380px;overflow-y:auto;">
                                                    <table class="tp-check-table">
                                                        <thead><tr><th style="width:36px;">#</th><th>Name</th><th>TP ID</th><th>District</th></tr></thead>
                                                        <tbody>
                                                        <?php if (empty($monthEndActiveRows)): ?>
                                                            <tr><td colspan="4" class="text-muted">None.</td></tr>
                                                        <?php else: foreach ($monthEndActiveRows as $__i => $r): ?>
                                                            <tr>
                                                                <td class="text-muted"><?php echo $__i + 1; ?></td>
                                                                <td><?php echo htmlspecialchars($r['name']); ?></td>
                                                                <td><code><?php echo htmlspecialchars($r['tp_id']); ?></code></td>
                                                                <td><?php echo htmlspecialchars($r['district'] ?? '-'); ?></td>
                                                            </tr>
                                                        <?php endforeach; endif; ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <h6 class="status-check-card-header inactive-heading mb-2">Inactive (<?php echo count($monthEndInactiveRows); ?>)</h6>
                                                <div style="max-height:380px;overflow-y:auto;">
                                                    <table class="tp-check-table">
                                                        <thead><tr><th style="width:36px;">#</th><th>Name</th><th>TP ID</th><th>District</th></tr></thead>
                                                        <tbody>
                                                        <?php if (empty($monthEndInactiveRows)): ?>
                                                            <tr><td colspan="4" class="text-muted">None.</td></tr>
                                                        <?php else: foreach ($monthEndInactiveRows as $__i => $r): ?>
                                                            <tr>
                                                                <td class="text-muted"><?php echo $__i + 1; ?></td>
                                                                <td><?php echo htmlspecialchars($r['name']); ?></td>
                                                                <td><code><?php echo htmlspecialchars($r['tp_id']); ?></code></td>
                                                                <td><?php echo htmlspecialchars($r['district'] ?? '-'); ?></td>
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

                        <!-- Date-wise trend — one row per date in the selected range; click a row
                             to see that exact date's Active/Inactive TP lists in a modal. -->
                        <div class="card mb-3">
                            <div class="card-header d-flex align-items-center justify-content-between">
                                <h6 class="status-check-card-header">Date-wise (<?php echo htmlspecialchars($fromDate); ?> to <?php echo htmlspecialchars($toDate); ?>)</h6>
                                <span class="text-muted" style="font-size:11.5px;">Click a row to see the exact list</span>
                            </div>
                            <div class="card-body" style="max-height:360px;overflow-y:auto;padding:0;">
                                <table class="tp-check-table">
                                    <thead><tr><th>Date</th><th>Active</th><th>Inactive</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($dailySnapshots as $d => $snap): ?>
                                    <tr class="daily-row" data-date="<?php echo htmlspecialchars($d); ?>" style="cursor:pointer;">
                                        <td><?php echo htmlspecialchars(date('d M Y (D)', strtotime($d))); ?></td>
                                        <td><span class="tp-chip active"><?php echo (int)$snap['active_count']; ?></span></td>
                                        <td><span class="tp-chip inactive"><?php echo (int)$snap['inactive_count']; ?></span></td>
                                    </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Shared modal for a clicked date-wise row — populated client-side from
                             the dailySnapshots JSON below, no re-fetch needed. -->
                        <div class="modal fade" id="dailyDetailModal" tabindex="-1" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-scrollable modal-lg">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h6 class="modal-title" style="font-weight:700;" id="dailyDetailTitle">Status as of —</h6>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body">
                                        <div class="row mb-3">
                                            <div class="col-md-6">
                                                <div class="stat-card active">
                                                    <div class="num" id="dailyActiveCount">0</div>
                                                    <div class="text-muted small">Active TPs</div>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="stat-card inactive">
                                                    <div class="num" id="dailyInactiveCount">0</div>
                                                    <div class="text-muted small">Inactive TPs</div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- What changed vs the previous day — explains a count jump (e.g.
                                             216 -> 218) instead of just showing it; a brand-new TP is called
                                             out separately since it explains a change with no matching flip
                                             on the other side. -->
                                        <div id="dailyChangeWrap" style="display:none;margin-bottom:14px;">
                                            <h6 class="tms-section-title" style="margin-bottom:8px;"><i class="material-icons-outlined">compare_arrows</i>What changed since <span id="dailyPrevDateLabel">—</span></h6>
                                            <div id="dailyChangeBody"></div>
                                        </div>

                                        <div class="row">
                                            <div class="col-md-6">
                                                <h6 class="status-check-card-header active-heading mb-2">Active</h6>
                                                <div style="max-height:380px;overflow-y:auto;">
                                                    <table class="tp-check-table">
                                                        <thead><tr><th style="width:36px;">#</th><th>Name</th><th>TP ID</th><th>District</th></tr></thead>
                                                        <tbody id="dailyActiveBody"></tbody>
                                                    </table>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <h6 class="status-check-card-header inactive-heading mb-2">Inactive</h6>
                                                <div style="max-height:380px;overflow-y:auto;">
                                                    <table class="tp-check-table">
                                                        <thead><tr><th style="width:36px;">#</th><th>Name</th><th>TP ID</th><th>District</th></tr></thead>
                                                        <tbody id="dailyInactiveBody"></tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="tms-search-wrap">
                            <i class="material-icons-outlined">search</i>
                            <input type="text" id="tmsNameSearch" class="form-control form-control-sm" placeholder="Search by name, TP ID or district...">
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="card">
                                    <div class="card-header"><h6 class="status-check-card-header active-heading">Active (<?php echo count($activeRows); ?>)</h6></div>
                                    <div class="card-body" style="max-height:520px;overflow-y:auto;">
                                        <table class="tp-check-table">
                                            <thead><tr><th style="width:36px;">#</th><th>Name</th><th>TP ID</th><th>District</th></tr></thead>
                                            <tbody id="activeListBody">
                                            <?php if (empty($activeRows)): ?>
                                                <tr><td colspan="4" class="text-muted">None.</td></tr>
                                            <?php else: foreach ($activeRows as $__i => $r): ?>
                                                <tr class="tms-list-row" data-search="<?php echo htmlspecialchars(strtolower($r['name'] . ' ' . $r['tp_id'] . ' ' . ($r['district'] ?? ''))); ?>">
                                                    <td class="text-muted"><?php echo $__i + 1; ?></td>
                                                    <td><?php echo htmlspecialchars($r['name']); ?></td>
                                                    <td><code><?php echo htmlspecialchars($r['tp_id']); ?></code></td>
                                                    <td><?php echo htmlspecialchars($r['district'] ?? '-'); ?></td>
                                                </tr>
                                            <?php endforeach; endif; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="card">
                                    <div class="card-header"><h6 class="status-check-card-header inactive-heading">Inactive (<?php echo count($inactiveRows); ?>)</h6></div>
                                    <div class="card-body" style="max-height:520px;overflow-y:auto;">
                                        <table class="tp-check-table">
                                            <thead><tr><th style="width:36px;">#</th><th>Name</th><th>TP ID</th><th>District</th></tr></thead>
                                            <tbody id="inactiveListBody">
                                            <?php if (empty($inactiveRows)): ?>
                                                <tr><td colspan="4" class="text-muted">None.</td></tr>
                                            <?php else: foreach ($inactiveRows as $__i => $r): ?>
                                                <tr class="tms-list-row" data-search="<?php echo htmlspecialchars(strtolower($r['name'] . ' ' . $r['tp_id'] . ' ' . ($r['district'] ?? ''))); ?>">
                                                    <td class="text-muted"><?php echo $__i + 1; ?></td>
                                                    <td><?php echo htmlspecialchars($r['name']); ?></td>
                                                    <td><code><?php echo htmlspecialchars($r['tp_id']); ?></code></td>
                                                    <td><?php echo htmlspecialchars($r['district'] ?? '-'); ?></td>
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
        </div>
    </div>
    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/popper.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script>
    function openMonthEndModal() {
        new bootstrap.Modal(document.getElementById('monthEndModal')).show();
    }

    var dailySnapshots = <?php echo json_encode($dailySnapshots, JSON_HEX_TAG | JSON_HEX_APOS); ?>;

    function escapeHtml(s) {
        var div = document.createElement('div');
        div.textContent = s === null || s === undefined ? '' : s;
        return div.innerHTML;
    }

    function renderDailyList(tbodyId, list, badgeMap) {
        var tbody = document.getElementById(tbodyId);
        if (!list || !list.length) {
            tbody.innerHTML = '<tr><td colspan="4" class="text-muted">None.</td></tr>';
            return;
        }
        var html = '';
        list.forEach(function (r, i) {
            var badge = (badgeMap && badgeMap[r.id]) ? badgeMap[r.id] : '';
            html += '<tr><td class="text-muted">' + (i + 1) + '</td><td>' + escapeHtml(r.name) + badge + '</td><td><code>' + escapeHtml(r.tp_id) + '</code></td><td>' + escapeHtml(r.district || '-') + '</td></tr>';
        });
        tbody.innerHTML = html;
    }

    function tmsNameList(list) {
        return list.map(function (r) { return '<span class="tms-change-pill">' + escapeHtml(r.name) + ' (' + escapeHtml(r.tp_id) + ')</span>'; }).join(' ');
    }

    function renderChangeSummary(snap) {
        var wrap = document.getElementById('dailyChangeWrap');
        var body = document.getElementById('dailyChangeBody');
        var na = snap.newly_active || [], ni = snap.newly_inactive || [], nt = snap.new_tp || [];

        if (!na.length && !ni.length && !nt.length) {
            wrap.style.display = 'block';
            body.innerHTML = '<div class="tms-no-change">No status changes since the previous day.</div>';
            return;
        }
        wrap.style.display = 'block';
        var html = '';
        if (na.length) {
            html += '<div class="tms-change-group newly-active"><div class="tms-change-label"><i class="material-icons-outlined" style="font-size:14px;">arrow_upward</i>Newly Active (' + na.length + ')</div>'
                + '<div class="tms-change-names">' + tmsNameList(na) + '</div></div>';
        }
        if (ni.length) {
            html += '<div class="tms-change-group newly-inactive"><div class="tms-change-label"><i class="material-icons-outlined" style="font-size:14px;">arrow_downward</i>Newly Inactive (' + ni.length + ')</div>'
                + '<div class="tms-change-names">' + tmsNameList(ni) + '</div></div>';
        }
        if (nt.length) {
            html += '<div class="tms-change-group new-tp"><div class="tms-change-label"><i class="material-icons-outlined" style="font-size:14px;">person_add</i>New TP Added (' + nt.length + ')</div>'
                + '<div class="tms-change-names">' + tmsNameList(nt) + '</div></div>';
        }
        body.innerHTML = html;
    }

    document.querySelectorAll('.daily-row').forEach(function (row) {
        row.addEventListener('click', function () {
            var d = row.getAttribute('data-date');
            var snap = dailySnapshots[d];
            if (!snap) return;
            var prevDate = new Date(d + 'T00:00:00');
            prevDate.setDate(prevDate.getDate() - 1);
            function pad(n) { return n < 10 ? '0' + n : '' + n; }
            var prevLabel = prevDate.getFullYear() + '-' + pad(prevDate.getMonth() + 1) + '-' + pad(prevDate.getDate());

            document.getElementById('dailyDetailTitle').textContent = 'Status as of ' + d;
            document.getElementById('dailyPrevDateLabel').textContent = prevLabel;
            document.getElementById('dailyActiveCount').textContent = snap.active_count;
            document.getElementById('dailyInactiveCount').textContent = snap.inactive_count;

            var naBadge = {}, niBadge = {}, ntBadge = {};
            (snap.newly_active || []).forEach(function (r) { naBadge[r.id] = '<span class="tms-row-badge na">New Active</span>'; });
            (snap.newly_inactive || []).forEach(function (r) { niBadge[r.id] = '<span class="tms-row-badge ni">New Inactive</span>'; });
            (snap.new_tp || []).forEach(function (r) { ntBadge[r.id] = '<span class="tms-row-badge nt">New TP</span>'; });
            var activeBadges = Object.assign({}, ntBadge, naBadge);
            var inactiveBadges = Object.assign({}, ntBadge, niBadge);

            renderDailyList('dailyActiveBody', snap.active, activeBadges);
            renderDailyList('dailyInactiveBody', snap.inactive, inactiveBadges);
            renderChangeSummary(snap);
            new bootstrap.Modal(document.getElementById('dailyDetailModal')).show();
        });
    });

    document.getElementById('tmsNameSearch').addEventListener('input', function () {
        var q = this.value.trim().toLowerCase();
        document.querySelectorAll('.tms-list-row').forEach(function (row) {
            var hay = row.getAttribute('data-search') || '';
            row.style.display = (!q || hay.indexOf(q) !== -1) ? '' : 'none';
        });
    });

    function tmsQuickRange(which) {
        var from = document.getElementById('tmsFromDate');
        var to = document.getElementById('tmsToDate');
        var now = new Date();
        var y = now.getFullYear(), m = now.getMonth();
        if (which === 'last_month') { m -= 1; if (m < 0) { m = 11; y -= 1; } }
        var first = new Date(y, m, 1);
        var last = new Date(y, m + 1, 0);
        function pad(n) { return n < 10 ? '0' + n : '' + n; }
        function fmt(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
        from.value = fmt(first);
        to.value = fmt(last);
        document.getElementById('tmsFilterForm').submit();
    }
    </script>
</body>
</html>

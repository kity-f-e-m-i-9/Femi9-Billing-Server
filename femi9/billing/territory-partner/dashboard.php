<?php
include("checksession.php");
include("config.php");
include("insert_wallet_referral.php");
require_once(__DIR__ . '/../shared/TpApproverContext.php');
require_once(__DIR__ . '/../shared/TpProductType.php');
require_once(__DIR__ . '/../shared/AgreementService.php');
require_once("include/ShopInvoiceHistory.php");

// Tomorrow's Firka reminder — a dismissable (non-blocking) "heads up" once
// it's past 4:30pm, same as the DM's own tomorrow reminder on marketing/
// dashboard.php (2026-11-12, user request). Shown only ONCE per fresh login
// — a session flag is set the moment it's rendered, so reloading/navigating
// this same dashboard again later tonight won't re-show it; logging out
// (session destroyed) and back in clears the flag, showing it again on that
// next login, same as the user asked. Wrapped in try/catch: tp_daily_
// assignments is a one-time-schema table that may not exist yet everywhere,
// and this must never be able to break the whole dashboard over it.
$tpTomorrowFirkas = [];
try {
    $__wsHour = (int) date('H'); $__wsMin = (int) date('i');
    $__wsPastHalfFour = $__wsHour >= 17 || ($__wsHour === 16 && $__wsMin >= 30);
    $__wsAlreadyShown = ($_SESSION['tp_tomorrow_reminder_date'] ?? '') === date('Y-m-d');
    if ($__wsPastHalfFour && !$__wsAlreadyShown) {
        require_once(__DIR__ . '/../shared/TpWorkStart.php');
        $tpTomorrowFirkas = fetchTpTomorrowFirkas($db_conn, (int) $Login_user_IDvl, date('Y-m-d', strtotime('+1 day')));
        if (!empty($tpTomorrowFirkas)) {
            $_SESSION['tp_tomorrow_reminder_date'] = date('Y-m-d');
        }
    }
} catch (\Throwable $e) {
    $tpTomorrowFirkas = [];
}

$agreementNeedsResign = agreement_needs_resign(get_or_create_tp_agreement($db_conn, (int) $Login_user_IDvl));

// Month-end "rate your DM/SalesBDM" feedback — shown on the last calendar
// day of every month (date('j')===date('t') handles 28/29/30/31
// automatically) until this TP has submitted for every DM/SalesBDM they
// actually have this month; re-shown on every login that day since it's a
// DB-backed check, not a session flag, so submitting mid-day on the last
// day stops it showing again for the rest of that day too. 2026-11-24,
// user-requested ("month last la tp login panna udaney... share your
// feedback about our work").
$tpFeedbackPending = [];
try {
    // Never shown while this TP session is a bridged "Login as TP" view
    // (company admin or a SalesBDM using the shared company/ TP pages) —
    // otherwise whoever is bridged in could submit this score themselves,
    // including a SalesBDM rating their own performance. 2026-11-30,
    // user-requested.
    if (empty($_SESSION['LOGGED_IN_VIA_COMPANY']) && (int)date('j') === (int)date('t')) {
        require_once(__DIR__ . '/../shared/TpStaffFeedback.php');
        $__tpId = (int)$Login_user_IDvl;
        $__ym = date('Y-m');
        foreach (getTpAssignedDmRows($db_conn, $__tpId) as $__dm) {
            if (!hasSubmittedTpFeedbackThisMonth($db_conn, $__tpId, 'dm', (int)$__dm['id'], $__ym)) {
                $tpFeedbackPending[] = ['target_type' => 'dm', 'target_id' => (int)$__dm['id'], 'name' => $__dm['ms_name'], 'questions' => tpStaffFeedbackQuestions('dm')];
            }
        }
        foreach (getTpAssignedSalesBdmRows($db_conn, $__tpId) as $__bdm) {
            if (!hasSubmittedTpFeedbackThisMonth($db_conn, $__tpId, 'salesbdm', (int)$__bdm['id'], $__ym)) {
                $tpFeedbackPending[] = ['target_type' => 'salesbdm', 'target_id' => (int)$__bdm['id'], 'name' => $__bdm['ms_name'], 'questions' => tpStaffFeedbackQuestions('salesbdm')];
            }
        }
    }
} catch (\Throwable $e) {
    $tpFeedbackPending = [];
}

// ── Safe defaults (used if try block below fails for any reason) ─────────────
$locCount    = 0; $invCount    = 0; $advBalance = 0; $totalTarget = 0;
$productsSold = 0; $paidRevenue = 0; $stockList  = [];
$advBalanceCompany = 0; $advBalanceSs = 0; $assignedSs = null;
$advBalanceNapkin = 0; $advBalanceDiaper = 0;

try {

// Forced password change check
$checkReset = mysqli_prepare($db_conn,
    "SELECT id FROM forgotpassword
     WHERE usertype = 'territory_partner' AND mobilenumber = ? AND must_change_password = 1
     ORDER BY reset_at DESC LIMIT 1"
);
if ($checkReset) {
    mysqli_stmt_bind_param($checkReset, "s", $Login_user_mobile);
    mysqli_stmt_execute($checkReset);
    $resetData = mysqli_stmt_get_result($checkReset)->fetch_assoc();
    mysqli_stmt_close($checkReset);
    if ($resetData) {
        echo "<script>alert('For security reasons, you must change your password before continuing.');
              window.location='change-password.php?forced=1';</script>";
        exit;
    }
}

// Assigned locations count
$locStmt = mysqli_prepare($db_conn,
    "SELECT COUNT(*) AS cnt FROM territory_partner_locations WHERE territory_partner_id = ?"
);
mysqli_stmt_bind_param($locStmt, "i", $Login_user_IDvl);
mysqli_stmt_execute($locStmt);
$locCount = (int)(mysqli_stmt_get_result($locStmt)->fetch_assoc()['cnt'] ?? 0);
mysqli_stmt_close($locStmt);

// Names of every assigned location — powers the "Locations" stat card's
// hover tooltip, so it's not just a bare count.
$locNames = [];
$locNamesStmt = mysqli_prepare($db_conn,
    "SELECT n.name
     FROM territory_partner_locations tpl
     JOIN partner_location_nodes n ON n.id = tpl.location_id
     WHERE tpl.territory_partner_id = ?
     ORDER BY n.name ASC"
);
mysqli_stmt_bind_param($locNamesStmt, "i", $Login_user_IDvl);
mysqli_stmt_execute($locNamesStmt);
$locNamesResult = mysqli_stmt_get_result($locNamesStmt);
while ($locRow = mysqli_fetch_assoc($locNamesResult)) {
    $locNames[] = $locRow['name'];
}
mysqli_stmt_close($locNamesStmt);

// Total invoices created by this TP (customer + shop)
$custInvStmt = mysqli_prepare($db_conn,
    "SELECT COUNT(*) AS cnt FROM invoice WHERE user_id = ? AND user_type = 'territory_partner'"
);
mysqli_stmt_bind_param($custInvStmt, "s", $Login_user_IDvl);
mysqli_stmt_execute($custInvStmt);
$custInvCount = (int)(mysqli_stmt_get_result($custInvStmt)->fetch_assoc()['cnt'] ?? 0);
mysqli_stmt_close($custInvStmt);

$shopInvStmt = mysqli_prepare($db_conn,
    "SELECT COUNT(*) AS cnt FROM user_invoice WHERE from_user_id = ? AND from_user_type = 'territory_partner'"
);
mysqli_stmt_bind_param($shopInvStmt, "s", $Login_user_IDvl);
mysqli_stmt_execute($shopInvStmt);
$shopInvCount = (int)(mysqli_stmt_get_result($shopInvStmt)->fetch_assoc()['cnt'] ?? 0);
mysqli_stmt_close($shopInvStmt);

$invCount = $custInvCount + $shopInvCount;

// Advance balance — total across both approver pools; when the TP is
// SS-assigned, also broken out per pool below so this tile can't be read as
// "spendable against either approver" when it's really a sum of two
// independent balances (see add-purchase-order.php for the per-approver gate).
$balStmt = mysqli_prepare($db_conn,
    "SELECT COALESCE(SUM(balance_amount), 0) AS bal
     FROM tp_advance_payments WHERE territory_partner_id = ? AND balance_amount > 0 AND status != 'fully_adjusted' AND deleted_at IS NULL"
);
mysqli_stmt_bind_param($balStmt, "i", $Login_user_IDvl);
mysqli_stmt_execute($balStmt);
$advBalance = (float)(mysqli_stmt_get_result($balStmt)->fetch_assoc()['bal'] ?? 0);
mysqli_stmt_close($balStmt);

// Same total, split by wallet (Napkin vs Diaper) — orthogonal to the
// approver split below, both apply together.
$balTypeStmt = mysqli_prepare($db_conn,
    "SELECT product_type, COALESCE(SUM(balance_amount), 0) AS bal
     FROM tp_advance_payments WHERE territory_partner_id = ? AND balance_amount > 0 AND status != 'fully_adjusted' AND deleted_at IS NULL
     GROUP BY product_type"
);
mysqli_stmt_bind_param($balTypeStmt, "i", $Login_user_IDvl);
mysqli_stmt_execute($balTypeStmt);
$balTypeRes = mysqli_stmt_get_result($balTypeStmt);
while ($r = mysqli_fetch_assoc($balTypeRes)) {
    if (tpResolveProductType($r['product_type']) === 'diaper') $advBalanceDiaper = (float)$r['bal'];
    else $advBalanceNapkin = (float)$r['bal'];
}
mysqli_stmt_close($balTypeStmt);

$assignedSs = tpGetAssignedSs($db_conn, (int)$Login_user_IDvl);
if ($assignedSs !== null) {
    $balCoStmt = mysqli_prepare($db_conn,
        "SELECT COALESCE(SUM(balance_amount), 0) AS bal
         FROM tp_advance_payments WHERE territory_partner_id = ? AND approver_type='company' AND balance_amount > 0 AND status != 'fully_adjusted' AND deleted_at IS NULL"
    );
    mysqli_stmt_bind_param($balCoStmt, "i", $Login_user_IDvl);
    mysqli_stmt_execute($balCoStmt);
    $advBalanceCompany = (float)(mysqli_stmt_get_result($balCoStmt)->fetch_assoc()['bal'] ?? 0);
    mysqli_stmt_close($balCoStmt);

    $balSsStmt = mysqli_prepare($db_conn,
        "SELECT COALESCE(SUM(balance_amount), 0) AS bal
         FROM tp_advance_payments WHERE territory_partner_id = ? AND approver_type='ss' AND approver_ss_id=? AND balance_amount > 0 AND status != 'fully_adjusted' AND deleted_at IS NULL"
    );
    mysqli_stmt_bind_param($balSsStmt, "ii", $Login_user_IDvl, $assignedSs['id']);
    mysqli_stmt_execute($balSsStmt);
    $advBalanceSs = (float)(mysqli_stmt_get_result($balSsStmt)->fetch_assoc()['bal'] ?? 0);
    mysqli_stmt_close($balSsStmt);
}

// Total target
$targetStmt = mysqli_prepare($db_conn,
    "SELECT COALESCE(SUM(n.target_amount), 0) AS total
     FROM territory_partner_locations tpl
     JOIN partner_location_nodes n ON n.id = tpl.location_id
     WHERE tpl.territory_partner_id = ?"
);
mysqli_stmt_bind_param($targetStmt, "i", $Login_user_IDvl);
mysqli_stmt_execute($targetStmt);
$totalTarget = (float)(mysqli_stmt_get_result($targetStmt)->fetch_assoc()['total'] ?? 0);
mysqli_stmt_close($targetStmt);

// Total products sold (units) from TP-created invoices (customer + shop)
$custProdStmt = mysqli_prepare($db_conn,
    "SELECT COALESCE(SUM(ii.qty), 0) AS total
     FROM invoice_items ii
     JOIN invoice i ON i.inv_id = ii.inv_id
     WHERE i.user_id = ? AND i.user_type = 'territory_partner'"
);
mysqli_stmt_bind_param($custProdStmt, "s", $Login_user_IDvl);
mysqli_stmt_execute($custProdStmt);
$custProdSold = (int)(mysqli_stmt_get_result($custProdStmt)->fetch_assoc()['total'] ?? 0);
mysqli_stmt_close($custProdStmt);

$shopProdStmt = mysqli_prepare($db_conn,
    "SELECT COALESCE(SUM(uii.qty), 0) AS total
     FROM user_invoice_items uii
     JOIN user_invoice ui ON ui.inv_id = uii.inv_id
     WHERE ui.from_user_id = ? AND ui.from_user_type = 'territory_partner'"
);
mysqli_stmt_bind_param($shopProdStmt, "s", $Login_user_IDvl);
mysqli_stmt_execute($shopProdStmt);
$shopProdSold = (int)(mysqli_stmt_get_result($shopProdStmt)->fetch_assoc()['total'] ?? 0);
mysqli_stmt_close($shopProdStmt);

$productsSold = $custProdSold + $shopProdSold;

// Paid revenue from TP-created invoices (customer + shop)
$custRevStmt = mysqli_prepare($db_conn,
    "SELECT COALESCE(SUM(r.received), 0) AS total
     FROM receipt r
     JOIN invoice i ON i.inv_id = r.inv_id
     WHERE i.user_id = ? AND i.user_type = 'territory_partner'"
);
mysqli_stmt_bind_param($custRevStmt, "s", $Login_user_IDvl);
mysqli_stmt_execute($custRevStmt);
$custRevenue = (float)(mysqli_stmt_get_result($custRevStmt)->fetch_assoc()['total'] ?? 0);
mysqli_stmt_close($custRevStmt);

$shopRevStmt = mysqli_prepare($db_conn,
    "SELECT COALESCE(SUM(r.received), 0) AS total
     FROM receipt r
     JOIN user_invoice ui ON ui.inv_id = r.inv_id
     WHERE ui.from_user_id = ? AND ui.from_user_type = 'territory_partner'"
);
mysqli_stmt_bind_param($shopRevStmt, "s", $Login_user_IDvl);
mysqli_stmt_execute($shopRevStmt);
$shopRevenue = (float)(mysqli_stmt_get_result($shopRevStmt)->fetch_assoc()['total'] ?? 0);
mysqli_stmt_close($shopRevStmt);

$paidRevenue = $custRevenue + $shopRevenue;

// Shop Invoice Return Amount / Removed (Deleted) Amount — lifetime, shop
// invoices only (this TP's own Manage Invoice -> Return/Remove actions).
// 2026-11-21, user-requested: so a TP can see, at a glance, how much ₹
// value has gone out via Return vs. how much has been taken off invoices
// via Remove/qty-reduction/Void, next to their Paid Revenue card.
// 2026-11-23, user-reported: both figures silently dropped back to ₹0 once
// a TP removed every line of an invoice and then deleted the now-empty
// invoice itself — querying by "this TP's current list of shop invoice ids"
// stopped including that invoice's history the moment it stopped existing
// in user_invoice. Fixed by summing straight from who made the change /
// who received the return (shop_invoice_change_log.changed_by_user_id,
// user_return_stock_items.to_userid) instead — both are immune to the
// originating invoice later being deleted.
$shopReturnAmount  = array_sum(getShopInvoiceReturnAmountByUser($db_conn, [(int)$Login_user_IDvl]));
$shopRemovedAmount = array_sum(getShopInvoiceRemovedAmountByUser($db_conn, 'territory_partner', [(int)$Login_user_IDvl]));

// All stock products sorted by qty sold from TP-created invoices
// return_qty = units the shop/customer sent back to THIS TP (user_return_stock_items,
// to_usertype='territory_partner') — subtracted from the gross sold_qty below so
// "Sales Unit" reads as the actual net units still out with a customer, not the raw
// invoice-line total. Without this split, closing_qty (which DOES rise back up on a
// return) didn't reconcile against what the table showed for units sold — per
// explicit user request: Sales Unit / Return Unit / Total Unit, shown separately.
$stockListStmt = mysqli_prepare($db_conn,
    "SELECT
         p.productName,
         tps.closing_qty,
         COALESCE(cust_sales.sold_qty, 0) + COALESCE(shop_sales.sold_qty, 0) AS sold_qty,
         COALESCE(returns.return_qty, 0) AS return_qty
     FROM territory_partner_stock tps
     JOIN products p ON p.id = tps.product_id
     LEFT JOIN (
         SELECT ii.pr_id, SUM(ii.qty) AS sold_qty
         FROM invoice_items ii
         JOIN invoice i ON i.inv_id = ii.inv_id
         WHERE i.user_id = ? AND i.user_type = 'territory_partner'
         GROUP BY ii.pr_id
     ) AS cust_sales ON cust_sales.pr_id = tps.product_id
     LEFT JOIN (
         SELECT uii.pr_id, SUM(uii.qty) AS sold_qty
         FROM user_invoice_items uii
         JOIN user_invoice ui ON ui.inv_id = uii.inv_id
         WHERE ui.from_user_id = ? AND ui.from_user_type = 'territory_partner'
         GROUP BY uii.pr_id
     ) AS shop_sales ON shop_sales.pr_id = tps.product_id
     LEFT JOIN (
         SELECT ursi.prid, SUM(ursi.qty) AS return_qty
         FROM user_return_stock_items ursi
         WHERE ursi.to_userid = ? AND ursi.to_usertype = 'territory_partner'
         GROUP BY ursi.prid
     ) AS returns ON returns.prid = tps.product_id
     WHERE tps.territory_partner_id = ?
     ORDER BY sold_qty DESC"
);
mysqli_stmt_bind_param($stockListStmt, "sssi", $Login_user_IDvl, $Login_user_IDvl, $Login_user_IDvl, $Login_user_IDvl);
mysqli_stmt_execute($stockListStmt);
$stockListResult = mysqli_stmt_get_result($stockListStmt);
$stockList = [];
while ($row = mysqli_fetch_assoc($stockListResult)) {
    $stockList[] = $row;
}
mysqli_stmt_close($stockListStmt);

} catch (\Throwable $_dash_e) {
    error_log('[TP dashboard] Query error: ' . $_dash_e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard : <?php echo $business_name; ?></title>

    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@100;300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="../../assets/images/neptune.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <link rel="manifest" href="manifest.json">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Femi9 TP">
    <meta name="theme-color" content="#f5b400">
    <link rel="apple-touch-icon" href="../../assets/images/pwa-icon-apple-touch.png">
    <style>
        /* "Locations" stat card hover — shows the actual assigned location
           names, not just the bare count. tabindex + focus-within so a tap
           on mobile (no real hover there) can still open it. */
        .tp-stat-hoverable { position:relative; cursor:default; }
        .tp-stat-tooltip {
            display:none; position:absolute; top:100%; left:0; margin-top:6px;
            z-index:50; background:#fff; border:1px solid #e5e7eb; border-radius:10px;
            box-shadow:0 8px 24px rgba(16,24,40,.14); padding:10px 12px;
            min-width:180px; max-width:260px; max-height:240px; overflow-y:auto; text-align:left;
            font-size:12.5px; color:#374151;
        }
        .tp-stat-hoverable:hover .tp-stat-tooltip,
        .tp-stat-hoverable:focus-within .tp-stat-tooltip,
        .tp-stat-hoverable:focus .tp-stat-tooltip { display:block; }
        .tp-stat-tooltip-row { padding:3px 0; border-bottom:1px solid #f8fafc; }
        .tp-stat-tooltip-row:last-child { border-bottom:none; }

        /* Mobile responsiveness — stat cards two-per-row instead of
           stacking full-width one-per-row on small phones, and the product
           table shrinks its padding/font so it fits without feeling huge. */
        @media (max-width: 575.98px) {
            .widget-stats-amount { font-size:20px; }
            .widget-stats-title { font-size:11px; }
            .widget-stats-icon { width:36px; height:36px; }
            .card-title { font-size:15px; }
            .table th, .table td { padding:8px 6px; font-size:12.5px; }
            .badge { font-size:11px !important; padding:3px 7px !important; }
        }
    </style>
    <script>
    if ("serviceWorker" in navigator) {
        window.addEventListener("load", function () {
            navigator.serviceWorker.register("service-worker.js");
        });
    }
    </script>
</head>
<body>
    <div id="app-preloader" style="position:fixed;inset:0;z-index:99999;background:#ffffff;display:flex;flex-direction:column;align-items:center;justify-content:center;transition:opacity .25s ease;">
        <img src="../../assets/images/pwa-icon-192.png" alt="" style="width:72px;height:72px;border-radius:50%;margin-bottom:18px;">
        <div style="width:34px;height:34px;border:3px solid #f0e2b9;border-top-color:#f5b400;border-radius:50%;animation:app-preloader-spin .8s linear infinite;"></div>
    </div>
    <style>@keyframes app-preloader-spin{to{transform:rotate(360deg)}}</style>
    <script>
    (function(){
        var el = document.getElementById('app-preloader');
        function hide(){
            if (!el) return;
            el.style.opacity = '0';
            setTimeout(function(){ el && el.remove(); }, 300);
        }
        document.addEventListener('DOMContentLoaded', hide);
        window.addEventListener('load', hide);
        setTimeout(hide, 1500);
    })();
    </script>
    <div class="app align-content-stretch d-flex flex-wrap">
        <div class="app-sidebar">
            <?php include("logo.php"); ?>
            <?php include("femi_menu.php"); ?>
        </div>
        <div class="app-container">
            <?php include("app-header.php"); ?>

            <div class="app-content">
                <div class="content-wrapper">
                    <div class="container">

                        <div class="row">
                            <div class="col-xl-12">
                                <div class="card widget widget-stats">
                                    <div class="card-body">
                                        <h1>Dashboard</h1>
                                        <h2>Welcome to <?php echo htmlspecialchars($business_name); ?></h2>

                                        <?php if ($agreementNeedsResign): ?>
                                        <div class="alert alert-warning d-flex justify-content-between align-items-center" style="margin-top:14px;">
                                            <span><i class="material-icons-outlined" style="vertical-align:middle;font-size:18px;">warning</i> Your agreement has been updated by the company — please review the new terms and sign again.</span>
                                            <a href="agreement.php" class="btn btn-sm btn-warning">Review &amp; Sign</a>
                                        </div>
                                        <?php endif; ?>

                                        <!-- Row 1: Locations / Invoices / Advance Balance / Total Target -->
                                        <div class="row" style="margin-top:20px;">

                                            <div class="col-xl-3 col-md-6 col-6">
                                                <div class="card widget widget-stats tp-stat-hoverable" tabindex="0">
                                                    <div class="card-body">
                                                        <div class="widget-stats-container d-flex">
                                                            <div class="widget-stats-icon widget-stats-icon-warning">
                                                                <i class="material-icons-outlined">place</i>
                                                            </div>
                                                            <div class="widget-stats-content flex-fill">
                                                                <span class="widget-stats-title">Locations</span>
                                                                <span class="widget-stats-amount"><?php echo $locCount; ?></span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <?php if (!empty($locNames)): ?>
                                                    <div class="tp-stat-tooltip">
                                                        <?php foreach ($locNames as $ln): ?>
                                                        <div class="tp-stat-tooltip-row"><?php echo htmlspecialchars($ln, ENT_QUOTES, 'UTF-8'); ?></div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>

                                            <div class="col-xl-3 col-md-6 col-6">
                                                <div class="card widget widget-stats">
                                                    <div class="card-body">
                                                        <div class="widget-stats-container d-flex">
                                                            <div class="widget-stats-icon widget-stats-icon-primary">
                                                                <i class="material-icons-outlined">receipt_long</i>
                                                            </div>
                                                            <div class="widget-stats-content flex-fill">
                                                                <span class="widget-stats-title">Total Invoices</span>
                                                                <span class="widget-stats-amount"><?php echo $invCount; ?></span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <div class="col-xl-3 col-md-6 col-6">
                                                <div class="card widget widget-stats">
                                                    <div class="card-body">
                                                        <div class="widget-stats-container d-flex">
                                                            <div class="widget-stats-icon widget-stats-icon-primary">
                                                                <i class="material-icons-outlined">account_balance_wallet</i>
                                                            </div>
                                                            <div class="widget-stats-content flex-fill">
                                                                <span class="widget-stats-title">Advance Balance</span>
                                                                <span class="widget-stats-amount">₹<?php echo inr_format($advBalance, 2); ?></span>
                                                                <div style="font-size:11px;color:#6b7280;margin-top:2px;">
                                                                    Napkin: ₹<?php echo inr_format($advBalanceNapkin, 2); ?> &middot;
                                                                    Diaper: ₹<?php echo inr_format($advBalanceDiaper, 2); ?>
                                                                </div>
                                                                <?php if ($assignedSs !== null): ?>
                                                                <div style="font-size:11px;color:#6b7280;margin-top:2px;">
                                                                    Company: ₹<?php echo inr_format($advBalanceCompany, 2); ?> &middot;
                                                                    <?php echo htmlspecialchars($assignedSs['name']); ?>: ₹<?php echo inr_format($advBalanceSs, 2); ?>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <div class="col-xl-3 col-md-6 col-6">
                                                <div class="card widget widget-stats">
                                                    <div class="card-body">
                                                        <div class="widget-stats-container d-flex">
                                                            <div class="widget-stats-icon widget-stats-icon-danger">
                                                                <i class="material-icons-outlined">flag</i>
                                                            </div>
                                                            <div class="widget-stats-content flex-fill">
                                                                <span class="widget-stats-title">Total Target</span>
                                                                <span class="widget-stats-amount">₹<?php echo inr_format($totalTarget, 2); ?></span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                        </div>
                                        <!-- End Row 1 -->

                                        <!-- Row 2: Products Sold / Paid Revenue -->
                                        <div class="row">

                                            <div class="col-xl-6 col-md-6">
                                                <div class="card widget widget-stats">
                                                    <div class="card-body">
                                                        <div class="widget-stats-container d-flex">
                                                            <div class="widget-stats-icon widget-stats-icon-warning">
                                                                <i class="material-icons-outlined">inventory_2</i>
                                                            </div>
                                                            <div class="widget-stats-content flex-fill">
                                                                <span class="widget-stats-title">Products Sold (Units)</span>
                                                                <span class="widget-stats-amount"><?php echo inr_format($productsSold, 0); ?></span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <div class="col-xl-6 col-md-6">
                                                <div class="card widget widget-stats">
                                                    <div class="card-body">
                                                        <div class="widget-stats-container d-flex">
                                                            <div class="widget-stats-icon widget-stats-icon-primary">
                                                                <i class="material-icons-outlined">payments</i>
                                                            </div>
                                                            <div class="widget-stats-content flex-fill">
                                                                <span class="widget-stats-title">Paid Invoice Revenue</span>
                                                                <span class="widget-stats-amount">₹<?php echo inr_format($paidRevenue, 2); ?></span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                        </div>
                                        <!-- End Row 2 -->

                                        <!-- Row 3: Shop Invoice Return Amount / Removed (Deleted) Amount -->
                                        <div class="row">

                                            <div class="col-xl-6 col-md-6">
                                                <div class="card widget widget-stats">
                                                    <div class="card-body">
                                                        <div class="widget-stats-container d-flex">
                                                            <div class="widget-stats-icon widget-stats-icon-warning">
                                                                <i class="material-icons-outlined">assignment_return</i>
                                                            </div>
                                                            <div class="widget-stats-content flex-fill">
                                                                <span class="widget-stats-title">Shop Invoice Return Amount</span>
                                                                <span class="widget-stats-amount">₹<?php echo inr_format($shopReturnAmount, 2); ?></span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <div class="col-xl-6 col-md-6">
                                                <div class="card widget widget-stats">
                                                    <div class="card-body">
                                                        <div class="widget-stats-container d-flex">
                                                            <div class="widget-stats-icon widget-stats-icon-danger">
                                                                <i class="material-icons-outlined">delete_sweep</i>
                                                            </div>
                                                            <div class="widget-stats-content flex-fill">
                                                                <span class="widget-stats-title">Shop Invoice Removed Amount</span>
                                                                <span class="widget-stats-amount">₹<?php echo inr_format($shopRemovedAmount, 2); ?></span>
                                                                <div style="font-size:11px;color:#6b7280;margin-top:2px;">From Remove / qty-edit / Void (from 21 Nov 2026 onward)</div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                        </div>
                                        <!-- End Row 3 -->

                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Product Stock & Sales Table -->
                        <div class="row">
                            <div class="col-xl-12">
                                <div class="card">
                                    <div class="card-header">
                                        <h5 class="card-title">
                                            <i class="material-icons-outlined" style="vertical-align:middle;margin-right:6px;">star</i>
                                            Product Stock &amp; Sales
                                            <span class="badge badge-success badge-style-light">Sorted by Top Selling</span>
                                        </h5>
                                    </div>
                                    <div class="card-body">
                                        <?php if (empty($stockList)): ?>
                                            <p class="text-muted">No stock assigned yet.</p>
                                        <?php else: ?>
                                        <div class="table-responsive">
                                            <table class="table table-hover">
                                                <thead>
                                                    <tr>
                                                        <th>#</th>
                                                        <th>Product Name</th>
                                                        <th class="text-center">Closing Stock</th>
                                                        <th class="text-center">Sales Rank</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                <?php
                                                $rank = 1;
                                                $maxSold = (int)($stockList[0]['sold_qty'] ?? 1) ?: 1;
                                                foreach ($stockList as $item):
                                                    $pct = $maxSold > 0 ? round(($item['sold_qty'] / $maxSold) * 100) : 0;
                                                    $badgeClass = $rank === 1 ? 'badge-warning' : ($rank === 2 ? 'badge-secondary' : ($rank === 3 ? 'badge-danger' : 'badge-light'));
                                                ?>
                                                    <tr>
                                                        <td><?php echo $rank; ?></td>
                                                        <td><b><?php echo htmlspecialchars($item['productName']); ?></b></td>
                                                        <td class="text-center"><?php echo inr_format((int)$item['closing_qty'], 0); ?></td>
                                                        <td style="min-width:140px;">
                                                            <div class="progress" style="height:8px;">
                                                                <div class="progress-bar <?php echo $rank===1 ? 'bg-warning' : ''; ?>"
                                                                     role="progressbar"
                                                                     style="width:<?php echo $pct; ?>%"
                                                                     aria-valuenow="<?php echo $pct; ?>"
                                                                     aria-valuemin="0" aria-valuemax="100">
                                                                </div>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php $rank++; endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <!-- End Product Table -->

                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if (!empty($tpTomorrowFirkas)): ?>
    <div class="modal fade" id="tpTomorrowReminderModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header" style="background:#eef2ff;">
                    <h5 class="modal-title" style="color:#3730a3;">Tomorrow's Area</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p style="margin:0 0 10px;font-size:13.5px;color:#374151;">Your DM has assigned you to the following area<?php echo count($tpTomorrowFirkas) > 1 ? 's' : ''; ?> tomorrow (<?php echo date('d M Y', strtotime('+1 day')); ?>):</p>
                    <ul style="margin:0;padding-left:20px;">
                        <?php foreach ($tpTomorrowFirkas as $_tf): ?>
                        <li style="font-size:14px;font-weight:600;color:#1f2937;"><?php echo htmlspecialchars($_tf['firka_name']); ?> <span style="font-weight:400;color:#6b7280;">(<?php echo htmlspecialchars($_tf['district_name']); ?>)</span></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>
    </div>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var _tpTomorrowEl = document.getElementById('tpTomorrowReminderModal');
            if (_tpTomorrowEl && window.bootstrap) { new bootstrap.Modal(_tpTomorrowEl).show(); }
        });
    </script>
    <?php endif; ?>

    <?php if (!empty($tpFeedbackPending)): ?>
    <!-- Month-end "rate your DM/SalesBDM" feedback — one star-rating form per
         pending target, 5 questions each (1-5 stars = 1-5 points).
         2026-11-24, user-requested. -->
    <style>
        .tp-star-row { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:10px 0; border-bottom:1px solid #f1f5f9; }
        .tp-star-q { font-size:13px; color:#374151; flex:1; }
        .tp-star-set { display:flex; gap:2px; flex-shrink:0; }
        .tp-star { font-size:26px; color:#d1d5db; cursor:pointer; user-select:none; }
        .tp-star.active { color:#f59e0b; }
    </style>
    <div class="modal fade" id="tpFeedbackModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header" style="background:#eef2ff;">
                    <h5 class="modal-title" style="color:#3730a3;">It's your SalesBDM &amp; DM scoring time!</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p style="font-size:13px;color:#6b7280;margin-bottom:14px;">Share your feedback about our work this month — rate each question 1 to 5 stars.</p>
                    <?php foreach ($tpFeedbackPending as $_fbIdx => $_fb): ?>
                    <form method="post" action="submit-tp-staff-feedback.php" class="tp-feedback-form" style="margin-bottom:18px;<?php echo $_fbIdx > 0 ? 'border-top:2px solid #e1e0d9;padding-top:14px;' : ''; ?>">
                        <input type="hidden" name="target_type" value="<?php echo htmlspecialchars($_fb['target_type']); ?>">
                        <input type="hidden" name="target_id" value="<?php echo (int)$_fb['target_id']; ?>">
                        <h6 style="font-weight:700;color:#1f2937;margin-bottom:4px;">
                            Rate your <?php echo $_fb['target_type'] === 'salesbdm' ? 'SalesBDM' : 'DM'; ?> — <?php echo htmlspecialchars($_fb['name']); ?>
                        </h6>
                        <?php foreach ($_fb['questions'] as $_qIdx => $_qText): ?>
                        <div class="tp-star-row">
                            <span class="tp-star-q"><?php echo htmlspecialchars($_qText); ?></span>
                            <input type="hidden" name="q<?php echo $_qIdx + 1; ?>" class="tp-star-value" value="0" required>
                            <div class="tp-star-set">
                                <?php for ($_s = 1; $_s <= 5; $_s++): ?>
                                <span class="tp-star material-icons-outlined" data-val="<?php echo $_s; ?>">star</span>
                                <?php endfor; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <button type="submit" class="btn btn-primary btn-sm mt-2">Submit Rating</button>
                    </form>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('.tp-star-set').forEach(function (set) {
                var stars = Array.prototype.slice.call(set.querySelectorAll('.tp-star'));
                var valueInput = set.previousElementSibling;
                stars.forEach(function (star) {
                    star.addEventListener('click', function () {
                        var val = parseInt(star.getAttribute('data-val'), 10);
                        valueInput.value = val;
                        stars.forEach(function (s) { s.classList.toggle('active', parseInt(s.getAttribute('data-val'), 10) <= val); });
                    });
                });
            });
            document.querySelectorAll('.tp-feedback-form').forEach(function (form) {
                form.addEventListener('submit', function (e) {
                    var unrated = form.querySelectorAll('.tp-star-value[value="0"]');
                    if (unrated.length) {
                        e.preventDefault();
                        alert('Please rate all 5 questions before submitting.');
                    }
                });
            });
            var _tpFeedbackEl = document.getElementById('tpFeedbackModal');
            if (_tpFeedbackEl && window.bootstrap) { new bootstrap.Modal(_tpFeedbackEl).show(); }
        });
    </script>
    <?php endif; ?>

    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
</body>
</html>

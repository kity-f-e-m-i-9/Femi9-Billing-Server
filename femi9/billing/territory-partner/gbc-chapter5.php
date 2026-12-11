<?php require_once __DIR__ . '/../shared/db-helpers.php';
include("checksession.php");
include("config.php");
require_once(__DIR__ . '/../shared/PortalRolePermissions.php');
error_reporting(0);
date_default_timezone_set("Asia/Kolkata");

// 2026-12-10 ask: a dedicated "GBC Chapter 5" page, scoped to exactly the
// Stage Requirements card (Napkin/Diaper/Balance per level) — not the whole
// Dashboard, and not the hero/roadmap/achievement-table either ("intha page
// venam intha second screenshot la irukkurathu venum" — only the card shown
// in the second screenshot is wanted, the first-screenshot content — hero
// card + Achievement Level Recognition table — is NOT wanted on this page).
// Same GBC computation dashboard.php itself uses (own try/catch, same
// convention, so a GBC-specific failure never breaks this page).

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

$gbcProgress = null;
try {
    require_once(__DIR__ . '/../shared/GbcQualifier.php');
    $gbcProgress = gbcComputeTpProgress($db_conn, (int)$Login_user_IDvl, $totalTarget, GBC_PROGRAM_FROM, GBC_PROGRAM_TO);
} catch (\Throwable $e) {
    $gbcProgress = null;
}

// Role-based visibility — same gate dashboard.php applies to the hero card.
if (!empty($_SESSION['TP_ROLE_ID']) && !hasPortalPageAccess($db_conn, 'tp', (int)$Login_user_IDvl, 'gbc', 'view')) {
    $gbcProgress = null;
}

$gbcAssetsBase = '../../assets/images/';
$gbcCat = $gbcProgress ? $gbcProgress['category'] : null;

if (!function_exists('gbcBadgeHtml')) {
    function gbcBadgeHtml(array $theme, string $assetsBase, string $alt, int $size = 26): string {
        if (!empty($theme['image'])) {
            return '<img src="' . htmlspecialchars($assetsBase . $theme['image']) . '" alt="' . htmlspecialchars($alt) . '" style="width:' . $size . 'px;height:' . $size . 'px;object-fit:contain;display:block;">';
        }
        return '<i class="material-icons-outlined">' . htmlspecialchars($theme['icon']) . '</i>';
    }
}

$gbcDiaperExtra = 0.0;
$gbcCombinedAdjusted = 0.0;
$gbcStageReqs = [];
if ($gbcProgress) {
    // Same "Napkin + Diaper-above-its-own-mandatory-floor" eligible-purchase
    // basis the hero card and the roadmap's own "Need ₹X more" text use
    // (shared/GbcQualifier.php's gbcPointsEligiblePurchase()) — so this
    // page's Achieved/Balance figures can never silently drift from those.
    $gbcEligible = gbcPointsEligiblePurchase($db_conn, (int)$Login_user_IDvl, $gbcProgress['napkin_purchase'], $gbcProgress['diaper_purchase'], $gbcProgress['target'], GBC_PROGRAM_FROM, GBC_PROGRAM_TO);
    $gbcDiaperExtra = $gbcEligible['diaper_extra'];
    $gbcCombinedAdjusted = $gbcProgress['napkin_purchase'] + $gbcDiaperExtra;
    $gbcStageReqs = gbcStageRequirements($gbcProgress['target']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>GBC Chapter 5 : <?php echo $business_name; ?></title>

    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="../../assets/images/neptune.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <style>
        .gbc-reqs-card { background:#fff; border-radius:14px; box-shadow:0 2px 12px rgba(0,0,0,0.08); padding:22px 26px; margin-top:16px; }
        .gbc-reqs-title { font-size:18px; font-weight:700; color:#343a40; margin-bottom:18px; }
        .gbc-reqs-title small { font-weight:500; color:#868e96; font-size:14px; }
        .gbc-reqs-list { display:flex; flex-direction:column; gap:12px; }
        .gbc-reqs-row {
            display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px;
            background:#f1f3f5; border-radius:11px; padding:16px 22px;
        }
        .gbc-reqs-row.current { box-shadow:0 2px 10px rgba(0,0,0,0.18); }
        .gbc-reqs-name { display:flex; align-items:center; gap:12px; font-size:17px; font-weight:700; }
        .gbc-reqs-name img, .gbc-reqs-name .material-icons-outlined { width:34px; height:34px; font-size:30px; flex-shrink:0; }
        .gbc-reqs-amt { display:flex; gap:14px 20px; font-size:13px; flex-wrap:wrap; row-gap:6px; }
        .gbc-reqs-amt b { font-weight:700; font-size:13.5px; }
        @media (max-width:575.98px) {
            .gbc-reqs-card { padding:16px 16px; }
            .gbc-reqs-row { padding:12px 14px; }
            .gbc-reqs-name { font-size:14.5px; }
            .gbc-reqs-name img, .gbc-reqs-name .material-icons-outlined { width:26px; height:26px; font-size:24px; }
            .gbc-reqs-amt { gap:8px 12px; font-size:11.5px; }
            .gbc-reqs-amt b { font-size:12px; }
        }
    </style>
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
                                        <h1>GBC Chapter 5</h1>
                                        <h2>Napkin, Diaper &amp; Combined &mdash; Target, Achieved, Balance</h2>

                                        <?php if (!$gbcProgress): ?>
                                        <div class="alert alert-secondary" style="margin-top:14px;">GBC Chapter 5 is not available for your account yet.</div>
                                        <?php else: ?>

                                        <div class="gbc-reqs-card">
                                            <div class="gbc-reqs-title">GBC Chapter 5 &mdash; Stage Requirements <small>(based on your own Target)</small></div>
                                            <div class="gbc-reqs-list">
                                                <?php foreach ($gbcStageReqs as $__sr):
                                                    $__srCurrent = $__sr['key'] === $gbcCat;
                                                    $__srTheme = GBC_CATEGORY_THEME[$__sr['key']];
                                                    $__srStyle = $__srCurrent ? 'background:linear-gradient(135deg,' . $__srTheme['from'] . ' 0%,' . $__srTheme['to'] . ' 100%);color:#fff;' : '';
                                                ?>
                                                <?php
                                                    $__srNapkinBal   = $__sr['key'] === 'qualifier' ? $gbcProgress['napkin_remaining'] : null;
                                                    $__srDiaperBal   = $__sr['key'] === 'qualifier' ? $gbcProgress['diaper_remaining'] : null;
                                                    $__srCombinedBal = $__sr['key'] !== 'qualifier' ? max(0.0, $__sr['combined_required'] - $gbcCombinedAdjusted) : null;
                                                ?>
                                                <div class="gbc-reqs-row<?=$__srCurrent ? ' current' : ''?>" style="<?=$__srStyle?>">
                                                    <div class="gbc-reqs-name">
                                                        <?=gbcBadgeHtml($__srTheme, $gbcAssetsBase, $__sr['label'], 22)?>
                                                        <span><?=htmlspecialchars($__sr['label'])?><?=$__srCurrent ? ' &mdash; You are here' : ''?></span>
                                                    </div>
                                                    <div class="gbc-reqs-amt">
                                                        <?php if ($__sr['key'] === 'qualifier'): ?>
                                                            <span>Napkin Target: <b>&#8377;<?=number_format($__sr['napkin_required'],0)?></b></span>
                                                            <span>Napkin Achieved: <b>&#8377;<?=number_format($gbcProgress['napkin_purchase'],0)?></b></span>
                                                            <span>Napkin Balance: <b><?=$__srNapkinBal <= 0 ? 'Achieved &#10003;' : '&#8377;'.number_format($__srNapkinBal,0)?></b></span>
                                                            <span>Diaper 50%: <b>&#8377;<?=number_format($__sr['diaper_required'],0)?></b></span>
                                                            <span>Diaper Achieved: <b>&#8377;<?=number_format($gbcProgress['diaper_purchase'],0)?></b></span>
                                                            <span>Diaper Balance: <b><?=$__srDiaperBal <= 0 ? 'Achieved &#10003;' : '&#8377;'.number_format($__srDiaperBal,0)?></b></span>
                                                        <?php else: ?>
                                                            <span>Target (Napkin or Diaper): <b>&#8377;<?=number_format($__sr['combined_required'],0)?></b></span>
                                                            <span>Napkin Achieved: <b>&#8377;<?=number_format($gbcProgress['napkin_purchase'],0)?></b></span>
                                                            <span>Diaper Achieved: <b>&#8377;<?=number_format($gbcDiaperExtra,0)?></b></span>
                                                            <span>Achieved (Combined): <b>&#8377;<?=number_format($gbcCombinedAdjusted,0)?></b></span>
                                                            <span>Balance: <b><?=$__srCombinedBal <= 0 ? 'Achieved &#10003;' : '&#8377;'.number_format($__srCombinedBal,0)?></b></span>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>

                                        <?php endif; ?>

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
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
</body>
</html>

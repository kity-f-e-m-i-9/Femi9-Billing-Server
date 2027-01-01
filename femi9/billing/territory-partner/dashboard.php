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
$gbcProgress = null; $gbcJustLeveledUp = false;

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

require_once __DIR__ . '/../shared/TpTargetAchievement.php';
$tpTargetPopup = tpCheckTargetAchievementPopup($db_conn, (int)$Login_user_IDvl, $totalTarget);
// Per-month target-vs-advance-paid history for the "Total Target" widget —
// 2026-12-31, user-requested, deliberately independent of GBC Chapter 5.
$tpMonthlyHistory = tpMonthlyAchievementHistory($db_conn, (int)$Login_user_IDvl, 6);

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

// GBC Chapter 5 progress widget — own try/catch (same convention as the
// Firka-reminder/feedback blocks above) so a GBC-specific failure never
// breaks the rest of the dashboard. 2026-12-03, user-requested: the TP's own
// dashboard theme should change to match their current achievement-level
// colour, with a game-style "collect balls to unlock the next level"
// progress bar, and a one-time celebration popup the moment a TP actually
// crosses into a new level (not on every login — see gbc_last_notified_
// category, shared/GbcQualifier.php).
$gbcProgress = null;
$gbcJustLeveledUp = false;
$gbcAchievedAt = null;
try {
    require_once(__DIR__ . '/../shared/GbcQualifier.php');
    $gbcProgress = gbcComputeTpProgress($db_conn, (int)$Login_user_IDvl, $totalTarget, GBC_PROGRAM_FROM, GBC_PROGRAM_TO);
    // Never tracked/popped while this is a bridged "Login as TP" view (company
    // admin/SalesBDM) — same convention as the month-end feedback gate above;
    // the real TP should be the only one who ever sees/consumes their own
    // level-up celebration.
    if (empty($_SESSION['LOGGED_IN_VIA_COMPANY'])) {
        $gbcLastNotified = gbcGetLastNotifiedCategory($db_conn, (int)$Login_user_IDvl);
        $gbcCurrentRank = array_search($gbcProgress['category'], GBC_CATEGORY_ORDER, true);
        $gbcLastRank = $gbcLastNotified !== null ? array_search($gbcLastNotified, GBC_CATEGORY_ORDER, true) : 0;
        if ($gbcCurrentRank !== false && $gbcCurrentRank > 0 && $gbcCurrentRank > $gbcLastRank) {
            $gbcJustLeveledUp = true;
        }
        gbcSetLastNotifiedCategory($db_conn, (int)$Login_user_IDvl, $gbcProgress['category']);
        // "Achieved on <date>" shown on the hero card (2026-12-04 ask —
        // "achieve panna date full ahh login pannura apola kattanum"). Stamped
        // to NOW() only the moment the TP's rank actually goes up, or on the
        // very first computation ever for this TP (no history exists before
        // this column shipped, so that first value is a one-time baseline,
        // not necessarily their true original achieve date).
        $gbcAchievedAt = gbcMaybeStampCategoryAchievedAt($db_conn, (int)$Login_user_IDvl, $gbcJustLeveledUp);
    } else {
        // Company-bridge view: read-only, never stamps/consumes anything.
        $gbcAchievedAt = gbcGetCategoryAchievedAt($db_conn, (int)$Login_user_IDvl);
    }
} catch (\Throwable $e) {
    $gbcProgress = null;
    $gbcJustLeveledUp = false;
    $gbcAchievedAt = null;
}

// Role-based visibility (shared/PortalRolePermissions.php) — a role with
// GBC explicitly turned off never sees the hero card at all; every existing
// TP (no role configured yet) keeps seeing it as before, since
// hasPortalPageAccess() defaults to allowed.
if (!empty($_SESSION['TP_ROLE_ID']) && !hasPortalPageAccess($db_conn, 'tp', (int)$Login_user_IDvl, 'gbc', 'view')) {
    $gbcProgress = null;
}

// GBC Chapter 5 Zone Leaderboard — "zone wise la yaaru top" surfaced on the
// TP's own dashboard (2026-12-07, user-requested), same zone membership and
// Femi9/Lumi9 Sales Points formula/span as company/gbc-zone-champions.php.
// Wrapped in its own try/catch (same convention as the GBC block above) so a
// zone-lookup failure never breaks the rest of the dashboard.
$gbcZoneInfo = null;
try {
    require_once(__DIR__ . '/../company/include/PartnerZones.php');
    ensurePartnerZonesTables($db_conn);
    $myTpId = (int)$Login_user_IDvl;
    $zones  = getAllZonesWithCounts($db_conn);

    // Every zone's own TP id list, collected once — reused both to find
    // which zone this TP belongs to AND (2026-12-08 ask: "ella zone laium
    // entha zone top la irukangalo athu vanthu irukanum" — across all
    // zones, which one is overall top, not just my own zone) to rank every
    // zone's total combined points.
    $zoneTpIdsMap = []; // zoneId => [tpId, ...]
    $myZoneId = null; $myZoneName = null; $myZoneTpIds = [];
    foreach ($zones as $z) {
        $zId = (int)$z['id'];
        $zTpIds = getZoneTpIds($db_conn, $zId, false);
        $zoneTpIdsMap[$zId] = $zTpIds;
        if ($myZoneId === null && in_array($myTpId, $zTpIds, true)) {
            $myZoneId = $zId; $myZoneName = $z['name']; $myZoneTpIds = $zTpIds;
        }
    }

    if ($myZoneId !== null && !empty($myZoneTpIds)) {
        // Points for EVERY TP across EVERY zone in one batched query (not
        // scoped to just my own zone any more) — needed for the overall
        // Top Zone ranking; still reused below for my own zone's own
        // champion/rank figures, same formula, just filtered to my zone's
        // own ids in PHP afterward (same convention as
        // company/gbc-zone-champions.php's own single-query-then-sum-per-
        // zone approach).
        $allTpIds = [];
        foreach ($zoneTpIdsMap as $ids) { foreach ($ids as $id) { $allTpIds[(int)$id] = true; } }
        $allTpIds = array_keys($allTpIds);
        $zonePts = []; // tp_id => ['femi9' => pts, 'lumi9' => pts]
        if (!empty($allTpIds)) {
            $idListAll = implode(',', array_map('intval', $allTpIds));
            $pointsStmt = $db_conn->prepare("
                SELECT ui.from_user_id AS tp_id, p.category AS cat, COALESCE(SUM(uii.total), 0) AS amt
                FROM user_invoice ui
                STRAIGHT_JOIN user_invoice_items uii ON uii.inv_id = ui.inv_id
                STRAIGHT_JOIN products p ON p.id = uii.pr_id
                WHERE ui.from_user_type = 'territory_partner' AND ui.to_user_type = 'shop'
                  AND ui.sub_total > 0 AND ui.rwpoints_enable = 1
                  AND ui.from_user_id IN ($idListAll)
                  AND ui.date BETWEEN ? AND ?
                  AND p.category IN ('napkin', 'diaper')
                GROUP BY ui.from_user_id, p.category
            ");
            $__gbcFrom = GBC_PROGRAM_FROM; $__gbcTo = GBC_PROGRAM_TO;
            $pointsStmt->bind_param('ss', $__gbcFrom, $__gbcTo);
            $pointsStmt->execute();
            $ptsRes = $pointsStmt->get_result();
            while ($row = $ptsRes->fetch_assoc()) {
                $tid = (int)$row['tp_id'];
                if (!isset($zonePts[$tid])) { $zonePts[$tid] = ['femi9' => 0.0, 'lumi9' => 0.0, 'femi9_amt' => 0.0]; }
                $amt = (float)$row['amt'];
                $pts = round($amt / 100, 2);
                if ($row['cat'] === 'napkin') { $zonePts[$tid]['femi9'] = $pts; $zonePts[$tid]['femi9_amt'] = $amt; }
                if ($row['cat'] === 'diaper') { $zonePts[$tid]['lumi9'] = $pts; }
            }
            $pointsStmt->close();
        }

        $idList = implode(',', array_map('intval', $myZoneTpIds));
        $namesRes = $db_conn->query("SELECT id, tp_id, name FROM territory_partners WHERE id IN ($idList)");
        $tpNames = [];
        while ($row = $namesRes->fetch_assoc()) { $tpNames[(int)$row['id']] = $row; }

        // 2026-12-09 ask: Napkin ranking ("Top 5 Retails Napkin" + this
        // zone leaderboard's Napkin side) is no longer by raw Sales Points —
        // each TP's own target amount differs, so a bigger-territory TP
        // always looked "ahead" regardless of effort. Ranked instead by
        // % of each TP's OWN target achieved via Napkin shop invoices
        // (same formula worked through with the user: target 10,000,
        // Napkin shop invoice 5,000 -> 50%; target 30,000, invoice 13,500
        // -> 45% — whoever's % is highest is #1, same span/invoice figure
        // as the points query above, just divided by target instead of
        // 100). Diaper/Lumi9 ranking is explicitly untouched ("ithu napkin
        // ku mattum thaan") — stays raw Sales Points.
        $targetMap = [];
        if ($idList !== '') {
            $targetRes = $db_conn->query("
                SELECT tpl.territory_partner_id AS tp_id, COALESCE(SUM(leaf.target_amount), 0) AS monthly_target
                FROM territory_partner_locations tpl
                JOIN partner_location_nodes leaf ON leaf.id = tpl.location_id
                WHERE tpl.territory_partner_id IN ($idList)
                GROUP BY tpl.territory_partner_id
            ");
            while ($row = $targetRes->fetch_assoc()) { $targetMap[(int)$row['tp_id']] = (float)$row['monthly_target']; }
        }

        $femi9Ranked = []; $lumi9Ranked = [];
        foreach ($myZoneTpIds as $tid) {
            $tid = (int)$tid;
            $p = $zonePts[$tid] ?? ['femi9' => 0.0, 'lumi9' => 0.0, 'femi9_amt' => 0.0];
            $tgt = $targetMap[$tid] ?? 0.0;
            if ($p['femi9_amt'] > 0 && $tgt > 0) {
                $femi9Ranked[] = ['tp_id' => $tid, 'pts' => $p['femi9'], 'pct' => round($p['femi9_amt'] / $tgt * 100, 2)];
            }
            if ($p['lumi9'] > 0) { $lumi9Ranked[] = ['tp_id' => $tid, 'pts' => $p['lumi9']]; }
        }
        usort($femi9Ranked, fn($a, $b) => $b['pct'] <=> $a['pct']);
        usort($lumi9Ranked, fn($a, $b) => $b['pts'] <=> $a['pts']);

        $findRank = function (array $ranked, int $tpId) {
            foreach ($ranked as $i => $r) { if ($r['tp_id'] === $tpId) return $i + 1; }
            return null;
        };
        $buildChampion = function (array $ranked) use ($tpNames) {
            if (empty($ranked)) return null;
            $top = $ranked[0];
            $tp  = $tpNames[$top['tp_id']] ?? null;
            if (!$tp) return null;
            return ['name' => $tp['name'], 'code' => $tp['tp_id'], 'pts' => $top['pts'], 'pct' => $top['pct'] ?? null, 'tp_id' => $top['tp_id']];
        };

        // Top 5 in MY OWN zone — per-category (Napkin/Femi9, Diaper/Lumi9),
        // shown as two carousel slides, per 2026-12-08 follow-up ("intha
        // TOP 5 napkin odathu kattuthu, aduthu diaper odathu TOP 5 carousel
        // la kattanum" — show a separate Napkin Top 5 and Diaper Top 5,
        // switchable via a carousel, instead of one combined-points list).
        $buildTop5 = function (array $ranked) use ($tpNames, $myTpId) {
            $out = [];
            foreach (array_slice($ranked, 0, 5) as $r) {
                $tp = $tpNames[$r['tp_id']] ?? null;
                if (!$tp) continue;
                $out[] = [
                    'tp_id'  => $r['tp_id'],
                    'name'   => $tp['name'],
                    'code'   => $tp['tp_id'],
                    'pts'    => $r['pts'],
                    'pct'    => $r['pct'] ?? null,
                    'is_me'  => $r['tp_id'] === $myTpId,
                ];
            }
            return $out;
        };
        $zoneTop5Femi9 = $buildTop5($femi9Ranked);
        $zoneTop5Lumi9 = $buildTop5($lumi9Ranked);

        $myFemi9Row = null;
        foreach ($femi9Ranked as $r) { if ($r['tp_id'] === $myTpId) { $myFemi9Row = $r; break; } }

        $gbcZoneInfo = [
            'zone_name'        => $myZoneName,
            'femi9_champion'   => $buildChampion($femi9Ranked),
            'lumi9_champion'   => $buildChampion($lumi9Ranked),
            'my_femi9_pts'     => $zonePts[$myTpId]['femi9'] ?? 0.0,
            'my_femi9_pct'     => $myFemi9Row['pct'] ?? 0.0,
            'my_lumi9_pts'     => $zonePts[$myTpId]['lumi9'] ?? 0.0,
            'my_femi9_rank'    => $findRank($femi9Ranked, $myTpId),
            'my_lumi9_rank'    => $findRank($lumi9Ranked, $myTpId),
            'femi9_total'      => count($femi9Ranked),
            'lumi9_total'      => count($lumi9Ranked),
            'femi9_leader_pts' => $femi9Ranked[0]['pts'] ?? 0.0,
            'femi9_leader_pct' => $femi9Ranked[0]['pct'] ?? 0.0,
            'lumi9_leader_pts' => $lumi9Ranked[0]['pts'] ?? 0.0,
            'top5_femi9'       => $zoneTop5Femi9,
            'top5_lumi9'       => $zoneTop5Lumi9,
        ];
    }
} catch (\Throwable $e) {
    $gbcZoneInfo = null;
}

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
    <!-- Only the CSS was ever linked here — window.Swal was undefined on
         this page, so every Swal.fire() below (the GBC level-up celebration
         AND the target-achievement popup) silently did nothing. 2026-12-28,
         found while debugging the target popup not appearing. -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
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
            z-index:500; background:#fff; border:1px solid #e5e7eb; border-radius:10px;
            box-shadow:0 8px 24px rgba(16,24,40,.14); padding:10px 12px;
            min-width:180px; max-width:260px; max-height:240px; overflow-y:auto; text-align:left;
            font-size:12.5px; color:#374151;
        }
        .tp-stat-hoverable:hover .tp-stat-tooltip,
        .tp-stat-hoverable:focus-within .tp-stat-tooltip,
        .tp-stat-hoverable:focus .tp-stat-tooltip,
        .tp-stat-hoverable.tp-stat-tooltip-open .tp-stat-tooltip { display:block; }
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

            /* GBC Chapter 5 widget on phones — 2026-12-04 ask ("mobile view
               ku proper aha kattanum"): tighter padding, smaller type, and a
               smaller roadmap circle/spacing so the whole path still reads
               clearly on a narrow screen (it already scrolls horizontally
               via .gbc-roadmap's overflow-x:auto, this just shrinks it so
               less scrolling is needed in the first place). */
            .gbc-hero { padding:14px 14px; }
            .gbc-hero-icon { width:42px; height:42px; }
            .gbc-hero-icon .material-icons-outlined { font-size:24px; }
            .gbc-hero-level { font-size:18px; }
            .gbc-hero-breakdown { gap:12px; }
            .gbc-hero-stat { font-size:11.5px; }
            .gbc-hero-stat b { font-size:13.5px; }
            .gbc-roadmap-node { width:58px; }
            .gbc-roadmap-circle { width:38px; height:38px; }
            .gbc-roadmap-circle .material-icons-outlined { font-size:18px; }
            .gbc-roadmap-label { font-size:9.5px; }
            .gbc-roadmap-connector { min-width:10px; margin:17px 1px 0; }
            .gbc-legend-item { font-size:10.5px; }

            /* Napkin/Diaper/Combined/Your Target hover tooltips were sitting
               relative to their own narrow stat cell and spilling down over
               the roadmap/progress-bar content right behind them, looking
               like a layering glitch on a phone (2026-12-09 ask — "hover
               panna irukurathu melaiyee ipadi irukku" / the popup sits
               messily on top of other content below it). Pinned as a proper
               centered overlay instead, with a dimmed backdrop (box-shadow
               spread-to-viewport trick, no extra markup needed) so it reads
               clearly as a popup covering the page, not stray overlap.
               Scoped to just the GBC hero stats — the Locations card / product
               table's own .tp-stat-hoverable tooltips are narrower and don't
               have this problem, left untouched. */
            .gbc-hero-stat.tp-stat-hoverable .tp-stat-tooltip {
                position:fixed; top:50%; left:50%; margin-top:0;
                transform:translate(-50%,-50%);
                width:88vw; max-width:300px; max-height:70vh;
                box-shadow:0 8px 24px rgba(16,24,40,.25), 0 0 0 9999px rgba(15,23,42,.55);
                z-index:2000;
            }

            /* Zone Leaderboard card (2026-12-07 addition) — 2026-12-08 ask
               ("mobile view ku ella pages responsive ahh panni, mukkiyama
               intha dashboard page proper ahh irukanum") — this card never
               got its own mobile tightening when it was split out into a
               separate card; same treatment as .gbc-hero above so neither
               card looks oversized next to the other once they stack. */
            .gbc-hero-zone-card { padding:16px 16px; }
            .gbc-hero-zone-title { font-size:10.5px; margin-bottom:9px; }
            .gbc-hero-zone-title small { font-size:15px; }
            .gbc-hero-zone-row { padding:9px 11px; margin-bottom:8px; }
            .gbc-hero-zone-label { font-size:12px; }
            .gbc-hero-zone-detail { font-size:10.5px; }

            /* Lock-unlock crown/badge fly animation — 2026-12-08 bug report
               ("vanathula mela parakkuthu illaina side la poguthu, antha
               path ah onnu kattala" — the badge looked like it was flying
               off-screen / covering everything, roadmap looked "missing"):
               real cause was .gbc-fly-badge's own 55vw sizing, tuned for
               desktop, computing to ~190px+ on a narrow phone — nearly half
               the screen, so the badge visually swallowed the Zone
               Leaderboard card and roadmap beneath it mid-animation (which
               were rendering correctly the whole time, just hidden under
               the oversized floating badge). Capped much smaller here so it
               reads as a badge, not a screen-covering overlay. */
            .gbc-fly-badge { width:clamp(100px, 32vw, 160px); height:clamp(100px, 32vw, 160px); }
        }

        /* GBC Chapter 5 progress widget — theme colour + "game" lock/unlock
           progress bar, matching the TP's own current achievement level.
           2026-12-03, user-requested. */
        .gbc-hero {
            border-radius:14px; padding:20px 22px; margin-top:16px; color:#fff;
            position:relative; overflow:hidden; box-shadow:0 6px 20px rgba(16,24,40,.18);
            /* 2026-12-08 real bug found ("last la antha icon iruka, ithu move
               aguthu, athunala intha content serthu mariduthu" — once the
               roadmap auto-scrolled to its last node, the card's OWN top
               content, above the roadmap, got clipped on the left too) —
               overflow:hidden still makes this a scroll container Chrome can
               silently shift via its own "scroll anchoring" feature when a
               scrollable descendant (.gbc-roadmap) changes scrollLeft/layout,
               even though nothing here is meant to scroll at all. Turning
               anchoring off stops the browser from ever touching this card's
               own scroll position. */
            overflow-anchor: none;
        }
        .gbc-hero::after {
            content:""; position:absolute; right:-40px; top:-40px; width:160px; height:160px;
            border-radius:50%; background:rgba(255,255,255,0.08);
        }
        .gbc-hero-top { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; position:relative; z-index:1; }
        .gbc-hero-title { display:flex; align-items:center; gap:12px; }
        .gbc-hero-icon {
            width:52px; height:52px; border-radius:50%; background:rgba(255,255,255,0.18);
            display:flex; align-items:center; justify-content:center; flex-shrink:0;
        }
        .gbc-hero-icon .material-icons-outlined { font-size:30px; }
        .gbc-hero-label { font-size:11.5px; letter-spacing:1px; opacity:.85; text-transform:uppercase; margin:0; }
        .gbc-hero-level { font-size:21px; font-weight:700; margin:0; }
        .gbc-hero-achieved-date { font-size:12px; font-weight:600; margin:3px 0 0; opacity:.85; }
        .gbc-hero-breakdown {
            /* z-index raised above .gbc-roadmap's own z-index:1 (2026-12-08
               fix — the Napkin/Diaper/Combined/Target hover tooltips were
               rendering BEHIND the roadmap icons below them, since the
               roadmap comes later in the DOM at the same z-index and so
               painted on top of this card's own stacking context). */
            display:flex; gap:18px; flex-wrap:wrap; margin-top:14px; position:relative; z-index:5;
        }
        .gbc-hero-stat { font-size:12.5px; opacity:.95; }
        .gbc-hero-stat b { display:block; font-size:15px; font-weight:700; }
        .gbc-progress-wrap { margin-top:16px; position:relative; z-index:1; }
        .gbc-progress-label { font-size:12px; display:flex; justify-content:space-between; margin-bottom:5px; opacity:.95; }
        .gbc-progress-track {
            width:100%; height:16px; border-radius:20px; background:rgba(0,0,0,0.22);
            overflow:hidden; position:relative;
        }
        .gbc-progress-fill {
            height:100%; border-radius:20px; background:rgba(255,255,255,0.92);
            display:flex; align-items:center; justify-content:flex-end;
            transition:width 1.1s ease;
        }
        .gbc-progress-ball {
            width:12px; height:12px; border-radius:50%; background:#fff; margin-right:3px;
            box-shadow:0 0 0 3px rgba(255,255,255,0.35);
        }
        .gbc-hero-link { font-size:12px; color:#fff; text-decoration:underline; opacity:.9; }
        .gbc-hero-link:hover { color:#fff; opacity:1; }
        .gbc-need-more {
            display:flex; flex-wrap:wrap; gap:16px; margin-top:8px; position:relative; z-index:1;
            background:rgba(0,0,0,0.16); border-radius:8px; padding:9px 14px; font-size:12.5px;
        }
        .gbc-need-more b { font-weight:700; }

        /* Game-style level roadmap — each achievement level as a lock/unlock
           "stop" with a connecting progress rail between them, like a game
           level-path. 2026-12-03, user-requested ("ball collect panni lock
           release agura mathiri"). */
        .gbc-roadmap { display:flex; align-items:flex-start; margin-top:18px; position:relative; z-index:1; overflow-x:auto; padding-bottom:4px; scrollbar-width:thin; scrollbar-color:rgba(255,255,255,0.4) transparent; }
        /* 2026-12-08 ask ("lowebar ivvalavu visible ahh venam" — the native
           horizontal scrollbar under the roadmap was too thick/prominent) —
           thin, semi-transparent track instead of the browser's bold
           default, same convention as a typical mobile "swipe strip". */
        .gbc-roadmap::-webkit-scrollbar { height:4px; }
        .gbc-roadmap::-webkit-scrollbar-track { background:transparent; }
        .gbc-roadmap::-webkit-scrollbar-thumb { background:rgba(255,255,255,0.4); border-radius:4px; }
        .gbc-roadmap-node { display:flex; flex-direction:column; align-items:center; flex-shrink:0; width:72px; position:relative; }
        .gbc-roadmap-circle {
            width:46px; height:46px; border-radius:50%; display:flex; align-items:center; justify-content:center;
            border:2px solid rgba(255,255,255,0.5); flex-shrink:0; position:relative; z-index:2;
        }
        .gbc-roadmap-circle .material-icons-outlined { font-size:22px; color:#fff; }
        .gbc-roadmap-locked .gbc-roadmap-circle { background:rgba(0,0,0,0.22); border-color:rgba(255,255,255,0.25); }
        .gbc-roadmap-locked .gbc-roadmap-circle .material-icons-outlined { color:rgba(255,255,255,0.55); }
        /* 2026-12-08 ask ("romba clear ahh therithu, lite ahh blur white
           sheet mela vechu kudu" — the achieved circle's white backdrop was
           too stark/bright behind the icon; softened to a translucent,
           blurred "frosted glass" sheet instead of a solid near-opaque white. */
        .gbc-roadmap-achieved .gbc-roadmap-circle { background:rgba(255,255,255,0.55); backdrop-filter:blur(3px); -webkit-backdrop-filter:blur(3px); box-shadow:0 2px 6px rgba(0,0,0,0.12); }
        .gbc-roadmap-achieved .gbc-roadmap-circle .material-icons-outlined { color:#16a34a; }
        /* 2026-12-08: achieved node now keeps its own level badge image behind
           a small overlaid check badge (not a plain checkmark replacing it). */
        .gbc-roadmap-check-badge {
            position:absolute; bottom:-3px; right:-3px; z-index:4;
            width:20px; height:20px; border-radius:50%;
            background:#16a34a; border:2px solid #fff;
            display:flex; align-items:center; justify-content:center;
            box-shadow:0 1px 4px rgba(0,0,0,0.3);
        }
        .gbc-roadmap-check-badge .material-icons-outlined { color:#fff !important; font-size:13px; line-height:1; }
        .gbc-roadmap-current .gbc-roadmap-circle {
            background:rgba(255,255,255,0.98); box-shadow:0 0 0 5px rgba(255,255,255,0.28), 0 2px 10px rgba(0,0,0,0.25);
            animation:gbcNodePulse 1.8s ease-in-out infinite;
        }
        .gbc-roadmap-current .gbc-roadmap-circle .material-icons-outlined { color:#111827; }
        @keyframes gbcNodePulse { 0%,100% { box-shadow:0 0 0 5px rgba(255,255,255,0.28), 0 2px 10px rgba(0,0,0,0.25); } 50% { box-shadow:0 0 0 9px rgba(255,255,255,0.12), 0 2px 10px rgba(0,0,0,0.25); } }
        /* Royal Icon, maxed out — there's no level above it left to "pulse
           toward," so the current-node's pulsing glow ring (meant to say
           "still working toward something") reads instead as unfinished/
           pending, inconsistent with the Stage Requirements card's own
           "Achieved ✓" right next to it (2026-12-07, user flagged the
           mismatch via screenshot: "achieve nu inga kattuthu, intha round
           partha full ah illa pending mathiri irukku"). Render it with the
           same crisp solid style every other ACHIEVED stop already uses
           instead — no glow ring, no pulse — while still keeping the real
           crown artwork (not a plain checkmark) since it's the top badge. */
        .gbc-roadmap-maxed .gbc-roadmap-circle {
            background:rgba(255,255,255,0.95); box-shadow:0 2px 8px rgba(0,0,0,0.2);
            animation:none;
        }
        .gbc-roadmap-label { font-size:10.5px; font-weight:600; margin-top:6px; text-align:center; opacity:.9; line-height:1.2; }
        .gbc-roadmap-locked .gbc-roadmap-label { opacity:.55; }
        .gbc-roadmap-pct { font-size:10px; font-weight:700; margin-top:2px; background:rgba(0,0,0,0.25); padding:1px 6px; border-radius:8px; }
        .gbc-roadmap-connector { flex:1; min-width:18px; height:4px; background:rgba(0,0,0,0.22); border-radius:4px; margin:21px 2px 0; position:relative; overflow:hidden; }
        .gbc-roadmap-connector-fill { height:100%; background:rgba(255,255,255,0.9); border-radius:4px; transition:width 1.1s ease; }

        /* Tap a locked stop to "try the lock" — a bright pop + icon swap to
           an open padlock for a moment, plus a "Need ₹X more" reveal — before
           it settles back to locked (it isn't ACTUALLY unlocked just by
           tapping; this is a preview/peek). 2026-12-04, user-requested. */
        .gbc-roadmap-locked { cursor:pointer; }
        .gbc-roadmap-achieved { cursor:pointer; }
        .gbc-roadmap-current { cursor:pointer; }
        .gbc-roadmap-circle { position:relative; }
        .gbc-icon-unlocked {
            position:absolute; top:0; left:0; right:0; bottom:0; z-index:3;
            display:flex; align-items:center; justify-content:center;
            opacity:0; transform:scale(0.5) rotate(-20deg); transition:opacity .3s ease, transform .3s ease;
            pointer-events:none;
        }
        .gbc-roadmap-locked.gbc-revealed .gbc-roadmap-circle {
            background:rgba(255,255,255,0.98) !important; border-color:#fff !important;
            animation:gbcUnlockPop .6s ease;
        }
        .gbc-roadmap-locked.gbc-revealed .gbc-icon-locked { opacity:0; transform:scale(0.5) rotate(20deg); }
        .gbc-roadmap-locked.gbc-revealed .gbc-icon-unlocked { opacity:1; transform:scale(1) rotate(0deg); color:#16a34a !important; }
        .gbc-icon-locked { transition:opacity .3s ease, transform .3s ease; }
        @keyframes gbcUnlockPop {
            0%   { box-shadow:0 0 0 0 rgba(255,255,255,0.6); }
            50%  { box-shadow:0 0 0 10px rgba(255,255,255,0); transform:scale(1.18); }
            100% { box-shadow:0 0 0 0 rgba(255,255,255,0); transform:scale(1); }
        }
        .gbc-roadmap-reveal-info {
            font-size:9.5px; font-weight:700; margin-top:3px; max-width:78px; text-align:center;
            color:#fff; opacity:1;
        }

        /* Standalone "Stage Requirements" card, 2026-12-04 — always-visible
           (not hover-gated) ladder below the hero card. */
        .gbc-reqs-card { background:#fff; border-radius:14px; box-shadow:0 2px 12px rgba(0,0,0,0.08); padding:22px 26px; margin-top:16px; }
        .gbc-reqs-title { font-size:18px; font-weight:700; color:#343a40; margin-bottom:18px; }
        .gbc-reqs-title small { font-weight:500; color:#868e96; font-size:14px; }
        /* 2026-12-10 ask: Stage Requirements card now hidden by default,
           only shown when the TP clicks the GBC Chapter 5 hero card above
           it ("GBC Chapter 5 ahh click panna varattum") — was previously
           always-visible. */
        #gbcHeroCard { cursor:pointer; }
        .gbc-hero-click-hint { font-size:11px; opacity:.85; margin:6px 0 0; position:relative; z-index:1; }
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

        /* "Achievement Level Recognition" table, 2026-12-08, user's final
           call: back INSIDE the hero card (dark/coloured gradient
           background) as a plain table, below the "Level Icons" legend —
           user explicitly pointed at a screenshot of this exact table-
           inside-the-hero layout and said "give me exactly this", after an
           earlier round that pulled it out into its own separate white
           card. Dark-on-colour styling to match the hero's own background;
           current level's own row gets a brighter underline + "You are
           here" suffix on its label (no separate badge column needed). */
        .gbc-cashback-inline { margin-top:22px; padding-top:18px; border-top:1px solid rgba(255,255,255,0.22); position:relative; z-index:1; }
        .gbc-cashback-inline-title { font-size:16px; font-weight:700; color:#fff; margin-bottom:10px; }
        .gbc-cashback-inline-title small { font-weight:500; color:rgba(255,255,255,0.75); font-size:13px; }
        .gbc-cashback-table-wrap {
            overflow-x:auto;
            scrollbar-width:thin;
            scrollbar-color:rgba(255,255,255,0.55) rgba(255,255,255,0.12);
        }
        .gbc-cashback-table-wrap::-webkit-scrollbar { height:6px; }
        .gbc-cashback-table-wrap::-webkit-scrollbar-track { background:rgba(255,255,255,0.12); border-radius:3px; }
        .gbc-cashback-table-wrap::-webkit-scrollbar-thumb { background:rgba(255,255,255,0.55); border-radius:3px; }
        .gbc-cashback-table-wrap::-webkit-scrollbar-thumb:hover { background:rgba(255,255,255,0.75); }
        .gbc-cashback-table { width:100%; border-collapse:collapse; }
        .gbc-cashback-table th { text-align:left; font-size:10.5px; letter-spacing:.4px; text-transform:uppercase; color:rgba(255,255,255,0.75); font-weight:600; padding:6px 10px; border-bottom:1px solid rgba(255,255,255,0.25); white-space:nowrap; }
        .gbc-cashback-table td { padding:12px 10px; font-size:13px; color:#fff; border-bottom:1px solid rgba(255,255,255,0.12); white-space:nowrap; }
        .gbc-cashback-table tr.current td { font-weight:700; background:rgba(255,255,255,0.10); }
        .gbc-cb-level { display:flex; align-items:center; gap:8px; font-weight:700; }
        .gbc-cb-level img, .gbc-cb-level .material-icons-outlined { width:20px; height:20px; font-size:19px; flex-shrink:0; }
        /* Mobile fallback, 2026-12-08 follow-up ("sidebar... movile view laium
           propoer ahh iruka mathiri" — the table's own horizontal scrollbar
           looked ugly/cramped on a narrow screen): below 767px the table is
           swapped for a plain stacked list (one block per level, label:value
           pairs) instead of a side-scrolling table — same data, no
           horizontal-scroll chrome to look awkward on a phone. */
        .gbc-cashback-mobile-list { display:none; }
        .gbc-cashback-mobile-row { padding:10px 0; border-bottom:1px solid rgba(255,255,255,0.14); }
        .gbc-cashback-mobile-row:last-child { border-bottom:none; }
        .gbc-cashback-mobile-row.current { background:rgba(255,255,255,0.10); border-radius:8px; padding:10px 8px; }
        .gbc-cashback-mobile-row .gbc-cb-level { font-size:13px; margin-bottom:6px; }
        .gbc-cashback-mobile-amts { display:flex; flex-wrap:wrap; gap:4px 14px; font-size:11.5px; color:rgba(255,255,255,0.9); }
        .gbc-cashback-mobile-amts b { color:#fff; }
        @media (max-width:767.98px) {
            .gbc-cashback-table-wrap { display:none; }
            .gbc-cashback-mobile-list { display:block; }
        }
        @media (max-width:575.98px) {
            .gbc-cashback-inline { margin-top:16px; padding-top:14px; }
            .gbc-cashback-table th, .gbc-cashback-table td { font-size:11.5px; padding:8px 6px; }
        }

        /* Big centered lock -> unlock -> zoom-out overlay, 2026-12-04
           follow-up ("periya lock vanthu ulla unlock agi apdiyee zoom out la
           vanthu dashboard kattanum") — tapping a locked roadmap stop now also
           plays this full-screen moment before settling back onto the small
           in-place reveal (above) underneath it. */
        .gbc-unlock-overlay {
            position:fixed; inset:0; z-index:9999; display:flex; align-items:center; justify-content:center;
            background:rgba(17,24,39,0); opacity:0; pointer-events:none;
            transition:opacity .35s ease, background .35s ease;
        }
        .gbc-unlock-overlay.gbc-unlock-active { opacity:1; pointer-events:auto; background:rgba(17,24,39,0.82); }
        /* Grander-looking lock, 2026-12-04 ask ("vera lock mathiri grand aha
           ethavathu" — a more impressive-looking lock) — filled icon (not
           outlined), with a strong glow ring behind it so it reads as a
           heavier, more ornate padlock. Colour order per follow-up ask
           ("first green colour la varattum, unlock aagura apo gold colour la
           varanum"): CLOSED = green, the moment it UNLOCKS = gold, then
           proceeds as before (zoom out, badge flies in). */
        .gbc-unlock-overlay-icon {
            font-size:150px; color:#22c55e; transform:scale(0.3); opacity:0;
            filter:drop-shadow(0 0 14px rgba(34,197,94,.85)) drop-shadow(0 0 32px rgba(34,197,94,.6));
            transition:transform .4s cubic-bezier(.34,1.56,.64,1), opacity .3s ease, color .3s ease, filter .3s ease;
        }
        .gbc-unlock-overlay.gbc-unlock-active .gbc-unlock-overlay-icon {
            transform:scale(1); opacity:1;
            animation:gbcLockGlowPulse 1.1s ease-in-out infinite;
        }
        .gbc-unlock-overlay.gbc-unlock-open .gbc-unlock-overlay-icon {
            color:#ffd54a; transform:scale(1.22) rotate(-8deg);
            filter:drop-shadow(0 0 16px rgba(255,213,74,.9)) drop-shadow(0 0 36px rgba(255,180,0,.65));
            animation:none;
        }
        .gbc-unlock-overlay.gbc-unlock-zoomout .gbc-unlock-overlay-icon { transform:scale(2.6) rotate(0deg); opacity:0; }
        @keyframes gbcLockGlowPulse {
            0%, 100% { filter:drop-shadow(0 0 14px rgba(34,197,94,.85)) drop-shadow(0 0 32px rgba(34,197,94,.6)); }
            50%      { filter:drop-shadow(0 0 22px rgba(34,197,94,1)) drop-shadow(0 0 50px rgba(34,197,94,.9)); }
        }
        .gbc-unlock-overlay-label {
            position:absolute; bottom:30%; left:5%; right:5%; text-align:center; color:#fff;
            font-size:19px; font-weight:700; opacity:0; transition:opacity .3s ease .1s; text-shadow:0 2px 8px rgba(0,0,0,.6);
        }
        .gbc-unlock-overlay.gbc-unlock-active .gbc-unlock-overlay-label { opacity:1; }
        .gbc-unlock-overlay.gbc-unlock-zoomout .gbc-unlock-overlay-label { opacity:0; }

        /* The TP's own real badge artwork sparkles in centre-screen right as
           the big lock clears, then spins and flies into its spot on the
           roadmap — 2026-12-04 follow-up ("antha image sparkle aganum...
           rotate agi intha path la ipo iruka [level] angu antha image
           ukkaranum"). A free-floating element appended to <body>, not part
           of the roadmap's own layout, so it can travel in fixed/viewport
           coordinates to the real node's on-screen position. */
        .gbc-fly-badge {
            position:fixed; top:50%; left:50%; width:clamp(190px, 55vw, 340px); height:clamp(190px, 55vw, 340px); object-fit:contain;
            transform:translate(-50%,-50%) scale(0.3); opacity:0; z-index:10000; pointer-events:none;
        }
        .gbc-fly-badge-sparkle {
            opacity:1; transform:translate(-50%,-50%) scale(1);
            transition:opacity .4s ease, transform .5s cubic-bezier(.34,1.56,.64,1);
            animation:gbcBadgeSparkle 1s ease-in-out .3s;
        }
        @keyframes gbcBadgeSparkle {
            0%, 100% { filter:drop-shadow(0 0 0 rgba(255,255,255,0)); }
            50%      { filter:drop-shadow(0 0 28px #fff) drop-shadow(0 0 55px gold); }
        }
        /* Royal Icon only (2026-12-07 ask, 3rd revision — "chumma irukkura
           place laiyee irunthu suthu perusa dashboard la rotate agi
           munnadi vantu, apram as usual matha eligibility ellam epadi
           pogumo apdi ponum" / starting right from its own spot on the
           roadmap it should spin + grow big, coming to the front
           [centre-screen] — then from there behave exactly like every
           OTHER level's own existing sparkle->fly-back animation below).
           This "entrance" leg (node's own spot -> centre, growing +
           3D-flipping) is a separate transition class applied only for
           this one level, right before the shared sparkle/move sequence
           every level already uses takes over — see gbcFlyBadgeToCurrentNode(). */
        .gbc-fly-badge-entrance {
            /* top/left/scale: the travel leg (node's spot -> centre, growing).
               rotate: a separate, longer, linear-speed transition — only
               triggered once travel has finished and the badge is already
               stationary at centre, so it plays as a full in-place spin,
               not blended into the travel motion (2026-12-07 ask above). */
            transition: top .7s cubic-bezier(.34,1.56,.64,1),
                        left .7s cubic-bezier(.34,1.56,.64,1),
                        scale .7s cubic-bezier(.34,1.56,.64,1),
                        rotate 1s linear;
        }
        .gbc-fly-badge-move {
            top:var(--dest-y); left:var(--dest-x);
            transform:translate(-50%,-50%) scale(0.26) rotate(720deg);
            opacity:0;
            transition:top 1.3s cubic-bezier(.65,0,.35,1), left 1.3s cubic-bezier(.65,0,.35,1),
                       transform 1.3s cubic-bezier(.65,0,.35,1), opacity .5s ease .85s;
        }

        /* Small sparkle points at 3 edges of the flying badge, 2026-12-04
           follow-up ("star la rotate aga venam, 3 edge la spark apdiye
           persu agi" — no rotating orbit, just a twinkling burst at 3 spots
           around the shield). A separate free-floating wrapper that travels
           in lockstep with the badge (same position transition) but each
           star stays put relative to the badge, only pulsing in brightness. */
        .gbc-fly-star-wrap {
            position:fixed; top:50%; left:50%; width:0; height:0; z-index:10001; pointer-events:none; opacity:0;
        }
        .gbc-fly-star-wrap.gbc-fly-badge-sparkle { opacity:1; transition:opacity .4s ease; }
        .gbc-fly-star-wrap.gbc-fly-badge-move {
            top:var(--dest-y); left:var(--dest-x); opacity:0;
            transition:top 1.3s cubic-bezier(.65,0,.35,1), left 1.3s cubic-bezier(.65,0,.35,1), opacity .5s ease .85s;
        }
        .gbc-fly-star {
            position:absolute; top:0; left:0; font-size:30px; color:#ffe27a;
            text-shadow:0 0 10px #fff, 0 0 18px gold;
            animation:gbcStarTwinkle 1s ease-in-out infinite;
        }
        .gbc-fly-star:nth-child(2) { animation-delay:.25s; }
        .gbc-fly-star:nth-child(3) { animation-delay:.5s; }
        @keyframes gbcStarTwinkle { 0%, 100% { opacity:.25; } 50% { opacity:1; } }

        .gbc-legend { margin-top:16px; position:relative; z-index:1; border-top:1px solid rgba(255,255,255,0.25); padding-top:10px; }
        .gbc-legend-title { font-size:10.5px; letter-spacing:1px; text-transform:uppercase; opacity:.8; margin-bottom:6px; }
        .gbc-legend-items { display:flex; flex-wrap:wrap; gap:10px 16px; }
        .gbc-legend-item { display:flex; align-items:center; gap:5px; font-size:11.5px; opacity:.95; }
        .gbc-legend-item .material-icons-outlined { font-size:16px; }

        /* Hero card split in two, 2026-12-07 ask ("intha card ahh split
           panni right side zone wise la yaaru top achieve-ah athu
           irukkanum" — split this card, right side should show who's the
           zone-wise top achiever), then corrected again same day ("rendu
           card ahh vechuru" — make it two separate cards, not one card
           with a divider line; + the right card's own background should
           match whichever zone this TP belongs to, not just reuse the
           level card's gradient) — two independent sibling cards side by
           side, each with its own rounded corners/shadow; the right one's
           background colour comes from $gbcZoneThemes above instead of
           the level theme. Zone Leaderboard content/data unchanged — the
           same PHP variables moved in from its own separate card further
           down the page. */
        .gbc-hero-row { display:flex; gap:20px; align-items:stretch; }
        .gbc-hero-row .gbc-hero { flex:1 1 0; min-width:0; margin:0; }
        /* 2026-12-08 ask ("two ah mela kila nu thani thani card ahh pirichu" —
           split into two separate cards, stacked top/bottom) — the zone
           column now holds TWO independent cards: an "Overall Top Zone" card
           (which zone, across ALL zones, is currently #1) on top, and the
           pre-existing per-own-zone Femi9/Lumi9 breakdown card below it,
           unchanged. Both share the same fixed-width column so the row
           layout next to the level card is untouched. */
        .gbc-zone-col { flex:0 0 320px; min-width:260px; display:flex; flex-direction:column; gap:16px; }
        .gbc-hero-zone-card {
            flex:1 1 auto;
            border-radius:16px; padding:24px 28px; color:#fff;
            box-shadow:0 4px 18px rgba(0,0,0,0.12);
            display:flex; flex-direction:column; justify-content:center;
            position:relative;
        }
        .gbc-hero-zone-title { font-size:11.5px; letter-spacing:1px; text-transform:uppercase; opacity:.85; margin-bottom:12px; font-weight:700; }
        .gbc-hero-zone-title small { text-transform:none; letter-spacing:0; opacity:1; font-weight:700; font-size:17px; }
        .gbc-hero-zone-row { background:rgba(255,255,255,0.14); border-radius:10px; padding:12px 14px; margin-bottom:10px; }
        .gbc-hero-zone-row:last-child { margin-bottom:0; }
        .gbc-hero-zone-row.current { background:rgba(255,255,255,0.28); box-shadow:0 2px 10px rgba(0,0,0,0.18); }
        .gbc-hero-zone-label { font-weight:700; font-size:13px; margin-bottom:4px; }
        .gbc-hero-zone-detail { font-size:11.5px; opacity:.9; line-height:1.5; }
        .gbc-hero-zone-detail b { font-weight:700; }
        /* Top 5 Napkin/Diaper carousel (2026-12-08) — two slides, one
           visible at a time, toggled by the prev/next arrows. */
        .gbc-top5-carousel-head { display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:12px; }
        .gbc-top5-carousel-head .gbc-hero-zone-title { flex:1; text-align:center; }
        .gbc-top5-nav-btn {
            background:rgba(255,255,255,0.18); border:none; color:#fff; width:28px; height:28px;
            border-radius:50%; font-size:13px; line-height:1; cursor:pointer; flex-shrink:0;
            display:flex; align-items:center; justify-content:center;
        }
        .gbc-top5-nav-btn:hover { background:rgba(255,255,255,0.3); }
        .gbc-top5-slide { display:none; }
        .gbc-top5-slide.active { display:block; }
        .gbc-top5-carousel { transition:background .4s ease; }
        @media (max-width:767.98px) {
            .gbc-hero-row { flex-direction:column; gap:16px; }
            .gbc-zone-col { flex:1 1 auto; }
            /* 2026-12-08 real bug found via devtools: .gbc-hero-row .gbc-hero
               keeps its desktop flex:1 1 0 (flex-basis:0) here too, but once
               the row above switches to flex-direction:column that same
               flex-basis now governs HEIGHT, not width — in a flex container
               with no fixed height (auto, from content) flex-grow has no
               extra space to distribute into, so the whole card collapsed
               to near-zero height and .gbc-hero's own overflow:hidden
               clipped everything below the title line (icon, level name,
               breakdown, progress bar, roadmap — all present in the DOM,
               confirmed via devtools, just visually clipped away). Only the
               Zone Leaderboard card (flex:1 1 auto, sized from its own
               content) rendered normally next to it. Overriding to
               flex-basis:auto here fixes it the same way. */
            .gbc-hero-row .gbc-hero { flex:1 1 auto; }

            /* 2026-12-08 ask — the lock-unlock badge animation's own size
               (.gbc-fly-badge, below) is tuned for desktop and reads as
               oversized once .gbc-hero-row has ALREADY stacked into a
               column here (the Zone Leaderboard card sits directly under
               the hero card at this width) — at the earlier, narrower
               575.98px breakpoint alone it stayed desktop-sized on any
               screen between 576px and 768px, visually swallowing the
               now-adjacent Zone Leaderboard card mid-animation. Capped at
               this wider breakpoint instead, matching where the stacking
               itself actually starts. */
            .gbc-fly-badge { width:clamp(100px, 30vw, 170px); height:clamp(100px, 30vw, 170px); }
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

                                        <?php if ($gbcProgress): ?>
                                        <?php
                                            // Real GBC Chapter 5 badge artwork where supplied (2026-12-04 ask),
                                            // falling back to the Material icon glyph for any level without one yet
                                            // (currently just royal_icon). Path is relative to THIS page's own
                                            // depth (territory-partner/ -> up 2 -> femi9/assets/images/), same
                                            // "../../assets/images/" convention already used by company/*.php pages.
                                            if (!function_exists('gbcBadgeHtml')) {
                                                function gbcBadgeHtml(array $theme, string $assetsBase, string $alt, int $size = 26): string {
                                                    if (!empty($theme['image'])) {
                                                        return '<img src="' . htmlspecialchars($assetsBase . $theme['image']) . '" alt="' . htmlspecialchars($alt) . '" style="width:' . $size . 'px;height:' . $size . 'px;object-fit:contain;display:block;">';
                                                    }
                                                    return '<i class="material-icons-outlined">' . htmlspecialchars($theme['icon']) . '</i>';
                                                }
                                            }
                                            // 2026-12-08 ask ("antha yellow na yellow la light ahh vechu" —
                                            // keep the Diaper slide's inverted (solid zone-font-colour)
                                            // background, just make it a lighter tint of that same colour,
                                            // not the full-strength swatch) — blends the hex colour toward
                                            // white by a fixed ratio.
                                            if (!function_exists('gbcLightenHex')) {
                                                function gbcLightenHex(string $hex, float $amt = 0.55): string {
                                                    $hex = ltrim($hex, '#');
                                                    if (strlen($hex) === 3) { $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2]; }
                                                    if (strlen($hex) !== 6) { return '#' . $hex; }
                                                    [$r, $g, $b] = [hexdec(substr($hex,0,2)), hexdec(substr($hex,2,2)), hexdec(substr($hex,4,2))];
                                                    $r = (int)round($r + (255 - $r) * $amt);
                                                    $g = (int)round($g + (255 - $g) * $amt);
                                                    $b = (int)round($b + (255 - $b) * $amt);
                                                    return sprintf('#%02x%02x%02x', $r, $g, $b);
                                                }
                                            }
                                            $gbcAssetsBase = '../../assets/images/';
                                            $gbcCat = $gbcProgress['category'];
                                            $gbcTheme = GBC_CATEGORY_THEME[$gbcCat];
                                            $gbcLabel = GBC_CATEGORY_LABELS[$gbcCat];

                                            // Zone Leaderboard card's own background colour, 2026-12-07 ask
                                            // ("entha zone top ahh la entha zone iruko athukku background antha
                                            // zone colour venum" — whichever zone this TP belongs to, that
                                            // card's background should use THAT zone's own brand colour),
                                            // matched against the real Femi9 zone logos the user shared
                                            // (West=maroon/gold, North=purple, Central=royal blue,
                                            // South=green, North West=light lavender). The plain "North"
                                            // zone (6th real row in partner_zones, no distinct logo shown)
                                            // and any future/unrecognised zone name fall back to the same
                                            // maroon used elsewhere in this app's own branding.
                                            $gbcZoneThemes = [
                                                'West Zone'       => ['#6b0f1a', '#8f1d2c'],
                                                'North Zone'      => ['#3a0a5c', '#5c1f8a'],
                                                'Central Zone'    => ['#0a2a6b', '#1657b8'],
                                                'South Zone'      => ['#0d4a2b', '#1f8a4d'],
                                                'North West Zone' => ['#6a5a9c', '#9a87c9'],
                                            ];
                                            $gbcZoneThemeDefault = ['#6b0f1a', '#8f1d2c'];

                                            // 2026-12-07 follow-up ("font colour antha image la irukkurathey
                                            // vekka sonna antha antha zone ku" — use the font colour that's
                                            // in each zone's own logo image, per zone) — the zone name/points
                                            // highlight colour now matches that zone logo's own wordmark
                                            // colour (West/Central logos: gold "ZONE" text; North logo:
                                            // white "ZONE" text; South/North West logos: dark green/purple
                                            // "ZONE" text on a light background — lightened here to a bright
                                            // tint of the same hue so it still reads against this card's own
                                            // dark gradient background instead of disappearing).
                                            $gbcZoneFontColors = [
                                                'West Zone'       => '#ffd966',
                                                'North Zone'      => '#ffffff',
                                                'Central Zone'    => '#ffd966',
                                                'South Zone'      => '#8df0b3',
                                                'North West Zone' => '#ddd0f5',
                                            ];
                                            $gbcZoneFontColorDefault = '#ffd966';

                                            // 2026-12-04 correction — the big lock/unlock celebration isn't a
                                            // one-time-ever flag (that was too strict); it should REPLAY on every
                                            // refresh for as long as the TP's combined purchase sits within a
                                            // "just arrived" window after crossing into their CURRENT stage: from
                                            // that stage's own required combined value, up to +10% of the gap to
                                            // the NEXT stage's required value (user's own worked example: Qualifier
                                            // needs 100,000, Rising Star needs 125,000 -> window is
                                            // 100,000 to 100,000 + 10%*(125,000-100,000) = 102,500). Past that
                                            // window (but before the next threshold) it goes quiet; the instant the
                                            // next threshold is actually crossed, that stage gets its own fresh
                                            // window the same way.
                                            $gbcAnimWindowActive = false;
                                            if ($gbcCat !== 'not_qualified') {
                                                $gbcReqByKey = [];
                                                foreach (gbcStageRequirements($gbcProgress['target']) as $sr) {
                                                    $gbcReqByKey[$sr['key']] = $sr['combined_required'];
                                                }
                                                $gbcCurrentRequired = $gbcReqByKey[$gbcCat] ?? null;
                                                $gbcCurIdxForAnim = array_search($gbcCat, GBC_CATEGORY_ORDER, true);
                                                $gbcNextCatForAnim = ($gbcCurIdxForAnim !== false && $gbcCurIdxForAnim < count(GBC_CATEGORY_ORDER) - 1)
                                                    ? GBC_CATEGORY_ORDER[$gbcCurIdxForAnim + 1] : null;
                                                $gbcNextRequired = $gbcNextCatForAnim !== null ? ($gbcReqByKey[$gbcNextCatForAnim] ?? null) : null;
                                                if ($gbcCurrentRequired !== null) {
                                                    if ($gbcNextRequired !== null) {
                                                        $gbcWindowEnd = $gbcCurrentRequired + 0.10 * ($gbcNextRequired - $gbcCurrentRequired);
                                                        $gbcAnimWindowActive = $gbcProgress['combined'] >= $gbcCurrentRequired && $gbcProgress['combined'] <= $gbcWindowEnd;
                                                    } else {
                                                        // Royal Icon — deliberately exempt from the 10%-window
                                                        // rule (2026-12-08 ask): every other stage goes quiet once
                                                        // the TP is deep past it, since they'll reach the NEXT
                                                        // stage soon anyway and get a fresh window there. Royal
                                                        // Icon has no next stage to "move on" to, so once it's
                                                        // achieved the celebration should just keep showing on
                                                        // every refresh, with no stop — explicitly NOT the same
                                                        // extrapolated-from-Champion window a prior pass added here.
                                                        $gbcAnimWindowActive = $gbcProgress['combined'] >= $gbcCurrentRequired;
                                                    }
                                                }
                                            }
                                            // On-demand preview trigger (2026-12-07 ask — "trail kattu, royal icon
                                            // value-ah thani-a pannalum varanum" / let me see a trial of this, it
                                            // should play even without actually re-achieving it) — opening this
                                            // page with ?gbc_preview_unlock=1 force-plays the current level's
                                            // lock-unlock + crown-fly celebration once, regardless of whether the
                                            // real $gbcAnimWindowActive window above is open or closed. Purely
                                            // cosmetic (no data read/written), safe for a TP to use on their own
                                            // dashboard to test/demo the animation at any time.
                                            if (isset($_GET['gbc_preview_unlock'])) {
                                                $gbcAnimWindowActive = true;
                                            }
                                            // Progress bar: before qualifying, show progress toward the entry
                                            // gate itself (napkin+diaper combined, out of the 150%-of-target
                                            // baseline); once qualified, show progress toward the next level.
                                            if ($gbcCat === 'not_qualified') {
                                                $gbcBarTarget = $gbcProgress['target'] + $gbcProgress['diaper_requirement'];
                                                $gbcBarHave = $gbcProgress['combined'];
                                                $gbcBarNextLabel = 'Qualifier';
                                            } else {
                                                $gbcBarTarget = $gbcProgress['combined_needed_for_next'];
                                                $gbcBarHave = $gbcProgress['combined'];
                                                $gbcBarNextLabel = $gbcProgress['next_category'] ? GBC_CATEGORY_LABELS[$gbcProgress['next_category']] : null;
                                            }
                                            $gbcBarPct = ($gbcBarTarget && $gbcBarTarget > 0) ? min(100, round($gbcBarHave / $gbcBarTarget * 100, 1)) : 100;

                                            // Hover-tooltip breakdowns for the 4 hero stats, 2026-12-08 ask:
                                            // - "Your Target": month-wise split (Dec/Jan/Feb/Mar) that sums to the
                                            //   total 4-month target shown on the card.
                                            // - "Napkin Purchase": the Points that value itself earns.
                                            // - "Diaper Purchase": the mandatory 50%-of-target floor doesn't earn
                                            //   points on its own (it's just the qualifying minimum) — only the
                                            //   portion ABOVE that floor earns points, shown split out here.
                                            // - "Combined": Napkin's full value + Diaper's extra-above-floor value
                                            //   (the mandatory Diaper floor itself excluded) — a TP-facing
                                            //   explanation of which part of their purchase actually "counts" for
                                            //   points, since the card's own headline Combined figure (used for
                                            //   level-gating elsewhere) is the plain raw napkin+diaper total.
                                            // 2027-01-01 fix: each month's own figure now comes from the TP's
                                            // real Firka assignment HISTORY ($gbcProgress['monthly_breakdown'],
                                            // see shared/GbcQualifier.php's gbcComputeTpProgress()) instead of
                                            // a flat $totalTarget repeated for every month — a Firka taken or
                                            // removed mid-program no longer shows the wrong figure for months
                                            // before/after it was actually held.
                                            $gbcMonthList = [];
                                            foreach (($gbcProgress['monthly_breakdown'] ?? []) as $__gbcYm => $__gbcAmt) {
                                                $gbcMonthList[] = ['label' => date('M Y', strtotime($__gbcYm . '-01')), 'amount' => $__gbcAmt];
                                            }
                                            // 2026-12-09 ask: an invoice Company has marked "Reward Points:
                                            // Disabled" (tp_invoices.rwpoints_enable=0) still counts toward
                                            // the raw Napkin/Diaper Purchase value above (qualification is
                                            // unaffected), but must earn ZERO GBC Points — shown as its own
                                            // separate breakdown line, not silently subtracted with no trace.
                                            // gbcPointsEligiblePurchase() (shared/GbcQualifier.php) is the same
                                            // single function company/gbc-qualifier.php's real Cash Back payout
                                            // uses, so this dashboard display and the actual payout can never
                                            // silently drift apart again.
                                            $gbcEligible = gbcPointsEligiblePurchase($db_conn, (int)$Login_user_IDvl, $gbcProgress['napkin_purchase'], $gbcProgress['diaper_purchase'], $gbcProgress['target'], GBC_PROGRAM_FROM, GBC_PROGRAM_TO);
                                            $gbcNapkinDisabledValue = $gbcEligible['napkin_disabled'];
                                            $gbcDiaperDisabledAboveFloor = $gbcEligible['diaper_disabled_above_floor'];
                                            $gbcNapkinPoints = gbcCombinedPoints($gbcEligible['napkin_eligible']);
                                            $gbcDiaperExtra = $gbcEligible['diaper_extra'];
                                            $gbcDiaperExtraPoints = gbcCombinedPoints($gbcEligible['diaper_extra_eligible']);
                                            $gbcCombinedAdjusted = $gbcProgress['napkin_purchase'] + $gbcDiaperExtra;
                                            $gbcCombinedAdjustedEligible = $gbcEligible['points_counted'];
                                            $gbcCombinedAdjustedPoints = gbcCombinedPoints($gbcCombinedAdjustedEligible);
                                        ?>
                                        <div class="gbc-hero-row">
                                        <div class="gbc-hero" style="background:linear-gradient(135deg, <?=$gbcTheme['from']?> 0%, <?=$gbcTheme['to']?> 100%);" id="gbcHeroCard" role="button" tabindex="0" onclick="gbcToggleStageReqs()" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();gbcToggleStageReqs();}">
                                            <div class="gbc-hero-top">
                                                <div class="gbc-hero-title">
                                                    <div class="gbc-hero-icon" id="gbcHeroIcon"><?=gbcBadgeHtml($gbcTheme, $gbcAssetsBase, $gbcLabel, 38)?></div>
                                                    <div>
                                                        <p class="gbc-hero-label">GBC Chapter 5 &middot; Your Level</p>
                                                        <p class="gbc-hero-level"><?=htmlspecialchars($gbcLabel)?></p>
                                                        <?php if ($gbcAchievedAt && $gbcCat !== 'not_qualified'): ?>
                                                        <p class="gbc-hero-achieved-date">Achieved on <?=date('d-m-Y h:i A', strtotime($gbcAchievedAt))?></p>
                                                        <?php endif; ?>
                                                        <p class="gbc-hero-click-hint" id="gbcHeroClickHint">&#9660; Tap to view Stage Requirements</p>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="gbc-hero-breakdown">
                                                <div class="gbc-hero-stat tp-stat-hoverable" tabindex="0">Napkin Purchase<b>&#8377;<?=number_format($gbcProgress['napkin_purchase'],0)?> <small style="font-weight:600;opacity:.85;">(<?=number_format($gbcNapkinPoints,2)?> points)</small></b>
                                                    <div class="tp-stat-tooltip">
                                                        <div class="tp-stat-tooltip-row">Napkin Purchase: <b>&#8377;<?=number_format($gbcProgress['napkin_purchase'],0)?></b></div>
                                                        <div class="tp-stat-tooltip-row">Points: <b><?=number_format($gbcNapkinPoints,2)?></b></div>
                                                        <?php if ($gbcNapkinDisabledValue > 0): ?>
                                                        <div class="tp-stat-tooltip-row" style="border-top:1px dashed rgba(255,255,255,.25);margin-top:4px;padding-top:4px;">Disabled Invoice Value: <b>&#8377;<?=number_format($gbcNapkinDisabledValue,0)?></b></div>
                                                        <div class="tp-stat-tooltip-row">Disabled Invoice Points: <b>0.00</b></div>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                                <div class="gbc-hero-stat tp-stat-hoverable" tabindex="0">Diaper Purchase<b>&#8377;<?=number_format($gbcProgress['diaper_purchase'],0)?> <small style="font-weight:600;opacity:.85;">(<?=number_format($gbcDiaperExtraPoints,2)?> points)</small></b>
                                                    <div class="tp-stat-tooltip">
                                                        <div class="tp-stat-tooltip-row">Diaper Purchase: <b>&#8377;<?=number_format($gbcProgress['diaper_purchase'],0)?></b></div>
                                                        <div class="tp-stat-tooltip-row">Mandatory (no points): <b>&#8377;<?=number_format($gbcProgress['diaper_requirement'],0)?></b></div>
                                                        <div class="tp-stat-tooltip-row">Extra (points counted): <b>&#8377;<?=number_format($gbcDiaperExtra,0)?></b></div>
                                                        <div class="tp-stat-tooltip-row">Points: <b><?=number_format($gbcDiaperExtraPoints,2)?></b></div>
                                                        <?php if ($gbcDiaperDisabledAboveFloor > 0): ?>
                                                        <div class="tp-stat-tooltip-row" style="border-top:1px dashed rgba(255,255,255,.25);margin-top:4px;padding-top:4px;">Disabled Invoice Value: <b>&#8377;<?=number_format($gbcDiaperDisabledAboveFloor,0)?></b></div>
                                                        <div class="tp-stat-tooltip-row">Disabled Invoice Points: <b>0.00</b></div>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                                <div class="gbc-hero-stat tp-stat-hoverable" tabindex="0">Combined<b>&#8377;<?=number_format($gbcCombinedAdjusted,0)?> <small style="font-weight:600;opacity:.85;">(<?=number_format($gbcCombinedAdjustedPoints,2)?> points)</small></b>
                                                    <div class="tp-stat-tooltip">
                                                        <div class="tp-stat-tooltip-row">Napkin Value: <b>&#8377;<?=number_format($gbcProgress['napkin_purchase'],0)?></b></div>
                                                        <div class="tp-stat-tooltip-row">+ Diaper Value (above mandatory 50%): <b>&#8377;<?=number_format($gbcDiaperExtra,0)?></b></div>
                                                        <div class="tp-stat-tooltip-row">= Points-Counted Total: <b>&#8377;<?=number_format($gbcCombinedAdjustedEligible,0)?></b></div>
                                                        <div class="tp-stat-tooltip-row">Points: <b><?=number_format($gbcCombinedAdjustedPoints,2)?></b></div>
                                                        <?php if (($gbcNapkinDisabledValue + $gbcDiaperDisabledAboveFloor) > 0): ?>
                                                        <div class="tp-stat-tooltip-row" style="border-top:1px dashed rgba(255,255,255,.25);margin-top:4px;padding-top:4px;">Disabled Invoice Value: <b>&#8377;<?=number_format($gbcNapkinDisabledValue + $gbcDiaperDisabledAboveFloor,0)?></b></div>
                                                        <div class="tp-stat-tooltip-row">Disabled Invoice Points: <b>0.00</b></div>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                                <div class="gbc-hero-stat tp-stat-hoverable" tabindex="0">Your Target<b>&#8377;<?=number_format($gbcProgress['target'],0)?></b>
                                                    <div class="tp-stat-tooltip">
                                                        <?php foreach ($gbcMonthList as $__gm): ?>
                                                        <div class="tp-stat-tooltip-row"><?=htmlspecialchars($__gm['label'])?>: <b>&#8377;<?=number_format($__gm['amount'],0)?></b></div>
                                                        <?php endforeach; ?>
                                                        <div class="tp-stat-tooltip-row">Total (<?=$gbcProgress['months']?> months): <b>&#8377;<?=number_format($gbcProgress['target'],0)?></b></div>
                                                    </div>
                                                </div>
                                            </div>
                                            <?php if ($gbcBarNextLabel): ?>
                                            <div class="gbc-progress-label" style="margin-top:14px;position:relative;z-index:1;">
                                                <span><?= $gbcCat === 'not_qualified' ? '&#128274; Collect to unlock' : '&#127942; Progress' ?> &mdash; <?=htmlspecialchars($gbcBarNextLabel)?></span>
                                                <span><?=$gbcBarPct?>%</span>
                                            </div>
                                            <?php if ($gbcCat === 'not_qualified'): ?>
                                            <!-- Pre-qualification: Napkin and Diaper are two SEPARATE mandatory
                                                 minimums (both required to clear the entry gate), so shown as
                                                 two distinct remaining amounts. -->
                                            <div class="gbc-need-more">
                                                <span>Napkin needed: <b>&#8377;<?=number_format($gbcProgress['napkin_remaining'],0)?></b> more</span>
                                                <span>Diaper needed: <b>&#8377;<?=number_format($gbcProgress['diaper_remaining'],0)?></b> more</span>
                                            </div>
                                            <?php elseif ($gbcProgress['combined_remaining_for_next'] !== null): ?>
                                            <!-- Once qualified, extra Napkin OR extra Diaper counts the same
                                                 toward the next level (per the user's own 2026-12-03 ruling), so
                                                 this is a single combined "either counts" figure, not a separate
                                                 Napkin target + Diaper target. -->
                                            <div class="gbc-need-more">
                                                <span>Need <b>&#8377;<?=number_format($gbcProgress['combined_remaining_for_next'],0)?></b> more purchase (Napkin or Diaper, either counts) to reach <b><?=htmlspecialchars($gbcBarNextLabel)?></b></span>
                                            </div>
                                            <?php endif; ?>
                                            <?php else: ?>
                                            <div class="gbc-progress-label" style="margin-top:14px;position:relative;z-index:1;"><span>&#128081; Maximum level reached &mdash; Royal Icon!</span></div>
                                            <?php endif; ?>

                                            <?php
                                                // Game-style level roadmap: every real achievement level (Qualifier
                                                // through Royal Icon) as a lock/unlock "stop," with the live
                                                // connector right after the TP's own current level filling up
                                                // exactly like the bar above (same $gbcBarPct) — so collecting
                                                // more purchase visibly fills the rail toward the next unlock.
                                                $gbcRoadmapLevels = ['qualifier', 'rising_star', 'leader', 'legend', 'elite', 'champion', 'royal_icon'];
                                                $gbcCurrentRank = array_search($gbcCat, GBC_CATEGORY_ORDER, true);
                                            ?>
                                            <div class="gbc-roadmap">
                                                <?php foreach ($gbcRoadmapLevels as $__i => $__lvl): $__lvlRank = $__i + 1; $__lvlTheme = GBC_CATEGORY_THEME[$__lvl];
                                                    if ($__lvlRank < $gbcCurrentRank) { $__state = 'achieved'; $__icon = 'check'; }
                                                    elseif ($__lvlRank === $gbcCurrentRank) { $__state = 'current'; $__icon = $__lvlTheme['icon']; }
                                                    else { $__state = 'locked'; $__icon = 'lock'; }
                                                    // Per-level "how much more" — needed so a TP can click ANY
                                                    // locked stop (not just the immediate next one) and see what
                                                    // it'll take to get there, not only the nearest unlock.
                                                    //
                                                    // 2026-12-09 bug fix ("67366 nu kattuthu etha base panni
                                                    // kattuthu" — Qualifier's own roadmap node showed Need
                                                    // ₹67,366, which didn't match the correct "Napkin needed
                                                    // ₹2,72,686 / Diaper needed ₹1,94,680" shown right above it)
                                                    // — Qualifier is a DUAL gate (full Napkin + 50% Diaper, BOTH
                                                    // mandatory, per gbcStageRequirements()'s own special-cased
                                                    // combined_required = target*1.5), not a single blended
                                                    // threshold like every level above it. The generic
                                                    // "(levelPct+50)/100*target" formula below is only valid from
                                                    // Rising Star onward; applied to Qualifier (levelPct=0) it
                                                    // silently computed 50% of target instead of the real 150%,
                                                    // understating what's actually needed. Qualifier's node now
                                                    // reuses $gbcProgress['napkin_remaining']/['diaper_remaining']
                                                    // directly — the exact same, already-correct figures the
                                                    // "Collect to unlock" line above already shows.
                                                    $__lvlNeedText = '';
                                                    if ($__state === 'locked' && $__lvl === 'qualifier') {
                                                        $__lvlNeedText = 'Napkin: &#8377;' . number_format($gbcProgress['napkin_remaining'], 0) . ' more, Diaper: &#8377;' . number_format($gbcProgress['diaper_remaining'], 0) . ' more';
                                                    } elseif ($__state === 'locked' && $gbcProgress['target'] > 0) {
                                                        // 2026-12-09: switched to the SAME raw published % (no +50
                                                        // offset) as the Achievement Level Recognition table below,
                                                        // per explicit user correction ("ithu innum change agala" —
                                                        // this still hadn't changed to match that table).
                                                        // Same day, user caught a 2nd gap with a worked example
                                                        // (Napkin 127,314 + Diaper 5,320, mandatory diaper floor not
                                                        // yet met at all so its extra-above-floor is ₹0): "remaining"
                                                        // must be measured against $gbcCombinedAdjusted (Napkin +
                                                        // Diaper-above-its-own-mandatory-floor only), the exact same
                                                        // points-counted figure already shown as "Combined" at the
                                                        // top of this card — NOT the raw napkin+diaper total, which
                                                        // double-counts the diaper floor that's purely a qualifying
                                                        // gate, never a progression contributor.
                                                        $__lvlThresholdPct = GBC_LEVEL_PCT_THRESHOLDS[$__lvl] ?? null;
                                                        if ($__lvlThresholdPct !== null) {
                                                            $__lvlCombinedNeeded = $__lvlThresholdPct / 100 * $gbcProgress['target'];
                                                            $__lvlRemaining = max(0.0, $__lvlCombinedNeeded - $gbcCombinedAdjusted);
                                                            $__lvlNeedText = 'Need &#8377;' . number_format($__lvlRemaining, 0) . ' more';
                                                        }
                                                    }
                                                ?>
                                                <div class="gbc-roadmap-node gbc-roadmap-<?=$__state?><?= ($__state === 'current' && $__lvl === 'royal_icon') ? ' gbc-roadmap-maxed' : '' ?>"<?= $__state === 'current' ? ' id="gbcRoadmapCurrentNode"' : '' ?><?= $__state === 'locked' ? ' onclick="gbcRevealNode(this)" onkeydown="if(event.key===\'Enter\'||event.key===\' \'){event.preventDefault();gbcRevealNode(this);}" role="button" tabindex="0"' : '' ?><?= ($__state === 'achieved' || $__state === 'current') ? ' onclick="gbcReplayUnlockForNode(this,\''.$__lvl.'\')" onkeydown="if(event.key===\'Enter\'||event.key===\' \'){event.preventDefault();gbcReplayUnlockForNode(this,\''.$__lvl.'\');}" role="button" tabindex="0"' : '' ?>>
                                                    <div class="gbc-roadmap-circle">
                                                        <?php if ($__state === 'current' || $__state === 'achieved'): ?>
                                                        <?=gbcBadgeHtml($__lvlTheme, $gbcAssetsBase, GBC_CATEGORY_LABELS[$__lvl], 26)?>
                                                        <?php else: ?>
                                                        <i class="material-icons-outlined gbc-icon-locked"><?=$__icon?></i>
                                                        <?php endif; ?>
                                                        <?php if ($__state === 'locked'): ?>
                                                        <i class="material-icons-outlined gbc-icon-unlocked">lock_open</i>
                                                        <?php endif; ?>
                                                        <?php if ($__state === 'achieved'): ?>
                                                        <!-- 2026-12-08 ask ("mudichathu ellam tick kattudhu, athukku
                                                             background la antha icon irukkanum athukku mela tick
                                                             varattum" — a finished level showed only a plain
                                                             checkmark, replacing its own level icon entirely;
                                                             wanted the real level badge kept, with the tick as a
                                                             small overlay on top of it instead). -->
                                                        <span class="gbc-roadmap-check-badge"><i class="material-icons-outlined">check</i></span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <div class="gbc-roadmap-label"><?=htmlspecialchars(GBC_CATEGORY_LABELS[$__lvl])?></div>
                                                    <?php if ($__state === 'current' && $gbcBarNextLabel): ?>
                                                    <div class="gbc-roadmap-pct"><?=$gbcBarPct?>%</div>
                                                    <?php endif; ?>
                                                    <?php if ($__state === 'locked'): ?>
                                                    <div class="gbc-roadmap-reveal-info"><?=$__lvlNeedText?></div>
                                                    <?php endif; ?>
                                                </div>
                                                <?php if ($__i < count($gbcRoadmapLevels) - 1):
                                                    if ($__lvlRank < $gbcCurrentRank) { $__fillPct = 100; }
                                                    elseif ($__lvlRank === $gbcCurrentRank) { $__fillPct = $gbcBarPct; }
                                                    else { $__fillPct = 0; }
                                                ?>
                                                <div class="gbc-roadmap-connector">
                                                    <div class="gbc-roadmap-connector-fill" data-target-width="<?=$__fillPct?>%" style="width:<?=$__fillPct?>%;"></div>
                                                </div>
                                                <?php endif; ?>
                                                <?php endforeach; ?>
                                            </div>

                                            <!-- Icon legend — which icon stands for which achievement level,
                                                 user-requested reference list matching the GBC Chapter 5 graphic. -->
                                            <div class="gbc-legend">
                                                <div class="gbc-legend-title">Level Icons</div>
                                                <div class="gbc-legend-items">
                                                    <?php foreach ($gbcRoadmapLevels as $__lvl): $__lvlTheme = GBC_CATEGORY_THEME[$__lvl]; ?>
                                                    <span class="gbc-legend-item"><?=gbcBadgeHtml($__lvlTheme, $gbcAssetsBase, GBC_CATEGORY_LABELS[$__lvl], 18)?><?=htmlspecialchars(GBC_CATEGORY_LABELS[$__lvl])?></span>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                            <?php
                                                // "Achievement Level Recognition" — 2026-12-08, user's final call:
                                                // back inside the hero card as a TABLE ("intha mathiri venam
                                                // enakku second image matthiriyee vechu kuduthudu" — pointed at
                                                // the exact table-inside-the-red-card screenshot and said give me
                                                // that, not the separate white tile-grid card). Back to the
                                                // table/column layout, same dark-on-colour styling as the rest of
                                                // the hero card, current level's row underlined + "You are here".
                                                // 2026-12-09: briefly switched this table to the (+50)-offset
                                                // formula (matching the roadmap's real unlock math) after the user
                                                // flagged a mismatch — user then looked at the rendered table and
                                                // explicitly reverted that call ("125% than correct, 175% thappu"
                                                // — the original raw-published-% figures were the correct ones for
                                                // THIS table). Reverted back to raw published % (125/150/180/
                                                // 210/250/300), no +50 offset, matching the printed poster exactly
                                                // — same as the 2026-12-08 state. The live roadmap's own "Need ₹X
                                                // more" wording still uses the separate (+50-offset) unlock math
                                                // (gbcResolveCategory()/gbcStageRequirements(), untouched) — that
                                                // mismatch between the two displays is a separate open question,
                                                // not resolved by this revert.
                                                $gbcCashbackLevels = ['rising_star', 'leader', 'legend', 'elite', 'champion', 'royal_icon'];
                                                $gbcCashbackReqs = [];
                                                $gbcCashbackPcts = [];
                                                foreach ($gbcCashbackLevels as $__clKey) {
                                                    $gbcCashbackPcts[$__clKey] = GBC_LEVEL_PCT_THRESHOLDS[$__clKey];
                                                    $gbcCashbackReqs[$__clKey] = $gbcCashbackPcts[$__clKey] / 100 * $gbcProgress['target'];
                                                }
                                            ?>
                                            <div class="gbc-cashback-inline">
                                                <div class="gbc-cashback-inline-title">GBC Chapter 5 &mdash; Achievement Level Recognition <small>(based on your own Target)</small></div>
                                                <div class="gbc-cashback-table-wrap">
                                                <table class="gbc-cashback-table">
                                                    <thead>
                                                        <tr>
                                                            <th>Level</th>
                                                            <th>Target Achievement</th>
                                                            <th>Combined Purchase Value</th>
                                                            <th>Points (PP)</th>
                                                            <th>Cash Back (Per Point)</th>
                                                            <th>Total Cash Back</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($gbcCashbackLevels as $__cl):
                                                            $__clTheme = GBC_CATEGORY_THEME[$__cl];
                                                            $__clPct = $gbcCashbackPcts[$__cl] ?? 0;
                                                            $__clReq = $gbcCashbackReqs[$__cl] ?? 0.0;
                                                            $__clPoints = gbcCombinedPoints($__clReq);
                                                            $__clRate = GBC_CASH_BACK_PER_POINT[$__cl] ?? 0;
                                                            $__clCashBack = gbcTotalCashBack($__clReq, $__cl);
                                                            $__clCurrent = $__cl === $gbcCat;
                                                        ?>
                                                        <tr class="<?=$__clCurrent ? 'current' : ''?>">
                                                            <td>
                                                                <div class="gbc-cb-level">
                                                                    <?=gbcBadgeHtml($__clTheme, $gbcAssetsBase, GBC_CATEGORY_LABELS[$__cl], 20)?>
                                                                    <span><?=htmlspecialchars(GBC_CATEGORY_LABELS[$__cl])?><?=$__clCurrent ? ' &mdash; You are here' : ''?></span>
                                                                </div>
                                                            </td>
                                                            <td><?=$__clPct?>%</td>
                                                            <td>&#8377;<?=number_format($__clReq,0)?></td>
                                                            <td><?=number_format($__clPoints,2)?></td>
                                                            <td>&#8377;<?=number_format($__clRate,2)?></td>
                                                            <td>&#8377;<?=number_format($__clCashBack,0)?></td>
                                                        </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                                </div>
                                                <div class="gbc-cashback-mobile-list">
                                                    <?php foreach ($gbcCashbackLevels as $__cl):
                                                        $__clTheme = GBC_CATEGORY_THEME[$__cl];
                                                        $__clPct = $gbcCashbackPcts[$__cl] ?? 0;
                                                        $__clReq = $gbcCashbackReqs[$__cl] ?? 0.0;
                                                        $__clPoints = gbcCombinedPoints($__clReq);
                                                        $__clRate = GBC_CASH_BACK_PER_POINT[$__cl] ?? 0;
                                                        $__clCashBack = gbcTotalCashBack($__clReq, $__cl);
                                                        $__clCurrent = $__cl === $gbcCat;
                                                    ?>
                                                    <div class="gbc-cashback-mobile-row<?=$__clCurrent ? ' current' : ''?>">
                                                        <div class="gbc-cb-level">
                                                            <?=gbcBadgeHtml($__clTheme, $gbcAssetsBase, GBC_CATEGORY_LABELS[$__cl], 18)?>
                                                            <span><?=htmlspecialchars(GBC_CATEGORY_LABELS[$__cl])?><?=$__clCurrent ? ' &mdash; You are here' : ''?></span>
                                                        </div>
                                                        <div class="gbc-cashback-mobile-amts">
                                                            <span>Target: <b><?=$__clPct?>%</b></span>
                                                            <span>Value: <b>&#8377;<?=number_format($__clReq,0)?></b></span>
                                                            <span>Points: <b><?=number_format($__clPoints,2)?></b></span>
                                                            <span>Cash Back/pt: <b>&#8377;<?=number_format($__clRate,2)?></b></span>
                                                            <span>Total Cash Back: <b>&#8377;<?=number_format($__clCashBack,0)?></b></span>
                                                        </div>
                                                    </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                            <div class="gbc-unlock-overlay" id="gbcUnlockOverlay">
                                                <i class="material-icons gbc-unlock-overlay-icon" id="gbcUnlockOverlayIcon">lock</i>
                                                <div class="gbc-unlock-overlay-label" id="gbcUnlockOverlayLabel"></div>
                                            </div>
                                        </div>
                                        <?php if ($gbcZoneInfo !== null):
                                            $__gbcZoneTheme = $gbcZoneThemes[$gbcZoneInfo['zone_name']] ?? $gbcZoneThemeDefault;
                                            $__gbcZoneFont = $gbcZoneFontColors[$gbcZoneInfo['zone_name']] ?? $gbcZoneFontColorDefault;
                                        ?>
                                        <!-- GBC Chapter 5 Zone Leaderboard — "zone wise la yaaru top" — its own
                                             column sitting next to the level card. 2026-12-08 correction: the
                                             "Overall Top Zone" card (which zone overall is #1) was explicitly
                                             removed ("intha overall top zone venam") and replaced with a
                                             "Top 5 in your own zone" card — the actual people, by name and
                                             combined Femi9+Lumi9 points, in the TP's own zone
                                             ("avanga zone la top 5 yaru avanga points ennathu athu venum"). -->
                                        <?php if (tpMenuCan('zone_leaderboard')): ?>
                                        <div class="gbc-zone-col">
                                        <?php
                                            // 2026-12-08 ask ("intha card mela vechuru mela iruka card ahh kila
                                            // kondu vanthidu" — put Zone Leaderboard on top, move Top 5 below it).
                                        ?>
                                        <div class="gbc-hero-zone-card" style="background:linear-gradient(135deg, <?=$__gbcZoneTheme[0]?> 0%, <?=$__gbcZoneTheme[1]?> 100%);">
                                            <div class="gbc-hero-zone-title" style="color:<?=$__gbcZoneFont?>;">Your Retail Shop Points <small>(<?=htmlspecialchars($gbcZoneInfo['zone_name'])?>)</small></div>
                                            <?php
                                                // 2026-12-09 ask ("Zone Leaderboard ithukku pathila YOUR RETAIL
                                                // SHOP POINTS nu varanum" — renamed). The "remove the box fill"
                                                // follow-up that briefly replaced this was actually meant for the
                                                // Top 5 carousel card below, not this one — user confirmed via a
                                                // screenshot of THIS exact card ("ithula iruka mathiri than venum")
                                                // that the solid yellow-bg/red-font box for the Diaper row here is
                                                // the wanted, final look — reverted back to it.
                                                // 2026-12-09 ask ("4th member nu mattum kattu first reach panna
                                                // innum evvalavu points venumo atha hover panna kattanum" — stop
                                                // showing "(#4 of 20)", show just the ordinal rank, and add a
                                                // hover telling them exactly how many more points they need to
                                                // reach #1 in their own zone).
                                                function gbcOrdinal(int $n): string {
                                                    if ($n % 100 >= 11 && $n % 100 <= 13) return $n . 'th';
                                                    switch ($n % 10) {
                                                        case 1: return $n . 'st';
                                                        case 2: return $n . 'nd';
                                                        case 3: return $n . 'rd';
                                                        default: return $n . 'th';
                                                    }
                                                }
                                                $__zlRows = [
                                                    ['label' => 'Femi9 (Napkin)', 'cat' => 'napkin', 'is_pct' => true,  'value' => $gbcZoneInfo['my_femi9_pct'], 'secondary' => $gbcZoneInfo['my_femi9_pts'], 'rank' => $gbcZoneInfo['my_femi9_rank'], 'leader_value' => $gbcZoneInfo['femi9_leader_pct'], 'bg' => null, 'font' => $__gbcZoneFont],
                                                    ['label' => 'Lumi9 (Diaper)',  'cat' => 'diaper', 'is_pct' => false, 'value' => $gbcZoneInfo['my_lumi9_pts'], 'secondary' => null, 'rank' => $gbcZoneInfo['my_lumi9_rank'], 'leader_value' => $gbcZoneInfo['lumi9_leader_pts'], 'bg' => $__gbcZoneFont, 'font' => $__gbcZoneTheme[0]],
                                                ];
                                            ?>
                                            <?php foreach ($__zlRows as $__zl):
                                                $__zlStyle = 'border-left:4px solid ' . $__zl['font'] . ';cursor:pointer;';
                                                if ($__zl['bg']) { $__zlStyle .= ' background:' . $__zl['bg'] . ';'; }
                                                $__zlGap = max(0.0, $__zl['leader_value'] - $__zl['value']);
                                            ?>
                                            <div class="gbc-hero-zone-row gbc-product-breakdown-trigger" data-cat="<?=$__zl['cat']?>" data-label="<?=htmlspecialchars($__zl['label'])?>" style="<?=$__zlStyle?>">
                                                <div class="gbc-hero-zone-label" style="<?=$__zl['bg'] ? 'color:'.$__zl['font'].';' : ''?>"><?=htmlspecialchars($__zl['label'])?> <i class="material-icons-outlined" style="font-size:14px;vertical-align:middle;opacity:.7;">touch_app</i></div>
                                                <div class="gbc-hero-zone-detail" style="<?=$__zl['bg'] ? 'color:'.$__zl['font'].';' : ''?>">
                                                    <?php if ($__zl['rank'] !== null): ?>
                                                        <?php if ($__zl['is_pct']): ?>
                                                        <b style="font-size:18px;color:<?=$__zl['font']?>;"><?=number_format($__zl['value'],2)?>%</b> of Target <small style="opacity:.8;">(<?=number_format($__zl['secondary'],2)?> pts)</small>
                                                        <?php else: ?>
                                                        <b style="font-size:18px;color:<?=$__zl['font']?>;"><?=number_format($__zl['value'],2)?></b> points
                                                        <?php endif; ?>
                                                        <span style="font-size:13px;font-weight:700;<?=$__zl['bg'] ? 'color:'.$__zl['font'].';' : ''?>">
                                                            <?=$__zl['rank'] === 1 ? '&#127942; 1st place' : gbcOrdinal((int)$__zl['rank']) . ' place'?>
                                                        </span>
                                                        <?php if ($__zl['rank'] !== 1): ?>
                                                            <div style="font-size:11px;opacity:0.8;<?=$__zl['bg'] ? 'color:'.$__zl['font'].';' : ''?>">Need <b><?=number_format($__zlGap, 2)?><?=$__zl['is_pct'] ? '%' : ''?></b> more <?=$__zl['is_pct'] ? 'to reach' : 'points for'?> 1st</div>
                                                        <?php endif; ?>
                                                    <?php else: ?>
                                                        No qualifying sales in this zone yet.
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <?php endforeach; ?>
                                        </div>

                                        <!-- Product-wise qty/amount behind the Femi9/Lumi9 figures above — tap
                                             either row to open. Mobile has no real "hover", so this is tap-to-
                                             open (with a touch_app icon hinting it's interactive) rather than a
                                             true CSS :hover, which wouldn't work reliably on the phones most TPs
                                             use this dashboard on. -->
                                        <div class="modal fade" id="gbcProductBreakdownModal" tabindex="-1" role="dialog">
                                            <div class="modal-dialog modal-dialog-centered" role="document">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title" id="gbcProductBreakdownTitle">Product-wise</h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                    </div>
                                                    <div class="modal-body" style="max-height:60vh;overflow-y:auto;">
                                                        <div id="gbcProductBreakdownLoading" class="text-muted text-center" style="padding:20px 0;">Loading…</div>
                                                        <table class="table table-sm table-bordered" id="gbcProductBreakdownTable" style="display:none;">
                                                            <thead><tr><th>Product</th><th class="text-right">Qty</th><th class="text-right">Amount</th></tr></thead>
                                                            <tbody id="gbcProductBreakdownBody"></tbody>
                                                            <tfoot>
                                                                <tr style="font-weight:700;">
                                                                    <td>Total</td>
                                                                    <td class="text-right" id="gbcProductBreakdownTotalQty"></td>
                                                                    <td class="text-right" id="gbcProductBreakdownTotalAmt"></td>
                                                                </tr>
                                                            </tfoot>
                                                        </table>
                                                        <div id="gbcProductBreakdownEmpty" class="text-muted text-center" style="display:none;padding:20px 0;">No qualifying sales in this period yet.</div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <script>
                                        // jQuery itself only loads near the bottom of this page (its own
                                        // <script src> tag, well after this inline block) — deferring to
                                        // DOMContentLoaded (which fires only once every earlier blocking
                                        // <script src> tag, jQuery included, has already run) avoids a
                                        // "$ is not defined" error that would otherwise silently drop this
                                        // whole click handler.
                                        document.addEventListener('DOMContentLoaded', function () {
                                        $(document).on('click', '.gbc-product-breakdown-trigger', function () {
                                            var cat = $(this).data('cat');
                                            var label = $(this).data('label');
                                            $('#gbcProductBreakdownTitle').text(label + ' — Product-wise');
                                            $('#gbcProductBreakdownLoading').show();
                                            $('#gbcProductBreakdownTable, #gbcProductBreakdownEmpty').hide();
                                            // This page is on Bootstrap 5.0.0-beta3 (vanilla JS Modal,
                                            // data-bs-dismiss) — not jQuery's old .modal('show') plugin, which
                                            // this version doesn't register at all (why the close button/backdrop
                                            // did nothing the first time this shipped). getOrCreateInstance()
                                            // only exists from Bootstrap 5.2 onward — this beta build doesn't have
                                            // it either (silently broke the open too, the second time) — `new
                                            // bootstrap.Modal(...).show()` is the one call this version actually
                                            // has, exactly like the other two modals on this same page (search
                                            // "new bootstrap.Modal" above).
                                            var _gbcModalEl = document.getElementById('gbcProductBreakdownModal');
                                            if (window.bootstrap) {
                                                new bootstrap.Modal(_gbcModalEl).show();
                                            }
                                            $.getJSON('gbc-zone-product-breakdown.php?cat=' + encodeURIComponent(cat), function (res) {
                                                $('#gbcProductBreakdownLoading').hide();
                                                if (res.error || !res.rows || !res.rows.length) {
                                                    $('#gbcProductBreakdownEmpty').show();
                                                    return;
                                                }
                                                var $body = $('#gbcProductBreakdownBody').empty();
                                                res.rows.forEach(function (r) {
                                                    $body.append(
                                                        '<tr><td>' + $('<div>').text(r.name).html() + '</td>' +
                                                        '<td class="text-right">' + Number(r.qty).toLocaleString('en-IN') + (r.unit ? ' ' + $('<div>').text(r.unit).html() : '') + '</td>' +
                                                        '<td class="text-right">\u20B9' + Number(r.amt).toLocaleString('en-IN', {maximumFractionDigits: 0}) + '</td></tr>'
                                                    );
                                                });
                                                $('#gbcProductBreakdownTotalQty').text(Number(res.total_qty).toLocaleString('en-IN'));
                                                $('#gbcProductBreakdownTotalAmt').text('\u20B9' + Number(res.total_amt).toLocaleString('en-IN', {maximumFractionDigits: 0}));
                                                $('#gbcProductBreakdownTable').show();
                                            }).fail(function () {
                                                $('#gbcProductBreakdownLoading').hide();
                                                $('#gbcProductBreakdownEmpty').text('Could not load — try again.').show();
                                            });
                                        });
                                        });
                                        </script>
                                        <?php
                                            // 2026-12-08 follow-up ("intha TOP 5 napkin odathu kattuthu, aduthu
                                            // diaper odathu TOP 5 carousel la kattanum" — two slides, Napkin
                                            // first then Diaper) — then further corrected the same day
                                            // ("napkin ku red with yellow avanga zone colour vechu iruka, diaper
                                            // ku yellow background red la font colour vechuru, 1s ku once
                                            // automatic-ah change aganum" — Napkin keeps the TP's own zone
                                            // theme (red bg / gold-ish font), Diaper slide INVERTS it (solid
                                            // zone-font colour as background, zone's own dark shade as text),
                                            // and the two auto-rotate every 1 second, not just on manual tap).
                                            // 2026-12-09 final correction ("kila iruka top 5 lumi diaper la
                                            // kattunalum background la same antha zone colour vechuttu antha
                                            // member oda card oda colour than matha sollura" — the SLIDE's own
                                            // background must stay the zone's normal theme (same red gradient as
                                            // the Napkin slide) for Diaper too; only each individual TP's own row
                                            // box gets its own distinct colour (gold), not the whole slide.
                                            $__top5Slides = [
                                                [
                                                    'key'         => 'femi9',
                                                    'label'       => 'Top 5 Retails Napkin',
                                                    'rows'        => $gbcZoneInfo['top5_femi9'],
                                                    'bgFrom'      => $__gbcZoneTheme[0],
                                                    'bgTo'        => $__gbcZoneTheme[1],
                                                    'fontCol'     => $__gbcZoneFont,
                                                    'rowBg'       => null,
                                                    'rowFontCol'  => $__gbcZoneFont,
                                                ],
                                                [
                                                    'key'         => 'lumi9',
                                                    'label'       => 'Top 5 Retails Diaper',
                                                    'rows'        => $gbcZoneInfo['top5_lumi9'],
                                                    'bgFrom'      => $__gbcZoneTheme[0],
                                                    'bgTo'        => $__gbcZoneTheme[1],
                                                    'fontCol'     => $__gbcZoneFont,
                                                    'rowBg'       => $__gbcZoneFont,
                                                    'rowFontCol'  => $__gbcZoneTheme[0],
                                                ],
                                            ];
                                        ?>
                                        <?php if (!empty($__top5Slides[0]['rows']) || !empty($__top5Slides[1]['rows'])): ?>
                                        <div class="gbc-hero-zone-card gbc-top5-carousel" data-autorotate="5000"
                                             style="background:linear-gradient(135deg, <?=$__top5Slides[0]['bgFrom']?> 0%, <?=$__top5Slides[0]['bgTo']?> 100%);">
                                            <div class="gbc-top5-carousel-head">
                                                <button type="button" class="gbc-top5-nav-btn" data-top5-prev aria-label="Previous">&#10094;</button>
                                                <div class="gbc-hero-zone-title" style="color:<?=$__gbcZoneFont?>;margin:0;" data-top5-title></div>
                                                <button type="button" class="gbc-top5-nav-btn" data-top5-next aria-label="Next">&#10095;</button>
                                            </div>
                                            <?php foreach ($__top5Slides as $__si => $__slide): ?>
                                            <div class="gbc-top5-slide<?=$__si === 0 ? ' active' : ''?>" data-top5-slide
                                                 data-title="<?=htmlspecialchars($__slide['label'] . ' (' . $gbcZoneInfo['zone_name'] . ')')?>"
                                                 data-bg-from="<?=htmlspecialchars($__slide['bgFrom'])?>" data-bg-to="<?=htmlspecialchars($__slide['bgTo'])?>"
                                                 data-font-col="<?=htmlspecialchars($__slide['fontCol'])?>">
                                                <?php if (empty($__slide['rows'])): ?>
                                                <div class="gbc-hero-zone-row"><div class="gbc-hero-zone-detail" style="color:<?=$__slide['fontCol']?>;">No qualifying sales in this zone yet.</div></div>
                                                <?php else: ?>
                                                <?php foreach ($__slide['rows'] as $__ti => $__t): $__rowTxt = $__slide['rowFontCol'] ?? $__slide['fontCol']; ?>
                                                <div class="gbc-hero-zone-row" style="border:2px solid #000000;<?=$__slide['rowBg'] ? ' background:'.$__slide['rowBg'].';' : ''?>">
                                                    <div class="gbc-hero-zone-label" style="color:<?=$__rowTxt?>;">#<?=$__ti + 1?> <?=htmlspecialchars($__t['name'])?> <small>(<?=htmlspecialchars($__t['code'])?>)</small><?=$__t['is_me'] ? ' <b>(You)</b>' : ''?></div>
                                                    <?php if (isset($__t['pct']) && $__t['pct'] !== null): ?>
                                                    <div class="gbc-hero-zone-detail"><b style="font-size:16px;color:<?=$__rowTxt?>;"><?=number_format($__t['pct'],2)?>%</b> <span style="color:<?=$__rowTxt?>;">of Target</span> <small style="color:<?=$__rowTxt?>;opacity:.8;">(<?=number_format($__t['pts'],2)?> pts)</small></div>
                                                    <?php else: ?>
                                                    <div class="gbc-hero-zone-detail"><b style="font-size:16px;color:<?=$__rowTxt?>;"><?=number_format($__t['pts'],2)?></b> <span style="color:<?=$__rowTxt?>;">points</span></div>
                                                    <?php endif; ?>
                                                </div>
                                                <?php endforeach; ?>
                                                <?php endif; ?>
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php endif; ?>
                                        </div>
                                        <?php endif; ?>
                                        <?php endif; ?>
                                        </div>


                                        <script>
                                        // Shared lock -> unlock -> zoom-out sequence, used by BOTH the automatic
                                        // page-load entrance (below) and a manual tap on a locked future stop.
                                        // onZoomStart fires the moment the overlay begins fading/zooming away, so
                                        // the roadmap "roll" animation underneath starts exactly as it's revealed.
                                        function gbcPlayUnlockOverlay(labelHtml, onZoomStart) {
                                            var overlay = document.getElementById('gbcUnlockOverlay');
                                            var icon = document.getElementById('gbcUnlockOverlayIcon');
                                            var label = document.getElementById('gbcUnlockOverlayLabel');
                                            if (!overlay || !icon || !label) { if (onZoomStart) onZoomStart(); return; }
                                            label.innerHTML = labelHtml || '';
                                            icon.textContent = 'lock';
                                            overlay.classList.remove('gbc-unlock-open', 'gbc-unlock-zoomout');
                                            // force reflow so replaying this twice in a row still restarts the CSS
                                            // transitions from scratch instead of being a no-op.
                                            void overlay.offsetWidth;
                                            overlay.classList.add('gbc-unlock-active');
                                            setTimeout(function () {
                                                icon.textContent = 'lock_open';
                                                overlay.classList.add('gbc-unlock-open');
                                            }, 550);
                                            setTimeout(function () {
                                                overlay.classList.remove('gbc-unlock-active');
                                                overlay.classList.add('gbc-unlock-zoomout');
                                                if (onZoomStart) onZoomStart();
                                            }, 1200);
                                            setTimeout(function () {
                                                overlay.classList.remove('gbc-unlock-open', 'gbc-unlock-zoomout');
                                                icon.textContent = 'lock';
                                            }, 1600);
                                        }

                                        // Tap a locked FUTURE stop to peek at what it needs — accordion-style,
                                        // only one stop "peeked" at a time.
                                        function gbcRevealNode(el) {
                                            document.querySelectorAll('.gbc-roadmap-locked.gbc-revealed').forEach(function (n) {
                                                if (n !== el) n.classList.remove('gbc-revealed');
                                            });
                                            el.classList.add('gbc-revealed');
                                            var infoEl = el.querySelector('.gbc-roadmap-reveal-info');
                                            var labelEl = el.querySelector('.gbc-roadmap-label');
                                            var labelHtml = (labelEl ? labelEl.textContent + ' &mdash; ' : '') + (infoEl ? infoEl.textContent : '');
                                            gbcPlayUnlockOverlay(labelHtml);
                                        }

                                        // Replays the lock-release + badge-fly celebration for a node the TP
                                        // has already achieved (tick-marked), targeting THAT node (not
                                        // necessarily their current level) — see gbcFlyBadgeToNode() above.
                                        var gbcReplayInProgress = false;
                                        function gbcReplayUnlockForNode(el, levelKey) {
                                            if (gbcReplayInProgress) { return; }
                                            gbcReplayInProgress = true;
                                            var labelEl = el.querySelector('.gbc-roadmap-label');
                                            var labelHtml = labelEl ? labelEl.textContent : '';
                                            gbcPlayUnlockOverlay(labelHtml, function () {
                                                gbcFlyBadgeToNode(el, levelKey, function () {
                                                    gbcReplayInProgress = false;
                                                });
                                            });
                                        }

                                        // Rolls the progress rail in from empty, leg by leg, left to right, up to
                                        // wherever the TP's current level actually sits — the "ball collecting its
                                        // way along the path" effect, 2026-12-04 ask ("ipo enga achieve panni
                                        // irukanalo anga" — should land exactly where they've actually achieved
                                        // to, not just appear already-filled).
                                        function gbcAnimateRoadmapFill() {
                                            var fills = document.querySelectorAll('.gbc-roadmap-connector-fill');
                                            fills.forEach(function (f, i) {
                                                var target = f.getAttribute('data-target-width') || '0%';
                                                f.style.transition = 'none';
                                                f.style.width = '0%';
                                                void f.offsetWidth;
                                                f.style.transition = '';
                                                setTimeout(function () { f.style.width = target; }, i * 400);
                                            });
                                        }

                                        // The real badge artwork sparkles in at screen centre, then spins and
                                        // flies to the TP's actual current-level node on the roadmap. Skips
                                        // quietly if that level has no real image yet (falls back to the plain
                                        // Material icon already shown on the node — nothing to animate there).
                                        function gbcFlyBadgeToCurrentNode(onDone) {
                                            gbcFlyBadgeToNode(document.getElementById('gbcRoadmapCurrentNode'), <?= json_encode($gbcCat) ?>, onDone);
                                        }

                                        // 2026-12-09 ask ("intha achieve pannatha click panna antha lock
                                        // release agi animation varum la thu varanum" — clicking an
                                        // already-achieved, tick-marked roadmap node should replay the same
                                        // lock-release + badge-fly celebration it played when first reached,
                                        // not just the plain info-reveal the still-locked nodes get) — same
                                        // fly sequence as gbcFlyBadgeToCurrentNode(), generalized to target
                                        // ANY node (achieved or current), with its own level key deciding
                                        // whether the Royal-Icon-only entrance leg applies.
                                        function gbcFlyBadgeToNode(targetNode, levelKey, onDone) {
                                            var srcImg = targetNode ? targetNode.querySelector('img') : null;
                                            if (!srcImg || !targetNode) { if (onDone) onDone(); return; }

                                            // 2026-12-08 ask ("ithu enna na enga engaiyoo roll agi poguthu" —
                                            // the badge looked like it flew off to some random spot) — the
                                            // roadmap scrolls horizontally on a narrow phone (.gbc-roadmap's
                                            // own overflow-x:auto), so a current level near the END of the
                                            // path (Champion/Royal Icon) can sit scrolled OUT of view when
                                            // this fires. getBoundingClientRect() below would then measure
                                            // its off-screen position, making the fly-to/fly-back destination
                                            // land somewhere the user never sees. Scrolling it into view
                                            // first (instant, not smooth, so the rect read right after is
                                            // already final) fixes the destination for every level, not just
                                            // this one case.
                                            //
                                            // 2026-12-08 real bug found ("content pathiya kanam maranjuruchu,
                                            // Royal icon oda image ahh pathi kanam" — half the hero card's
                                            // content, including the crown badge up top, got clipped on the
                                            // left) — native scrollIntoView() walks up EVERY ancestor that is
                                            // programmatically scrollable, and overflow:hidden (not just auto)
                                            // still counts as scrollable even though it shows no scrollbar.
                                            // .gbc-hero itself is overflow:hidden, so the browser was setting
                                            // scrollLeft on the WHOLE hero card (not just the roadmap strip)
                                            // to center this node, clipping everything above/beside it.
                                            // Scrolling only the roadmap's own strip directly (not letting the
                                            // browser touch any outer ancestor) fixes this.
                                            var scrollStrip = targetNode.closest('.gbc-roadmap');
                                            if (scrollStrip) {
                                                var targetCenter = targetNode.offsetLeft + (targetNode.offsetWidth / 2);
                                                scrollStrip.scrollLeft = targetCenter - (scrollStrip.clientWidth / 2);
                                            }

                                            var floater = document.createElement('img');
                                            floater.src = srcImg.src;
                                            floater.alt = '';
                                            floater.className = 'gbc-fly-badge';
                                            document.body.appendChild(floater);

                                            // Sparkle wrapper — travels in lockstep with the badge (identical
                                            // position classes/transition), 3 stars fixed at 3 edges of the shield
                                            // (top, lower-left, lower-right), each just twinkling in place. Radius
                                            // is read from the badge's own ACTUAL rendered size (it scales down on
                                            // narrow/mobile screens via CSS clamp()), so the stars always land just
                                            // outside its edge instead of overlapping it, on any screen size.
                                            var starWrap = document.createElement('div');
                                            starWrap.className = 'gbc-fly-star-wrap';
                                            // getComputedStyle (not getBoundingClientRect) on purpose — this reads
                                            // the un-transformed CSS layout width, unaffected by the badge's own
                                            // scale(0.3) starting transform at this point in the sequence.
                                            var badgeRadius = parseFloat(getComputedStyle(floater).width) / 2;
                                            var starRadius = badgeRadius + 22;
                                            [270, 30, 150].forEach(function (deg) {
                                                var star = document.createElement('i');
                                                star.className = 'material-icons-outlined gbc-fly-star';
                                                star.textContent = 'star';
                                                star.style.transform = 'rotate(' + deg + 'deg) translate(' + starRadius + 'px)';
                                                starWrap.appendChild(star);
                                            });
                                            document.body.appendChild(starWrap);

                                            // Royal Icon only (2026-12-07, 3rd revision — "chumma irukkura
                                            // place laiyee irunthu suthu perusa dashboard la rotate agi
                                            // munnadi vantu, apram as usual matha eligibility ellam epadi
                                            // pogumo apdi ponum" / from its own spot on the roadmap it
                                            // should spin, grow big and come to the front [centre-screen],
                                            // THEN behave exactly like every other level's own animation
                                            // below). An extra "entrance" leg plays first — the badge
                                            // starts right at the node's own on-screen spot (small, as it
                                            // already looks there) and grows + 3D-flips (rotateY) while
                                            // travelling up to centre-screen; only once that lands does the
                                            // shared sparkle->fly-back sequence every other level already
                                            // uses take over, completely unchanged for them.
                                            var isRoyalIcon = (levelKey === 'royal_icon');
                                            var entranceDelay = 0;
                                            if (isRoyalIcon) {
                                                // Uses the independent `translate`/`rotate`/`scale` CSS
                                                // properties (not the combined `transform` shorthand) for
                                                // this leg specifically — mixing `perspective()`/`rotateY()`
                                                // inside one `transform` string makes the visible 3D depth
                                                // depend on function ORDER (translate-then-perspective
                                                // flattens/distorts the spin); keeping them as separate
                                                // properties plus a plain `perspective` property sidesteps
                                                // that entirely and gives a real, reliably visible 3D
                                                // coin-spin. Cleared again below before the shared
                                                // sparkle/move phase (which still uses the old `transform`
                                                // shorthand, untouched, same as every other level).
                                                //
                                                // 2026-12-07 follow-up correction ("lock release ana aprm
                                                // nikkuthula, athu angaiyee full kiritamum suthi apdiyee
                                                // float agi, athukku aprm anga irunthu poganum" — once it
                                                // stops at centre [big], it should do a FULL spin floating
                                                // right there, only THEN fly off) — split into two legs:
                                                // leg 1 (TRAVEL_MS) moves + grows from the node's own spot
                                                // up to centre with NO rotation yet; leg 2 (SPIN_MS) then
                                                // plays the full 360° rotateY spin while stationary at
                                                // centre, already at full size.
                                                // 2026-12-08 ask ("ipadiyee romba neram nikkuthu" — the crown
                                                // was sitting centre-screen too long before handing off to the
                                                // shared sparkle/fly-back) — trimmed from 700/1000 to tighten
                                                // the travel+spin leg without losing the visible 3D spin.
                                                var TRAVEL_MS = 450;
                                                var SPIN_MS = 600;
                                                var circle0 = targetNode.querySelector('.gbc-roadmap-circle');
                                                var rect0 = (circle0 || targetNode).getBoundingClientRect();
                                                floater.style.transition = 'none';
                                                floater.style.top = (rect0.top + rect0.height / 2) + 'px';
                                                floater.style.left = (rect0.left + rect0.width / 2) + 'px';
                                                floater.style.opacity = '1';
                                                floater.style.transform = 'none';
                                                floater.style.perspective = '1000px';
                                                floater.style.translate = '-50% -50%';
                                                floater.style.scale = '0.35';
                                                floater.style.rotate = 'y 0deg';
                                                void floater.offsetWidth;
                                                floater.classList.add('gbc-fly-badge-entrance');
                                                requestAnimationFrame(function () {
                                                    floater.style.top = '50%';
                                                    floater.style.left = '50%';
                                                    floater.style.scale = '1';
                                                });
                                                setTimeout(function () {
                                                    // Now floating, stationary, full size at centre — spin
                                                    // a full 360° in place before flying back.
                                                    floater.style.rotate = 'y 360deg';
                                                }, TRAVEL_MS);
                                                entranceDelay = TRAVEL_MS + SPIN_MS;
                                            }

                                            function startSparkle() {
                                                if (isRoyalIcon) {
                                                    // The entrance leg's independent translate/rotate/scale
                                                    // properties must be cleared HERE, not only later before
                                                    // the move phase — otherwise they keep composing on top
                                                    // of 'gbc-fly-badge-sparkle's own `transform:translate(
                                                    // -50%,-50%) scale(1)` (both apply a -50%,-50% shift at
                                                    // once), doubling the offset and making the badge visibly
                                                    // jump away from centre right as it should be settling
                                                    // there (2026-12-07, user-reported "center la iruka
                                                    // kiridam thidirnu kila vanthudichu" — the crown sitting
                                                    // at centre suddenly dropped). Setting transform to the
                                                    // exact same value the sparkle class targets keeps this
                                                    // visually seamless (no jump) while the independent
                                                    // properties are zeroed out.
                                                    floater.classList.remove('gbc-fly-badge-entrance');
                                                    floater.style.perspective = '';
                                                    floater.style.translate = '';
                                                    floater.style.rotate = '';
                                                    floater.style.scale = '';
                                                    floater.style.transform = 'translate(-50%,-50%) scale(1)';
                                                }
                                                floater.classList.add('gbc-fly-badge-sparkle');
                                                starWrap.classList.add('gbc-fly-badge-sparkle');
                                            }
                                            if (entranceDelay > 0) {
                                                setTimeout(startSparkle, entranceDelay);
                                            } else {
                                                requestAnimationFrame(startSparkle);
                                            }

                                            setTimeout(function () {
                                                if (isRoyalIcon) {
                                                    // Clear the entrance leg's inline overrides so the
                                                    // 'gbc-fly-badge-move' class's own CSS transition (below)
                                                    // can take over cleanly from here — values match exactly
                                                    // what the entrance already settled on, so this is a
                                                    // no-op visually, not a jump.
                                                    floater.style.transition = '';
                                                    floater.style.top = '';
                                                    floater.style.left = '';
                                                    floater.style.transform = '';
                                                    floater.style.perspective = '';
                                                    floater.style.translate = '';
                                                    floater.style.scale = '';
                                                    floater.style.rotate = '';
                                                    floater.style.opacity = '';
                                                }
                                                var circle = targetNode.querySelector('.gbc-roadmap-circle');
                                                var rect = (circle || targetNode).getBoundingClientRect();
                                                var destX = (rect.left + rect.width / 2) + 'px';
                                                var destY = (rect.top + rect.height / 2) + 'px';
                                                floater.style.setProperty('--dest-x', destX);
                                                floater.style.setProperty('--dest-y', destY);
                                                starWrap.style.setProperty('--dest-x', destX);
                                                starWrap.style.setProperty('--dest-y', destY);
                                                floater.classList.add('gbc-fly-badge-move');
                                                starWrap.classList.add('gbc-fly-badge-move');
                                            }, entranceDelay + 1000);
                                            setTimeout(function () {
                                                floater.remove();
                                                starWrap.remove();
                                                if (onDone) onDone();
                                            }, entranceDelay + 2450);
                                        }

                                        // 2026-12-04 fix + follow-up correction ("antha lock vanthu release
                                        // aguthu...exact ah antha avanga achieve panna vendiya value vanthaa apram
                                        // thaan varanum...adutha eligiblity ku 10% varaikkum antha animation
                                        // varanum") — the big lock/unlock celebration replays on every refresh
                                        // for as long as $gbcAnimWindowActive (computed above — within 10% of the
                                        // gap toward the NEXT stage's requirement) is true, not gated by a
                                        // one-time-ever flag. Outside that window it goes quiet; the roadmap
                                        // connector bars still fill to the real current progress either way.
                                        (function gbcAutoPlayEntrance() {
                                            var animWindowActive = <?= json_encode($gbcAnimWindowActive) ?>;
                                            var currentLabel = <?= json_encode($gbcLabel) ?>;
                                            if (animWindowActive) {
                                                setTimeout(function () {
                                                    gbcPlayUnlockOverlay('Your Current Level &mdash; ' + currentLabel, function () {
                                                        gbcAnimateRoadmapFill();
                                                        gbcFlyBadgeToCurrentNode();
                                                    });
                                                }, 400);
                                            } else {
                                                setTimeout(function () {
                                                    gbcAnimateRoadmapFill();
                                                }, 400);
                                            }
                                        })();

                                        // 2026-12-10 ask: Stage Requirements card is hidden by default now —
                                        // clicking the GBC Chapter 5 hero card above toggles it open/closed.
                                        // The auto-scroll-to-card that used to run here (removed 2026-12-28,
                                        // user-reported "click panna keela ethukku move aguthu puriyala" — the
                                        // sudden jump down, often landing right under the still-animating
                                        // crown-fly floater from a roadmap-node click, read as a confusing,
                                        // unexplained scroll) — the card now just opens/closes in place.
                                        function gbcToggleStageReqs() {
                                            var card = document.getElementById('gbcReqsCard');
                                            var hint = document.getElementById('gbcHeroClickHint');
                                            if (!card) return;
                                            var isHidden = (card.style.display === 'none' || !card.style.display);
                                            card.style.display = isHidden ? '' : 'none';
                                            if (hint) hint.innerHTML = isHidden ? '&#9650; Tap to hide Stage Requirements' : '&#9660; Tap to view Stage Requirements';
                                        }

                                        </script>

                                        <?php
                                            // Standalone "Stage Requirements" card (2026-12-04 ask — "ithukku
                                            // kila enakku thaniya oru card kudu" / a separate card below the hero,
                                            // always visible, not a hover) — every stage, Qualifier's own Napkin/
                                            // Diaper split shown explicitly, every stage above it as one combined
                                            // figure (extra Napkin or Diaper either counts the same toward it),
                                            // all based on this TP's own Target. Current stage highlighted in its
                                            // own theme colour, same convention as the roadmap above.
                                            $gbcStageReqs = gbcStageRequirements($gbcProgress['target']);
                                        ?>
                                        <div class="gbc-reqs-card" id="gbcReqsCard" style="display:none;">
                                            <div class="gbc-reqs-title">GBC Chapter 5 &mdash; Stage Requirements <small>(based on your own Target)</small></div>
                                            <div class="gbc-reqs-list">
                                                <?php foreach ($gbcStageReqs as $__sr):
                                                    $__srCurrent = $__sr['key'] === $gbcCat;
                                                    $__srTheme = GBC_CATEGORY_THEME[$__sr['key']];
                                                    $__srStyle = $__srCurrent ? 'background:linear-gradient(135deg,' . $__srTheme['from'] . ' 0%,' . $__srTheme['to'] . ' 100%);color:#fff;' : '';
                                                ?>
                                                <?php
                                                    // 2026-12-07 ask ("total achieve panna vendiya value, athula
                                                    // achieve pannatu evvalavu, balance evvalavu aanum") — each row
                                                    // now also shows how much of THIS stage's own requirement the
                                                    // TP has actually achieved so far, and the balance still needed,
                                                    // not just the bare requirement amount. Qualifier keeps its own
                                                    // Napkin/Diaper split (real purchases vs the entry gate); every
                                                    // stage above it compares the TP's real combined purchase
                                                    // against that stage's own combined requirement.
                                                    $__srNapkinBal   = $__sr['key'] === 'qualifier' ? $gbcProgress['napkin_remaining'] : null;
                                                    $__srDiaperBal   = $__sr['key'] === 'qualifier' ? $gbcProgress['diaper_remaining'] : null;
                                                    // 2026-12-09: "Achieved"/"Balance" above Qualifier now measured
                                                    // against $gbcCombinedAdjusted (Napkin + Diaper-above-its-own-
                                                    // mandatory-floor), not the raw napkin+diaper total — same fix
                                                    // and same reasoning as the roadmap's own "Need ₹X more" text.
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
                                                <div class="card widget widget-stats" style="cursor:pointer;" data-bs-toggle="modal" data-bs-target="#tpMonthlyHistoryModal" title="Tap to view monthly target history">
                                                    <div class="card-body">
                                                        <div class="widget-stats-container d-flex">
                                                            <div class="widget-stats-icon widget-stats-icon-danger">
                                                                <i class="material-icons-outlined">flag</i>
                                                            </div>
                                                            <div class="widget-stats-content flex-fill">
                                                                <span class="widget-stats-title">Total Target</span>
                                                                <span class="widget-stats-amount">₹<?php echo inr_format($totalTarget, 2); ?></span>
                                                                <div style="font-size:11px;color:#6b7280;margin-top:2px;">&#9660; Tap for monthly history</div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                        </div>

                                        <!-- Monthly Target Achievement history modal (Total Target widget) —
                                             independent of GBC Chapter 5; shows this month's own advance-paid
                                             vs this month's own Firka target, for each of the last 6 months. -->
                                        <div class="modal fade" id="tpMonthlyHistoryModal" tabindex="-1" role="dialog">
                                            <div class="modal-dialog" role="document">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title"><i class="material-icons-outlined" style="vertical-align:middle;">flag</i> Monthly Target Achievement</h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <table class="table table-sm">
                                                            <thead>
                                                                <tr><th>Month</th><th class="text-end">Target</th><th class="text-end">Advance Paid</th><th class="text-center">Status</th></tr>
                                                            </thead>
                                                            <tbody>
                                                                <?php foreach ($tpMonthlyHistory as $tpmh): ?>
                                                                <tr>
                                                                    <td><?php echo htmlspecialchars($tpmh['label']); ?></td>
                                                                    <td class="text-end">₹<?php echo inr_format($tpmh['target'], 0); ?></td>
                                                                    <td class="text-end">₹<?php echo inr_format($tpmh['paid'], 0); ?></td>
                                                                    <td class="text-center">
                                                                        <?php if ($tpmh['achieved']): ?>
                                                                        <span style="color:#16a34a;font-weight:700;">&#10003; Achieved</span>
                                                                        <?php else: ?>
                                                                        <span style="color:#dc2626;font-weight:700;">&#10007; Not Achieved</span>
                                                                        <?php endif; ?>
                                                                    </td>
                                                                </tr>
                                                                <?php endforeach; ?>
                                                            </tbody>
                                                        </table>
                                                        <small class="text-muted d-block">Each month compares that month's own advance paid against that month's own Firka target (based on which Firka(s) you actually held that month).</small>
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

                        <!-- 2026-12-15 ask: every option in the TP's own sidebar, as its
                             own card here on the Dashboard too, below the existing
                             features — same tpMenuCan() role-gating as femi_menu.php,
                             so a restricted Role sees the same cards it would see links
                             for in the sidebar, nothing more. -->
                        <style>
                            .tp-qa-card {
                                margin-top: 0; border: none; border-radius: 18px; overflow: hidden;
                                box-shadow: 0 2px 10px rgba(17,24,39,.05), 0 10px 30px rgba(17,24,39,.04);
                            }
                            .tp-qa-card .card-header {
                                background: linear-gradient(135deg, #6a5bf5 0%, #9f6bff 55%, #c66bff 100%);
                                border: none; padding: 20px 26px;
                            }
                            .tp-qa-card .card-header .card-title {
                                margin: 0; color: #fff; font-weight: 800; letter-spacing: .01em;
                                display: flex; align-items: center;
                            }
                            .tp-qa-card .card-header .card-title i { color: #fff; }
                            .tp-qa-card .card-header .badge-style-light {
                                background: rgba(255,255,255,.22); color: #fff; font-weight: 600;
                                border: 1px solid rgba(255,255,255,.3);
                            }
                            .tp-qa-card .card-body { padding: 26px 26px 10px; background: #fbfbfe; }

                            .tp-qa-group { margin-bottom: 28px; }
                            .tp-qa-group-title {
                                font-size: 12.5px; font-weight: 800; text-transform: uppercase;
                                letter-spacing: .07em; color: #475569; margin: 0 0 14px;
                                display: flex; align-items: center; gap: 9px;
                            }
                            .tp-qa-group-title::before {
                                content: ''; width: 9px; height: 9px; border-radius: 50%;
                                background: var(--grp-c, #7b61ff); flex: none;
                                box-shadow: 0 0 0 4px var(--grp-bg, rgba(123,97,255,.14));
                            }
                            .tp-qa-grid {
                                display: grid;
                                grid-template-columns: repeat(auto-fill, minmax(152px, 1fr));
                                gap: 14px;
                            }
                            .tp-qa-tile {
                                display: flex; flex-direction: column; align-items: center;
                                justify-content: center; text-align: center;
                                padding: 20px 10px 16px; border-radius: 16px;
                                background: #ffffff; border: 1px solid #eef0f5;
                                text-decoration: none; color: #1f2937; min-height: 112px;
                                transition: transform .15s ease, box-shadow .15s ease, border-color .15s ease;
                            }
                            .tp-qa-tile:hover {
                                transform: translateY(-4px);
                                box-shadow: 0 14px 28px -8px var(--grp-bg, rgba(123,97,255,.35)), 0 4px 10px rgba(17,24,39,.06);
                                border-color: var(--grp-c, #7b61ff);
                                color: #1f2937; text-decoration: none;
                            }
                            .tp-qa-icon-wrap {
                                width: 48px; height: 48px; border-radius: 13px;
                                display: flex; align-items: center; justify-content: center;
                                margin-bottom: 10px; background: var(--grp-bg, #efeafe);
                                transition: transform .15s ease;
                            }
                            .tp-qa-tile:hover .tp-qa-icon-wrap { transform: scale(1.1) rotate(-4deg); }
                            .tp-qa-icon-wrap i { font-size: 23px; color: var(--grp-c, #7b61ff); }
                            .tp-qa-label { font-size: 12.5px; font-weight: 700; line-height: 1.3; color: #334155; }
                        </style>
                        <div class="row">
                            <div class="col-xl-12">
                                <div class="card tp-qa-card">
                                    <div class="card-header">
                                        <h5 class="card-title">
                                            <i class="material-icons-outlined" style="vertical-align:middle;margin-right:8px;">apps</i>
                                            All Features
                                            <span class="badge badge-style-light" style="margin-left:10px;">Same as your sidebar</span>
                                        </h5>
                                    </div>
                                    <div class="card-body">
                                        <?php if (tpMenuCan('gbc') || tpMenuCan('mis_report') || tpMenuCan('invoice_report')): ?>
                                        <div class="tp-qa-group" style="--grp-c:#2563eb;--grp-bg:#eaf1ff;">
                                        <div class="tp-qa-group-title">Reports</div>
                                        <div class="tp-qa-grid">
                                            <?php if (tpMenuCan('gbc')): ?><a class="tp-qa-tile" href="gbc-chapter5.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">military_tech</i></span><span class="tp-qa-label">GBC Chapter 5</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('mis_report')): ?><a class="tp-qa-tile" href="mis-report.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">assessment</i></span><span class="tp-qa-label">MIS Report</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('invoice_report')): ?><a class="tp-qa-tile" href="invoice-report.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">receipt_long</i></span><span class="tp-qa-label">Invoice Report</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('gstr1')): ?><a class="tp-qa-tile" href="gstr1.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">request_quote</i></span><span class="tp-qa-label">GSTR1</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('gstr3b')): ?><a class="tp-qa-tile" href="gstr3b.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">fact_check</i></span><span class="tp-qa-label">GSTR3B</span></a><?php endif; ?>
                                        </div>
                                        </div>
                                        <?php endif; ?>

                                        <?php if (tpMenuCan('manage_orders')): ?>
                                        <div class="tp-qa-group" style="--grp-c:#4f46e5;--grp-bg:#eef0ff;">
                                        <div class="tp-qa-group-title">DM Orders</div>
                                        <div class="tp-qa-grid">
                                            <a class="tp-qa-tile" href="manage-orders.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">assignment_turned_in</i></span><span class="tp-qa-label">Manage Orders</span></a>
                                        </div>
                                        </div>
                                        <?php endif; ?>

                                        <?php if (tpMenuCan('purchase_order_add') || tpMenuCan('purchase_order_manage') || tpMenuCan('emergency_requests') || tpMenuCan('advance_payment_add') || tpMenuCan('advance_payment_manage')): ?>
                                        <?php require_once __DIR__ . '/include/PurchaseOrderBlock.php'; ?>
                                        <div class="tp-qa-group" style="--grp-c:#ea8a00;--grp-bg:#fff3e0;">
                                        <div class="tp-qa-group-title">Product Order</div>
                                        <div class="tp-qa-grid">
                                            <?php if (!tpPurchaseOrderBlocked() && tpMenuCan('purchase_order_add')): ?><a class="tp-qa-tile" href="add-purchase-order.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">shopping_cart</i></span><span class="tp-qa-label">Purchase Order</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('purchase_order_manage')): ?><a class="tp-qa-tile" href="manage-purchase-orders.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">list_alt</i></span><span class="tp-qa-label">My Purchase Orders</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('emergency_requests')): ?><a class="tp-qa-tile" href="my-emergency-requests.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">priority_high</i></span><span class="tp-qa-label">My Emergency Requests</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('advance_payment_add')): ?><a class="tp-qa-tile" href="add-advance-payment.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">payments</i></span><span class="tp-qa-label">Advance Payment</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('advance_payment_manage')): ?><a class="tp-qa-tile" href="manage-advance-payments.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">account_balance_wallet</i></span><span class="tp-qa-label">My Advance Payments</span></a><?php endif; ?>
                                        </div>
                                        </div>
                                        <?php endif; ?>

                                        <?php if (tpMenuCan('reward_points_pur') || tpMenuCan('reward_points_sls') || tpMenuCan('zone_leaderboard') || tpMenuCan('wallet_history') || tpMenuCan('referrals')): ?>
                                        <div class="tp-qa-group" style="--grp-c:#8b5cf6;--grp-bg:#f3edff;">
                                        <div class="tp-qa-group-title">Points &amp; Wallet</div>
                                        <div class="tp-qa-grid">
                                            <?php if (tpMenuCan('reward_points_pur')): ?><a class="tp-qa-tile" href="reward-points.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">workspace_premium</i></span><span class="tp-qa-label">Reward Points: Pur</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('reward_points_sls')): ?><a class="tp-qa-tile" href="reward-points-sls.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">emoji_events</i></span><span class="tp-qa-label">Reward Points: Sls</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('zone_leaderboard')): ?><a class="tp-qa-tile" href="my-zone-leaderboard.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">military_tech</i></span><span class="tp-qa-label">Zone: Competitor Points</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('wallet_history')): ?><a class="tp-qa-tile" href="wallet-history.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">wallet</i></span><span class="tp-qa-label">Wallet History</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('referrals')): ?><a class="tp-qa-tile" href="my-referrals.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">groups</i></span><span class="tp-qa-label">My Referrals</span></a><?php endif; ?>
                                        </div>
                                        </div>
                                        <?php endif; ?>

                                        <?php if (tpMenuCan('shop_add') || tpMenuCan('shop_manage') || ($_tp_can_invoice && tpMenuCan('shop_invoice_add')) || tpMenuCan('shop_invoice_manage') || tpMenuCan('shop_report')): ?>
                                        <div class="tp-qa-group" style="--grp-c:#10b981;--grp-bg:#e6fbf3;">
                                        <div class="tp-qa-group-title">Shop (Retailers)</div>
                                        <div class="tp-qa-grid">
                                            <?php if (tpMenuCan('shop_add')): ?><a class="tp-qa-tile" href="shop-add.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">add_business</i></span><span class="tp-qa-label">Add Shop</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('shop_manage')): ?><a class="tp-qa-tile" href="shop-manage.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">storefront</i></span><span class="tp-qa-label">Manage Shop</span></a><?php endif; ?>
                                            <?php if ($_tp_can_invoice && tpMenuCan('shop_invoice_add')): ?><a class="tp-qa-tile" href="shop-invoice-add.php?invuser=shop"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">note_add</i></span><span class="tp-qa-label">Add Shop Invoice</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('shop_invoice_manage')): ?><a class="tp-qa-tile" href="shop-manage-invoice.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">receipt_long</i></span><span class="tp-qa-label">Manage Shop Invoice</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('shop_report')): ?><a class="tp-qa-tile" href="shop-report.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">insights</i></span><span class="tp-qa-label">Shop Report</span></a><?php endif; ?>
                                        </div>
                                        </div>
                                        <?php endif; ?>

                                        <?php if (tpMenuCan('customer_add') || tpMenuCan('customer_manage') || ($_tp_can_invoice && tpMenuCan('customer_invoice_add')) || tpMenuCan('customer_invoice_manage')): ?>
                                        <div class="tp-qa-group" style="--grp-c:#f43f5e;--grp-bg:#ffeef1;">
                                        <div class="tp-qa-group-title">Customer</div>
                                        <div class="tp-qa-grid">
                                            <?php if (tpMenuCan('customer_add')): ?><a class="tp-qa-tile" href="customer-add.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">person_add</i></span><span class="tp-qa-label">Add Customer</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('customer_manage')): ?><a class="tp-qa-tile" href="customer-manage.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">people</i></span><span class="tp-qa-label">Manage Customer</span></a><?php endif; ?>
                                            <?php if ($_tp_can_invoice && tpMenuCan('customer_invoice_add')): ?><a class="tp-qa-tile" href="customer-invoice-add.php?invuser=customer"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">post_add</i></span><span class="tp-qa-label">Add Customer Invoice</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('customer_invoice_manage')): ?><a class="tp-qa-tile" href="customer-manage-invoice.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">fact_check</i></span><span class="tp-qa-label">Manage Customer Invoice</span></a><?php endif; ?>
                                        </div>
                                        </div>
                                        <?php endif; ?>

                                        <?php if (tpMenuCan('overall_stock') || tpMenuCan('demofree_add') || tpMenuCan('demofree_manage') || tpMenuCan('manage_return') || tpMenuCan('debit_note')): ?>
                                        <div class="tp-qa-group" style="--grp-c:#0d9488;--grp-bg:#e3fbf8;">
                                        <div class="tp-qa-group-title">Stock &amp; Returns</div>
                                        <div class="tp-qa-grid">
                                            <?php if (tpMenuCan('overall_stock')): ?><a class="tp-qa-tile" href="overall-stock.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">inventory_2</i></span><span class="tp-qa-label">Overall Stock</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('demofree_add')): ?><a class="tp-qa-tile" href="demofree-new.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">add_box</i></span><span class="tp-qa-label">Add Demo/Free/Damage</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('demofree_manage')): ?><a class="tp-qa-tile" href="demofree-manage.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">inventory</i></span><span class="tp-qa-label">Manage Demo/Free/Damage</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('manage_return')): ?><a class="tp-qa-tile" href="manage-return.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">assignment_return</i></span><span class="tp-qa-label">Manage Return</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('debit_note')): ?><a class="tp-qa-tile" href="debit-note.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">description</i></span><span class="tp-qa-label">Debit Note</span></a><?php endif; ?>
                                        </div>
                                        </div>
                                        <?php endif; ?>

                                        <?php if (tpMenuCan('district_note_add') || tpMenuCan('district_note_manage')): ?>
                                        <div class="tp-qa-group" style="--grp-c:#d97706;--grp-bg:#fff6e5;">
                                        <div class="tp-qa-group-title">District Notes</div>
                                        <div class="tp-qa-grid">
                                            <?php if (tpMenuCan('district_note_add')): ?><a class="tp-qa-tile" href="add-district-note.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">sticky_note_2</i></span><span class="tp-qa-label">Add Note</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('district_note_manage')): ?><a class="tp-qa-tile" href="manage-district-notes.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">edit_note</i></span><span class="tp-qa-label">Manage Notes</span></a><?php endif; ?>
                                        </div>
                                        </div>
                                        <?php endif; ?>

                                        <?php if (tpMenuCan('agreement') || tpMenuCan('account_manager') || tpMenuCan('my_profile')): ?>
                                        <div class="tp-qa-group" style="--grp-c:#475569;--grp-bg:#eef2f6;">
                                        <div class="tp-qa-group-title">Account</div>
                                        <div class="tp-qa-grid">
                                            <?php if (tpMenuCan('agreement')): ?><a class="tp-qa-tile" href="agreement.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">description</i></span><span class="tp-qa-label">Agreement</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('account_manager')): ?><a class="tp-qa-tile" href="account-manager.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">info</i></span><span class="tp-qa-label">Account Manager</span></a><?php endif; ?>
                                            <?php if (tpMenuCan('my_profile')): ?><a class="tp-qa-tile" href="my-profile.php"><span class="tp-qa-icon-wrap"><i class="material-icons-outlined">person</i></span><span class="tp-qa-label">My Profile</span></a><?php endif; ?>
                                        </div>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <!-- End All Features -->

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

    <?php if ($tpTargetPopup): ?>
    <!-- "Congrats, you completed your target!" popup — fires only on the
         single calendar day right after the TP's advance-paid amount first
         crosses their Firka target_amount, capped at 3 dashboard loads that
         day (tpCheckTargetAchievementPopup() enforces both server-side).
         2026-12-28, user-requested. -->
    <script src="https://cdn.jsdelivr.net/npm/canvas-confetti@1.9.2/dist/confetti.browser.min.js"></script>
    <style>
        .tp-target-popup { border-radius: 18px !important; box-shadow: 0 20px 60px rgba(0,0,0,0.5); }
        .tp-target-popup .swal2-html-container { margin: 0.5em 1.2em 1em; }
        @keyframes tpTrophyBob { 0%,100% { transform: translateY(0) rotate(-3deg); } 50% { transform: translateY(-6px) rotate(3deg); } }
        @keyframes tpGlow { 0%,100% { text-shadow: 0 0 18px rgba(251,191,36,0.55); } 50% { text-shadow: 0 0 32px rgba(251,191,36,0.9); } }
    </style>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            // Gold/amber/dark palette matching the GBC Chapter 5 card's own
            // dark-navy-and-gold look, instead of canvas-confetti's pastel
            // default colors. 2026-12-28, user-requested ("dark color-la,
            // paakka nalla irukanum").
            var tpGoldColors = ['#fbbf24', '#f59e0b', '#d97706', '#fde68a', '#eab308'];
            if (window.confetti) {
                confetti({ particleCount: 150, spread: 100, origin: { y: 0 }, startVelocity: 50, gravity: 0.9, ticks: 260, colors: tpGoldColors });
                setTimeout(function () {
                    confetti({ particleCount: 90, angle: 60, spread: 70, origin: { x: 0, y: 0 }, colors: tpGoldColors });
                    confetti({ particleCount: 90, angle: 120, spread: 70, origin: { x: 1, y: 0 }, colors: tpGoldColors });
                }, 250);
            }
            if (window.Swal) {
                Swal.fire({
                    html:
                        '<div style="font-size:54px;line-height:1;animation:tpTrophyBob 1.6s ease-in-out infinite;">🏆</div>' +
                        '<div style="font-size:24px;font-weight:800;color:#fbbf24;margin:14px 0 4px;animation:tpGlow 1.8s ease-in-out infinite;">Target Achieved!</div>' +
                        '<div style="font-size:14px;color:#cbd5e1;margin-bottom:16px;">You have completed your Firka target 🎯</div>' +
                        '<div style="background:rgba(255,255,255,0.06);border:1px solid rgba(251,191,36,0.35);border-radius:12px;padding:14px 16px;text-align:left;">' +
                            '<div style="display:flex;justify-content:space-between;font-size:13px;color:#94a3b8;margin-bottom:6px;"><span>Your Target</span><span style="color:#e2e8f0;font-weight:700;">&#8377;<?=number_format($tpTargetPopup['target_amount'], 0)?></span></div>' +
                            '<div style="display:flex;justify-content:space-between;font-size:13px;color:#94a3b8;"><span>Advance Paid</span><span style="color:#4ade80;font-weight:700;">&#8377;<?=number_format($tpTargetPopup['achieved_amount'], 0)?></span></div>' +
                        '</div>',
                    showConfirmButton: true,
                    confirmButtonText: 'Thank You! 🎉',
                    confirmButtonColor: '#f59e0b',
                    background: 'linear-gradient(145deg, #1e293b 0%, #0f172a 100%)',
                    color: '#f1f5f9',
                    customClass: { popup: 'tp-target-popup' },
                    backdrop: 'rgba(0,0,0,0.75)'
                });
            }
        });
    </script>
    <?php endif; ?>

    <?php if ($gbcJustLeveledUp && $gbcProgress): ?>
    <!-- GBC Chapter 5 "you unlocked a new level" celebration — fires only
         once per level-up (gbc_last_notified_category guards this server-
         side), not on every dashboard load. 2026-12-03, user-requested
         "game-style unlock" popup + theme flash. -->
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var heroCard = document.getElementById('gbcHeroCard');
            if (heroCard) {
                heroCard.style.animation = 'gbcPulse 1s ease-in-out 3';
                var styleEl = document.createElement('style');
                styleEl.textContent = '@keyframes gbcPulse { 0%,100% { transform:scale(1); } 50% { transform:scale(1.015); box-shadow:0 10px 32px rgba(0,0,0,0.28); } }';
                document.head.appendChild(styleEl);
            }
            if (window.Swal) {
                Swal.fire({
                    title: '🔓 Level Unlocked!',
                    html: 'Congratulations! You have reached <b><?=htmlspecialchars(GBC_CATEGORY_LABELS[$gbcProgress['category']])?></b> in GBC Chapter 5!',
                    icon: 'success',
                    confirmButtonText: 'Awesome!',
                    confirmButtonColor: '<?=GBC_CATEGORY_THEME[$gbcProgress['category']]['to']?>',
                    background: 'linear-gradient(135deg, <?=GBC_CATEGORY_THEME[$gbcProgress['category']]['from']?> 0%, <?=GBC_CATEGORY_THEME[$gbcProgress['category']]['to']?> 100%)',
                    color: '#fff'
                });
            }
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

    <script>
        /* Tap-to-toggle fallback for .tp-stat-hoverable tooltips on mobile —
           the plain :focus/:focus-within CSS trick is unreliable on iOS
           Safari for non-form elements, so toggle an explicit class on tap
           instead (2026-12-08, "touch panna therium ahh mobile view ku"). */
        document.addEventListener('DOMContentLoaded', function () {
            var hoverables = document.querySelectorAll('.tp-stat-hoverable');
            hoverables.forEach(function (el) {
                el.addEventListener('click', function (e) {
                    var wasOpen = el.classList.contains('tp-stat-tooltip-open');
                    hoverables.forEach(function (other) { other.classList.remove('tp-stat-tooltip-open'); });
                    if (!wasOpen) {
                        el.classList.add('tp-stat-tooltip-open');
                        e.stopPropagation();
                    }
                });
            });
            document.addEventListener('click', function (e) {
                if (!e.target.closest('.tp-stat-hoverable')) {
                    hoverables.forEach(function (el) { el.classList.remove('tp-stat-tooltip-open'); });
                }
            });

            /* Top 5 Napkin/Diaper carousel (2026-12-08) — auto-rotates every
               5 seconds (data-autorotate, ms) between the Napkin (zone theme)
               and Diaper (inverted colour) slides, each slide swapping the
               whole card's background/font colour to match; manual
               prev/next also jumps straight there and restarts the timer. */
            document.querySelectorAll('.gbc-top5-carousel').forEach(function (carousel) {
                var slides = Array.prototype.slice.call(carousel.querySelectorAll('[data-top5-slide]'));
                var titleEl = carousel.querySelector('[data-top5-title]');
                var idx = slides.findIndex(function (s) { return s.classList.contains('active'); });
                if (idx < 0) { idx = 0; }
                function render() {
                    slides.forEach(function (s, i) { s.classList.toggle('active', i === idx); });
                    var cur = slides[idx];
                    if (!cur) { return; }
                    if (titleEl) { titleEl.innerHTML = cur.getAttribute('data-title') || ''; }
                    var bgFrom = cur.getAttribute('data-bg-from');
                    var bgTo = cur.getAttribute('data-bg-to');
                    var fontCol = cur.getAttribute('data-font-col');
                    if (bgFrom && bgTo) {
                        carousel.style.background = 'linear-gradient(135deg, ' + bgFrom + ' 0%, ' + bgTo + ' 100%)';
                    }
                    if (titleEl && fontCol) { titleEl.style.color = fontCol; }
                }
                var timer = null;
                function startAuto() {
                    var ms = parseInt(carousel.getAttribute('data-autorotate'), 10) || 0;
                    if (ms > 0 && slides.length > 1) {
                        if (timer) { clearInterval(timer); }
                        timer = setInterval(function () { idx = (idx + 1) % slides.length; render(); }, ms);
                    }
                }
                var prevBtn = carousel.querySelector('[data-top5-prev]');
                var nextBtn = carousel.querySelector('[data-top5-next]');
                if (prevBtn) { prevBtn.addEventListener('click', function () { idx = (idx - 1 + slides.length) % slides.length; render(); startAuto(); }); }
                if (nextBtn) { nextBtn.addEventListener('click', function () { idx = (idx + 1) % slides.length; render(); startAuto(); }); }
                render();
                startAuto();
            });
        });
    </script>

    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
</body>
</html>

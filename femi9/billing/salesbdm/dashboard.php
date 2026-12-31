<?php
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "salesbdm", (int)$Login_user_IDvl, "dashboard", "view");
include("config.php");
// Accounts created with the shared default password must change it before using the portal.
require_once __DIR__ . '/../shared/PasswordService.php';
{
    $__mc = mysqli_prepare($db_conn, "SELECT id FROM forgotpassword WHERE usertype = 'salesbdm' AND mobilenumber = ? AND must_change_password = 1 LIMIT 1");
    $__mob = (string)($result_LoGuserDtails['bdm_mobile'] ?? '');
    mysqli_stmt_bind_param($__mc, 's', $__mob);
    mysqli_stmt_execute($__mc);
    if (mysqli_stmt_get_result($__mc)->fetch_assoc()) {
        echo "<script>alert('For security reasons, you must change your password before continuing.');window.location='change-password.php?forced=1';</script>";
        exit;
    }
    mysqli_stmt_close($__mc);
}
require_once("include/BdmTpScope.php");
require_once("include/TeamSubtree.php");
require_once __DIR__ . '/../shared/TpProductType.php';
error_reporting(0);
date_default_timezone_set("Asia/Kolkata");

// "View as" mode — a manager drilling into a team member's own dashboard
// from Our Team Report sees this exact page, scoped to that person instead
// of themselves. Only allowed for someone in the viewer's own reporting
// chain (never an arbitrary id typed into the URL).
$effectiveBdmId = (int)$salesBdmID;
$viewingOther = false;
$viewBdmName = '';
$viewBackUrl = 'my-team-report.php';
// Company staff viewing this BDM's own dashboard via the read-only bridge
// (checksession.php) — already resolved to this BDM's own id, so treat it
// the same as a manager's "view as", just with a different back-link.
if (!empty($_companyBridgeView)) {
    $viewingOther = true;
    $viewBdmName = $result_LoGuserDtails['bdm_name'] ?? '';
    $viewBackUrl = '../company/salesbdm-team-report.php';
}
if (!empty($_GET['view_bdm_id'])) {
    $requestedId = (int)$_GET['view_bdm_id'];
    if ($requestedId > 0 && $requestedId !== (int)$salesBdmID) {
        $mySubtree = getBdmSubtreeIds($db_conn, (int)$salesBdmID);
        if (in_array($requestedId, $mySubtree, true)) {
            $effectiveBdmId = $requestedId;
            $viewingOther = true;
            $nameRow = $db_conn->query("SELECT bdm_name FROM sales_bdm_staff WHERE id=" . $requestedId)->fetch_assoc();
            $viewBdmName = $nameRow['bdm_name'] ?? '';
        }
    }
}

// ── DB helpers (copied verbatim from company/mis-report.php) ───────────────
function cq($db, $sql, $types = '', $params = []) {
    if (!$types) {
        $r = $db->query($sql);
        return $r ?: null;
    }
    $s = $db->prepare($sql);
    if (!$s) return null;
    $s->bind_param($types, ...$params);
    $s->execute();
    $r = $s->get_result();
    $s->close();
    return $r;
}
function cval($db, $sql, $types = '', $params = []) {
    $r = cq($db, $sql, $types, $params);
    return $r ? ($r->fetch_row()[0] ?? 0) : 0;
}
function crow($db, $sql, $types = '', $params = []) {
    $r = cq($db, $sql, $types, $params);
    return $r ? ($r->fetch_assoc() ?? []) : [];
}
function call_rows($db, $sql, $types = '', $params = []) {
    $r = cq($db, $sql, $types, $params);
    return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}

// Optional "view one district only" filter — Company's Sales BDM report tab
// (mis-report.php) narrows this exact same dashboard down to one of this
// BDM's own districts instead of their whole zone. Validated against this
// BDM's actual district list (getBdmAssignedDistrictNames) so it can never
// be used to peek into a district outside their zone. Feeds both the TP
// match (getBdmAssignedTpIds' override param) and the district-tree target/
// Firka-coverage queries further down, which both normally re-derive the
// BDM's full district list themselves — passing this through instead
// narrows everything on the page to just the picked district, consistently.
$_allBdmDistrictNames = getBdmAssignedDistrictNames($db_conn, $effectiveBdmId);
$filter_district = trim($_GET['district'] ?? '');
if ($filter_district !== '') {
    $_matchedDistrict = null;
    foreach ($_allBdmDistrictNames as $_dn0) {
        if (mb_strtolower(trim($_dn0)) === mb_strtolower($filter_district)) { $_matchedDistrict = $_dn0; break; }
    }
    $filter_district = $_matchedDistrict; // null if not actually one of this BDM's own districts
} else {
    $filter_district = null;
}
$_effectiveDistrictNames = $filter_district !== null ? [$filter_district] : $_allBdmDistrictNames;

// "embed" — Company's Sales BDM report tab (mis-report.php) loads this page
// inside an iframe, which already sits inside the company's own sidebar/
// header; this skips rendering a second, redundant sidebar/header so only
// the dashboard content itself shows, full-width.
$embed = !empty($_GET['embed']);

// ── This BDM's assigned TPs (district-name matched, see BdmTpScope.php) ────
$tpIds = getBdmAssignedTpIds($db_conn, $effectiveBdmId, false, $_effectiveDistrictNames);
$hasTps = !empty($tpIds);
$tpIdList = $hasTps ? implode(',', array_map('intval', $tpIds)) : '0';

$tpNameMap = [];
if ($hasTps) {
    $tpRows = call_rows($db_conn, "SELECT id, name FROM territory_partners WHERE id IN ($tpIdList) ORDER BY name ASC");
    foreach ($tpRows as $r) { $tpNameMap[(int)$r['id']] = $r['name']; }
}

// A specific TP picked from the filter dropdown narrows every query below to
// just that one TP — 0 (or anything not actually assigned to this BDM) means
// "all of my TPs", same as company MIS report's "All Territory Partners".
$filter_tp_id = (int)($_GET['tp_id'] ?? 0);
if ($filter_tp_id > 0 && in_array($filter_tp_id, $tpIds, true)) {
    $tpIdList = (string)$filter_tp_id;
} else {
    $filter_tp_id = 0;
}

// ── Date range & presets (same UX as company MIS report) ───────────────────
$preset = $_GET['preset'] ?? 'month';
$today  = date('Y-m-d');
switch ($preset) {
    case 'today': $df = $today; $dt = $today; break;
    case 'week':  $df = date('Y-m-d', strtotime('monday this week')); $dt = date('Y-m-d', strtotime('sunday this week')); break;
    case 'year':  $df = date('Y-01-01'); $dt = date('Y-12-31'); break;
    default:      $df = date('Y-m-01'); $dt = date('Y-m-t');
}
$from = isset($_GET['from']) && $_GET['from'] ? date('Y-m-d', strtotime($_GET['from'])) : $df;
$to   = isset($_GET['to'])   && $_GET['to']   ? date('Y-m-d', strtotime($_GET['to']))   : $dt;

// ── This BDM's own district tree (every node under their assigned
// district(s), at any depth) — used below to scope the TP coverage card's
// Target Amount to only the Firkas that actually fall inside this BDM's own
// districts. A TP can carry Firkas in more than one district (e.g. a TP
// based near a district border covering a neighboring district's Firka
// too); that Firka's target belongs to whichever BDM's district it's
// actually in, never to this BDM just because they "own" the TP overall —
// same rule the District Total Target / Active Firkas cards already follow.
// Without this scoping, "Active TPs" Target Amount used to double-attribute
// a stray cross-district Firka to this BDM even though "Active Firkas"
// (Firka-centric, already district-scoped) correctly excluded it — the two
// cards would then disagree by exactly that Firka's target_amount.
$_districtDepthRowEarly = crow($db_conn, "SELECT depth FROM partner_location_layers WHERE LOWER(layer_name) LIKE 'district%' ORDER BY depth ASC LIMIT 1");
$_districtDepth = (int)($_districtDepthRowEarly['depth'] ?? 0);
$_districtNames = $_effectiveDistrictNames;
$_districtTreeSql = '';
$_dtTypes = ''; $_dtParams = [];
if ($_districtDepth && !empty($_districtNames)) {
    $_dn = array_map(fn($n) => mb_strtolower(trim($n)), $_districtNames);
    $_ph = implode(',', array_fill(0, count($_dn), '?'));
    $_dtTypes = 'i' . str_repeat('s', count($_dn));
    $_dtParams = array_merge([$_districtDepth], $_dn);
    $_districtTreeSql = "WITH RECURSIVE district_tree AS (
                SELECT id FROM partner_location_nodes WHERE depth = ? AND LOWER(TRIM(name)) IN ($_ph)
                UNION ALL
                SELECT n.id FROM partner_location_nodes n JOIN district_tree dt ON n.parent_id = dt.id
             ) ";
}

// ── TP coverage card — Total / Active / Inactive / New, plus each group's
// own Target Amount (sum of their assigned Firkas' target_amount, but only
// the Firkas that fall inside this BDM's own district tree — see above).
// $tpIds above is active-only (getBdmAssignedTpIds default), so this
// re-fetches including inactive ones specifically for this card — every
// other query on this page intentionally stays active-only and is untouched.
$tp_total_count = 0; $tp_active_count = 0; $tp_inactive_count = 0; $tp_new_count = 0;
$tp_target_active = 0.0; $tp_target_inactive = 0.0;
$tpIdsAll = getBdmAssignedTpIds($db_conn, $effectiveBdmId, true, $_effectiveDistrictNames);
if (!empty($tpIdsAll)) {
    $tpIdListAll = implode(',', array_map('intval', $tpIdsAll));
    if ($_districtTreeSql) {
        $_tpStatusRows = call_rows($db_conn,
            $_districtTreeSql .
            "SELECT tp.id, tp.is_active, tp.created_at,
                    COALESCE(SUM(CASE WHEN pln.id IN (SELECT id FROM district_tree) THEN pln.target_amount END), 0) AS target
             FROM territory_partners tp
             LEFT JOIN territory_partner_locations tpl ON tpl.territory_partner_id = tp.id
             LEFT JOIN partner_location_nodes pln ON pln.id = tpl.location_id
             WHERE tp.id IN ($tpIdListAll) AND tp.deleted_at IS NULL
             GROUP BY tp.id",
            $_dtTypes, $_dtParams);
    } else {
        $_tpStatusRows = call_rows($db_conn,
            "SELECT tp.id, tp.is_active, tp.created_at, 0 AS target
             FROM territory_partners tp
             WHERE tp.id IN ($tpIdListAll) AND tp.deleted_at IS NULL");
    }
    $tp_total_count = count($_tpStatusRows);
    foreach ($_tpStatusRows as $_tr) {
        $_active = (int)$_tr['is_active'] === 1;
        if ($_active) { $tp_active_count++; $tp_target_active += (float)$_tr['target']; }
        else { $tp_inactive_count++; $tp_target_inactive += (float)$_tr['target']; }
        if (!empty($_tr['created_at']) && $_tr['created_at'] >= $from . ' 00:00:00' && $_tr['created_at'] <= $to . ' 23:59:59') {
            $tp_new_count++;
        }
    }
}

// ═══ "Advance from Company — by TP" — every Active TP (including ones who
// paid ₹0 this period, unlike "Purchases from Company" below which only
// lists TPs who actually bought something), with their own Target Amount
// (district-tree scoped, same rule as the Active TPs card above),
// Napkin-only advance paid within this page's From/To filter, and an
// Achievement % = Advance Paid ÷ Target (NOT the downstream-sales-based
// Achievement used by "Purchases from Company" — this one is advance-vs-target).
tpEnsureAdvanceWalletColumns($db_conn);
$advanceTpRows = [];
if (!empty($tpIds) && $_districtTreeSql) {
    $_advStmt = $db_conn->prepare(
        $_districtTreeSql .
        "SELECT tp.id, tp.tp_id, tp.name,
                COALESCE(NULLIF(tp.assigned_district,''), tp.branch_district) AS district,
                COALESCE(SUM(CASE WHEN pln.id IN (SELECT id FROM district_tree) THEN pln.target_amount END), 0) AS target
         FROM territory_partners tp
         LEFT JOIN territory_partner_locations tpl ON tpl.territory_partner_id = tp.id
         LEFT JOIN partner_location_nodes pln ON pln.id = tpl.location_id
         WHERE tp.id IN ($tpIdList) AND tp.deleted_at IS NULL
         GROUP BY tp.id
         ORDER BY tp.name ASC"
    );
    $_advStmt->bind_param($_dtTypes, ...$_dtParams);
    $_advStmt->execute();
    $_advTpBase = $_advStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $_advStmt->close();

    $_advPaidByTp = [];
    if ($hasTps) {
        $_advPaidStmt = $db_conn->prepare("
            SELECT territory_partner_id, COALESCE(SUM(amount),0) AS paid
            FROM tp_advance_payments
            WHERE territory_partner_id IN ($tpIdList) AND product_type = 'napkin' AND deleted_at IS NULL
              AND payment_date BETWEEN ? AND ?
            GROUP BY territory_partner_id
        ");
        $_advPaidStmt->bind_param('ss', $from, $to);
        $_advPaidStmt->execute();
        foreach ($_advPaidStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $_r) {
            $_advPaidByTp[(int)$_r['territory_partner_id']] = (float)$_r['paid'];
        }
        $_advPaidStmt->close();
    }

    foreach ($_advTpBase as $_r) {
        $tid = (int)$_r['id'];
        $target = (float)$_r['target'];
        $paid = $_advPaidByTp[$tid] ?? 0.0;
        $advanceTpRows[] = [
            'id' => $tid, 'tp_id' => $_r['tp_id'], 'name' => $_r['name'],
            'district' => $_r['district'] ?: '—', 'target' => $target, 'advance_paid' => $paid,
            'pct' => $target > 0 ? min(round($paid / $target * 100, 1), 999) : 0,
        ];
    }
}
$advanceDistrictOptions = $_districtNames ?? [];
sort($advanceDistrictOptions);

// Fully Paid Active TPs card — 3 independent percentages, per explicit
// user request:
//   1. tp_fp_count_pct — headcount: how many of the Active TPs are Fully
//      Paid (pct >= 100), as a % of all Active TPs.
//   2. tp_raw_amount_pct — every Active TP's raw advance paid (uncapped,
//      overpayment included) summed and compared to the total Active
//      Target — can exceed 100% if enough TPs overpaid.
//   3. tp_capped_amount_pct — same sum, but each TP's own contribution is
//      capped at their own target (min(advance_paid, target)) before
//      summing, so one TP's overpayment can't read as covering part of a
//      DIFFERENT TP's target. Never exceeds 100%.
$tp_fp_count = 0;
$tp_raw_amount = 0.0;
$tp_capped_amount = 0.0;
foreach ($advanceTpRows as $_ar) {
    if ($_ar['pct'] >= 100) { $tp_fp_count++; }
    $tp_raw_amount += $_ar['advance_paid'];
    $tp_capped_amount += min($_ar['advance_paid'], $_ar['target']);
}
$tp_fp_count_pct = $tp_active_count > 0 ? round($tp_fp_count / $tp_active_count * 100, 1) : 0;
$tp_raw_amount_pct = $tp_target_active > 0 ? round($tp_raw_amount / $tp_target_active * 100, 1) : 0;
$tp_capped_amount_pct = $tp_target_active > 0 ? round($tp_capped_amount / $tp_target_active * 100, 1) : 0;
// Kept for any other code still referencing the old names.
$tp_fp_amount = $tp_capped_amount;
$tp_fp_pct = $tp_capped_amount_pct;

// ═══ "New TPs" modal — every TP (active or inactive) onboarded within this
// page's From/To filter, with their Firka(s) and district-tree-scoped
// Target Amount — same base rows as $_tpStatusRows above (which is where
// $tp_new_count itself comes from), just with name/Firka detail added for
// the modal.
$newTpRows = [];
if (!empty($_tpStatusRows) && $_districtTreeSql) {
    $_newTpIds = [];
    foreach ($_tpStatusRows as $_tr) {
        if (!empty($_tr['created_at']) && $_tr['created_at'] >= $from . ' 00:00:00' && $_tr['created_at'] <= $to . ' 23:59:59') {
            $_newTpIds[] = (int)$_tr['id'];
        }
    }
    if (!empty($_newTpIds)) {
        $_newIdList = implode(',', $_newTpIds);
        $_newStmt = $db_conn->prepare(
            $_districtTreeSql .
            "SELECT tp.id, tp.tp_id, tp.name, tp.created_at,
                    COALESCE(SUM(CASE WHEN pln.id IN (SELECT id FROM district_tree) THEN pln.target_amount END), 0) AS target,
                    GROUP_CONCAT(DISTINCT CASE WHEN pln.id IN (SELECT id FROM district_tree) THEN pln.name END ORDER BY pln.name SEPARATOR ', ') AS firka_names
             FROM territory_partners tp
             LEFT JOIN territory_partner_locations tpl ON tpl.territory_partner_id = tp.id
             LEFT JOIN partner_location_nodes pln ON pln.id = tpl.location_id
             WHERE tp.id IN ($_newIdList) AND tp.deleted_at IS NULL
             GROUP BY tp.id
             ORDER BY tp.created_at ASC"
        );
        $_newStmt->bind_param($_dtTypes, ...$_dtParams);
        $_newStmt->execute();
        foreach ($_newStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $_r) {
            $newTpRows[] = [
                'id' => (int)$_r['id'], 'tp_id' => $_r['tp_id'], 'name' => $_r['name'],
                'created_at' => $_r['created_at'], 'target' => (float)$_r['target'],
                'firka_names' => $_r['firka_names'] ?: '—',
            ];
        }
    }
}

$days_diff = (strtotime($to) - strtotime($from)) / 86400;
$prev_from = date('Y-m-d', strtotime($from) - ($days_diff + 1) * 86400);
$prev_to   = date('Y-m-d', strtotime($from) - 86400);

$gross_revenue = 0.0; $total_revenue = 0.0; $total_invoices = 0; $total_units = 0;
$total_returns = 0; $total_return_amt = 0.0; $total_return_qty = 0.0; $net_units = 0;
$revenue_growth = 0; $product_sales = []; $returns_by_pid = [];
$purchaseRows = []; $purchaseReturnByTp = []; $downstreamByTp = []; $downstreamReturnByTp = [];
$purchaseByTpCat = ['napkin' => [], 'diaper' => []]; $downstreamByTpCat = ['napkin' => [], 'diaper' => []];
$overall_target = 0.0; $overall_achieved = 0.0; $overall_target_pct = 0; $overall_napkin_sold = 0.0;
$overall_napkin_purchased = 0.0;
$prevAdvanceUsed = 0.0; $prevAdvanceUsedRows = [];
$overviewByCatDefault = ['amount'=>0,'invoices'=>0,'units'=>0,'return_amt'=>0,'return_count'=>0,'return_qty'=>0,'turnover_amt'=>0,'turnover_qty'=>0,'growth'=>0,'cust_amt'=>0,'cust_cnt'=>0,'cust_qty'=>0,'shop_amt'=>0,'shop_cnt'=>0,'shop_qty'=>0];
$overviewByCat = ['all' => $overviewByCatDefault, 'napkin' => $overviewByCatDefault, 'diaper' => $overviewByCatDefault];

if ($hasTps) {
    // ═══ Overview — "TP → downstream sales" (TP selling onward to shops/customers) ═══
    $cust_row = crow($db_conn,
        "SELECT COUNT(*) cnt, COALESCE(SUM(total-courier_charges),0) rev FROM invoice
         WHERE user_type='territory_partner' AND sub_total>0 AND `date` BETWEEN ? AND ? AND user_id IN ($tpIdList)",
        'ss', [$from, $to]);
    $shop_row = crow($db_conn,
        "SELECT COUNT(*) cnt, COALESCE(SUM(total-courier_charges),0) rev FROM user_invoice
         WHERE from_user_type='territory_partner' AND sub_total>0 AND `date` BETWEEN ? AND ? AND from_user_id IN ($tpIdList)",
        'ss', [$from, $to]);
    $total_invoices = (int)$cust_row['cnt'] + (int)$shop_row['cnt'];
    $total_revenue  = (float)$cust_row['rev'] + (float)$shop_row['rev'];

    $cust_units = (int)cval($db_conn,
        "SELECT COALESCE(SUM(ii.qty),0) FROM invoice_items ii JOIN invoice i ON i.inv_id=ii.inv_id
         WHERE i.user_type='territory_partner' AND i.date BETWEEN ? AND ? AND i.user_id IN ($tpIdList)",
        'ss', [$from, $to]);
    $shop_units = (int)cval($db_conn,
        "SELECT COALESCE(SUM(uii.qty),0) FROM user_invoice_items uii JOIN user_invoice ui ON ui.inv_id=uii.inv_id
         WHERE ui.from_user_type='territory_partner' AND ui.date BETWEEN ? AND ? AND ui.from_user_id IN ($tpIdList)",
        'ss', [$from, $to]);
    $total_units = $cust_units + $shop_units;

    $returns_row = crow($db_conn,
        "SELECT COUNT(*) cnt, COALESCE(SUM(total),0) amount FROM (
            SELECT returnid, MAX(total) total FROM user_return_stock
            WHERE to_usertype='territory_partner' AND to_userid IN ($tpIdList) AND `date` BETWEEN ? AND ?
            GROUP BY returnid
         ) x",
        'ss', [$from, $to]);
    $total_returns    = (int)$returns_row['cnt'];
    $total_return_amt = (float)$returns_row['amount'];

    $gross_revenue  = $total_revenue;
    $total_revenue -= $total_return_amt;

    $prev_revenue_row = crow($db_conn,
        "SELECT COALESCE(SUM(total-courier_charges),0) rev FROM invoice
         WHERE user_type='territory_partner' AND sub_total>0 AND `date` BETWEEN ? AND ? AND user_id IN ($tpIdList)",
        'ss', [$prev_from, $prev_to]);
    $prev_shop_row = crow($db_conn,
        "SELECT COALESCE(SUM(total-courier_charges),0) rev FROM user_invoice
         WHERE from_user_type='territory_partner' AND sub_total>0 AND `date` BETWEEN ? AND ? AND from_user_id IN ($tpIdList)",
        'ss', [$prev_from, $prev_to]);
    $prev_return_amt = (float)cval($db_conn,
        "SELECT COALESCE(SUM(total),0) FROM (
            SELECT returnid, MAX(total) total FROM user_return_stock
            WHERE to_usertype='territory_partner' AND to_userid IN ($tpIdList) AND `date` BETWEEN ? AND ?
            GROUP BY returnid
         ) x",
        'ss', [$prev_from, $prev_to]);
    $prev_revenue = (float)($prev_revenue_row['rev'] ?? 0) + (float)($prev_shop_row['rev'] ?? 0) - $prev_return_amt;
    $revenue_growth = $prev_revenue > 0 ? round((($total_revenue - $prev_revenue) / $prev_revenue) * 100, 1) : 0;

    // ═══ Napkin/Diaper split of the Sales/Returns/Total Turnover cards above —
    // same figures, computed at the invoice-ITEM level (joined to products)
    // instead of the whole-invoice level, so they can be filtered by
    // category. Powers the Napkin/Diaper toggle on those 3 cards; the
    // combined ("All") numbers already computed above are left untouched.
    $overviewByCat = [];
    foreach (['napkin' => "AND COALESCE(p.category,'') != 'diaper'", 'diaper' => "AND p.category = 'diaper'"] as $catKey => $catCond) {
        $custRowC = crow($db_conn,
            "SELECT COUNT(DISTINCT i.inv_id) cnt, COALESCE(SUM(ii.total),0) amt, COALESCE(SUM(ii.qty),0) qty
             FROM invoice_items ii JOIN invoice i ON i.inv_id=ii.inv_id JOIN products p ON p.id=ii.pr_id
             WHERE i.user_type='territory_partner' AND i.sub_total>0 AND i.date BETWEEN ? AND ?
               AND i.user_id IN ($tpIdList) $catCond",
            'ss', [$from, $to]);
        $shopRowC = crow($db_conn,
            "SELECT COUNT(DISTINCT ui.inv_id) cnt, COALESCE(SUM(uii.total),0) amt, COALESCE(SUM(uii.qty),0) qty
             FROM user_invoice_items uii JOIN user_invoice ui ON ui.inv_id=uii.inv_id JOIN products p ON p.id=uii.pr_id
             WHERE ui.from_user_type='territory_partner' AND ui.sub_total>0 AND ui.date BETWEEN ? AND ?
               AND ui.from_user_id IN ($tpIdList) $catCond",
            'ss', [$from, $to]);
        $invoicesC = (int)$custRowC['cnt'] + (int)$shopRowC['cnt'];
        $unitsC    = (int)$custRowC['qty'] + (int)$shopRowC['qty'];
        $revenueC  = (float)$custRowC['amt'] + (float)$shopRowC['amt'];

        $returnRowC = crow($db_conn,
            "SELECT COUNT(DISTINCT uri.returnid) cnt, COALESCE(SUM(uri.total),0) amt, COALESCE(SUM(uri.qty),0) qty
             FROM user_return_stock_items uri
             JOIN user_return_stock ur ON ur.returnid = uri.returnid
             JOIN products p ON p.id = uri.prid
             WHERE ur.to_usertype='territory_partner' AND ur.to_userid IN ($tpIdList) AND uri.date BETWEEN ? AND ? $catCond",
            'ss', [$from, $to]);
        $returnCountC = (int)$returnRowC['cnt'];
        $returnAmtC   = (float)$returnRowC['amt'];
        $returnQtyC   = (float)$returnRowC['qty'];

        $prevCustRowC = crow($db_conn,
            "SELECT COALESCE(SUM(ii.total),0) amt FROM invoice_items ii JOIN invoice i ON i.inv_id=ii.inv_id JOIN products p ON p.id=ii.pr_id
             WHERE i.user_type='territory_partner' AND i.sub_total>0 AND i.date BETWEEN ? AND ? AND i.user_id IN ($tpIdList) $catCond",
            'ss', [$prev_from, $prev_to]);
        $prevShopRowC = crow($db_conn,
            "SELECT COALESCE(SUM(uii.total),0) amt FROM user_invoice_items uii JOIN user_invoice ui ON ui.inv_id=uii.inv_id JOIN products p ON p.id=uii.pr_id
             WHERE ui.from_user_type='territory_partner' AND ui.sub_total>0 AND ui.date BETWEEN ? AND ? AND ui.from_user_id IN ($tpIdList) $catCond",
            'ss', [$prev_from, $prev_to]);
        $prevReturnAmtC = (float)cval($db_conn,
            "SELECT COALESCE(SUM(uri.total),0) FROM user_return_stock_items uri
             JOIN user_return_stock ur ON ur.returnid = uri.returnid JOIN products p ON p.id = uri.prid
             WHERE ur.to_usertype='territory_partner' AND ur.to_userid IN ($tpIdList) AND uri.date BETWEEN ? AND ? $catCond",
            'ss', [$prev_from, $prev_to]);
        $prevNetC = (float)($prevCustRowC['amt'] ?? 0) + (float)($prevShopRowC['amt'] ?? 0) - $prevReturnAmtC;
        $netC = $revenueC - $returnAmtC;
        $growthC = $prevNetC > 0 ? round((($netC - $prevNetC) / $prevNetC) * 100, 1) : 0;

        $overviewByCat[$catKey] = [
            'amount' => $revenueC, 'invoices' => $invoicesC, 'units' => $unitsC,
            'return_amt' => $returnAmtC, 'return_count' => $returnCountC, 'return_qty' => $returnQtyC,
            'turnover_amt' => $netC, 'turnover_qty' => $unitsC - $returnQtyC, 'growth' => $growthC,
            'cust_amt' => (float)$custRowC['amt'], 'cust_cnt' => (int)$custRowC['cnt'], 'cust_qty' => (int)$custRowC['qty'],
            'shop_amt' => (float)$shopRowC['amt'], 'shop_cnt' => (int)$shopRowC['cnt'], 'shop_qty' => (int)$shopRowC['qty'],
        ];
    }

    // ═══ District Total Target — every Firka's target_amount within this
    // BDM's assigned districts, regardless of whether that Firka currently
    // has a TP, or whether that TP is active/inactive. This is the full
    // district-level potential. Restricted to pll.is_tp_filter_enabled=1
    // + pln.is_active=1 to match exactly what company's Add Territory Partner
    // location picker (get-tp-flat-nodes.php) shows/lets a TP be assigned —
    // otherwise target_amount set at a non-assignable depth (e.g. Division)
    // gets double-counted on top of the Firka figure.
    $district_total_target = 0.0;
    $_districtDepthRow = crow($db_conn, "SELECT depth FROM partner_location_layers WHERE LOWER(layer_name) LIKE 'district%' ORDER BY depth ASC LIMIT 1");
    $_districtDepth = (int)($_districtDepthRow['depth'] ?? 0);
    $_districtNames = $_effectiveDistrictNames;
    if ($_districtDepth && !empty($_districtNames)) {
        $_dn = array_map(fn($n) => mb_strtolower(trim($n)), $_districtNames);
        $_ph = implode(',', array_fill(0, count($_dn), '?'));
        $_types = 'i' . str_repeat('s', count($_dn));
        $_params = array_merge([$_districtDepth], $_dn);
        $district_total_target = (float)cval($db_conn,
            "WITH RECURSIVE district_tree AS (
                SELECT id FROM partner_location_nodes WHERE depth = ? AND LOWER(TRIM(name)) IN ($_ph)
                UNION ALL
                SELECT n.id FROM partner_location_nodes n JOIN district_tree dt ON n.parent_id = dt.id
             )
             SELECT COALESCE(SUM(pln.target_amount),0) FROM partner_location_nodes pln
             JOIN partner_location_layers pll ON pll.depth = pln.depth
             WHERE pln.id IN (SELECT id FROM district_tree) AND pll.is_tp_filter_enabled = 1 AND pln.is_active = 1",
            $_types, $_params);
    }

    // ═══ District / Firka coverage counts — how many districts are assigned
    // to this BDM, how many Firkas exist across them in total, and of those,
    // how many have at least one Territory Partner assigned vs none at all.
    $district_count = count($_districtNames);
    $firka_total_count = 0;
    $firka_filled_count = 0;
    if ($_districtDepth && !empty($_districtNames)) {
        $_firkaRow = crow($db_conn,
            "WITH RECURSIVE district_tree AS (
                SELECT id FROM partner_location_nodes WHERE depth = ? AND LOWER(TRIM(name)) IN ($_ph)
                UNION ALL
                SELECT n.id FROM partner_location_nodes n JOIN district_tree dt ON n.parent_id = dt.id
             )
             SELECT
                 COUNT(*) AS total_firkas,
                 COUNT(DISTINCT tpl.location_id) AS filled_firkas
             FROM partner_location_nodes pln
             JOIN partner_location_layers pll ON pll.depth = pln.depth
             LEFT JOIN territory_partner_locations tpl ON tpl.location_id = pln.id
             WHERE pln.id IN (SELECT id FROM district_tree) AND pll.is_tp_filter_enabled = 1 AND pln.is_active = 1",
            $_types, $_params);
        $firka_total_count  = (int)($_firkaRow['total_firkas'] ?? 0);
        $firka_filled_count = (int)($_firkaRow['filled_firkas'] ?? 0);
    }
    $firka_unassigned_count = $firka_total_count - $firka_filled_count;

    // ═══ District Total Target, split by Firka TP status — Active (has an
    // active TP), Inactive (TP assigned but none active), Unassigned (no TP
    // at all). The three always add up to $district_total_target above.
    $target_active_amount = 0.0;
    $target_inactive_amount = 0.0;
    $target_unassigned_amount = 0.0;
    if ($_districtDepth && !empty($_districtNames)) {
        $_targetSplitRows = call_rows($db_conn,
            "WITH RECURSIVE district_tree AS (
                SELECT id FROM partner_location_nodes WHERE depth = ? AND LOWER(TRIM(name)) IN ($_ph)
                UNION ALL
                SELECT n.id FROM partner_location_nodes n JOIN district_tree dt ON n.parent_id = dt.id
             )
             SELECT pln.id, pln.target_amount, MAX(tp.is_active) AS has_active_tp, COUNT(tpl.location_id) AS tp_count
             FROM partner_location_nodes pln
             JOIN partner_location_layers pll ON pll.depth = pln.depth
             LEFT JOIN territory_partner_locations tpl ON tpl.location_id = pln.id
             LEFT JOIN territory_partners tp ON tp.id = tpl.territory_partner_id
             WHERE pln.id IN (SELECT id FROM district_tree) AND pll.is_tp_filter_enabled = 1 AND pln.is_active = 1
             GROUP BY pln.id, pln.target_amount",
            $_types, $_params);
        foreach ($_targetSplitRows as $_r) {
            $_val = (float)($_r['target_amount'] ?? 0);
            if ((int)($_r['tp_count'] ?? 0) === 0) { $target_unassigned_amount += $_val; }
            elseif ((int)($_r['has_active_tp'] ?? 0) === 1) { $target_active_amount += $_val; }
            else { $target_inactive_amount += $_val; }
        }
    }

    // ═══ Overall Target % — target is the SAME "Active" figure as the
    // District Total Target card above ($target_active_amount: every Firka
    // in your districts that currently has an active TP). Kept as one
    // number so the two cards can never show a different target for what is
    // the same underlying scope — a mismatch used to happen here because
    // this used to be computed bottom-up (TP → its assigned locations,
    // matched by TP ownership) while District Total Target is computed
    // top-down (district tree → Firka → is there an active TP), and a TP's
    // free-text branch_district doesn't always agree with which district
    // tree its assigned Firka actually falls under.
    $overall_target = $target_active_amount;
    // Target % is driven by Napkin advance-wallet PAYMENTS, not downstream
    // sales — same basis switch as the Filled Firkas weekly on-track/behind
    // logic (see include/TpWeeklyTarget.php): a TP could sell from stock
    // they already hold without paying anything new inside this date
    // filter, which shouldn't count as progress against the target. The
    // old Napkin-sales figure is still shown alongside for reference (not
    // used for the % itself). Lumi Baby Diaper doesn't count toward the
    // Firka target either way, even though it still shows in
    // Sales/Turnover/Purchases figures elsewhere on this page.
    $overall_achieved = (float)cval($db_conn,
        "SELECT COALESCE(SUM(amount),0) FROM tp_advance_payments
         WHERE territory_partner_id IN ($tpIdList) AND product_type='napkin' AND deleted_at IS NULL
           AND payment_date BETWEEN ? AND ?",
        'ss', [$from, $to]);
    $overall_target_pct = $overall_target > 0 ? min(round($overall_achieved / $overall_target * 100, 1), 999) : 0;

    // ═══ Advance Payment, split into calendar-day bands: Week 1-3 are
    // always exactly 1-7 / 8-14 / 15-21; Week 4 runs from day 22 through the
    // month's actual last day (28/29/30/31) — same convention as
    // include/TpWeeklyTarget.php. Every day of the month now belongs to
    // some week, so there's no separate "day 29-31" band anymore.
    $advanceByWeekBand = [1 => 0.0, 2 => 0.0, 3 => 0.0, 4 => 0.0];
    $advanceByWeekBandCount = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
    $_weekBandRows = call_rows($db_conn,
        "SELECT
            CASE
                WHEN DAY(payment_date) BETWEEN 1 AND 7  THEN 1
                WHEN DAY(payment_date) BETWEEN 8 AND 14 THEN 2
                WHEN DAY(payment_date) BETWEEN 15 AND 21 THEN 3
                ELSE 4
            END AS week_band,
            COALESCE(SUM(amount),0) AS amt,
            COUNT(*) AS cnt
         FROM tp_advance_payments
         WHERE territory_partner_id IN ($tpIdList) AND product_type='napkin' AND deleted_at IS NULL
           AND payment_date BETWEEN ? AND ?
         GROUP BY week_band",
        'ss', [$from, $to]);
    foreach ($_weekBandRows as $_wb) {
        $wk = (int)$_wb['week_band'];
        if (isset($advanceByWeekBand[$wk])) {
            $advanceByWeekBand[$wk] = (float)$_wb['amt'];
            $advanceByWeekBandCount[$wk] = (int)$_wb['cnt'];
        }
    }

    $napkin_sold_cust = (float)cval($db_conn,
        "SELECT COALESCE(SUM(ii.total),0) FROM invoice_items ii
         JOIN invoice i ON i.inv_id=ii.inv_id JOIN products p ON p.id=ii.pr_id
         WHERE i.user_type='territory_partner' AND i.sub_total>0 AND i.date BETWEEN ? AND ?
           AND i.user_id IN ($tpIdList) AND COALESCE(p.category,'') != 'diaper'",
        'ss', [$from, $to]);
    $napkin_sold_shop = (float)cval($db_conn,
        "SELECT COALESCE(SUM(uii.total),0) FROM user_invoice_items uii
         JOIN user_invoice ui ON ui.inv_id=uii.inv_id JOIN products p ON p.id=uii.pr_id
         WHERE ui.from_user_type='territory_partner' AND ui.sub_total>0 AND ui.date BETWEEN ? AND ?
           AND ui.from_user_id IN ($tpIdList) AND COALESCE(p.category,'') != 'diaper'",
        'ss', [$from, $to]);
    $overall_napkin_sold = $napkin_sold_cust + $napkin_sold_shop;

    // How much Napkin these TPs bought FROM the company (tp_invoices) in the
    // range — distinct from the advance payment (money in) and from Napkin
    // Sold (downstream resale) above. Same Napkin-only filter, same query
    // shape as "Purchases from Company" below ($napkinPurchaseByTp).
    $overall_napkin_purchased = (float)cval($db_conn,
        "SELECT COALESCE(SUM(tii.amount),0) FROM tp_invoice_items tii
         JOIN tp_invoices ti ON ti.id=tii.tp_invoice_id JOIN products p ON p.id=tii.product_id
         WHERE ti.territory_partner_id IN ($tpIdList) AND ti.invoice_date BETWEEN ? AND ?
           AND COALESCE(p.category,'') != 'diaper'",
        'ss', [$from, $to]);

    // ═══ Previous Month Advance (used this period) — the part of this
    // period's Napkin Purchase that was actually FUNDED by advance money
    // paid in an earlier period (still-unspent wallet balance carried
    // forward), not by advance received inside this date filter. Traced via
    // tp_invoice_advance_log, the same table TpAdvanceService.php's FIFO
    // deduction writes to — each row already names exactly which advance
    // payment funded how much of which invoice, so this is exact, not an
    // estimate. This is what makes "Available Advance Payment" above go
    // negative: that figure only nets THIS period's advance against THIS
    // period's purchase, so spend funded by older money reads as a shortfall
    // there even though it wasn't actually unfunded.
    $prevAdvanceUsedRows = call_rows($db_conn,
        "SELECT tial.deducted_amount, tap.payment_date, tap.id adv_id, tp.name tp_name, tp.tp_id tp_code,
                ti.invoice_number, ti.invoice_date
         FROM tp_invoice_advance_log tial
         JOIN tp_advance_payments tap ON tap.id = tial.tp_advance_id
         JOIN tp_invoices ti ON ti.id = tial.tp_invoice_id
         JOIN territory_partners tp ON tp.id = ti.territory_partner_id
         WHERE ti.territory_partner_id IN ($tpIdList)
           AND ti.invoice_date BETWEEN ? AND ?
           AND tap.product_type = 'napkin'
           AND tap.payment_date < ?
         ORDER BY tp.name, ti.invoice_date",
        'sss', [$from, $to, $from]);
    $prevAdvanceUsed = (float)array_sum(array_column($prevAdvanceUsedRows, 'deducted_amount'));

    // ═══ Products — downstream sold + returned, across all assigned TPs ═══
    // Split by channel (Customer via `invoice`, Shop via `user_invoice`) so the
    // Products table can show a Customer/Shop breakdown per product.
    $product_sales_cust = call_rows($db_conn,
        "SELECT p.id pid, p.productName, COALESCE(p.category,'') category, COALESCE(SUM(ii.qty),0) qty, COALESCE(SUM(ii.total),0) rev
         FROM invoice_items ii JOIN invoice i ON i.inv_id=ii.inv_id JOIN products p ON p.id=ii.pr_id
         WHERE i.user_type='territory_partner' AND i.date BETWEEN ? AND ? AND i.user_id IN ($tpIdList)
         GROUP BY p.id, p.productName, p.category",
        'ss', [$from, $to]);
    $product_sales_shop = call_rows($db_conn,
        "SELECT p.id pid, p.productName, COALESCE(p.category,'') category, COALESCE(SUM(uii.qty),0) qty, COALESCE(SUM(uii.total),0) rev
         FROM user_invoice_items uii JOIN user_invoice ui ON ui.inv_id=uii.inv_id JOIN products p ON p.id=uii.pr_id
         WHERE ui.from_user_type='territory_partner' AND ui.date BETWEEN ? AND ? AND ui.from_user_id IN ($tpIdList)
         GROUP BY p.id, p.productName, p.category",
        'ss', [$from, $to]);
    $product_sales_map = [];
    foreach ($product_sales_cust as $r) {
        $pid = (int)$r['pid'];
        $product_sales_map[$pid]['pid'] = $pid;
        $product_sales_map[$pid]['productName'] = $r['productName'];
        $product_sales_map[$pid]['category'] = $r['category'] === 'diaper' ? 'diaper' : 'napkin';
        $product_sales_map[$pid]['cust_qty'] = (float)$r['qty'];
        $product_sales_map[$pid]['cust_rev'] = (float)$r['rev'];
        $product_sales_map[$pid]['total_qty'] = ($product_sales_map[$pid]['total_qty'] ?? 0) + (float)$r['qty'];
        $product_sales_map[$pid]['total_rev'] = ($product_sales_map[$pid]['total_rev'] ?? 0) + (float)$r['rev'];
    }
    foreach ($product_sales_shop as $r) {
        $pid = (int)$r['pid'];
        $product_sales_map[$pid]['pid'] = $pid;
        $product_sales_map[$pid]['productName'] = $r['productName'];
        $product_sales_map[$pid]['category'] = $r['category'] === 'diaper' ? 'diaper' : 'napkin';
        $product_sales_map[$pid]['shop_qty'] = (float)$r['qty'];
        $product_sales_map[$pid]['shop_rev'] = (float)$r['rev'];
        $product_sales_map[$pid]['total_qty'] = ($product_sales_map[$pid]['total_qty'] ?? 0) + (float)$r['qty'];
        $product_sales_map[$pid]['total_rev'] = ($product_sales_map[$pid]['total_rev'] ?? 0) + (float)$r['rev'];
    }
    $product_sales_map = array_values($product_sales_map);
    usort($product_sales_map, function ($a, $b) { return ($b['total_qty'] ?? 0) <=> ($a['total_qty'] ?? 0); });
    $product_sales = array_slice($product_sales_map, 0, 25);

    $product_returns_cust = call_rows($db_conn,
        "SELECT ri.prid pid, COALESCE(SUM(ri.qty),0) qty, COALESCE(SUM(ri.total),0) amt
         FROM user_return_stock_items ri
         WHERE ri.to_usertype='territory_partner' AND ri.to_userid IN ($tpIdList)
           AND ri.from_usertype='customer' AND ri.date BETWEEN ? AND ?
         GROUP BY ri.prid",
        'ss', [$from, $to]);
    $product_returns_shop = call_rows($db_conn,
        "SELECT ri.prid pid, COALESCE(SUM(ri.qty),0) qty, COALESCE(SUM(ri.total),0) amt
         FROM user_return_stock_items ri
         WHERE ri.to_usertype='territory_partner' AND ri.to_userid IN ($tpIdList)
           AND ri.from_usertype='shop' AND ri.date BETWEEN ? AND ?
         GROUP BY ri.prid",
        'ss', [$from, $to]);
    foreach ($product_returns_cust as $r) {
        $pid = (int)$r['pid'];
        $returns_by_pid[$pid]['cust_qty'] = (float)$r['qty'];
        $returns_by_pid[$pid]['cust_amt'] = (float)$r['amt'];
        $returns_by_pid[$pid]['qty'] = ($returns_by_pid[$pid]['qty'] ?? 0) + (float)$r['qty'];
        $returns_by_pid[$pid]['amt'] = ($returns_by_pid[$pid]['amt'] ?? 0) + (float)$r['amt'];
    }
    foreach ($product_returns_shop as $r) {
        $pid = (int)$r['pid'];
        $returns_by_pid[$pid]['shop_qty'] = (float)$r['qty'];
        $returns_by_pid[$pid]['shop_amt'] = (float)$r['amt'];
        $returns_by_pid[$pid]['qty'] = ($returns_by_pid[$pid]['qty'] ?? 0) + (float)$r['qty'];
        $returns_by_pid[$pid]['amt'] = ($returns_by_pid[$pid]['amt'] ?? 0) + (float)$r['amt'];
    }
    $total_return_qty = (float)array_sum(array_column($returns_by_pid, 'qty'));
    $net_units = $total_units - $total_return_qty;

    $overviewByCat['all'] = [
        'amount' => $gross_revenue, 'invoices' => $total_invoices, 'units' => $total_units,
        'return_amt' => $total_return_amt, 'return_count' => $total_returns, 'return_qty' => $total_return_qty,
        'turnover_amt' => $total_revenue, 'turnover_qty' => $net_units, 'growth' => $revenue_growth,
        'cust_amt' => (float)($cust_row['rev'] ?? 0), 'cust_cnt' => (int)($cust_row['cnt'] ?? 0), 'cust_qty' => $cust_units,
        'shop_amt' => (float)($shop_row['rev'] ?? 0), 'shop_cnt' => (int)($shop_row['cnt'] ?? 0), 'shop_qty' => $shop_units,
    ];

    // ═══ "Purchases from Company" — per assigned TP ═══
    // Includes purchases billed by either Company or a Super Stockist —
    // both are "upstream of the TP" from a Sales BDM's point of view.
    $purchaseRows = call_rows($db_conn,
        "SELECT ti.territory_partner_id tp_id,
                COALESCE(SUM(tii.quantity),0) qty,
                COALESCE(SUM(tii.amount),0) amt
         FROM tp_invoice_items tii JOIN tp_invoices ti ON ti.id=tii.tp_invoice_id
         WHERE ti.territory_partner_id IN ($tpIdList) AND ti.invoice_date BETWEEN ? AND ?
         GROUP BY ti.territory_partner_id
         ORDER BY amt DESC",
        'ss', [$from, $to]);

    $purchaseReturnRows = call_rows($db_conn,
        "SELECT ri.from_userid tp_id, COALESCE(SUM(ri.qty),0) qty FROM user_return_stock_items ri
         WHERE ri.from_usertype='territory_partner' AND ri.from_userid IN ($tpIdList)
           AND ri.to_usertype='company' AND ri.date BETWEEN ? AND ?
         GROUP BY ri.from_userid",
        'ss', [$from, $to]);
    foreach ($purchaseReturnRows as $r) { $purchaseReturnByTp[(int)$r['tp_id']] = (float)$r['qty']; }

    // Napkin-only purchased amount per TP — used for the Target/Achievement/
    // Balance columns below (Lumi Baby Diaper purchases don't count toward
    // the Firka target); "Value Purchased" itself still shows the full amount.
    $napkinPurchaseByTp = [];
    $napkinPurchaseRows = call_rows($db_conn,
        "SELECT ti.territory_partner_id tp_id, COALESCE(SUM(tii.amount),0) amt
         FROM tp_invoice_items tii JOIN tp_invoices ti ON ti.id=tii.tp_invoice_id
         JOIN products p ON p.id = tii.product_id
         WHERE ti.territory_partner_id IN ($tpIdList) AND ti.invoice_date BETWEEN ? AND ? AND COALESCE(p.category,'') != 'diaper'
         GROUP BY ti.territory_partner_id",
        'ss', [$from, $to]);
    foreach ($napkinPurchaseRows as $r) { $napkinPurchaseByTp[(int)$r['tp_id']] = (float)$r['amt']; }

    // Napkin/Diaper split of "Qty Purchased"/"Value Purchased" per TP —
    // powers the Napkin/Diaper toggle on "Purchases from Company" below.
    $purchaseByTpCat = ['napkin' => [], 'diaper' => []];
    foreach (['napkin' => "AND COALESCE(p.category,'') != 'diaper'", 'diaper' => "AND p.category = 'diaper'"] as $catKey => $catCond) {
        $pRows = call_rows($db_conn,
            "SELECT ti.territory_partner_id tp_id, COALESCE(SUM(tii.quantity),0) qty, COALESCE(SUM(tii.amount),0) amt
             FROM tp_invoice_items tii JOIN tp_invoices ti ON ti.id=tii.tp_invoice_id
             JOIN products p ON p.id = tii.product_id
             WHERE ti.territory_partner_id IN ($tpIdList) AND ti.invoice_date BETWEEN ? AND ? $catCond
             GROUP BY ti.territory_partner_id",
            'ss', [$from, $to]);
        foreach ($pRows as $r) {
            $purchaseByTpCat[$catKey][(int)$r['tp_id']] = ['qty' => (float)$r['qty'], 'amt' => (float)$r['amt']];
        }
    }

    // Per-TP Firka/location name + target amount — same join pattern as the
    // page-wide $overall_target calc, just grouped per TP instead of summed.
    $tpTargetByTp = []; $tpLocByTp = [];
    $tpTargetRows = call_rows($db_conn,
        "SELECT tpl.territory_partner_id tp_id,
                COALESCE(SUM(pln.target_amount),0) target,
                GROUP_CONCAT(DISTINCT pln.name ORDER BY pln.name SEPARATOR ', ') loc_names
         FROM territory_partner_locations tpl
         JOIN partner_location_nodes pln ON pln.id = tpl.location_id
         WHERE tpl.territory_partner_id IN ($tpIdList)
         GROUP BY tpl.territory_partner_id");
    foreach ($tpTargetRows as $r) {
        $tid = (int)$r['tp_id'];
        $tpTargetByTp[$tid] = (float)$r['target'];
        $tpLocByTp[$tid] = $r['loc_names'];
    }

    // ═══ "Your Sales via TP" — downstream sales + returns, per assigned TP ═══
    $downstreamCust = call_rows($db_conn,
        "SELECT i.user_id tp_id, COUNT(*) cnt, COALESCE(SUM(i.total-i.courier_charges),0) rev, COALESCE(SUM(ii.qty),0) qty
         FROM invoice i JOIN invoice_items ii ON ii.inv_id=i.inv_id
         WHERE i.user_type='territory_partner' AND i.sub_total>0 AND i.date BETWEEN ? AND ? AND i.user_id IN ($tpIdList)
         GROUP BY i.user_id",
        'ss', [$from, $to]);
    $downstreamShop = call_rows($db_conn,
        "SELECT ui.from_user_id tp_id, COUNT(*) cnt, COALESCE(SUM(ui.total-ui.courier_charges),0) rev, COALESCE(SUM(uii.qty),0) qty
         FROM user_invoice ui JOIN user_invoice_items uii ON uii.inv_id=ui.inv_id
         WHERE ui.from_user_type='territory_partner' AND ui.sub_total>0 AND ui.date BETWEEN ? AND ? AND ui.from_user_id IN ($tpIdList)
         GROUP BY ui.from_user_id",
        'ss', [$from, $to]);
    foreach ($downstreamCust as $r) {
        $tid = (int)$r['tp_id'];
        $downstreamByTp[$tid]['rev'] = ($downstreamByTp[$tid]['rev'] ?? 0) + (float)$r['rev'];
        $downstreamByTp[$tid]['qty'] = ($downstreamByTp[$tid]['qty'] ?? 0) + (float)$r['qty'];
        $downstreamByTp[$tid]['cust_rev'] = (float)$r['rev'];
        $downstreamByTp[$tid]['cust_qty'] = (float)$r['qty'];
    }
    foreach ($downstreamShop as $r) {
        $tid = (int)$r['tp_id'];
        $downstreamByTp[$tid]['rev'] = ($downstreamByTp[$tid]['rev'] ?? 0) + (float)$r['rev'];
        $downstreamByTp[$tid]['qty'] = ($downstreamByTp[$tid]['qty'] ?? 0) + (float)$r['qty'];
        $downstreamByTp[$tid]['shop_rev'] = (float)$r['rev'];
        $downstreamByTp[$tid]['shop_qty'] = (float)$r['qty'];
    }

    // Napkin/Diaper split of the same per-TP downstream figures — item-level
    // (joined to products), powers the Napkin/Diaper toggle on "Your Sales
    // via TP" below. Row list itself never changes with the toggle, only
    // these two numbers per row.
    $downstreamByTpCat = ['napkin' => [], 'diaper' => []];
    foreach (['napkin' => "AND COALESCE(p.category,'') != 'diaper'", 'diaper' => "AND p.category = 'diaper'"] as $catKey => $catCond) {
        $dCustRows = call_rows($db_conn,
            "SELECT i.user_id tp_id, COALESCE(SUM(ii.total),0) rev, COALESCE(SUM(ii.qty),0) qty
             FROM invoice_items ii JOIN invoice i ON i.inv_id=ii.inv_id JOIN products p ON p.id=ii.pr_id
             WHERE i.user_type='territory_partner' AND i.sub_total>0 AND i.date BETWEEN ? AND ? AND i.user_id IN ($tpIdList) $catCond
             GROUP BY i.user_id",
            'ss', [$from, $to]);
        $dShopRows = call_rows($db_conn,
            "SELECT ui.from_user_id tp_id, COALESCE(SUM(uii.total),0) rev, COALESCE(SUM(uii.qty),0) qty
             FROM user_invoice_items uii JOIN user_invoice ui ON ui.inv_id=uii.inv_id JOIN products p ON p.id=uii.pr_id
             WHERE ui.from_user_type='territory_partner' AND ui.sub_total>0 AND ui.date BETWEEN ? AND ? AND ui.from_user_id IN ($tpIdList) $catCond
             GROUP BY ui.from_user_id",
            'ss', [$from, $to]);
        foreach ($dCustRows as $r) {
            $tid = (int)$r['tp_id'];
            $downstreamByTpCat[$catKey][$tid]['rev'] = ($downstreamByTpCat[$catKey][$tid]['rev'] ?? 0) + (float)$r['rev'];
            $downstreamByTpCat[$catKey][$tid]['qty'] = ($downstreamByTpCat[$catKey][$tid]['qty'] ?? 0) + (float)$r['qty'];
        }
        foreach ($dShopRows as $r) {
            $tid = (int)$r['tp_id'];
            $downstreamByTpCat[$catKey][$tid]['rev'] = ($downstreamByTpCat[$catKey][$tid]['rev'] ?? 0) + (float)$r['rev'];
            $downstreamByTpCat[$catKey][$tid]['qty'] = ($downstreamByTpCat[$catKey][$tid]['qty'] ?? 0) + (float)$r['qty'];
        }
    }

    $downstreamReturnRows = call_rows($db_conn,
        "SELECT returnid, to_userid tp_id, MAX(total) total FROM user_return_stock
         WHERE to_usertype='territory_partner' AND to_userid IN ($tpIdList) AND `date` BETWEEN ? AND ?
         GROUP BY returnid, to_userid",
        'ss', [$from, $to]);
    foreach ($downstreamReturnRows as $r) {
        $tid = (int)$r['tp_id'];
        $downstreamReturnByTp[$tid]['amt'] = ($downstreamReturnByTp[$tid]['amt'] ?? 0) + (float)$r['total'];
    }
    $downstreamReturnQtyRows = call_rows($db_conn,
        "SELECT to_userid tp_id, COALESCE(SUM(qty),0) qty FROM user_return_stock_items
         WHERE to_usertype='territory_partner' AND to_userid IN ($tpIdList) AND `date` BETWEEN ? AND ?
         GROUP BY to_userid",
        'ss', [$from, $to]);
    foreach ($downstreamReturnQtyRows as $r) {
        $tid = (int)$r['tp_id'];
        $downstreamReturnByTp[$tid]['qty'] = ($downstreamReturnByTp[$tid]['qty'] ?? 0) + (float)$r['qty'];
    }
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
    <style>
        :root {
            --surface-1: #ffffff; --page-plane: #f7f7f6; --text-primary: #0b0b0b;
            --text-secondary: #52514e; --text-muted: #898781; --gridline: #e1e0d9; --border: rgba(11,11,11,0.10);
            --blue: #2a78d6; --blue-tint: #eaf2fc; --good: #0ca30c; --good-tint: #e5f7e5;
            --critical: #d03b3b; --critical-tint: #fbe6e6;
        }
        body { background: var(--page-plane); }
        .section-nav { position: sticky; top: 0; z-index: 20; background: var(--surface-1); border: 1px solid var(--border); border-radius: 10px; padding: 8px 10px; margin-bottom: 22px; display: flex; gap: 4px; overflow-x: auto; box-shadow: 0 1px 2px rgba(11,11,11,0.03); }
        .section-nav a { flex: 0 0 auto; padding: 7px 14px; border-radius: 7px; font-size: 12.5px; font-weight: 600; color: var(--text-secondary); text-decoration: none; white-space: nowrap; transition: background .12s, color .12s; }
        .section-nav a:hover { background: var(--page-plane); color: var(--text-primary); }
        .section-nav a.active { background: var(--blue-tint); color: var(--blue); }
        .mis-section { scroll-margin-top: 90px; }
        .mt { width:100%; border-collapse:collapse; font-size:13px; }
        .mt th { background:#f7f7f6; font-weight:600; color:#52514e; padding:8px 11px; text-align:left; border-bottom:1px solid #e1e0d9; white-space:nowrap; font-size:11.5px; text-transform:uppercase; letter-spacing:.3px; }
        .mt td { padding:7px 11px; border-bottom:1px solid #e1e0d9; vertical-align:middle; }
        .mt tr:hover td { background:#f7f7f6; }
        .kpi-card { background: var(--surface-1); border: 1px solid var(--border); border-radius: 12px; padding: 18px 20px 18px 22px; position: relative; overflow: hidden; height: 100%; box-shadow: 0 1px 2px rgba(11,11,11,0.03); }
        .kpi-card::before { content:''; position:absolute; left:0; top:0; bottom:0; width:4px; background: var(--kpi-accent, var(--blue)); }
        .kpi-card .kpi-ico { width:32px; height:32px; border-radius:9px; display:flex; align-items:center; justify-content:center; background: var(--kpi-tint, var(--blue-tint)); color: var(--kpi-accent, var(--blue)); font-size:17px; position:absolute; right:16px; top:16px; }
        .kpi-card .kpi-t  { font-size: 11.5px; text-transform: uppercase; letter-spacing: .6px; font-weight:700; color: var(--text-secondary); padding-right:40px; }
        .equation-row { display:flex; align-items:stretch; gap:10px; flex-wrap:wrap; margin-bottom:14px; }
        .equation-row .kpi-card { flex:1 1 220px; }
        .equation-op { display:flex; align-items:center; justify-content:center; font-size:26px; font-weight:300; color: var(--text-muted); flex:0 0 auto; padding:0 2px; }
        .equation-op.eq { color: var(--text-secondary); font-weight:600; }
        .kpi-multi { margin-top:10px; }
        .kpi-multi > div { display:flex; justify-content:space-between; align-items:baseline; padding:5px 0; border-bottom:1px dashed var(--gridline); font-size:13px; color: var(--text-secondary); }
        .kpi-multi > div:last-child { border-bottom:none; padding-top:8px; font-size:15px; }
        .kpi-multi > div:last-child b { font-size:17px; color: var(--text-primary); }
        .kpi-multi b { font-weight:700; color: var(--text-primary); }
        .mis-filter { background: var(--surface-1); border: 1px solid var(--border); border-radius: 10px; padding: 14px 18px; margin-bottom: 14px; }
        .preset-btn { padding:4px 13px; border-radius:20px; border:1.5px solid var(--blue); color:var(--blue); background:var(--surface-1); font-size:12px; cursor:pointer; text-decoration:none; display:inline-block; }
        .preset-btn.active, .preset-btn:hover { background:var(--blue); color:#fff; border-color:var(--blue); }
        .ff-status-btn { padding:4px 13px; border-radius:20px; border:1.5px solid #9ca3af; color:#4b5563; background:#fff; font-size:12px; cursor:pointer; }
        .ff-status-btn.active { background:#4b5563; color:#fff; border-color:#4b5563; }
        .tp-name-cell { cursor: pointer; color: var(--blue); font-weight: 600; text-decoration: underline dotted; }
        .snote { font-size:12px; color:var(--text-muted); margin-bottom:10px; }
        .col-toggle-btn { border:1px solid var(--blue); background:#fff; color:var(--blue); font-size:10.5px; font-weight:700; padding:1px 7px; border-radius:10px; cursor:pointer; margin-top:3px; }
        .col-toggle-btn.active, .col-toggle-btn:hover { background:var(--blue); color:#fff; }
        .pbar { height:7px; border-radius:4px; background: var(--blue-tint); overflow:hidden; }
        .pbar .pf { height:100%; border-radius:4px; background: var(--blue); }

        /* ── Mobile responsiveness ─────────────────────────────────────── */
        @media (max-width: 768px) {
            .mis-filter form { flex-direction: column; align-items: stretch !important; }
            .mis-filter form > div { width: 100% !important; }
            .mis-filter select, .mis-filter input { width: 100% !important; }
            .mis-filter form > div[style*="margin-left:auto"] { margin-left: 0 !important; justify-content: flex-start !important; }
            .kpi-card { margin-bottom: 12px; }
            .section-nav { overflow-x: auto; flex-wrap: nowrap; -webkit-overflow-scrolling: touch; }
            .section-nav a { white-space: nowrap; }
            .equation-row { flex-direction: column; }
            .equation-row .equation-op { display: none; }
            .mt { font-size: 12px; }
        }
        @media (max-width: 480px) {
            .page-description h1 { font-size: 20px; }
            .kpi-multi b { font-size: 15px; }
        }
    </style>
    <?php if ($embed): ?>
    <style>
        .app-sidebar { display: none !important; }
        .app-container { margin-left: 0 !important; width: 100% !important; }
        /* .app-content's margin-top is normally there to clear the fixed
           header we just removed — without this it leaves a tall blank gap
           above the page title instead. */
        .app-content { margin-top: 0 !important; }
        .app-content .page-description { padding: 15px 0 !important; margin-bottom: 15px !important; }
    </style>
    <?php endif; ?>
</head>
<body<?php echo $embed ? ' class="sbdm-embed"' : ''; ?>>
<div class="app align-content-stretch d-flex flex-wrap">
    <?php if (!$embed): ?>
    <div class="app-sidebar">
        <?php include("logo.php"); ?>
        <?php include("femi_menu.php"); ?>
    </div>
    <?php endif; ?>
    <div class="app-container">
        <?php if (!$embed) include("app-header.php"); ?>
        <div class="app-content">
            <div class="content-wrapper">
                <div class="container-fluid">
                    <div class="row mb-2">
                        <div class="col">
                            <div class="page-description" style="margin-left:-10px;">
                                <h1>
                                    <i class="material-icons-outlined" style="vertical-align:middle;margin-right:6px;">dashboard</i>
                                    Dashboard — <?php echo $viewingOther ? htmlspecialchars($viewBdmName) . "'s TPs" : 'Your TPs'; ?>
                                </h1>
                            </div>
                        </div>
                    </div>

                    <?php if ($viewingOther && !$embed): ?>
                        <div class="alert alert-info" style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;">
                            <span><i class="material-icons-outlined" style="vertical-align:middle;font-size:17px;">visibility</i> Viewing <b><?php echo htmlspecialchars($viewBdmName); ?>'s</b> dashboard (read-only)<?php echo $filter_district ? ' — <b>' . htmlspecialchars($filter_district) . '</b> district only' : ''; ?>.</span>
                            <a href="<?php echo htmlspecialchars($viewBackUrl); ?>" class="btn btn-sm" style="background:#fff;color:#0b5ed7;font-weight:700;border:none;box-shadow:0 1px 4px rgba(0,0,0,.15);">&larr; Back to Our Team Report</a>
                        </div>
                    <?php endif; ?>

                    <?php if (!$hasTps): ?>
                        <div class="alert alert-info">No Territory Partners are assigned to your districts yet. Contact your admin if this looks wrong.</div>
                    <?php else: ?>

                    <?php if ($embed): ?>
                    <!-- Embedded in company's Sales BDM report tab, whose own
                         filter bar (Sales BDM / District / TP / From / To /
                         Search) already drives tp_id/from/to via the iframe's
                         URL — this page's own matching controls would just
                         be a confusing duplicate, so only the read-only
                         summary line shows here. -->
                    <div class="mis-filter">
                        <div style="font-size:12px;color:#888;">
                            <?php if ($filter_tp_id>0): ?>
                            Filtered by TP: <b><?php echo htmlspecialchars($tpNameMap[$filter_tp_id] ?? ''); ?></b> &nbsp;|&nbsp;
                            <?php endif; ?>
                            Period: <b><?php echo date('d M Y', strtotime($from)); ?></b> to <b><?php echo date('d M Y', strtotime($to)); ?></b> &nbsp;|&nbsp;
                            <?php echo count($tpIds); ?> TP(s) in your districts
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="mis-filter">
                        <form method="get" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">
                            <div>
                                <label style="font-size:12px;font-weight:600;display:block;margin-bottom:3px;">Territory Partner</label>
                                <select name="tp_id" class="form-control form-control-sm" style="width:200px;" onchange="this.form.submit()">
                                    <option value="0">All Territory Partners</option>
                                    <?php foreach ($tpNameMap as $tid => $tname): ?>
                                        <option value="<?php echo $tid; ?>" <?php echo $filter_tp_id===$tid?'selected':''; ?>><?php echo htmlspecialchars($tname); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label style="font-size:12px;font-weight:600;display:block;margin-bottom:3px;">From</label>
                                <input type="date" name="from" value="<?php echo htmlspecialchars($from); ?>" class="form-control form-control-sm" style="width:145px;">
                            </div>
                            <div>
                                <label style="font-size:12px;font-weight:600;display:block;margin-bottom:3px;">To</label>
                                <input type="date" name="to" value="<?php echo htmlspecialchars($to); ?>" class="form-control form-control-sm" style="width:145px;">
                            </div>
                            <div>
                                <label style="font-size:12px;font-weight:600;display:block;margin-bottom:3px;">&nbsp;</label>
                                <button type="submit" class="btn btn-primary btn-sm">Apply</button>
                            </div>
                            <div style="margin-left:auto;display:flex;gap:6px;align-items:flex-end;flex-wrap:wrap;">
                                <?php $presetQs = $filter_tp_id > 0 ? "&tp_id={$filter_tp_id}" : ''; ?>
                                <a href="?preset=today<?php echo $presetQs; ?>" class="preset-btn <?php echo $preset==='today'?'active':''; ?>">Today</a>
                                <a href="?preset=week<?php echo $presetQs; ?>" class="preset-btn <?php echo $preset==='week'?'active':''; ?>">This Week</a>
                                <a href="?preset=month<?php echo $presetQs; ?>" class="preset-btn <?php echo $preset==='month'?'active':''; ?>">This Month</a>
                                <a href="?preset=year<?php echo $presetQs; ?>" class="preset-btn <?php echo $preset==='year'?'active':''; ?>">This Year</a>
                            </div>
                        </form>
                        <div style="font-size:12px;color:#888;margin-top:7px;">
                            <?php if ($filter_tp_id>0): ?>
                            Filtered by TP: <b><?php echo htmlspecialchars($tpNameMap[$filter_tp_id] ?? ''); ?></b> &nbsp;|&nbsp;
                            <?php endif; ?>
                            Period: <b><?php echo date('d M Y', strtotime($from)); ?></b> to <b><?php echo date('d M Y', strtotime($to)); ?></b> &nbsp;|&nbsp;
                            <?php echo count($tpIds); ?> TP(s) in your districts
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- ── SECTION NAVIGATION (quick jump) ─────────────────── -->
                    <nav class="section-nav" id="sectionNav">
                        <a href="#sec-overview">Overview</a>
                        <a href="#sec-products">Products</a>
                        <a href="#sec-advance">Advance from Company</a>
                        <a href="#sec-purchases">Purchases from Company</a>
                        <a href="#sec-yoursales">Your Sales via TP</a>
                    </nav>

                    <!-- ══ District / Firka coverage — how much of your territory has a TP yet ══ -->
                    <div class="row mb-3">
                        <div class="col-md-3 col-sm-6">
                            <div class="kpi-card" style="--kpi-accent:var(--blue);--kpi-tint:var(--blue-tint);">
                                <i class="material-icons-outlined kpi-ico">public</i>
                                <div class="kpi-t">Districts Assigned</div>
                                <div class="kpi-multi"><div><b><?php echo $district_count; ?></b></div></div>
                            </div>
                        </div>
                        <div class="col-md-3 col-sm-6">
                            <div class="kpi-card" style="--kpi-accent:#6b7280;--kpi-tint:#f3f4f6;">
                                <i class="material-icons-outlined kpi-ico">grid_view</i>
                                <div class="kpi-t">Total Firkas</div>
                                <div class="kpi-multi"><div><b><?php echo $firka_total_count; ?></b></div></div>
                            </div>
                        </div>
                        <div class="col-md-3 col-sm-6">
                            <div class="kpi-card" style="--kpi-accent:var(--good);--kpi-tint:var(--good-tint);">
                                <i class="material-icons-outlined kpi-ico">check_circle</i>
                                <div class="kpi-t">Filled Firkas</div>
                                <div class="kpi-multi"><div><b><?php echo $firka_filled_count; ?></b></div></div>
                                <p class="snote" style="margin:6px 0 0;">Has at least one Territory Partner assigned.</p>
                            </div>
                        </div>
                        <div class="col-md-3 col-sm-6">
                            <div class="kpi-card" id="unassignedFirkasCard" style="--kpi-accent:var(--critical);--kpi-tint:var(--critical-tint);cursor:pointer;" title="Click to see the unassigned Firkas in your districts">
                                <i class="material-icons-outlined kpi-ico">error_outline</i>
                                <div class="kpi-t">Unassigned Firkas</div>
                                <div class="kpi-multi"><div><b><?php echo $firka_unassigned_count; ?></b></div></div>
                                <p class="snote" style="margin:6px 0 0;">No Territory Partner assigned yet.</p>
                                <button type="button" style="margin-top:8px;background:linear-gradient(135deg,#667eea 0%,#764ba2 100%);color:#fff;border:none;border-radius:6px;padding:6px 14px;font-size:12px;font-weight:600;display:inline-flex;align-items:center;gap:5px;">
                                    <i class="material-icons-outlined" style="font-size:15px;">visibility</i> View Firkas
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- ══ TP coverage — Total / Active / Inactive / New, each with its own Target Amount ══ -->
                    <div class="row mb-3">
                        <div class="col-md-2 col-sm-6">
                            <div class="kpi-card" style="--kpi-accent:var(--blue);--kpi-tint:var(--blue-tint);">
                                <i class="material-icons-outlined kpi-ico">groups</i>
                                <div class="kpi-t">Total TPs</div>
                                <div class="kpi-multi">
                                    <div><b><?php echo $tp_total_count; ?></b></div>
                                    <div><span>Target Amount</span><b>&#8377;<?php echo inr_format($tp_target_active + $tp_target_inactive, 0); ?></b></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4 col-sm-6">
                            <div class="kpi-card" id="activeTpsCard" style="--kpi-accent:var(--good);--kpi-tint:var(--good-tint);">
                                <i class="material-icons-outlined kpi-ico">check_circle</i>
                                <div class="kpi-t">Active TPs</div>
                                <div class="kpi-multi">
                                    <div><b><?php echo $tp_active_count; ?></b></div>
                                    <div><span>Target Amount</span><b>&#8377;<?php echo inr_format($tp_target_active, 0); ?></b></div>
                                </div>
                                <div style="margin-top:8px;padding-top:8px;border-top:1px solid #f1f0ec;font-size:12px;">
                                    <div>
                                        <span style="color:#6b7280;">Fully Paid (TPs)</span>
                                        <b style="color:var(--good);"><?php echo $tp_fp_count; ?> / <?php echo $tp_active_count; ?></b>
                                        <b style="color:var(--good);">(<?php echo $tp_fp_count_pct; ?>%)</b>
                                    </div>
                                    <div style="margin-top:3px;">
                                        <span style="color:#6b7280;">Advance Paid / Target</span>
                                        <b>&#8377;<?php echo inr_format($tp_raw_amount, 0); ?></b> / &#8377;<?php echo inr_format($tp_target_active, 0); ?>
                                        <b style="color:var(--good);">(<?php echo $tp_raw_amount_pct; ?>%)</b>
                                    </div>
                                    <div style="margin-top:3px;">
                                        <span style="color:#6b7280;">Advance Paid (capped) / Target</span>
                                        <b>&#8377;<?php echo inr_format($tp_capped_amount, 0); ?></b> / &#8377;<?php echo inr_format($tp_target_active, 0); ?>
                                        <b style="color:var(--good);">(<?php echo $tp_capped_amount_pct; ?>%)</b>
                                    </div>
                                </div>
                                <div style="display:flex;gap:6px;margin-top:8px;">
                                    <button type="button" id="activeTpsViewBtn" style="background:linear-gradient(135deg,#667eea 0%,#764ba2 100%);color:#fff;border:none;border-radius:5px;padding:3px 9px;font-size:10.5px;font-weight:600;display:inline-flex;align-items:center;gap:3px;">
                                        <i class="material-icons-outlined" style="font-size:12px;">visibility</i> Monthly
                                    </button>
                                    <button type="button" id="filledFirkasWeeklyBtn" data-href="filled-firkas.php?month=<?php echo urlencode(date('Y-m', strtotime($from))); ?><?php echo $viewingOther && !empty($_GET['view_bdm_id']) ? '&view_bdm_id=' . urlencode($_GET['view_bdm_id']) : ''; ?><?php echo $embed ? '&embed=1' : ''; ?>" title="Click to see the Territory Partners in your filled Firkas" style="background:linear-gradient(135deg,#667eea 0%,#764ba2 100%);color:#fff;border:none;border-radius:5px;padding:3px 9px;font-size:10.5px;font-weight:600;display:inline-flex;align-items:center;gap:3px;">
                                        <i class="material-icons-outlined" style="font-size:12px;">visibility</i> Weekly
                                    </button>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3 col-sm-6">
                            <div class="kpi-card" style="--kpi-accent:var(--critical);--kpi-tint:var(--critical-tint);">
                                <i class="material-icons-outlined kpi-ico">cancel</i>
                                <div class="kpi-t">Inactive TPs</div>
                                <div class="kpi-multi">
                                    <div><b><?php echo $tp_inactive_count; ?></b></div>
                                    <div><span>Target Amount</span><b>&#8377;<?php echo inr_format($tp_target_inactive, 0); ?></b></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3 col-sm-6">
                            <div class="kpi-card" id="newTpsCard" style="--kpi-accent:#8b5cf6;--kpi-tint:#ede9fe;<?php echo $tp_new_count > 0 ? 'cursor:pointer;' : ''; ?>" title="<?php echo $tp_new_count > 0 ? 'Click to see who was onboarded' : ''; ?>">
                                <i class="material-icons-outlined kpi-ico">person_add</i>
                                <div class="kpi-t">New TPs</div>
                                <div class="kpi-multi"><div><b><?php echo $tp_new_count; ?></b></div></div>
                                <p class="snote" style="margin:6px 0 0;">Onboarded between <?php echo date('d M', strtotime($from)); ?>–<?php echo date('d M Y', strtotime($to)); ?>.</p>
                            </div>
                        </div>
                    </div>

                    <!-- New TPs Modal -->
                    <div class="modal fade" id="newTpsModal" tabindex="-1" aria-labelledby="newTpsModalLabel" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-scrollable modal-lg">
                            <div class="modal-content">
                                <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                                    <h6 class="modal-title" id="newTpsModalLabel" style="font-weight:600;color:#1f2937;">
                                        <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#8b5cf6;">person_add</i>
                                        New Territory Partners
                                    </h6>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body" style="padding:14px 20px;overflow-x:auto;">
                                    <table class="mt">
                                        <thead><tr><th>S.No</th><th>Date</th><th>Name</th><th>Target Amount</th><th>Firka</th></tr></thead>
                                        <tbody>
                                        <?php if (empty($newTpRows)): ?>
                                            <tr><td colspan="5" class="text-muted">No new Territory Partners in this period.</td></tr>
                                        <?php else: $__ntSno = 0; foreach ($newTpRows as $__nt): $__ntSno++; ?>
                                            <tr>
                                                <td><?php echo $__ntSno; ?></td>
                                                <td style="white-space:nowrap;"><?php echo date('d M Y', strtotime($__nt['created_at'])); ?></td>
                                                <td><span style="font-weight:600;"><?php echo htmlspecialchars($__nt['name']); ?></span><br><small style="color:#9ca3af;"><?php echo htmlspecialchars($__nt['tp_id']); ?></small></td>
                                                <td><?php echo $__nt['target'] > 0 ? '&#8377;' . inr_format($__nt['target'], 0) : '—'; ?></td>
                                                <td style="font-size:12px;color:#666;"><?php echo htmlspecialchars($__nt['firka_names']); ?></td>
                                            </tr>
                                        <?php endforeach; endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ══ Overview — District Total Target / Payment, then Sales / Returns / Total Turnover ══ -->
                    <div class="mis-section" id="sec-overview">
                    <?php
                        $tgtAccent = $overall_target_pct >= 100 ? 'var(--good)' : ($overall_target_pct >= 50 ? '#eab308' : 'var(--critical)');
                    ?>
                    <?php
                        // Only the part of this period's Napkin Purchase that was
                        // actually funded by THIS period's advance counts against
                        // it — the part already funded by an earlier period's
                        // leftover balance ($prevAdvanceUsed) shouldn't be deducted
                        // twice (once against that earlier period, once again
                        // here). Without this correction, a TP whose spend was
                        // genuinely covered read as a shortfall just because part
                        // of the money came from an older payment.
                        $overall_available_advance = $overall_achieved - max(0, $overall_napkin_purchased - $prevAdvanceUsed);
                    ?>
                    <div class="row mb-3">
                        <div class="col-md-6 col-sm-12">
                            <div class="kpi-card" style="--kpi-accent:var(--blue);--kpi-tint:var(--blue-tint);">
                                <i class="material-icons-outlined kpi-ico">map</i>
                                <div class="kpi-t">District Total Target</div>
                                <div class="kpi-multi">
                                    <div><span>All Firkas in your districts</span><b>&#8377;<?php echo inr_format($district_total_target, 0); ?></b></div>
                                    <div><span style="color:var(--good);">Active Firkas</span><b style="color:var(--good);">&#8377;<?php echo inr_format($target_active_amount, 0); ?></b></div>
                                    <div><span style="color:#eab308;">Inactive Firkas</span><b style="color:#eab308;">&#8377;<?php echo inr_format($target_inactive_amount, 0); ?></b></div>
                                    <div><span style="color:var(--critical);">Unassigned Firkas</span><b style="color:var(--critical);">&#8377;<?php echo inr_format($target_unassigned_amount, 0); ?></b></div>
                                </div>
                                <p class="snote" style="margin:6px 0 0;">Includes every Firka's target in your assigned districts — even ones with no TP, or an inactive TP.</p>
                            </div>
                        </div>
                        <div class="col-md-6 col-sm-12">
                            <div class="kpi-card" style="--kpi-accent:#8b5cf6;--kpi-tint:#ede9fe;">
                                <i class="material-icons-outlined kpi-ico">payments</i>
                                <div class="kpi-t">Payment</div>
                                <div class="kpi-multi">
                                    <div><span>Total Target Amount</span><b>&#8377;<?php echo inr_format($overall_target, 0); ?></b></div>
                                    <div><span>Advance Payment</span><b><a href="#" id="advanceByWeekLink" data-bs-toggle="modal" data-bs-target="#advanceByWeekModal" style="color:#8b5cf6;text-decoration:underline dotted;">&#8377;<?php echo inr_format($overall_achieved, 0); ?></a></b></div>
                                    <div><span>%</span><b style="color:<?php echo $tgtAccent; ?>;"><?php echo $overall_target_pct; ?>%</b></div>
                                    <div><span>Napkin Purchase</span><b>&#8377;<?php echo inr_format($overall_napkin_purchased, 0); ?></b></div>
                                    <?php if ($prevAdvanceUsed > 0): ?>
                                    <div>
                                        <span>Previous Month Advance</span>
                                        <b><a href="#" id="prevAdvanceLink" data-bs-toggle="modal" data-bs-target="#prevAdvanceModal" style="color:#8b5cf6;text-decoration:underline dotted;">&#8377;<?php echo inr_format($prevAdvanceUsed, 0); ?></a></b>
                                    </div>
                                    <?php endif; ?>
                                    <div><span>Available Advance Payment</span><b>&#8377;<?php echo inr_format($overall_available_advance, 0); ?></b></div>
                                </div>
                                <p class="snote" id="paymentNoteText" style="margin:6px 0 0;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">% is Advance Payment against Total Target Amount. Previous Month Advance = this period's purchases that were actually funded by advance paid in an earlier period (click to see who). Available Advance Payment = Advance Payment received minus only the Napkin Purchase funded by THIS period's advance (Napkin Purchase minus Previous Month Advance) — spend already covered by an older payment isn't deducted twice.</p>
                                <button type="button" id="paymentNoteToggle" style="border:none;background:none;color:var(--blue);font-size:11px;font-weight:600;cursor:pointer;padding:2px 0;margin-top:2px;">more</button>
                                <script>
                                document.getElementById('paymentNoteToggle').addEventListener('click', function () {
                                    var p = document.getElementById('paymentNoteText');
                                    var isClamped = p.style.webkitLineClamp === '2';
                                    if (isClamped) {
                                        p.style.webkitLineClamp = 'unset';
                                        p.style.overflow = 'visible';
                                        this.textContent = 'less';
                                    } else {
                                        p.style.webkitLineClamp = '2';
                                        p.style.overflow = 'hidden';
                                        this.textContent = 'more';
                                    }
                                });
                                </script>
                            </div>
                        </div>
                    </div>

                    <!-- ══ Previous Month Advance — who paid earlier, what it funded this period ══ -->
                    <div class="modal fade" id="prevAdvanceModal" tabindex="-1" aria-labelledby="prevAdvanceModalLabel" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-scrollable modal-lg">
                            <div class="modal-content">
                                <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                                    <h6 class="modal-title" id="prevAdvanceModalLabel" style="font-weight:600;color:#1f2937;">
                                        <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#8b5cf6;">history</i>
                                        Previous Month Advance — Used This Period
                                    </h6>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body" style="padding:14px 20px;">
                                    <p class="snote" style="margin:0 0 12px;">TPs who paid Napkin advance in an earlier period, and whose leftover balance funded an invoice dated <?php echo date('d M Y', strtotime($from)); ?>–<?php echo date('d M Y', strtotime($to)); ?>.</p>
                                    <div style="overflow-x:auto;">
                                    <table class="mt" style="min-width:640px;">
                                        <thead><tr><th>TP</th><th>Advance Paid On</th><th style="text-align:right;">Amount Used</th><th>Invoice #</th><th>Invoice Date</th></tr></thead>
                                        <tbody>
                                        <?php foreach ($prevAdvanceUsedRows as $par): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($par['tp_name']); ?><div style="font-size:11px;color:#9ca3af;"><?php echo htmlspecialchars($par['tp_code']); ?></div></td>
                                                <td><?php echo date('d M Y', strtotime($par['payment_date'])); ?></td>
                                                <td style="text-align:right;">&#8377;<?php echo inr_format($par['deducted_amount'], 2); ?></td>
                                                <td><?php echo htmlspecialchars($par['invoice_number']); ?></td>
                                                <td><?php echo date('d M Y', strtotime($par['invoice_date'])); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                        <tfoot><tr style="font-weight:700;border-top:2px solid var(--gridline);">
                                            <td colspan="2">Total</td>
                                            <td style="text-align:right;">&#8377;<?php echo inr_format($prevAdvanceUsed, 2); ?></td>
                                            <td colspan="2"></td>
                                        </tr></tfoot>
                                    </table>
                                    </div>
                                </div>
                                <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ══ Advance Payment — by calendar-day band (1-7 / 8-14 / 15-21 / 22-end) ══ -->
                    <div class="modal fade" id="advanceByWeekModal" tabindex="-1" aria-labelledby="advanceByWeekModalLabel" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered">
                            <div class="modal-content">
                                <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                                    <h6 class="modal-title" id="advanceByWeekModalLabel" style="font-weight:600;color:#1f2937;">
                                        <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#8b5cf6;">calendar_view_week</i>
                                        Advance Payment — by Week
                                    </h6>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body" style="padding:14px 20px;">
                                    <p class="snote" style="margin:0 0 12px;">Napkin advance payments dated <?php echo date('d M Y', strtotime($from)); ?>–<?php echo date('d M Y', strtotime($to)); ?>, split by the day-of-month it was paid on.</p>
                                    <table class="mt">
                                        <thead><tr><th>Days</th><th style="text-align:right;">Payments</th><th style="text-align:right;">Amount</th></tr></thead>
                                        <tbody>
                                        <?php
                                            $_weekLastDay = (int)date('t', strtotime($from));
                                            $_weekLabels = [1 => 'Week 1 (Day 1–7)', 2 => 'Week 2 (Day 8–14)', 3 => 'Week 3 (Day 15–21)', 4 => 'Week 4 (Day 22–' . $_weekLastDay . ')'];
                                            foreach ($_weekLabels as $_wk => $_label):
                                        ?>
                                            <tr>
                                                <td><?php echo $_label; ?></td>
                                                <td style="text-align:right;"><?php echo (int)$advanceByWeekBandCount[$_wk]; ?></td>
                                                <td style="text-align:right;">&#8377;<?php echo inr_format($advanceByWeekBand[$_wk], 2); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                        <tfoot><tr style="font-weight:700;border-top:2px solid var(--gridline);">
                                            <td>Total</td>
                                            <td style="text-align:right;"><?php echo array_sum($advanceByWeekBandCount); ?></td>
                                            <td style="text-align:right;">&#8377;<?php echo inr_format($overall_achieved, 2); ?></td>
                                        </tr></tfoot>
                                    </table>
                                </div>
                                <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin:6px 0 8px;">
                        <h3 style="font-size:16px;font-weight:700;margin:0;">Overview — Your TPs' Downstream Sales</h3>
                        <div id="overviewCatToggle" style="display:flex;gap:6px;">
                            <button type="button" class="ov-cat-btn active" data-cat="all">All</button>
                            <button type="button" class="ov-cat-btn" data-cat="napkin">Napkin</button>
                            <button type="button" class="ov-cat-btn" data-cat="diaper">Diaper</button>
                        </div>
                    </div>
                    <style>
                        .ov-cat-btn { padding:5px 14px; border-radius:20px; border:1.5px solid var(--blue); color:var(--blue); background:#fff; font-size:12px; font-weight:600; cursor:pointer; }
                        .ov-cat-btn.active { background:var(--blue); color:#fff; }
                        .mis-pagination { display:flex; align-items:center; justify-content:flex-end; gap:6px; margin-top:10px; flex-wrap:wrap; }
                        .mis-pagination button { padding:4px 11px; border-radius:6px; border:1px solid var(--gridline,#e5e7eb); background:#fff; color:#374151; font-size:12.5px; font-weight:600; cursor:pointer; }
                        .mis-pagination button.active { background:var(--blue); border-color:var(--blue); color:#fff; }
                        .mis-pagination button:disabled { opacity:.4; cursor:default; }
                        .mis-pagination .mis-pg-info { font-size:12px; color:#6b7280; margin-right:6px; }
                    </style>
                    <div class="equation-row">
                        <div class="kpi-card" style="--kpi-accent:var(--blue);--kpi-tint:var(--blue-tint);">
                            <i class="material-icons-outlined kpi-ico">payments</i>
                            <div class="kpi-t">Sales</div>
                            <div class="kpi-multi">
                                <div><span>Amount</span><b>&#8377;<span id="ovSalesAmt"><?php echo inr_format($gross_revenue, 0); ?></span></b></div>
                                <div><span>Invoices</span><b><span id="ovSalesInv"><?php echo inr_format($total_invoices, 0); ?></span></b></div>
                                <div><span>Units</span><b><span id="ovSalesUnits"><?php echo inr_format($total_units, 0); ?></span></b></div>
                            </div>
                        </div>
                        <div class="equation-op">&minus;</div>
                        <div class="kpi-card" style="--kpi-accent:var(--critical);--kpi-tint:var(--critical-tint);">
                            <i class="material-icons-outlined kpi-ico">keyboard_return</i>
                            <div class="kpi-t">Returns</div>
                            <div class="kpi-multi">
                                <div><span>Amount</span><b>&#8377;<span id="ovRetAmt"><?php echo inr_format($total_return_amt, 0); ?></span></b></div>
                                <div><span>Returns</span><b><span id="ovRetCount"><?php echo inr_format($total_returns, 0); ?></span></b></div>
                                <div><span>Quantity</span><b><span id="ovRetQty"><?php echo inr_format($total_return_qty, 0); ?></span></b></div>
                            </div>
                        </div>
                        <div class="equation-op eq">=</div>
                        <div class="kpi-card" style="--kpi-accent:var(--good);--kpi-tint:var(--good-tint);">
                            <i class="material-icons-outlined kpi-ico">account_balance_wallet</i>
                            <div class="kpi-t">Total Turnover</div>
                            <div class="kpi-multi">
                                <div><span>Amount</span><b>&#8377;<span id="ovTurnAmt"><?php echo inr_format($total_revenue, 0); ?></span></b></div>
                                <div><span>Quantity</span><b><span id="ovTurnQty"><?php echo inr_format($net_units, 0); ?></span></b></div>
                                <div><span>vs Prev Period</span><b id="ovGrowthWrap" style="color:<?php echo $revenue_growth>=0?'var(--good)':'var(--critical)'; ?>"><span id="ovGrowthArrow"><?php echo $revenue_growth>=0?'&#9650;':'&#9660;'; ?></span> <span id="ovGrowth"><?php echo abs($revenue_growth); ?></span>%</b></div>
                            </div>
                        </div>
                    </div>
                    <script>
                    (function () {
                        // One global Napkin/Diaper/All category — every toggle button on this
                        // page (Overview, Products, Purchases from Company, Your Sales via TP,
                        // Downstream Sales Customer vs Shop) is a mirror of the same control;
                        // clicking any of them re-renders every section together.
                        var ovData = <?php echo json_encode($overviewByCat); ?>;
                        function fmt(n) { return Math.round(n).toLocaleString('en-IN'); }

                        function renderOverview(cat) {
                            var d = ovData[cat];
                            if (!d) return;
                            document.getElementById('ovSalesAmt').textContent = fmt(d.amount);
                            document.getElementById('ovSalesInv').textContent = fmt(d.invoices);
                            document.getElementById('ovSalesUnits').textContent = fmt(d.units);
                            document.getElementById('ovRetAmt').textContent = fmt(d.return_amt);
                            document.getElementById('ovRetCount').textContent = fmt(d.return_count);
                            document.getElementById('ovRetQty').textContent = fmt(d.return_qty);
                            document.getElementById('ovTurnAmt').textContent = fmt(d.turnover_amt);
                            document.getElementById('ovTurnQty').textContent = fmt(d.turnover_qty);
                            document.getElementById('ovGrowth').textContent = Math.abs(d.growth);
                            document.getElementById('ovGrowthArrow').innerHTML = d.growth >= 0 ? '&#9650;' : '&#9660;';
                            document.getElementById('ovGrowthWrap').style.color = d.growth >= 0 ? 'var(--good)' : 'var(--critical)';

                            var cvs = {
                                cvsCustAmt: d.cust_amt.toFixed(2), cvsCustCnt: fmt(d.cust_cnt), cvsCustQty: fmt(d.cust_qty),
                                cvsShopAmt: d.shop_amt.toFixed(2), cvsShopCnt: fmt(d.shop_cnt), cvsShopQty: fmt(d.shop_qty),
                                cvsTotalAmt: d.amount.toFixed(2), cvsTotalCnt: fmt(d.invoices), cvsTotalQty: fmt(d.units)
                            };
                            Object.keys(cvs).forEach(function (id) {
                                var el = document.getElementById(id);
                                if (el) el.textContent = cvs[id];
                            });
                        }

                        function renderProducts(cat) {
                            window.productsCurrentCat = cat;
                            if (window.productsRender) {
                                window.productsCurrentPage = 1;
                                window.productsRender();
                            } else {
                                document.querySelectorAll('#productsCatTable tbody tr[data-cat]').forEach(function (tr) {
                                    tr.style.display = (cat === 'all' || tr.getAttribute('data-cat') === cat) ? '' : 'none';
                                });
                            }
                        }

                        function renderByCatCells(selector, cat) {
                            document.querySelectorAll(selector).forEach(function (td) {
                                var raw = td.getAttribute('data-by-cat');
                                if (!raw) return;
                                var d = JSON.parse(raw);
                                var val = d[cat] || 0;
                                var prefix = td.classList.contains('pc-amt') || td.classList.contains('ys-rev') ? '₹' : '';
                                var decimals = (td.classList.contains('pc-amt') || td.classList.contains('ys-rev')) ? 2 : 0;
                                var text = prefix + Number(val).toLocaleString('en-IN', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
                                if (td.querySelector('b')) { td.querySelector('b').textContent = text; }
                                else { td.textContent = text; }
                            });
                        }

                        function renderAll(cat) {
                            renderOverview(cat);
                            renderProducts(cat);
                            renderByCatCells('#purchasesCatTable .pc-qty', cat);
                            renderByCatCells('#purchasesCatTable .pc-amt', cat);
                            renderByCatCells('#yourSalesCatTable .ys-qty', cat);
                            renderByCatCells('#yourSalesCatTable .ys-rev', cat);
                            // Target Amount/Achievement/Balance are Napkin-only figures
                            // (no Diaper target concept exists) — hide them in Diaper view
                            // instead of showing a Napkin-based % that doesn't apply.
                            document.querySelectorAll('#purchasesCatTable .napkin-only-col').forEach(function (el) {
                                el.style.display = (cat === 'diaper') ? 'none' : '';
                            });
                        }

                        document.addEventListener('click', function (e) {
                            var btn = e.target.closest('.ov-cat-btn');
                            if (!btn) return;
                            var cat = btn.getAttribute('data-cat');
                            document.querySelectorAll('.ov-cat-btn').forEach(function (b) {
                                b.classList.toggle('active', b.getAttribute('data-cat') === cat);
                            });
                            renderAll(cat);
                        });
                    })();
                    </script>

                    </div><!-- /#sec-overview -->

                    <!-- ══ Products ══ -->
                    <div class="mis-section" id="sec-products">
                    <div class="row mb-3">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                                    <h5 class="card-title" style="margin:0;font-size:14px;">Products — Downstream Sales &amp; Returns</h5>
                                    <div class="ov-cat-mirror" style="display:flex;gap:6px;">
                                        <button type="button" class="ov-cat-btn active" data-cat="all">All</button>
                                        <button type="button" class="ov-cat-btn" data-cat="napkin">Napkin</button>
                                        <button type="button" class="ov-cat-btn" data-cat="diaper">Diaper</button>
                                    </div>
                                </div>
                                <div class="card-body" style="overflow-x:auto;">
                                    <table class="mt" id="productsCatTable">
                                        <thead>
                                            <tr>
                                                <th>Product</th>
                                                <th class="col-cust-qty" style="display:none;">Customer Qty</th>
                                                <th class="col-shop-qty" style="display:none;">Shop Qty</th>
                                                <th>Total Qty<br><button type="button" class="col-toggle-btn" data-target="col-cust-qty col-shop-qty">Split</button></th>
                                                <th class="col-cust-svalue" style="display:none;">Customer Value</th>
                                                <th class="col-shop-svalue" style="display:none;">Shop Value</th>
                                                <th>Sales Value<br><button type="button" class="col-toggle-btn" data-target="col-cust-svalue col-shop-svalue">Value</button></th>
                                                <th class="col-cust-rqty" style="display:none;">Customer Ret. Qty</th>
                                                <th class="col-shop-rqty" style="display:none;">Shop Ret. Qty</th>
                                                <th>Total Ret. Qty<br><button type="button" class="col-toggle-btn" data-target="col-cust-rqty col-shop-rqty">Split</button></th>
                                                <th class="col-cust-rvalue" style="display:none;">Customer Ret. Value</th>
                                                <th class="col-shop-rvalue" style="display:none;">Shop Ret. Value</th>
                                                <th>Return Value<br><button type="button" class="col-toggle-btn" data-target="col-cust-rvalue col-shop-rvalue">Value</button></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                        <?php if (empty($product_sales)): ?>
                                            <tr><td colspan="13" class="text-muted">No sales in this period.</td></tr>
                                        <?php else: foreach ($product_sales as $ps):
                                            $pid = (int)$ps['pid'];
                                            $ret = $returns_by_pid[$pid] ?? ['qty' => 0, 'amt' => 0, 'cust_qty' => 0, 'cust_amt' => 0, 'shop_qty' => 0, 'shop_amt' => 0];
                                        ?>
                                            <tr data-cat="<?php echo htmlspecialchars($ps['category']); ?>">
                                                <td><?php echo htmlspecialchars($ps['productName']); ?></td>
                                                <td class="col-cust-qty" style="display:none;"><?php echo inr_format($ps['cust_qty'] ?? 0, 0); ?></td>
                                                <td class="col-shop-qty" style="display:none;"><?php echo inr_format($ps['shop_qty'] ?? 0, 0); ?></td>
                                                <td><b><?php echo inr_format($ps['total_qty'], 0); ?></b></td>
                                                <td class="col-cust-svalue" style="display:none;">&#8377;<?php echo inr_format($ps['cust_rev'] ?? 0, 2); ?></td>
                                                <td class="col-shop-svalue" style="display:none;">&#8377;<?php echo inr_format($ps['shop_rev'] ?? 0, 2); ?></td>
                                                <td><b>&#8377;<?php echo inr_format($ps['total_rev'], 2); ?></b></td>
                                                <td class="col-cust-rqty" style="display:none;"><?php echo inr_format($ret['cust_qty'] ?? 0, 0); ?></td>
                                                <td class="col-shop-rqty" style="display:none;"><?php echo inr_format($ret['shop_qty'] ?? 0, 0); ?></td>
                                                <td><b><?php echo inr_format($ret['qty'] ?? 0, 0); ?></b></td>
                                                <td class="col-cust-rvalue" style="display:none;">&#8377;<?php echo inr_format($ret['cust_amt'] ?? 0, 2); ?></td>
                                                <td class="col-shop-rvalue" style="display:none;">&#8377;<?php echo inr_format($ret['shop_amt'] ?? 0, 2); ?></td>
                                                <td><b>&#8377;<?php echo inr_format($ret['amt'] ?? 0, 2); ?></b></td>
                                            </tr>
                                        <?php endforeach; endif; ?>
                                        </tbody>
                                    </table>
                                    <div id="productsPagination" class="mis-pagination"></div>
                                    <script>
                                    (function () {
                                        // Shows only 5 products at a time — the rest via pagination.
                                        // Composes with the All/Napkin/Diaper toggle above (renderProducts()
                                        // in the Overview section's script defers to window.productsRender
                                        // once this has run), so filtering by category re-paginates against
                                        // just the matching rows, not the full unfiltered set.
                                        var pageSize = 5;
                                        var table = document.getElementById('productsCatTable');
                                        var tbody = table.querySelector('tbody');
                                        var allRows = Array.prototype.slice.call(tbody.querySelectorAll('tr[data-cat]'));
                                        var pager = document.getElementById('productsPagination');
                                        if (!allRows.length || !pager) return;

                                        window.productsCurrentPage = window.productsCurrentPage || 1;
                                        if (typeof window.productsCurrentCat === 'undefined') window.productsCurrentCat = 'all';

                                        function visibleRows() {
                                            var cat = window.productsCurrentCat || 'all';
                                            return allRows.filter(function (row) {
                                                return cat === 'all' || row.getAttribute('data-cat') === cat;
                                            });
                                        }

                                        window.productsRender = function () {
                                            var rows = visibleRows();
                                            var totalPages = Math.max(1, Math.ceil(rows.length / pageSize));
                                            if (window.productsCurrentPage > totalPages) window.productsCurrentPage = totalPages;
                                            allRows.forEach(function (row) { row.style.display = 'none'; });
                                            var start = (window.productsCurrentPage - 1) * pageSize;
                                            rows.slice(start, start + pageSize).forEach(function (row) { row.style.display = ''; });

                                            if (rows.length <= pageSize) { pager.innerHTML = ''; return; }
                                            var s = start + 1, e = Math.min(start + pageSize, rows.length);
                                            var html = '<span class="mis-pg-info">' + s + '–' + e + ' of ' + rows.length + '</span>';
                                            html += '<button type="button" data-pg="prev"' + (window.productsCurrentPage === 1 ? ' disabled' : '') + '>Prev</button>';
                                            for (var p = 1; p <= totalPages; p++) {
                                                html += '<button type="button" data-pg="' + p + '" class="' + (p === window.productsCurrentPage ? 'active' : '') + '">' + p + '</button>';
                                            }
                                            html += '<button type="button" data-pg="next"' + (window.productsCurrentPage === totalPages ? ' disabled' : '') + '>Next</button>';
                                            pager.innerHTML = html;
                                        };

                                        pager.addEventListener('click', function (e) {
                                            var btn = e.target.closest('button[data-pg]');
                                            if (!btn) return;
                                            var pg = btn.getAttribute('data-pg');
                                            var totalPages = Math.max(1, Math.ceil(visibleRows().length / pageSize));
                                            if (pg === 'prev') window.productsCurrentPage = Math.max(1, window.productsCurrentPage - 1);
                                            else if (pg === 'next') window.productsCurrentPage = Math.min(totalPages, window.productsCurrentPage + 1);
                                            else window.productsCurrentPage = parseInt(pg, 10);
                                            window.productsRender();
                                        });

                                        window.productsRender();
                                    })();
                                    </script>
                                </div>
                            </div>
                        </div>
                    </div>
                    </div><!-- /#sec-products -->

                    <div class="mis-section" id="sec-advance">
                    <div class="row mb-3">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                                    <h5 class="card-title" style="margin:0;font-size:14px;">Advance from Company — by TP</h5>
                                    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                                        <div id="advStatusFilter" style="display:flex;gap:5px;">
                                            <button type="button" class="adv-status-btn active" data-status="all" style="border:1px solid #e5e7eb;background:#4f46e5;color:#fff;border-radius:14px;padding:3px 11px;font-size:11px;font-weight:600;">All</button>
                                            <button type="button" class="adv-status-btn" data-status="fp" style="border:1px solid #e5e7eb;background:#fff;color:#374151;border-radius:14px;padding:3px 11px;font-size:11px;font-weight:600;" title="Fully Paid">FP</button>
                                            <button type="button" class="adv-status-btn" data-status="pp" style="border:1px solid #e5e7eb;background:#fff;color:#374151;border-radius:14px;padding:3px 11px;font-size:11px;font-weight:600;" title="Partially Paid">PP</button>
                                            <button type="button" class="adv-status-btn" data-status="np" style="border:1px solid #e5e7eb;background:#fff;color:#374151;border-radius:14px;padding:3px 11px;font-size:11px;font-weight:600;" title="Not Paid">NP</button>
                                        </div>
                                        <div style="display:flex;align-items:center;gap:8px;">
                                            <label style="font-size:12px;color:#6b7280;margin:0;">District</label>
                                            <select id="advDistrictSelect" class="form-control form-control-sm" style="width:auto;font-size:12px;">
                                                <option value="">All Districts</option>
                                                <?php foreach ($advanceDistrictOptions as $_adn): ?>
                                                    <option value="<?php echo htmlspecialchars($_adn); ?>"><?php echo htmlspecialchars($_adn); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body" style="overflow-x:auto;">
                                    <p class="snote">Every active Territory Partner in your districts — including ones who haven't paid any advance this period. Achievement here is Advance Paid &divide; Target Amount (not downstream sales).</p>
                                    <table class="mt" id="advanceTable">
                                        <thead><tr><th>S.No</th><th>TP</th><th>District</th><th>Target Amount</th><th>Advance Paid</th><th>Achievement</th></tr></thead>
                                        <tbody id="advanceTbody"></tbody>
                                        <tfoot><tr id="advanceTotalRow" style="border-top:2px solid #e9ecef;font-weight:700;">
                                            <td colspan="4" style="text-align:right;">Total (filtered)</td>
                                            <td id="advanceTotalPaid"></td>
                                            <td></td>
                                        </tr></tfoot>
                                    </table>
                                    <div id="advancePagination" class="mis-pagination"></div>
                                    <script>
                                    (function () {
                                        var allRows = <?php echo json_encode($advanceTpRows); ?>;
                                        var pageSize = 10;
                                        var currentPage = 1;
                                        var currentDistrict = '';
                                        var currentStatus = 'all';

                                        var escDiv = document.createElement('div');
                                        function esc(s) { escDiv.textContent = (s == null ? '' : s); return escDiv.innerHTML; }
                                        function money(n) { return '&#8377;' + Number(n || 0).toLocaleString('en-IN', {minimumFractionDigits: 0, maximumFractionDigits: 0}); }

                                        // Fully Paid: Achievement >= 100%. Not Paid: nothing paid at all
                                        // (or no target to measure against). Partially Paid: everything
                                        // in between — paid something, but hasn't reached 100% yet.
                                        function rowStatus(r) {
                                            if (r.advance_paid <= 0) return 'np';
                                            if (r.pct >= 100) return 'fp';
                                            return 'pp';
                                        }

                                        function filteredRows() {
                                            return allRows.filter(function (r) {
                                                if (currentDistrict && r.district !== currentDistrict) return false;
                                                if (currentStatus !== 'all' && rowStatus(r) !== currentStatus) return false;
                                                return true;
                                            });
                                        }

                                        function render() {
                                            var rows = filteredRows();
                                            var tbody = document.getElementById('advanceTbody');
                                            if (!rows.length) {
                                                tbody.innerHTML = '<tr><td colspan="6" class="text-muted">No Territory Partners found.</td></tr>';
                                                document.getElementById('advancePagination').innerHTML = '';
                                                document.getElementById('advanceTotalPaid').innerHTML = money(0);
                                                return;
                                            }
                                            var totalPages = Math.ceil(rows.length / pageSize);
                                            if (currentPage > totalPages) currentPage = totalPages;
                                            var start = (currentPage - 1) * pageSize;
                                            var pageRows = rows.slice(start, start + pageSize);
                                            var html = '';
                                            pageRows.forEach(function (r, i) {
                                                var bc = r.pct >= 100 ? 'var(--good)' : (r.pct >= 50 ? '#eab308' : 'var(--critical)');
                                                html += '<tr>' +
                                                    '<td>' + (start + i + 1) + '</td>' +
                                                    '<td><span style="font-weight:600;">' + esc(r.name) + '</span><br><small style="color:#9ca3af;">' + esc(r.tp_id) + '</small></td>' +
                                                    '<td style="font-size:12px;color:#666;">' + esc(r.district) + '</td>' +
                                                    '<td>' + money(r.target) + '</td>' +
                                                    '<td>' + money(r.advance_paid) + '</td>' +
                                                    '<td><div style="display:flex;align-items:center;gap:5px;"><div class="pbar" style="width:70px;"><div class="pf" style="width:' + Math.min(r.pct, 100) + '%;background:' + bc + ';"></div></div><span style="font-size:12.5px;font-weight:700;color:' + bc + ';">' + r.pct + '%</span></div></td>' +
                                                    '</tr>';
                                            });
                                            tbody.innerHTML = html;

                                            var totalPaid = rows.reduce(function (sum, r) { return sum + (r.advance_paid || 0); }, 0);
                                            document.getElementById('advanceTotalPaid').innerHTML = money(totalPaid);

                                            var pager = document.getElementById('advancePagination');
                                            var pHtml = '<span class="mis-pg-info">' + (start + 1) + '–' + Math.min(start + pageSize, rows.length) + ' of ' + rows.length + '</span>';
                                            pHtml += '<button type="button" data-pg="prev"' + (currentPage === 1 ? ' disabled' : '') + '>Prev</button>';
                                            for (var p = 1; p <= totalPages; p++) {
                                                pHtml += '<button type="button" data-pg="' + p + '" class="' + (p === currentPage ? 'active' : '') + '">' + p + '</button>';
                                            }
                                            pHtml += '<button type="button" data-pg="next"' + (currentPage === totalPages ? ' disabled' : '') + '>Next</button>';
                                            pager.innerHTML = pHtml;
                                        }

                                        document.getElementById('advancePagination').addEventListener('click', function (e) {
                                            var btn = e.target.closest('button[data-pg]');
                                            if (!btn) return;
                                            var pg = btn.getAttribute('data-pg');
                                            var totalPages = Math.ceil(filteredRows().length / pageSize);
                                            if (pg === 'prev') currentPage = Math.max(1, currentPage - 1);
                                            else if (pg === 'next') currentPage = Math.min(totalPages, currentPage + 1);
                                            else currentPage = parseInt(pg, 10);
                                            render();
                                        });

                                        document.getElementById('advDistrictSelect').addEventListener('change', function () {
                                            currentDistrict = this.value;
                                            currentPage = 1;
                                            render();
                                        });

                                        document.getElementById('advStatusFilter').addEventListener('click', function (e) {
                                            var btn = e.target.closest('.adv-status-btn');
                                            if (!btn) return;
                                            document.querySelectorAll('.adv-status-btn').forEach(function (b) {
                                                b.classList.remove('active');
                                                b.style.background = '#fff';
                                                b.style.color = '#374151';
                                            });
                                            btn.classList.add('active');
                                            btn.style.background = '#4f46e5';
                                            btn.style.color = '#fff';
                                            currentStatus = btn.getAttribute('data-status');
                                            currentPage = 1;
                                            render();
                                        });

                                        render();
                                    })();
                                    </script>
                                </div>
                            </div>
                        </div>
                    </div>
                    </div><!-- /#sec-advance -->

                    <!-- ══ Purchases from Company (per TP, hover for product breakdown) ══ -->
                    <div class="mis-section" id="sec-purchases">
                    <div class="row mb-3">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                                    <h5 class="card-title" style="margin:0;font-size:14px;">Purchases from Company — by TP</h5>
                                    <div class="ov-cat-mirror" style="display:flex;gap:6px;">
                                        <button type="button" class="ov-cat-btn active" data-cat="all">All</button>
                                        <button type="button" class="ov-cat-btn" data-cat="napkin">Napkin</button>
                                        <button type="button" class="ov-cat-btn" data-cat="diaper">Diaper</button>
                                    </div>
                                </div>
                                <div class="card-body" style="overflow-x:auto;">
                                    <p class="snote">Hover a TP name to see their product-wise purchase &amp; return breakdown. Achievement/Balance count Napkin products only &mdash; Lumi Baby Diaper purchases don't count toward the Firka target. Qty/Value Purchased follow the Napkin/Diaper toggle above.</p>
                                    <table class="mt" id="purchasesCatTable">
                                        <thead><tr><th>S.No</th><th>TP</th><th>District (Firka)</th><th>Qty Purchased</th><th>Value Purchased</th><th>Qty Returned to Company</th><th class="napkin-only-col">Target Amount</th><th class="napkin-only-col">Achievement</th><th class="napkin-only-col">Balance</th></tr></thead>
                                        <tbody>
                                        <?php if (empty($purchaseRows)): ?>
                                            <tr><td colspan="9" class="text-muted">No purchases in this period.</td></tr>
                                        <?php else: $__pcSno = 0; foreach ($purchaseRows as $pr):
                                            $__pcSno++;
                                            $tid = (int)$pr['tp_id'];
                                            $tname = $tpNameMap[$tid] ?? ('TP #' . $tid);
                                            $tp_target = $tpTargetByTp[$tid] ?? 0;
                                            $tp_napkin_amt = $napkinPurchaseByTp[$tid] ?? 0;
                                            $tp_pct = $tp_target > 0 ? min(round($tp_napkin_amt / $tp_target * 100, 1), 999) : 0;
                                            $tp_bc = $tp_pct >= 100 ? 'var(--good)' : ($tp_pct >= 50 ? '#eab308' : 'var(--critical)');
                                            $tp_balance = $tp_target - $tp_napkin_amt;
                                            $pcQtyByCat = json_encode(['all' => (float)$pr['qty'], 'napkin' => $purchaseByTpCat['napkin'][$tid]['qty'] ?? 0, 'diaper' => $purchaseByTpCat['diaper'][$tid]['qty'] ?? 0]);
                                            $pcAmtByCat = json_encode(['all' => (float)$pr['amt'], 'napkin' => $purchaseByTpCat['napkin'][$tid]['amt'] ?? 0, 'diaper' => $purchaseByTpCat['diaper'][$tid]['amt'] ?? 0]);
                                        ?>
                                            <tr>
                                                <td><?php echo $__pcSno; ?></td>
                                                <td><span class="tp-name-cell" data-tp-id="<?php echo $tid; ?>" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-html="true" data-type="purchase"><?php echo htmlspecialchars($tname); ?></span></td>
                                                <td style="font-size:12px;color:#666;"><?php echo htmlspecialchars($tpLocByTp[$tid] ?? '—'); ?></td>
                                                <td class="pc-qty" data-by-cat='<?php echo $pcQtyByCat; ?>'><?php echo inr_format($pr['qty'], 0); ?></td>
                                                <td class="pc-amt" data-by-cat='<?php echo $pcAmtByCat; ?>'>&#8377;<?php echo inr_format($pr['amt'], 2); ?></td>
                                                <td><?php echo inr_format($purchaseReturnByTp[$tid] ?? 0, 0); ?></td>
                                                <td class="napkin-only-col"><?php echo $tp_target > 0 ? '&#8377;' . inr_format($tp_target, 0) : '—'; ?></td>
                                                <td class="napkin-only-col">
                                                    <?php if ($tp_target > 0): ?>
                                                    <div style="display:flex;align-items:center;gap:5px;">
                                                        <div class="pbar" style="width:70px;"><div class="pf" style="width:<?php echo min($tp_pct, 100); ?>%;background:<?php echo $tp_bc; ?>;"></div></div>
                                                        <span style="font-size:12.5px;font-weight:700;color:<?php echo $tp_bc; ?>;"><?php echo $tp_pct; ?>%</span>
                                                    </div>
                                                    <?php else: ?>—<?php endif; ?>
                                                </td>
                                                <td class="napkin-only-col" style="<?php echo $tp_target > 0 ? 'color:' . ($tp_balance > 0 ? 'var(--critical)' : 'var(--good)') . ';' : ''; ?>">
                                                    <?php echo $tp_target > 0 ? ($tp_balance > 0 ? '&minus;' : '+') . '&#8377;' . inr_format(abs($tp_balance), 0) : '—'; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; endif; ?>
                                        </tbody>
                                    </table>
                                    <div id="purchasesPagination" class="mis-pagination"></div>
                                    <script>
                                    (function () {
                                        // Client-side only — the category toggle (All/Napkin/Diaper)
                                        // changes each row's own qty/amt cells, never how many TP
                                        // rows exist, so a fixed page size here never fights it.
                                        var pageSize = 5;
                                        var table = document.getElementById('purchasesCatTable');
                                        var tbody = table.querySelector('tbody');
                                        var allRows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
                                        // A single "No purchases in this period." placeholder row
                                        // (colspan) never needs pagination.
                                        if (allRows.length <= pageSize || (allRows.length === 1 && allRows[0].children.length === 1)) return;

                                        var pager = document.getElementById('purchasesPagination');
                                        var totalPages = Math.ceil(allRows.length / pageSize);
                                        var currentPage = 1;

                                        function render() {
                                            allRows.forEach(function (row, i) {
                                                var onPage = Math.floor(i / pageSize) + 1;
                                                row.style.display = (onPage === currentPage) ? '' : 'none';
                                            });
                                            var start = (currentPage - 1) * pageSize + 1;
                                            var end = Math.min(currentPage * pageSize, allRows.length);
                                            var html = '<span class="mis-pg-info">' + start + '–' + end + ' of ' + allRows.length + '</span>';
                                            html += '<button type="button" data-pg="prev"' + (currentPage === 1 ? ' disabled' : '') + '>Prev</button>';
                                            for (var p = 1; p <= totalPages; p++) {
                                                html += '<button type="button" data-pg="' + p + '" class="' + (p === currentPage ? 'active' : '') + '">' + p + '</button>';
                                            }
                                            html += '<button type="button" data-pg="next"' + (currentPage === totalPages ? ' disabled' : '') + '>Next</button>';
                                            pager.innerHTML = html;
                                        }
                                        pager.addEventListener('click', function (e) {
                                            var btn = e.target.closest('button[data-pg]');
                                            if (!btn) return;
                                            var pg = btn.getAttribute('data-pg');
                                            if (pg === 'prev') currentPage = Math.max(1, currentPage - 1);
                                            else if (pg === 'next') currentPage = Math.min(totalPages, currentPage + 1);
                                            else currentPage = parseInt(pg, 10);
                                            render();
                                        });
                                        render();
                                    })();
                                    </script>
                                </div>
                            </div>
                        </div>
                    </div>
                    </div><!-- /#sec-purchases -->

                    <div class="mis-section" id="sec-yoursales">
                    <!-- ══ Sales Channel Breakdown — TP → direct Customer vs TP → Shop/business ══ -->
                    <div class="row mb-3">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                                    <h5 class="card-title" style="margin:0;font-size:14px;">Downstream Sales — Customer vs Shop</h5>
                                    <div class="ov-cat-mirror" style="display:flex;gap:6px;">
                                        <button type="button" class="ov-cat-btn active" data-cat="all">All</button>
                                        <button type="button" class="ov-cat-btn" data-cat="napkin">Napkin</button>
                                        <button type="button" class="ov-cat-btn" data-cat="diaper">Diaper</button>
                                    </div>
                                </div>
                                <div class="card-body" style="overflow-x:auto;">
                                    <table class="mt">
                                        <thead><tr><th>Channel</th><th>Amount</th><th>Invoices</th><th>Units</th></tr></thead>
                                        <tbody>
                                            <tr>
                                                <td>Customer</td>
                                                <td>&#8377;<span id="cvsCustAmt"><?php echo inr_format((float)($cust_row['rev'] ?? 0), 2); ?></span></td>
                                                <td><span id="cvsCustCnt"><?php echo inr_format((int)($cust_row['cnt'] ?? 0), 0); ?></span></td>
                                                <td><span id="cvsCustQty"><?php echo inr_format($cust_units, 0); ?></span></td>
                                            </tr>
                                            <tr>
                                                <td>Shop</td>
                                                <td>&#8377;<span id="cvsShopAmt"><?php echo inr_format((float)($shop_row['rev'] ?? 0), 2); ?></span></td>
                                                <td><span id="cvsShopCnt"><?php echo inr_format((int)($shop_row['cnt'] ?? 0), 0); ?></span></td>
                                                <td><span id="cvsShopQty"><?php echo inr_format($shop_units, 0); ?></span></td>
                                            </tr>
                                            <tr style="font-weight:700;border-top:2px solid var(--gridline);">
                                                <td>Total</td>
                                                <td>&#8377;<span id="cvsTotalAmt"><?php echo inr_format($gross_revenue, 2); ?></span></td>
                                                <td><span id="cvsTotalCnt"><?php echo inr_format($total_invoices, 0); ?></span></td>
                                                <td><span id="cvsTotalQty"><?php echo inr_format($total_units, 0); ?></span></td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ══ Your Sales via TP (downstream, per TP) ══ -->
                    <div class="row mb-3">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                                    <h5 class="card-title" style="margin:0;font-size:14px;">Your Sales via TP — Downstream</h5>
                                    <div class="ov-cat-mirror" style="display:flex;gap:6px;">
                                        <button type="button" class="ov-cat-btn active" data-cat="all">All</button>
                                        <button type="button" class="ov-cat-btn" data-cat="napkin">Napkin</button>
                                        <button type="button" class="ov-cat-btn" data-cat="diaper">Diaper</button>
                                    </div>
                                </div>
                                <div class="card-body" style="overflow-x:auto;">
                                    <p class="snote">Hover a TP name to see their product-wise downstream sales &amp; return breakdown. Total Qty/Value follow the Napkin/Diaper toggle above.</p>
                                    <table class="mt" id="yourSalesCatTable">
                                        <thead>
                                            <tr>
                                                <th>S.No</th>
                                                <th>TP</th>
                                                <th>Customer Qty<br><button type="button" class="col-toggle-btn" data-target="col-cust-value">Value</button></th>
                                                <th class="col-cust-value" style="display:none;">Customer Value</th>
                                                <th>Shop Qty<br><button type="button" class="col-toggle-btn" data-target="col-shop-value">Value</button></th>
                                                <th class="col-shop-value" style="display:none;">Shop Value</th>
                                                <th>Total Qty</th>
                                                <th>Total Value</th>
                                                <th>Return Qty</th>
                                                <th>Return Value</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                        <?php if (empty($downstreamByTp)): ?>
                                            <tr><td colspan="10" class="text-muted">No downstream sales in this period.</td></tr>
                                        <?php else: $__ysSno = 0; foreach ($downstreamByTp as $tid => $d):
                                            $__ysSno++;
                                            $tname = $tpNameMap[$tid] ?? ('TP #' . $tid);
                                            $dret = $downstreamReturnByTp[$tid] ?? ['qty' => 0, 'amt' => 0];
                                            $ysQtyByCat = json_encode(['all' => (float)$d['qty'], 'napkin' => $downstreamByTpCat['napkin'][$tid]['qty'] ?? 0, 'diaper' => $downstreamByTpCat['diaper'][$tid]['qty'] ?? 0]);
                                            $ysRevByCat = json_encode(['all' => (float)$d['rev'], 'napkin' => $downstreamByTpCat['napkin'][$tid]['rev'] ?? 0, 'diaper' => $downstreamByTpCat['diaper'][$tid]['rev'] ?? 0]);
                                        ?>
                                            <tr>
                                                <td><?php echo $__ysSno; ?></td>
                                                <td><span class="tp-name-cell" data-tp-id="<?php echo $tid; ?>" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-html="true" data-type="downstream"><?php echo htmlspecialchars($tname); ?></span></td>
                                                <td><?php echo inr_format($d['cust_qty'] ?? 0, 0); ?></td>
                                                <td class="col-cust-value" style="display:none;">&#8377;<?php echo inr_format($d['cust_rev'] ?? 0, 2); ?></td>
                                                <td><?php echo inr_format($d['shop_qty'] ?? 0, 0); ?></td>
                                                <td class="col-shop-value" style="display:none;">&#8377;<?php echo inr_format($d['shop_rev'] ?? 0, 2); ?></td>
                                                <td class="ys-qty" data-by-cat='<?php echo $ysQtyByCat; ?>'><b><?php echo inr_format($d['qty'], 0); ?></b></td>
                                                <td class="ys-rev" data-by-cat='<?php echo $ysRevByCat; ?>'><b>&#8377;<?php echo inr_format($d['rev'], 2); ?></b></td>
                                                <td><?php echo inr_format($dret['qty'] ?? 0, 0); ?></td>
                                                <td>&#8377;<?php echo inr_format($dret['amt'] ?? 0, 2); ?></td>
                                            </tr>
                                        <?php endforeach; endif; ?>
                                        </tbody>
                                    </table>
                                    <div id="yourSalesPagination" class="mis-pagination"></div>
                                    <script>
                                    (function () {
                                        var pageSize = 5;
                                        var table = document.getElementById('yourSalesCatTable');
                                        var tbody = table.querySelector('tbody');
                                        var allRows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
                                        if (allRows.length <= pageSize || (allRows.length === 1 && allRows[0].children.length === 1)) return;

                                        var pager = document.getElementById('yourSalesPagination');
                                        var totalPages = Math.ceil(allRows.length / pageSize);
                                        var currentPage = 1;

                                        function render() {
                                            allRows.forEach(function (row, i) {
                                                var onPage = Math.floor(i / pageSize) + 1;
                                                row.style.display = (onPage === currentPage) ? '' : 'none';
                                            });
                                            var start = (currentPage - 1) * pageSize + 1;
                                            var end = Math.min(currentPage * pageSize, allRows.length);
                                            var html = '<span class="mis-pg-info">' + start + '–' + end + ' of ' + allRows.length + '</span>';
                                            html += '<button type="button" data-pg="prev"' + (currentPage === 1 ? ' disabled' : '') + '>Prev</button>';
                                            for (var p = 1; p <= totalPages; p++) {
                                                html += '<button type="button" data-pg="' + p + '" class="' + (p === currentPage ? 'active' : '') + '">' + p + '</button>';
                                            }
                                            html += '<button type="button" data-pg="next"' + (currentPage === totalPages ? ' disabled' : '') + '>Next</button>';
                                            pager.innerHTML = html;
                                        }
                                        pager.addEventListener('click', function (e) {
                                            var btn = e.target.closest('button[data-pg]');
                                            if (!btn) return;
                                            var pg = btn.getAttribute('data-pg');
                                            if (pg === 'prev') currentPage = Math.max(1, currentPage - 1);
                                            else if (pg === 'next') currentPage = Math.min(totalPages, currentPage + 1);
                                            else currentPage = parseInt(pg, 10);
                                            render();
                                        });
                                        render();
                                    })();
                                    </script>
                                </div>
                            </div>
                        </div>
                    </div>
                    </div><!-- /#sec-yoursales -->

                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Unassigned Firkas Modal -->
<div class="modal fade" id="unassignedFirkasModal" tabindex="-1" aria-labelledby="unassignedFirkasModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-md">
        <div class="modal-content">
            <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                <h6 class="modal-title" id="unassignedFirkasModalLabel" style="font-weight:600;color:#1f2937;">
                    <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#dc2626;">error_outline</i>
                    Unassigned Firkas in your Districts
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" style="padding:14px 20px;">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
                    <input type="text" id="ufSearchBox" class="form-control form-control-sm" placeholder="Search District / Firka..." style="max-width:260px;">
                    <a href="#" id="ufExportBtn" class="btn btn-sm btn-outline-danger" style="white-space:nowrap;">
                        <i class="material-icons-outlined" style="font-size:15px;vertical-align:middle;">file_download</i> Export Excel
                    </a>
                </div>
                <div id="ufListBody">
                    <div style="color:#9ca3af;font-size:13px;padding:20px 0;text-align:center;">Loading&hellip;</div>
                </div>
                <div id="ufPagination" style="display:flex;justify-content:center;align-items:center;gap:10px;margin-top:12px;"></div>
            </div>
            <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Active TPs Modal -->
<div class="modal fade" id="activeTpsModal" tabindex="-1" aria-labelledby="activeTpsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-xl">
        <div class="modal-content">
            <div class="modal-header" style="border-bottom:1px solid #e9ecef;display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
                <h6 class="modal-title" id="activeTpsModalLabel" style="font-weight:600;color:#1f2937;margin:0;">
                    <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#16a34a;">check_circle</i>
                    Active Territory Partners
                </h6>
                <span id="atHeaderTotal" style="margin-left:auto;font-size:12.5px;font-weight:700;color:#16a34a;background:#e6f9e6;padding:4px 12px;border-radius:20px;white-space:nowrap;"></span>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" style="padding:14px 20px;">
                <p class="snote" id="atRangeNote" style="margin:0 0 10px;"></p>
                <input type="text" id="atSearchBox" class="form-control form-control-sm" placeholder="Search TP name / ID / phone..." style="max-width:260px;margin-bottom:12px;">
                <div id="atListBody">
                    <div style="color:#9ca3af;font-size:13px;padding:20px 0;text-align:center;">Loading&hellip;</div>
                </div>
                <div id="atPagination" style="display:flex;justify-content:center;align-items:center;gap:10px;margin-top:12px;"></div>
            </div>
            <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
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
// Section nav: smooth scroll + scrollspy active-state
(function() {
    var navLinks = Array.from(document.querySelectorAll('#sectionNav a'));
    if (!navLinks.length) return;
    var sections = navLinks.map(a => document.querySelector(a.getAttribute('href'))).filter(Boolean);

    navLinks.forEach(function(a) {
        a.addEventListener('click', function(e) {
            e.preventDefault();
            var target = document.querySelector(a.getAttribute('href'));
            if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    });

    var onScroll = function() {
        var pos = window.scrollY + 110;
        var current = sections[0];
        sections.forEach(function(s) { if (s.offsetTop <= pos) current = s; });
        navLinks.forEach(function(a) {
            a.classList.toggle('active', current && a.getAttribute('href') === '#' + current.id);
        });
    };
    window.addEventListener('scroll', onScroll, { passive: true });
    onScroll();
})();
</script>
<script>
// Value columns start hidden — click "Value" next to Customer/Shop Qty to reveal that one column.
document.querySelectorAll('.col-toggle-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var targets = btn.getAttribute('data-target').split(' ');
        var show = btn.classList.toggle('active');
        targets.forEach(function (target) {
            document.querySelectorAll('.' + target).forEach(function (el) {
                el.style.display = show ? '' : 'none';
            });
        });
    });
});
</script>
<script>
(function ($) {
    var cache = {};
    var fromDate = <?php echo json_encode($from); ?>;
    var toDate   = <?php echo json_encode($to); ?>;

    function buildPopoverHtml(data) {
        if (!data || !data.rows || !data.rows.length) {
            return '<div style="font-size:12px;color:#999;">No data</div>';
        }
        var html = '<table style="font-size:11.5px;border-collapse:collapse;min-width:220px;">';
        html += '<tr><th style="text-align:left;padding:2px 6px;">Product</th><th style="text-align:right;padding:2px 6px;">Qty</th><th style="text-align:right;padding:2px 6px;">Value</th><th style="text-align:right;padding:2px 6px;">Returned</th></tr>';
        $.each(data.rows, function (_, r) {
            html += '<tr><td style="padding:2px 6px;">' + $('<div/>').text(r.name).html() + '</td>'
                  + '<td style="text-align:right;padding:2px 6px;">' + r.qty + '</td>'
                  + '<td style="text-align:right;padding:2px 6px;">₹' + r.value + '</td>'
                  + '<td style="text-align:right;padding:2px 6px;">' + r.ret_qty + '</td></tr>';
        });
        html += '</table>';
        return html;
    }

    $('.tp-name-cell').each(function () {
        var $el = $(this);
        var tpId = $el.data('tp-id');
        var type = $el.data('type');
        $el.popover({
            content: function () {
                var key = type + '-' + tpId;
                if (cache[key]) return buildPopoverHtml(cache[key]);
                $.getJSON('get-tp-product-breakdown.php', { tp_id: tpId, type: type, from: fromDate, to: toDate }, function (data) {
                    cache[key] = data;
                    $el.attr('data-bs-content', buildPopoverHtml(data));
                    var inst = bootstrap.Popover.getInstance($el[0]);
                    if (inst) { inst.setContent({ '.popover-body': buildPopoverHtml(data) }); }
                });
                return '<div style="font-size:12px;color:#999;">Loading&hellip;</div>';
            }
        });
    });
})(jQuery);
</script>

<script>
(function ($) {
    var viewBdmId = <?php echo json_encode($_GET['view_bdm_id'] ?? ''); ?>;
    var ufCache = {};
    var ufCurrentPage = 1;
    var ufCurrentSearch = '';
    var ufSearchTimer = null;

    function ufEsc(s) { return $('<div/>').text(s == null ? '' : s).html(); }
    function ufMoney(n) { return '&#8377;' + Number(n || 0).toLocaleString('en-IN', {minimumFractionDigits: 0, maximumFractionDigits: 0}); }

    function ufRenderRows(data) {
        if (!data || !data.rows || !data.rows.length) {
            return '<div style="color:#9ca3af;font-size:13px;padding:20px 0;text-align:center;">No unassigned Firkas found.</div>';
        }
        var serialStart = ((data.page || 1) - 1) * (data.per_page || 15);
        var html = '<div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:13px;">' +
            '<thead><tr style="border-bottom:2px solid #e9ecef;text-align:left;color:#6b7280;">' +
            '<th style="padding:6px 8px;">S.No</th><th style="padding:6px 8px;">District</th>' +
            '<th style="padding:6px 8px;">Firka</th><th style="padding:6px 8px;text-align:right;">Target Amount</th></tr></thead><tbody>';
        $.each(data.rows, function (i, r) {
            html += '<tr style="border-bottom:1px solid #f3f4f6;">' +
                '<td style="padding:7px 8px;color:#9ca3af;">' + (serialStart + i + 1) + '</td>' +
                '<td style="padding:7px 8px;">' + ufEsc(r.district_name) + '</td>' +
                '<td style="padding:7px 8px;font-weight:600;color:#1f2937;">' + ufEsc(r.firka_name) + '</td>' +
                '<td style="padding:7px 8px;text-align:right;font-weight:600;">' + ufMoney(r.target_amount) + '</td>' +
                '</tr>';
        });
        html += '</tbody></table></div>';
        return html;
    }

    function ufRenderPagination(data) {
        var totalPages = Math.max(1, Math.ceil((data.total || 0) / (data.per_page || 15)));
        if (totalPages <= 1) return '';
        return '<button type="button" class="btn btn-sm btn-outline-secondary uf-page-btn" data-page="' + (data.page - 1) + '"' + (data.page <= 1 ? ' disabled' : '') + '>Prev</button>' +
            '<span style="font-size:12.5px;color:#6b7280;">Page ' + data.page + ' of ' + totalPages + ' &nbsp;(' + data.total + ' total)</span>' +
            '<button type="button" class="btn btn-sm btn-outline-secondary uf-page-btn" data-page="' + (data.page + 1) + '"' + (data.page >= totalPages ? ' disabled' : '') + '>Next</button>';
    }

    function ufUpdateExportLink(search) {
        var params = { q: search || '' };
        if (viewBdmId) { params.view_bdm_id = viewBdmId; }
        $('#ufExportBtn').attr('href', 'export-unassigned-firkas-xlsx.php?' + $.param(params));
    }

    function ufLoad(page, search) {
        var key = page + '-' + search;
        $('#ufListBody').html('<div style="color:#9ca3af;font-size:13px;padding:20px 0;text-align:center;">Loading&hellip;</div>');
        $('#ufPagination').html('');
        ufUpdateExportLink(search);
        if (ufCache[key]) {
            $('#ufListBody').html(ufRenderRows(ufCache[key]));
            $('#ufPagination').html(ufRenderPagination(ufCache[key]));
            return;
        }
        var params = { page: page, q: search };
        if (viewBdmId) { params.view_bdm_id = viewBdmId; }
        $.getJSON('get-unassigned-firkas.php', params, function (data) {
            ufCache[key] = data;
            $('#ufListBody').html(ufRenderRows(data));
            $('#ufPagination').html(ufRenderPagination(data));
        }).fail(function () {
            $('#ufListBody').html('<div style="color:#b91c1c;font-size:13px;padding:20px 0;text-align:center;">Could not load data.</div>');
        });
    }

    $('#unassignedFirkasCard').on('click', function () {
        ufCurrentPage = 1;
        ufCurrentSearch = '';
        $('#ufSearchBox').val('');
        $('#unassignedFirkasModal').modal('show');
        ufLoad(ufCurrentPage, ufCurrentSearch);
    });

    $('#ufSearchBox').on('input', function () {
        var val = $(this).val();
        clearTimeout(ufSearchTimer);
        ufSearchTimer = setTimeout(function () {
            ufCurrentSearch = val;
            ufCurrentPage = 1;
            ufLoad(ufCurrentPage, ufCurrentSearch);
        }, 350);
    });

    $(document).on('click', '.uf-page-btn', function () {
        if ($(this).is(':disabled')) return;
        ufCurrentPage = parseInt($(this).data('page'), 10);
        ufLoad(ufCurrentPage, ufCurrentSearch);
    });

    $('#filledFirkasWeeklyBtn').on('click', function () {
        window.location.href = $(this).data('href');
    });

    // ── Active TPs modal ──────────────────────────────────────────────────
    var atFromDate = <?php echo json_encode($from); ?>;
    var atToDate   = <?php echo json_encode($to); ?>;
    var atCache = {};
    var atCurrentPage = 1;
    var atCurrentSearch = '';
    var atSearchTimer = null;

    function atEsc(s) { return $('<div/>').text(s == null ? '' : s).html(); }
    function atMoney(n) { return '&#8377;' + Number(n || 0).toLocaleString('en-IN', {minimumFractionDigits: 0, maximumFractionDigits: 0}); }

    function atRenderRows(data) {
        if (data && data.error) {
            return '<div style="color:#b91c1c;font-size:13px;padding:20px 0;text-align:center;">Could not load data: ' + atEsc(data.error) + '</div>';
        }
        if (!data || !data.rows || !data.rows.length) {
            return '<div style="color:#9ca3af;font-size:13px;padding:20px 0;text-align:center;">No active Territory Partners found.</div>';
        }
        var serialStart = ((data.page || 1) - 1) * (data.per_page || 15);
        var html = '<div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:13px;">' +
            '<thead><tr style="border-bottom:2px solid #e9ecef;text-align:left;color:#6b7280;">' +
            '<th style="padding:6px 8px;">S.No</th><th style="padding:6px 8px;">TP ID</th><th style="padding:6px 8px;">Name</th>' +
            '<th style="padding:6px 8px;">District</th><th style="padding:6px 8px;">Firkas</th>' +
            '<th style="padding:6px 8px;text-align:right;">Target Amount</th>' +
            '<th style="padding:6px 8px;text-align:right;">Advance Paid (period)</th>' +
            '</tr></thead><tbody>';
        $.each(data.rows, function (i, r) {
            var firkaBadge = r.firka_count > 0
                ? '<span class="firka-badge" tabindex="0" data-bs-toggle="popover" data-bs-trigger="focus" data-bs-content="' + atEsc(r.firka_names || '') + '" style="cursor:pointer;background:#ede9fe;color:#5b21b6;font-size:11px;font-weight:600;padding:2px 9px;border-radius:20px;white-space:nowrap;">' + r.firka_count + ' Firka' + (r.firka_count > 1 ? 's' : '') + '</span>'
                : '<span style="color:#d1d5db;font-size:12px;">—</span>';
            html += '<tr style="border-bottom:1px solid #f3f4f6;">' +
                '<td style="padding:6px 8px;color:#9ca3af;">' + (serialStart + i + 1) + '</td>' +
                '<td style="padding:6px 8px;"><code style="font-size:11.5px;background:#f3f4f6;padding:2px 6px;border-radius:4px;">' + atEsc(r.tp_id) + '</code></td>' +
                '<td style="padding:6px 8px;font-weight:600;">' + atEsc(r.name) + '</td>' +
                '<td style="padding:6px 8px;color:#6b7280;">' + atEsc(r.district || '—') + '</td>' +
                '<td style="padding:6px 8px;">' + firkaBadge + '</td>' +
                '<td style="padding:6px 8px;text-align:right;">' + atMoney(r.target) + '</td>' +
                '<td style="padding:6px 8px;text-align:right;color:var(--good);font-weight:600;">' + atMoney(r.advance_paid) + '</td>' +
                '</tr>';
        });
        html += '</tbody>';
        if (typeof data.total_advance_paid !== 'undefined') {
            html += '<tfoot><tr style="border-top:2px solid #e9ecef;font-weight:700;">' +
                '<td colspan="6" style="padding:8px;text-align:right;">Total Monthly Advance (all ' + data.total + ' TPs)</td>' +
                '<td style="padding:8px;text-align:right;color:var(--good);">' + atMoney(data.total_advance_paid) + '</td>' +
                '</tr></tfoot>';
        }
        html += '</table></div>';
        return html;
    }

    function atRenderPagination(data) {
        var totalPages = Math.ceil((data.total || 0) / (data.per_page || 15));
        if (totalPages <= 1) return '';
        var page = data.page || 1;
        var html = '<span style="font-size:12px;color:#6b7280;">Page ' + page + ' of ' + totalPages + '</span>';
        html += '<button type="button" class="at-page-btn" data-page="' + (page - 1) + '" ' + (page <= 1 ? 'disabled' : '') + ' style="border:1px solid #e5e7eb;background:#fff;border-radius:6px;padding:3px 10px;font-size:12px;">Prev</button>';
        html += '<button type="button" class="at-page-btn" data-page="' + (page + 1) + '" ' + (page >= totalPages ? 'disabled' : '') + ' style="border:1px solid #e5e7eb;background:#fff;border-radius:6px;padding:3px 10px;font-size:12px;">Next</button>';
        return html;
    }

    function atInitPopovers() {
        $('#atListBody .firka-badge').each(function () {
            var $el = $(this);
            var inst = bootstrap.Popover.getInstance($el[0]);
            if (inst) { inst.dispose(); }
            $el.popover({ trigger: 'focus', placement: 'top', container: 'body' });
        });
    }

    function atUpdateHeaderTotal(data) {
        if (!data || data.error || typeof data.total_advance_paid === 'undefined') {
            $('#atHeaderTotal').text('');
            return;
        }
        $('#atHeaderTotal').html('Total Monthly Advance (all ' + data.total + ' TPs): ' + atMoney(data.total_advance_paid));
    }

    function atLoad(page, search) {
        var key = page + '|' + search + '|' + atFromDate + '|' + atToDate;
        if (atCache[key]) {
            $('#atListBody').html(atRenderRows(atCache[key]));
            $('#atPagination').html(atRenderPagination(atCache[key]));
            atUpdateHeaderTotal(atCache[key]);
            atInitPopovers();
            return;
        }
        var params = { page: page, q: search, from: atFromDate, to: atToDate };
        if (viewBdmId) { params.view_bdm_id = viewBdmId; }
        $.getJSON('get-active-tps.php', params, function (data) {
            if (!data || !data.error) { atCache[key] = data; }
            $('#atListBody').html(atRenderRows(data));
            $('#atPagination').html(atRenderPagination(data));
            atUpdateHeaderTotal(data);
            atInitPopovers();
        }).fail(function () {
            $('#atListBody').html('<div style="color:#b91c1c;font-size:13px;padding:20px 0;text-align:center;">Could not load data.</div>');
        });
    }

    $('#activeTpsViewBtn').on('click', function (e) {
        e.stopPropagation();
        atCurrentPage = 1;
        atCurrentSearch = '';
        $('#atSearchBox').val('');
        var rangeLabel = atFromDate === atToDate ? atFromDate : (atFromDate + ' to ' + atToDate);
        $('#atRangeNote').text('Advance Paid reflects the dashboard\'s current date filter: ' + rangeLabel + '.');
        $('#activeTpsModal').modal('show');
        atLoad(atCurrentPage, atCurrentSearch);
    });

    $('#newTpsCard').on('click', function () {
        if (<?php echo (int)$tp_new_count; ?> <= 0) return;
        $('#newTpsModal').modal('show');
    });

    $('#atSearchBox').on('input', function () {
        var val = $(this).val();
        clearTimeout(atSearchTimer);
        atSearchTimer = setTimeout(function () {
            atCurrentSearch = val;
            atCurrentPage = 1;
            atLoad(atCurrentPage, atCurrentSearch);
        }, 350);
    });

    $(document).on('click', '.at-page-btn', function () {
        if ($(this).is(':disabled')) return;
        atCurrentPage = parseInt($(this).data('page'), 10);
        atLoad(atCurrentPage, atCurrentSearch);
    });
})(jQuery);
</script>
</body>
</html>

<?php
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "tp", (int)$Login_user_IDvl, "purchase_order_add", "add");
include("config.php");
require_once __DIR__ . '/../shared/TpApproverContext.php';
require_once __DIR__ . '/../shared/TpProductType.php';
require_once __DIR__ . '/../shared/TpCourierPayment.php';
error_reporting(0);

date_default_timezone_set("Asia/Kolkata");
$order_date = date("Y-m-d");
$title      = "Purchase Order";

// Every PO belongs to exactly one product type, chosen upfront — the picker
// below only offers that type's products, and purchase-order-action.php
// re-validates every submitted line matches server-side. Not defaulted
// silently: if ?type= is missing/invalid, a small chooser screen renders
// instead of the order form so the TP always makes this choice explicitly.
$requestedType = $_GET['type'] ?? null;
$productType = null;
if ($requestedType === 'napkin' || $requestedType === 'diaper') {
    $productType = $requestedType;
}

if ($productType === null) {
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo $title;?> : <?php echo $business_name;?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .apo-type-choice { display: flex; gap: 20px; flex-wrap: wrap; max-width: 640px; margin: 30px auto; }
        .apo-type-card {
            flex: 1; min-width: 240px; background: #fff; border: 2px solid #e5e7eb; border-radius: 14px;
            padding: 28px 22px; text-align: center; text-decoration: none; color: #1f2937; transition: all .2s;
        }
        .apo-type-card:hover { border-color: #667eea; box-shadow: 0 4px 16px rgba(102,126,234,.18); transform: translateY(-2px); color: #1f2937; }
        .apo-type-card .material-icons-outlined { font-size: 40px; color: #667eea; margin-bottom: 10px; }
        .apo-type-card .name { font-size: 18px; font-weight: 700; }
        .apo-type-card .desc { font-size: 12.5px; color: #6b7280; margin-top: 4px; }
    </style>
</head>
<body>
    <div class="app align-content-stretch d-flex flex-wrap">
        <div class="app-sidebar">
            <?php include("logo.php");?>
            <?php include("femi_menu.php");?>
        </div>
        <div class="app-container">
            <?php include("app-header.php");?>
            <div class="app-content">
                <div class="content-wrapper">
                    <div class="container-fluid">
                        <div class="page-description"><h1 style="margin:0;"><?php echo $title;?></h1></div>
                        <p style="color:#6b7280;margin-top:6px;">What kind of order is this?</p>
                        <div class="apo-type-choice">
                            <a href="?type=napkin" class="apo-type-card">
                                <i class="material-icons-outlined">inventory_2</i>
                                <div class="name">Napkin</div>
                                <div class="desc">Femi9 Sanitary Napkin products</div>
                            </a>
                            <a href="?type=diaper" class="apo-type-card">
                                <i class="material-icons-outlined">inventory_2</i>
                                <div class="name">Lumi Diaper</div>
                                <div class="desc">Lumi Baby Diaper products</div>
                            </a>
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
<?php
    exit;
}

tpEnsureAdvanceWalletColumns($db_conn);
tpEnsureCourierPaymentTables($db_conn);

// Courier payment is mandatory before this cart can become a real PO — see
// purchase-order-action.php for the authoritative server-side gate (this is
// only a courtesy preview so the button doesn't invite a submit that's just
// going to bounce). Pool total is independent of the specific cart contents;
// the exact per-cart required amount is only known once the cart is built,
// so a courier payment made against an earlier (possibly smaller) cart may
// not fully cover a since-grown one — purchase-order-action.php catches that.
$courierPoolTotal = tpCourierPoolTotal($db_conn, (int)$Login_user_IDvl, $productType);
// "Pick up myself" only shows for a TP Company has opted into self-pickup
// for THIS product type — manage-territory-partner.php's Pickup Restriction
// dropdown per Napkin/Diaper, which can allow it for every order ('all') or
// only for CP-sourced orders ('cp_only'); everyone else must pay courier.
// Scaffolding below renders whenever the mode isn't 'disabled' — the actual
// live availability (once the TP picks an approver) is handled by this
// page's own JS, refreshPickupAvailability(), since 'cp_only' depends on a
// choice made after this page has already rendered.
$pickupMode = tpPickupMode($db_conn, (int)$Login_user_IDvl, $productType);
$allowSelfPickup = ($pickupMode !== 'disabled');

// Product catalog scoped to the chosen type — this is a stock replenishment
// request to the company (or, per the approver choice below, the TP's
// assigned Super Stockist — same list either way), not limited to what the
// TP already holds (unlike Field Order). Also gated on visible_to_tp_cp,
// independent of Active/Inactive: see db_migrations/
// 2026_11_03_products_visible_to_tp_cp.sql for why.
$_vtcCol = $db_conn->query("SHOW COLUMNS FROM products LIKE 'visible_to_tp_cp'");
if ($_vtcCol && $_vtcCol->num_rows === 0) {
    $db_conn->query("ALTER TABLE products ADD COLUMN visible_to_tp_cp TINYINT(1) NOT NULL DEFAULT 1 AFTER visible_in_get_order");
    $db_conn->query("UPDATE products SET visible_to_tp_cp = IF(deleted_at IS NULL, 1, 0)");
}
$productList = [];
$resProd = mysqli_query($db_conn, "SELECT id, productName, stockist_price, packs_per_carton FROM products WHERE deleted_at IS NULL AND visible_to_tp_cp = 1 AND (temp_id NOT LIKE 'NKS-%' OR temp_id IS NULL) AND " . tpProductTypeSqlFilter($productType, 'products') . " ORDER BY productName ASC");
if ($resProd) while ($p = mysqli_fetch_assoc($resProd)) $productList[] = $p;

// If this TP is assigned to a Super Stockist, they get a choice of approver
// per order — otherwise everything routes to Company exactly as before, and
// $assignedSs stays null so the selector never renders.
$assignedSs = tpGetAssignedSs($db_conn, (int)$Login_user_IDvl);

// If a Channel Partner's coverage area includes one of this TP's own
// assigned locations, the TP can additionally choose to source stock from
// that CP directly — same walk-up-the-location-tree resolution
// company/get-tp-source-locations.php uses to find a covering CP for a TP,
// just scoped to this TP's own login instead of trusting a posted tp_id.
// This is purely a STOCK SOURCE preference, tagged onto the order as
// preferred_cp_id — it doesn't create a third advance-balance pool; a
// CP-sourced order still draws from and is approved against the Company
// pool exactly like a plain Company order (per explicit instruction,
// 2026-09-15). Only the product picker changes, to the CP's own real stock.
// Collects EVERY distinct covering CP across ALL of this TP's assigned
// locations — not just the first one found. A TP who covers firkas in two
// different districts (e.g. one in Namakkal, one in Erode) can have a
// different covering CP per district, and needs to see and choose between
// both when placing an order; the earlier version's `break` on the first
// match silently hid every CP after the first. Confirmed 2026-09-26.
$myCps = [];
$seenCpIds = [];
$tpLocRes = mysqli_query($db_conn, "SELECT location_id FROM territory_partner_locations WHERE territory_partner_id=" . (int)$Login_user_IDvl);
if ($tpLocRes) {
    while ($locRow = mysqli_fetch_assoc($tpLocRes)) {
        $loc_id = (int)$locRow['location_id'];
        $cpRes = mysqli_query($db_conn, "
            WITH RECURSIVE ancestors AS (
                SELECT id, parent_id, 0 AS steps
                FROM partner_location_nodes
                WHERE id = $loc_id
                UNION ALL
                SELECT n.id, n.parent_id, a.steps + 1
                FROM partner_location_nodes n
                INNER JOIN ancestors a ON n.id = a.parent_id
                WHERE a.parent_id IS NOT NULL
            )
            SELECT cp.id AS cp_db_id, cp.cp_id AS cp_code, cp.name AS cp_name
            FROM ancestors a
            JOIN channel_partner_locations cpl ON cpl.location_id = a.id
            JOIN channel_partners cp ON cp.id = cpl.channel_partner_id
            ORDER BY a.steps ASC
            LIMIT 1
        ");
        if ($cpRes && ($found = mysqli_fetch_assoc($cpRes))) {
            $cpDbId = (int)$found['cp_db_id'];
            if (!isset($seenCpIds[$cpDbId])) {
                $seenCpIds[$cpDbId] = true;
                $myCps[] = $found;
            }
        }
    }
}
// Kept for any code path that only needs "is there at least one CP option" —
// the first one found, same as the old single-CP behavior where that's all
// that's needed (e.g. gating a hint's wording).
$myCp = $myCps[0] ?? null;

// Available advance balance and reserved-by-waiting-orders amount, computed
// per approver pool — reused as-is (same query, just filtered by approver)
// so the existing single-pool math for TPs with no SS assignment is
// byte-for-byte unchanged.
function tpApoBalanceFor(mysqli $db_conn, int $tpId, array $approver, string $productType): array {
    $balStmt = mysqli_prepare($db_conn,
        "SELECT COALESCE(SUM(balance_amount), 0) AS bal
         FROM tp_advance_payments
         WHERE territory_partner_id = ? AND balance_amount > 0 AND status != 'fully_adjusted' AND deleted_at IS NULL
           AND approver_type = ? AND approver_ss_id <=> ? AND product_type = ?"
    );
    mysqli_stmt_bind_param($balStmt, "isis", $tpId, $approver['type'], $approver['ss_id'], $productType);
    mysqli_stmt_execute($balStmt);
    $advBalance = (float)(mysqli_stmt_get_result($balStmt)->fetch_assoc()['bal'] ?? 0);
    mysqli_stmt_close($balStmt);

    // Orders still "waiting" (not yet invoiced/fulfilled, not cancelled) already
    // have their advance-covered portion (order total minus any excess covered
    // by uploaded payment proof) implicitly earmarked, even though
    // tp_advance_payments.balance_amount is only actually decremented once the
    // order is fulfilled. Without subtracting this, a TP could place several
    // pending orders that each look "within budget" individually while
    // cumulatively over-committing the real balance. Scoped to the same
    // approver pool the order itself was routed to.
    $reservedStmt = mysqli_prepare($db_conn,
        "SELECT COALESCE(SUM(poi.total - po.excess_amount), 0) AS reserved
         FROM tp_purchase_orders po
         JOIN (SELECT po_id, SUM(amount) AS total FROM tp_purchase_order_items GROUP BY po_id) poi
           ON poi.po_id = po.id
         WHERE po.territory_partner_id = ? AND po.status = 'waiting'
           AND po.approver_type = ? AND po.approver_ss_id <=> ? AND po.product_type = ?"
    );
    mysqli_stmt_bind_param($reservedStmt, "isis", $tpId, $approver['type'], $approver['ss_id'], $productType);
    mysqli_stmt_execute($reservedStmt);
    $reservedAmount = (float)(mysqli_stmt_get_result($reservedStmt)->fetch_assoc()['reserved'] ?? 0);
    mysqli_stmt_close($reservedStmt);

    return [max(0, round($advBalance - $reservedAmount, 2))];
}

[$advBalanceCompany] = tpApoBalanceFor($db_conn, (int)$Login_user_IDvl, ['type' => 'company', 'ss_id' => null], $productType);
$advBalanceSs = null;
if ($assignedSs !== null) {
    [$advBalanceSs] = tpApoBalanceFor($db_conn, (int)$Login_user_IDvl, ['type' => 'ss', 'ss_id' => $assignedSs['id']], $productType);
}

// Default selection and displayed balance — Company unless the TP has an SS
// assignment, matching "routes to Company exactly as today" for TPs without one.
$advBalance = $advBalanceCompany;

// Self-migrating: ensure used_for_po_id exists so an already-consumed
// submission (one that already unlocked a different order) can be told
// apart from one still available to cover this order's excess.
$_usedForPoCol = $db_conn->query("SHOW COLUMNS FROM tp_advance_payment_submissions LIKE 'used_for_po_id'");
if ($_usedForPoCol && $_usedForPoCol->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_advance_payment_submissions ADD COLUMN used_for_po_id INT UNSIGNED NULL AFTER advance_payment_id");
}

// Advance-payment submission(s) made specifically to cover this order's
// excess. A TP is redirected to add-advance-payment.php when their order
// exceeds the available balance, then bounced back here — so a submission
// still 'pending_review' AND not yet claimed by another order
// (used_for_po_id IS NULL) means the excess is covered and the PO can go
// ahead; company reviews the actual payment before the order is invoiced,
// same checkpoint the old inline screenshot upload used to provide.
//
// Deliberately excludes status='accepted': once company accepts a
// submission it becomes a real row in tp_advance_payments (via
// advance_payment_id) and its amount is already inside $advBalance above —
// counting it again here as a separate "still covering the excess" pool
// double-counts the same money and can make an order look covered when the
// balance was never actually enough (e.g. an old accepted ₹10,000
// submission, whose money is already spent as part of the visible balance,
// otherwise kept "covering" every future unrelated order indefinitely).
function tpApoEligibleSubmissionFor(mysqli $db_conn, int $tpId, array $approver, string $productType): array {
    $advSubStmt = mysqli_prepare($db_conn,
        "SELECT COALESCE(SUM(amount), 0) AS total, COUNT(*) AS cnt
         FROM tp_advance_payment_submissions
         WHERE territory_partner_id = ? AND status = 'pending_review' AND used_for_po_id IS NULL
           AND approver_type = ? AND approver_ss_id <=> ? AND product_type = ?"
    );
    mysqli_stmt_bind_param($advSubStmt, "isis", $tpId, $approver['type'], $approver['ss_id'], $productType);
    mysqli_stmt_execute($advSubStmt);
    $advSubRow = mysqli_stmt_get_result($advSubStmt)->fetch_assoc();
    mysqli_stmt_close($advSubStmt);
    return [(float)($advSubRow['total'] ?? 0), (int)($advSubRow['cnt'] ?? 0) > 0];
}

[$eligibleAdvanceSubmissionTotalCompany, $hasEligibleAdvanceSubmissionCompany] =
    tpApoEligibleSubmissionFor($db_conn, (int)$Login_user_IDvl, ['type' => 'company', 'ss_id' => null], $productType);
$eligibleAdvanceSubmissionTotalSs = 0.0;
$hasEligibleAdvanceSubmissionSs = false;
if ($assignedSs !== null) {
    [$eligibleAdvanceSubmissionTotalSs, $hasEligibleAdvanceSubmissionSs] =
        tpApoEligibleSubmissionFor($db_conn, (int)$Login_user_IDvl, ['type' => 'ss', 'ss_id' => $assignedSs['id']], $productType);
}
$eligibleAdvanceSubmissionTotal = $eligibleAdvanceSubmissionTotalCompany;
$hasEligibleAdvanceSubmission = $hasEligibleAdvanceSubmissionCompany;

// Restore an in-progress cart/delivery draft saved right before the TP was
// sent to add-advance-payment.php (see stash-po-draft.php) — cleared once
// read so it doesn't resurface on unrelated future visits.
$poDraft = $_SESSION['po_draft_' . (int)$Login_user_IDvl] ?? null;
unset($_SESSION['po_draft_' . (int)$Login_user_IDvl]);

// TP's own registered delivery address — shown as the default when the
// "use existing delivery address" checkbox is left checked.
$tpDeliveryStmt = mysqli_prepare($db_conn,
    "SELECT delivery_line1, delivery_line2, delivery_city, delivery_district, delivery_state, delivery_country, delivery_pincode
     FROM territory_partners WHERE id = ?"
);
mysqli_stmt_bind_param($tpDeliveryStmt, "i", $Login_user_IDvl);
mysqli_stmt_execute($tpDeliveryStmt);
$tpDeliveryAddress = mysqli_stmt_get_result($tpDeliveryStmt)->fetch_assoc() ?: [];
mysqli_stmt_close($tpDeliveryStmt);
$tpDeliveryAddressParts = array_filter([
    $tpDeliveryAddress['delivery_line1'] ?? '',
    $tpDeliveryAddress['delivery_line2'] ?? '',
    implode(', ', array_filter([$tpDeliveryAddress['delivery_city'] ?? '', $tpDeliveryAddress['delivery_district'] ?? ''])),
    implode(', ', array_filter([$tpDeliveryAddress['delivery_state'] ?? '', $tpDeliveryAddress['delivery_country'] ?? ''])),
    !empty($tpDeliveryAddress['delivery_pincode']) ? 'Pincode: ' . $tpDeliveryAddress['delivery_pincode'] : '',
]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo $title;?> : <?php echo $business_name;?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/plugins/select2/css/select2.min.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        body { font-family: 'Poppins', sans-serif; }

        .btn-back-orders {
            display: inline-flex; align-items: center; gap: 6px;
            background: #fff; color: #667eea; border: 1px solid #e5e7eb;
            padding: 8px 16px; border-radius: 8px; font-weight: 600; font-size: 13.5px;
            text-decoration: none; transition: all .2s;
        }
        .btn-back-orders:hover { background: #f8fafc; color: #667eea; border-color: #667eea; }

        .apo-card { background: #fff; border-radius: 12px; padding: 22px; margin-bottom: 20px; box-shadow: 0 1px 3px rgba(0,0,0,.06); }
        .apo-card-title {
            font-size: 12.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .5px; color: #6b7280;
            margin-bottom: 16px; display: flex; align-items: center; gap: 6px;
        }
        .apo-card-title .material-icons-outlined { font-size: 17px; color: #667eea; }

        .apo-info-row { display: flex; gap: 24px; flex-wrap: wrap; margin-bottom: 4px; }
        .apo-info-chip { flex: 1; min-width: 180px; }
        .apo-info-chip label { display: block; font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .4px; color: #9ca3af; margin-bottom: 3px; }
        .apo-info-chip .value { font-size: 14.5px; font-weight: 600; color: #1f2937; }

        .apo-balance-card {
            background: linear-gradient(135deg, #ecfdf5 0%, #f0fdf4 100%); border: 1px solid #a7f3d0;
            border-radius: 12px; padding: 16px 20px; margin-bottom: 20px;
            display: flex; align-items: center; gap: 12px;
        }
        .apo-balance-card .material-icons-outlined { font-size: 30px; color: #10b981; }
        .apo-balance-card .value { font-size: 20px; font-weight: 700; color: #065f46; }
        .apo-balance-card .label { font-size: 11.5px; font-weight: 600; text-transform: uppercase; letter-spacing: .4px; color: #059669; }

        .apo-delivery-default { background: #f8fafc; border: 1px solid #e5e7eb; border-radius: 10px; padding: 14px 16px; font-size: 13.5px; color: #374151; line-height: 1.6; }
        .apo-delivery-check { display: flex; align-items: center; gap: 8px; margin-bottom: 14px; font-size: 14px; font-weight: 600; color: #374151; }
        .apo-delivery-check input { width: 16px; height: 16px; }
        .apo-delivery-fields { display: none; }
        .apo-delivery-fields.show { display: block; }

        .apo-add-panel { background: #f8fafc; border: 1px solid #e5e7eb; border-radius: 10px; padding: 18px; margin-bottom: 6px; }
        .apo-add-panel .form-label { font-size: 11.5px; font-weight: 600; color: #6b7280; margin-bottom: 4px; }
        #po_pickup_now_label:hover { background: #fef3c7; }
        #po_pickup_now_label.active { background: #f59e0b; border-color: #f59e0b; color: #fff; }
        /* Bootstrap's plain .col splits Qty/Price/Total/Disc%/Disc(Rs.)/Add
           into 6 equal-width slivers below ~576px — too narrow to read the
           number being typed. Two per row (with Add on its own full-width
           row) keeps every field wide enough to actually use on a phone. */
        @media (max-width: 576px) {
            .apo-add-panel .row.g-2 > .col { flex: 0 0 50%; max-width: 50%; }
            .apo-add-panel .row.g-2 > .col-auto { flex: 0 0 100%; max-width: 100%; margin-top: 4px; }
            .apo-add-panel .row.g-2 > .col-auto #add { width: 100%; }
        }
        #add {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); border: none; color: #fff;
            font-weight: 600; border-radius: 8px; transition: all .2s;
        }
        #add:hover, #add:focus { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(102,126,234,.35); color: #fff; }

        /* Product/Qty/Price/Disc/Total/action never fit six-across on a
           phone — scroll the table itself sideways instead of letting it
           force the whole page wider than the screen. */
        .apo-table-wrap { border: 1px solid #f1f5f9; border-radius: 10px; overflow-x: auto; margin-top: 18px; }
        .apo-table-wrap table { width: 100%; margin: 0; min-width: 520px; }
        .apo-table-wrap thead th {
            background: #f8fafc; color: #64748b; font-size: 11px; font-weight: 700;
            text-transform: uppercase; letter-spacing: .4px; padding: 10px 14px; border-bottom: 2px solid #e5e7eb;
        }
        .apo-table-wrap tbody td { padding: 5px !important; padding: 10px 14px !important; vertical-align: middle; font-size: 13.5px; color: #1e293b; border-bottom: 1px solid #f1f5f9; }
        .apo-table-wrap tbody tr:last-child td { border-bottom: none; }
        .apo-remove-chip {
            border: none; cursor: pointer; background: #fee2e2; color: #991b1b;
            font-size: 11px; font-weight: 600; padding: 4px 10px; border-radius: 20px;
        }
        .apo-remove-chip:hover { background: #fecaca; }

        .apo-summary-row {
            display: flex; align-items: center; gap: 18px; flex-wrap: wrap;
            background: #f8fafc; border-radius: 10px; padding: 14px 18px; margin: 18px 0;
            font-size: 14px; color: #374151;
        }
        .apo-summary-row .amt { font-weight: 700; color: #1f2937; }

        .apo-excess-card {
            background: #fffbeb; border: 1px solid #fde68a; border-radius: 12px; padding: 18px 20px; margin-bottom: 20px;
        }
        .apo-excess-card .apo-excess-title { font-weight: 700; color: #92400e; font-size: 14.5px; margin-bottom: 8px; }
        .apo-excess-card .apo-excess-desc { font-size: 12.5px; color: #78716c; margin-bottom: 10px; }
        .apo-progress-track { background: #fde68a; border-radius: 20px; height: 8px; overflow: hidden; margin: 8px 0 14px; }
        .apo-progress-fill { background: #10b981; height: 100%; border-radius: 20px; transition: width .3s; }

        .apo-screenshot-card {
            background: #fff; border: 1px solid #f1f5f9; border-radius: 10px; padding: 12px 14px;
            display: flex; align-items: center; gap: 12px; margin-bottom: 10px;
        }
        .apo-screenshot-card .thumb { width: 48px; height: 48px; border-radius: 8px; object-fit: cover; border: 1px solid #e5e7eb; flex-shrink: 0; }
        .apo-screenshot-card .thumb-placeholder {
            width: 48px; height: 48px; border-radius: 8px; background: #f3f4f6; flex-shrink: 0;
            display: flex; align-items: center; justify-content: center; color: #9ca3af;
        }
        .apo-screenshot-card .details { flex: 1; min-width: 0; font-size: 12.5px; color: #4b5563; }
        .apo-status-pill { padding: 3px 10px; border-radius: 20px; font-size: 10.5px; font-weight: 700; letter-spacing: .3px; text-transform: uppercase; }
        .apo-status-pill.accepted { background: #d1fae5; color: #065f46; }
        .apo-status-pill.rejected { background: #fee2e2; color: #991b1b; }
        .apo-status-pill.pending  { background: #fef3c7; color: #92400e; }

        .apo-upload-row { background: #fff; border: 1px dashed #d1d5db; border-radius: 10px; padding: 14px; }

        .btn-submit-po {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); border: none; color: #fff;
            font-weight: 600; padding: 11px 26px; border-radius: 10px; font-size: 14.5px; transition: all .2s;
        }
        .btn-submit-po:hover { transform: translateY(-1px); box-shadow: 0 4px 14px rgba(102,126,234,.4); color: #fff; }
    </style>
</head>
<body>
    <div class="app align-content-stretch d-flex flex-wrap">
        <div class="app-sidebar">
            <?php include("logo.php");?>
            <?php include("femi_menu.php");?>
        </div>
        <div class="app-container">
            <?php include("app-header.php");?>
            <div class="app-content">
                <div class="content-wrapper">
                    <div class="container-fluid">

                        <div class="row">
                            <div class="col d-flex align-items-center justify-content-between flex-wrap" style="gap:10px;">
                                <div class="page-description">
                                    <h1 style="margin:0;"><?php echo $title;?>
                                        <?php [$badgeBg, $badgeFg] = tpProductTypeBadgeColors($productType); ?>
                                        <span style="font-size:13px;font-weight:700;padding:4px 12px;border-radius:20px;background:<?=$badgeBg?>;color:<?=$badgeFg?>;vertical-align:middle;"><?=htmlspecialchars(tpProductTypeLabel($productType))?></span>
                                    </h1>
                                    <a href="add-purchase-order.php" style="font-size:12.5px;color:#6b7280;">Change order type</a>
                                </div>
                                <a href="manage-purchase-orders.php" class="btn-back-orders">
                                    <i class="material-icons" style="font-size:17px;">list_alt</i> My Purchase Orders
                                </a>
                            </div>
                        </div>

                        <?php if (isset($_SESSION['errorMessage'])): ?>
                        <div class="alert alert-danger"><?=htmlspecialchars($_SESSION['errorMessage']); unset($_SESSION['errorMessage']);?></div>
                        <?php endif; ?>
                        <br/>

                        <form action="purchase-order-action.php" method="post" id="uploadForm" onsubmit="return validatePoLines();">
                            <input type="hidden" id="advBalanceVal" value="<?=$advBalance?>">
                            <input type="hidden" name="approver_type" id="approver_type_input" value="company">
                            <input type="hidden" name="product_type" value="<?=htmlspecialchars($productType)?>">
                            <input type="hidden" name="preferred_cp_id" id="preferred_cp_id_input" value="">

                            <?php if ($assignedSs !== null || !empty($myCps)): ?>
                            <div class="apo-card">
                                <div class="apo-card-title"><i class="material-icons-outlined">alt_route</i>Submit To</div>
                                <div class="row g-2">
                                    <div class="col-md-4">
                                        <label class="d-flex align-items-center gap-2" style="border:1px solid #e5e7eb;border-radius:10px;padding:12px 14px;cursor:pointer;">
                                            <input type="radio" name="approver_choice" value="company" checked onchange="onApproverChange()"> Company
                                        </label>
                                    </div>
                                    <?php if ($assignedSs !== null): ?>
                                    <div class="col-md-4">
                                        <label class="d-flex align-items-center gap-2" style="border:1px solid #e5e7eb;border-radius:10px;padding:12px 14px;cursor:pointer;">
                                            <input type="radio" name="approver_choice" value="ss" onchange="onApproverChange()"> <?=htmlspecialchars($assignedSs['name'])?> (Super Stockist)
                                        </label>
                                    </div>
                                    <?php endif; ?>
                                    <?php foreach ($myCps as $cpOption): ?>
                                    <div class="col-md-4">
                                        <label class="d-flex align-items-center gap-2" style="border:1px solid #e5e7eb;border-radius:10px;padding:12px 14px;cursor:pointer;">
                                            <input type="radio" name="approver_choice" value="cp" data-cp-id="<?=(int)$cpOption['cp_db_id']?>" onchange="onApproverChange()"> <?=htmlspecialchars($cpOption['cp_name'])?> (<?=htmlspecialchars($cpOption['cp_code'])?>)
                                        </label>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                                <?php if (!empty($myCps) || $assignedSs !== null): ?>
                                <div id="cpStockHint" class="text-muted" style="font-size:12px;margin-top:8px;display:none;">Only products currently in stock there are shown below.</div>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>

                            <div class="apo-balance-card">
                                <i class="material-icons-outlined">account_balance_wallet</i>
                                <div>
                                    <div class="label">Available <?=htmlspecialchars(tpProductTypeLabel($productType))?> Advance Balance</div>
                                    <div class="value">&#8377;<span id="advBalanceDisplay"><?=inr_format($advBalance, 2)?></span></div>
                                </div>
                            </div>

                            <div class="apo-card">
                                <div class="apo-card-title"><i class="material-icons-outlined">badge</i>Order Details</div>
                                <div class="apo-info-row">
                                    <div class="apo-info-chip">
                                        <label>Territory Partner</label>
                                        <div class="value"><?=htmlspecialchars($Login_user_name)?></div>
                                    </div>
                                    <div class="apo-info-chip">
                                        <label>Invoice Date</label>
                                        <div class="value"><?=date("d-m-Y", strtotime($order_date))?></div>
                                    </div>
                                </div>
                            </div>

                            <div class="apo-card">
                                <div class="apo-card-title"><i class="material-icons-outlined">local_shipping</i>Delivery Address</div>

                                <label class="apo-delivery-check">
                                    <input type="checkbox" id="useDefaultDeliveryAddress" name="use_default_delivery_address" value="1" checked onchange="toggleDeliveryFields()">
                                    Use existing delivery address
                                </label>

                                <div id="defaultDeliveryPreview" class="apo-delivery-default">
                                    <?php if (!empty($tpDeliveryAddressParts)): ?>
                                        <?=implode('<br/>', array_map('htmlspecialchars', $tpDeliveryAddressParts))?>
                                    <?php else: ?>
                                        <span class="text-muted">No delivery address on file. Uncheck above to enter one.</span>
                                    <?php endif; ?>
                                </div>

                                <div id="customDeliveryFields" class="apo-delivery-fields">
                                    <div class="row g-2 mb-2">
                                        <div class="col-md-6">
                                            <label class="form-label">Address Line 1</label>
                                            <input type="text" name="custom_delivery_line1" id="custom_delivery_line1" class="form-control" placeholder="Address Line 1">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Address Line 2</label>
                                            <input type="text" name="custom_delivery_line2" class="form-control" placeholder="Address Line 2">
                                        </div>
                                    </div>
                                    <div class="row g-2 mb-2">
                                        <div class="col-md-3">
                                            <label class="form-label">City</label>
                                            <input type="text" name="custom_delivery_city" class="form-control" placeholder="City">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label">District</label>
                                            <input type="text" name="custom_delivery_district" class="form-control" placeholder="District">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label">State</label>
                                            <input type="text" name="custom_delivery_state" class="form-control" placeholder="State">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label">Pincode</label>
                                            <input type="text" name="custom_delivery_pincode" class="form-control" placeholder="Pincode">
                                        </div>
                                    </div>
                                    <div class="row g-2">
                                        <div class="col-md-4">
                                            <label class="form-label">Country</label>
                                            <input type="text" name="custom_delivery_country" class="form-control" placeholder="Country" value="India">
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="po-eta-banner">
                                <div class="po-eta-banner-track">
                                    <span><i class="material-icons-outlined">local_shipping</i> Your purchase order will reach you within 3 to 5 working days.</span>
                                </div>
                            </div>
                            <?php include __DIR__ . '/include/po-eta-banner-style.php'; ?>

                            <?php if (empty($productList)): ?>
                            <div class="alert alert-warning">No products available to order.</div>
                            <?php else: ?>
                            <div class="apo-card">
                                <div class="apo-card-title"><i class="material-icons-outlined">add_shopping_cart</i>Add Product</div>

                                <div class="apo-add-panel">
                                    <label class="form-label">Select Product</label>
                                    <select class="form-control mb-2" id="pr_select" onchange="showPoPrice(this.value)">
                                        <option value=""></option>
                                        <?php foreach ($productList as $p): ?>
                                        <option value="<?=$p['id']?>" data-price="<?=htmlspecialchars($p['stockist_price'])?>" data-ppc="<?=(int)($p['packs_per_carton'] ?? 0)?>"><?=htmlspecialchars($p['productName'])?></option>
                                        <?php endforeach; ?>
                                    </select>

                                    <div class="row g-2 align-items-end">
                                        <div class="col">
                                            <label class="form-label">Qty</label>
                                            <input type="number" min="1" id="po_qty" onkeyup="poTotal()" placeholder="Qty" class="form-control">
                                            <div id="po_qty_ppc_hint" style="display:none;font-size:11px;color:#f59e0b;font-weight:600;margin-top:3px;"></div>
                                        </div>
                                        <div class="col">
                                            <label class="form-label">Price</label>
                                            <input type="number" min="0" step="any" id="po_price" placeholder="Price" class="form-control" disabled>
                                        </div>
                                        <div class="col">
                                            <label class="form-label">Total</label>
                                            <input type="number" min="0" step="any" id="po_total" placeholder="Total" class="form-control" readonly>
                                        </div>
                                        <div class="col">
                                            <label class="form-label">Disc(%)</label>
                                            <input type="number" min="0" step="any" id="po_disc_pct" onkeyup="poDiscAmount()" placeholder="Disc(%)" class="form-control">
                                        </div>
                                        <div class="col">
                                            <label class="form-label">Disc(Rs.)</label>
                                            <input type="number" min="0" step="any" id="po_disc_amt" placeholder="Disc(Rs.)" class="form-control">
                                        </div>
                                        <?php if ($allowSelfPickup): ?>
                                        <div class="col-auto">
                                            <label class="form-label" style="display:block;">&nbsp;</label>
                                            <label id="po_pickup_now_label" for="po_pickup_now" style="display:flex;align-items:center;justify-content:center;gap:6px;font-size:12.5px;font-weight:600;white-space:nowrap;height:38px;padding:0 14px;border-radius:8px;cursor:pointer;user-select:none;border:1.5px solid #fde68a;background:#fffbeb;color:#92400e;transition:background .15s,border-color .15s,color .15s;width:100%;box-sizing:border-box;">
                                                <input type="checkbox" id="po_pickup_now" onchange="document.getElementById('po_pickup_now_label').classList.toggle('active', this.checked)" style="width:16px;height:16px;accent-color:#f59e0b;">
                                                <i class="material-icons-outlined" style="font-size:16px;">storefront</i> Pick up myself
                                            </label>
                                        </div>
                                        <?php endif; ?>
                                        <div class="col-auto">
                                            <button type="button" class="btn" id="add" onclick="addPoLine()"><i class="material-icons" style="font-size:16px;vertical-align:middle;">add</i> Add</button>
                                        </div>
                                    </div>
                                </div>

                                <div class="apo-table-wrap">
                                <table class="table table-bordered mb-0">
                                    <thead><tr><th>#</th><th>Product</th><th>Qty</th><th>Price</th><th>Disc</th><th>Total</th><th></th></tr></thead>
                                    <tbody id="poItemsBody">
                                        <tr id="poItemsEmptyRow"><td colspan="7" class="text-center text-muted">No products added yet.</td></tr>
                                    </tbody>
                                </table>
                                </div>
                                <div id="hiddenInputsHolder"></div>

                                <div class="apo-summary-row">
                                    <span>Order Total: <span class="amt" id="poGrandTotal">&#8377;0.00</span></span>
                                    <span style="color:#d1d5db;">|</span>
                                    <span>Available <?=htmlspecialchars(tpProductTypeLabel($productType))?> Advance Balance: <span class="amt">&#8377;<span id="advBalanceDisplay2"><?=inr_format($advBalance, 2)?></span></span></span>
                                </div>
                            </div>

                            <div id="poExcessWarning" class="apo-excess-card" style="display:none;">
                                <div class="apo-excess-title">Your order total exceeds your available <?=htmlspecialchars(tpProductTypeLabel($productType))?> advance balance by &#8377;<span id="poExcessAmount">0.00</span></div>
                                <div class="apo-excess-desc">
                                    Submit a <?=htmlspecialchars(tpProductTypeLabel($productType))?> advance payment for review to cover the difference. Your cart and delivery details will be
                                    saved and restored automatically when you come back to finish this order.
                                </div>

                                <div id="poAdvanceCoveredNote" style="display:none;font-size:13px;color:#065f46;background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:10px 14px;margin-bottom:12px;">
                                    <i class="material-icons-outlined" style="font-size:16px;vertical-align:middle;">check_circle</i>
                                    An advance payment of &#8377;<span id="poAdvanceCoveredAmt">0.00</span> is already submitted and awaiting/passed company review —
                                    you can submit this order now; the payment will be verified before invoicing.
                                </div>

                                <button type="button" class="btn-submit-po" id="poGoToAdvanceBtn" onclick="goToAdvancePayment()">
                                    <i class="material-icons-outlined" style="vertical-align:middle;font-size:18px;">account_balance_wallet</i>
                                    Submit Advance Payment for &#8377;<span id="poExcessAmount2">0.00</span>
                                </button>
                            </div>

                            <div id="poCourierCard" class="apo-card" style="<?=$courierPoolTotal > 0 ? 'background:#ecfdf5;border-color:#a7f3d0;' : 'background:#fffbeb;border-color:#fde68a;'?>">
                                <div class="apo-card-title" style="margin-bottom:8px;"><i class="material-icons-outlined">local_shipping</i>Courier Payment</div>
                                <div id="poCourierNote">
                                <?php if ($courierPoolTotal > 0): ?>
                                <div style="color:#065f46;font-size:13.5px;font-weight:600;margin-bottom:10px;">
                                    <i class="material-icons-outlined" style="vertical-align:middle;font-size:16px;">check_circle</i>
                                    &#8377;<?=number_format($courierPoolTotal, 2)?> already paid. If this order's exact courier fee (based on its real box count) comes to more than that, click "Pay Courier Amount" below to see and pay the remaining difference.
                                </div>
                                <?php elseif ($allowSelfPickup): ?>
                                <div style="color:#92400e;font-size:13.5px;margin-bottom:10px;">
                                    A courier fee (based on your order's box count) must be paid before this order can be submitted. Picking up some or all of it yourself? Use "Pick Up Order" below.
                                </div>
                                <?php else: ?>
                                <div style="color:#92400e;font-size:13.5px;margin-bottom:10px;">
                                    A courier fee (based on your order's box count) must be paid before this order can be submitted.
                                </div>
                                <?php endif; ?>
                                </div>
                                <div style="display:flex;gap:10px;flex-wrap:wrap;">
                                <button type="button" class="btn-submit-po" id="poGoToCourierBtn" onclick="goToCourierPayment()" style="background:linear-gradient(135deg, #f59e0b 0%, #d97706 100%);">
                                    <i class="material-icons-outlined" style="vertical-align:middle;font-size:18px;">qr_code_2</i>
                                    Pay Courier Amount
                                </button>
                                <?php if ($allowSelfPickup): ?>
                                <button type="button" class="btn-submit-po" id="poPickupBtn" onclick="openPickupModal()" style="background:#fff;border:2px solid #f59e0b;color:#92400e;">
                                    <i class="material-icons-outlined" style="vertical-align:middle;font-size:18px;">storefront</i>
                                    Pick Up Order
                                </button>
                                <?php endif; ?>
                                </div>
                            </div>

                            <button type="submit" name="submit_po" id="poSubmitBtn" onclick="return confirm('Submit this purchase order?');" class="btn-submit-po">
                                <i class="material-icons" style="vertical-align:middle;font-size:18px;">add</i> Submit Purchase Order
                            </button>
                            <?php endif; ?>
                        </form>

                        <!-- Pick Up Order modal — per-line "I'll collect this
                             myself" toggle. A line marked pickup is excluded
                             from the courier box/fee calc entirely (not
                             discounted, fully exempt) — see
                             shared/TpCourierPayment.php's
                             tpCourierFilterToCourierItems(). Only rendered for
                             a TP Company has opted into self-pickup. -->
                        <?php if ($allowSelfPickup): ?>
                        <div class="modal fade" id="pickupModal" tabindex="-1" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-scrollable">
                                <div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;">
                                    <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                                        <h6 class="modal-title" style="font-weight:700;color:#1f2937;">
                                            <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#f59e0b;">storefront</i>
                                            Which products will you pick up yourself?
                                        </h6>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body" style="padding:18px 22px;">
                                        <p style="font-size:12.5px;color:#6b7280;margin-bottom:14px;">
                                            A product marked "Pick up" is excluded from the courier fee entirely. Anything left as "Courier" still needs to be paid for and delivered.
                                        </p>
                                        <label style="display:flex;align-items:center;gap:6px;font-size:13px;font-weight:600;color:#1f2937;border-bottom:1px solid #e9ecef;padding-bottom:10px;margin-bottom:10px;cursor:pointer;">
                                            <input type="checkbox" id="pickupSelectAll" onchange="togglePickupSelectAll(this.checked)" style="width:17px;height:17px;"> Pick up all
                                        </label>
                                        <div id="pickupModalList"></div>
                                    </div>
                                    <div class="modal-footer" style="border-top:1px solid #e9ecef;">
                                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                                        <button type="button" class="btn btn-primary btn-sm" onclick="savePickupSelections()">Save</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- Switching Submit To → Channel Partner mid-cart: any
                             line already added that this CP doesn't actually
                             stock (or doesn't have enough of) can't silently
                             ride along — the TP must explicitly confirm
                             dropping it, or the switch itself is cancelled and
                             the cart stays exactly as it was under
                             Company/SS. See checkCpStockMismatch() /
                             showCpSwitchWarning() in the script below. -->
                        <?php if ($myCp !== null || $assignedSs !== null): ?>
                        <div class="modal fade" id="cpSwitchWarningModal" tabindex="-1" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-scrollable">
                                <div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;">
                                    <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                                        <h6 class="modal-title" style="font-weight:700;color:#1f2937;">
                                            <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#ef4444;">error_outline</i>
                                            Not enough stock at the selected source
                                        </h6>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body" style="padding:18px 22px;">
                                        <p style="font-size:12.5px;color:#6b7280;margin-bottom:14px;">
                                            These products already added to your cart aren't available (or don't have enough stock) there. Remove them and continue, or cancel to keep this order with your current Submit To.
                                        </p>
                                        <div id="cpSwitchWarningList"></div>
                                    </div>
                                    <div class="modal-footer" style="border-top:1px solid #e9ecef;flex-wrap:wrap;gap:8px;">
                                        <button type="button" class="btn btn-secondary btn-sm" onclick="cancelCpSwitch()">Cancel — Keep Current</button>
                                        <button type="button" class="btn btn-danger btn-sm" onclick="confirmCpSwitchRemoveItems()">Remove &amp; Continue</button>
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
    <script src="../../assets/plugins/select2/js/select2.full.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/heic2any/dist/heic2any.min.js"></script>

    <script>
    $(document).ready(function() {
        $('#pr_select').select2({ width: '100%', placeholder: 'Select Product' });
    });

    function toggleDeliveryFields() {
        var useDefault = document.getElementById('useDefaultDeliveryAddress').checked;
        document.getElementById('defaultDeliveryPreview').style.display = useDefault ? '' : 'none';
        document.getElementById('customDeliveryFields').classList.toggle('show', !useDefault);
    }

    // Diaper purchase orders must be ordered in whole cartons — see
    // showPoPrice()/addPoLine()'s packs_per_carton (data-ppc) enforcement
    // below. Napkin orders are unaffected; not requested for that type.
    var isDiaperType = <?php echo json_encode($productType === 'diaper'); ?>;

    // 'disabled' | 'all' | 'cp_only' — see shared/TpCourierPayment.php's
    // tpPickupMode(). 'cp_only' means pickup is only actually usable once
    // the TP has the CP submit-to option selected below, so live-toggled by
    // refreshPickupAvailability() rather than baked in at page render.
    var pickupMode      = <?php echo json_encode($pickupMode); ?>;
    var currentApprover = 'company';
    // The actual radio element currently in effect — tracked separately
    // from currentApprover's string value because a TP covering more than
    // one district can now have several radios all sharing value="cp" (one
    // per Channel Partner), so looking a radio back up by value="cp" alone
    // is ambiguous. cancelCpSwitch() needs the exact element to restore.
    var currentApproverEl = document.querySelector('input[name="approver_choice"][value="company"]');

    var poLines = [];

    function showPoPrice(str) {
        var sel = document.getElementById('pr_select');
        var opt = sel.options[sel.selectedIndex];
        document.getElementById('po_price').value = str ? (opt.getAttribute('data-price') || '') : '';
        // Only present on CP-sourced options — caps the qty field at what
        // that CP actually has, so a TP can't request more than their CP
        // can supply. Absent entirely for Company/SS's unrestricted list.
        var avail = str ? opt.getAttribute('data-avail') : null;
        var qtyInput = document.getElementById('po_qty');
        qtyInput.max = avail || '';

        // Diaper qty must land on a whole-carton multiple — see addPoLine()
        // for the actual enforcement; this just steers the input + shows why.
        var ppcHint = document.getElementById('po_qty_ppc_hint');
        var ppc = (isDiaperType && str) ? (parseInt(opt.getAttribute('data-ppc'), 10) || 0) : 0;
        if (ppc > 0) {
            qtyInput.step = ppc;
            qtyInput.min = ppc;
            if (ppcHint) {
                ppcHint.textContent = 'Carton = ' + ppc + ' — enter ' + ppc + ', ' + (ppc * 2) + ', ' + (ppc * 3) + '… only';
                ppcHint.style.display = '';
            }
        } else {
            qtyInput.step = 1;
            qtyInput.min = 1;
            if (ppcHint) ppcHint.style.display = 'none';
        }
        poTotal();
    }

    function poTotal() {
        var qty   = parseFloat(document.getElementById('po_qty').value) || 0;
        var price = parseFloat(document.getElementById('po_price').value) || 0;
        document.getElementById('po_total').value = (qty * price).toFixed(2);
        poDiscAmount();
    }

    function poDiscAmount() {
        var total = parseFloat(document.getElementById('po_total').value) || 0;
        var pct   = parseFloat(document.getElementById('po_disc_pct').value) || 0;
        document.getElementById('po_disc_amt').value = (total * pct / 100).toFixed(2);
    }

    function addPoLine() {
        var sel   = document.getElementById('pr_select');
        var prId  = sel.value;
        var prName = sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].text : '';
        var qty   = parseInt(document.getElementById('po_qty').value) || 0;
        var price = parseFloat(document.getElementById('po_price').value) || 0;
        var discPct = parseFloat(document.getElementById('po_disc_pct').value) || 0;
        var discAmt = parseFloat(document.getElementById('po_disc_amt').value) || 0;

        if (!prId) { alert('Select a product.'); return; }
        if (qty <= 0) { alert('Enter a valid qty.'); return; }
        var selOpt = sel.options[sel.selectedIndex];
        var availAttr = selOpt ? selOpt.getAttribute('data-avail') : null;
        if (availAttr !== null && qty > parseInt(availAttr)) {
            alert('Only ' + availAttr + ' available in stock at this CP.');
            return;
        }
        // Diaper orders must be placed in whole cartons — packs_per_carton
        // (data-ppc) is this product's carton size; the qty input's step/min
        // above already steers toward this, but re-checked here since the
        // field can still be typed/pasted around that.
        var ppcAttr = (isDiaperType && selOpt) ? (parseInt(selOpt.getAttribute('data-ppc'), 10) || 0) : 0;
        if (ppcAttr > 0 && qty % ppcAttr !== 0) {
            alert('Qty must be a multiple of ' + ppcAttr + ' for this product (1 carton = ' + ppcAttr + ') — e.g. ' + ppcAttr + ', ' + (ppcAttr * 2) + ', ' + (ppcAttr * 3) + '.');
            return;
        }
        for (var i = 0; i < poLines.length; i++) {
            if (poLines[i].pr_id === prId) { alert('That product is already added.'); return; }
        }

        var pickupNowEl = document.getElementById('po_pickup_now');
        var pickupNow = pickupNowEl ? pickupNowEl.checked : false;
        poLines.push({ pr_id: prId, name: prName, qty: qty, price: price, discPct: discPct, discAmt: discAmt, method: pickupNow ? 'pickup' : 'courier' });
        renderPoLines();

        $(sel).val('').trigger('change');
        document.getElementById('po_qty').value = '';
        document.getElementById('po_price').value = '';
        document.getElementById('po_total').value = '';
        document.getElementById('po_disc_pct').value = '';
        document.getElementById('po_disc_amt').value = '';
        if (pickupNowEl) {
            pickupNowEl.checked = false;
            document.getElementById('po_pickup_now_label').classList.remove('active');
        }
    }

    function removePoLine(idx) {
        poLines.splice(idx, 1);
        renderPoLines();
    }

    function renderPoLines() {
        var tbody = document.getElementById('poItemsBody');
        tbody.innerHTML = '';
        if (poLines.length === 0) {
            tbody.innerHTML = '<tr id="poItemsEmptyRow"><td colspan="7" class="text-center text-muted">No products added yet.</td></tr>';
        } else {
            poLines.forEach(function(l, idx) {
                var grossTotal = l.qty * l.price;
                var netTotal = (grossTotal - l.discAmt).toFixed(2);
                var tr = document.createElement('tr');
                var pickupBadge = l.method === 'pickup'
                    ? ' <span style="font-size:10px;font-weight:700;padding:2px 8px;border-radius:12px;background:#fef3c7;color:#92400e;vertical-align:middle;">Pickup</span>'
                    : '';
                tr.innerHTML =
                    '<th>' + (idx + 1) + '</th>' +
                    '<td>' + l.name + pickupBadge + '</td>' +
                    '<td>' + l.qty + '</td>' +
                    '<td>₹' + l.price.toFixed(2) + '</td>' +
                    '<td>₹' + l.discAmt.toFixed(2) + '(' + l.discPct.toFixed(2) + '%)</td>' +
                    '<td><strong>₹' + netTotal + '</strong></td>' +
                    '<td><button type="button" class="apo-remove-chip" onclick="removePoLine(' + idx + ')">Remove</button></td>';
                tbody.appendChild(tr);
            });
        }

        var holder = document.getElementById('hiddenInputsHolder');
        holder.innerHTML = '';
        poLines.forEach(function(l) {
            holder.innerHTML +=
                '<input type="hidden" name="pr_id[]" value="' + l.pr_id + '">' +
                '<input type="hidden" name="qty[]" value="' + l.qty + '">' +
                '<input type="hidden" name="price[]" value="' + l.price + '">' +
                '<input type="hidden" name="discount_percentage[]" value="' + l.discPct + '">' +
                '<input type="hidden" name="discount_amount[]" value="' + l.discAmt + '">' +
                '<input type="hidden" name="pickup_method[]" value="' + (l.method || 'courier') + '">';
        });

        updateCourierNote();
        updatePoSummary();
    }

    // Whether any line still needs a courier at all — if every line is
    // marked "pickup", the whole courier requirement (payment button,
    // client-side gate) drops away entirely, since there's genuinely
    // nothing left for the box/fee calc to charge for.
    function cartHasCourierItems() {
        return poLines.some(function (l) { return l.method !== 'pickup'; });
    }

    function updateCourierNote() {
        var card = document.getElementById('poCourierCard');
        var note = document.getElementById('poCourierNote');
        var payBtn = document.getElementById('poGoToCourierBtn');
        if (!card || !note || !payBtn) return;

        if (poLines.length > 0 && !cartHasCourierItems()) {
            card.style.background = '#ecfdf5';
            card.style.borderColor = '#a7f3d0';
            note.innerHTML = '<div style="color:#065f46;font-size:13.5px;font-weight:600;margin-bottom:10px;">' +
                '<i class="material-icons-outlined" style="vertical-align:middle;font-size:16px;">check_circle</i> ' +
                'All items marked for pickup — no courier payment needed. You can submit this order directly.</div>';
            payBtn.style.display = 'none';
        } else {
            payBtn.style.display = '';
            if (courierPoolTotal <= 0) {
                card.style.background = '#fffbeb';
                card.style.borderColor = '#fde68a';
            }
        }
    }

    // Pick Up Order modal — lets the TP mark individual lines as "pick up
    // myself" instead of courier. Reflects/edits poLines[].method directly.
    function openPickupModal() {
        if (poLines.length === 0) {
            alert('Add at least one product first.');
            return;
        }
        var list = document.getElementById('pickupModalList');
        list.innerHTML = poLines.map(function (l, idx) {
            var checked = l.method === 'pickup' ? 'checked' : '';
            return '<label style="display:flex;align-items:center;justify-content:space-between;gap:10px;border:1px solid #e5e7eb;border-radius:10px;padding:10px 14px;margin-bottom:8px;cursor:pointer;">' +
                '<span>' + l.name + ' <span class="text-muted" style="font-size:11.5px;">(Qty ' + l.qty + ')</span></span>' +
                '<span style="display:flex;align-items:center;gap:6px;white-space:nowrap;">' +
                    '<input type="checkbox" class="pickup-line-check" data-idx="' + idx + '" ' + checked + ' style="width:17px;height:17px;"> Pick up myself' +
                '</span>' +
            '</label>';
        }).join('');
        // "Pick up all" reflects the current state (checked only when every
        // line is already marked pickup), not just reset to unchecked.
        document.getElementById('pickupSelectAll').checked = poLines.every(function (l) { return l.method === 'pickup'; });
        var modal = new bootstrap.Modal(document.getElementById('pickupModal'));
        modal.show();
    }

    function togglePickupSelectAll(checked) {
        document.querySelectorAll('.pickup-line-check').forEach(function (chk) { chk.checked = checked; });
    }

    function savePickupSelections() {
        document.querySelectorAll('.pickup-line-check').forEach(function (chk) {
            var idx = parseInt(chk.getAttribute('data-idx'), 10);
            if (poLines[idx]) poLines[idx].method = chk.checked ? 'pickup' : 'courier';
        });
        renderPoLines();
        var modalEl = document.getElementById('pickupModal');
        var modal = bootstrap.Modal.getInstance(modalEl);
        if (modal) modal.hide();
    }

    // Whether an advance-payment submission already exists (pending review
    // or accepted) that can cover the excess — set server-side by checking
    // tp_advance_payment_submissions, refreshed on every page load including
    // the redirect back from add-advance-payment.php. Both pools are sent
    // down so the radio toggle can swap between them without a reload —
    // company is the default/fallback and the only pool that exists at all
    // when this TP has no SS assignment.
    var advBalanceByApprover = {
        company: <?=json_encode($advBalanceCompany)?>,
        ss: <?=json_encode($advBalanceSs)?>
    };
    var eligibleSubmissionByApprover = {
        company: { has: <?=json_encode($hasEligibleAdvanceSubmissionCompany)?>, total: <?=json_encode($eligibleAdvanceSubmissionTotalCompany)?> },
        ss: { has: <?=json_encode($hasEligibleAdvanceSubmissionSs)?>, total: <?=json_encode($eligibleAdvanceSubmissionTotalSs)?> }
    };
    var hasEligibleAdvanceSubmission = eligibleSubmissionByApprover.company.has;
    var eligibleAdvanceSubmissionTotal = eligibleSubmissionByApprover.company.total;

    // The static, unfiltered <option> list rendered server-side for Company/SS
    // — captured once so switching back from CP mode can restore it exactly,
    // instead of re-fetching or losing it.
    var defaultProductOptionsHtml = null;
    var cpHintEl = document.getElementById('cpStockHint');

    // Switching Submit To → this Channel Partner while the cart already has
    // lines added under Company/SS needs a detour: those lines were added
    // with no stock constraint at all, so some may not exist (or not have
    // enough qty) at this specific CP. Checked against the CP's real stock
    // before the switch is allowed to actually happen — see
    // showCpSwitchWarning()/cancelCpSwitch()/confirmCpSwitchRemoveItems().
    var pendingCpSwitchChoice = null;
    var pendingCpSwitchApprover = null;
    var pendingCpMismatchedIds = [];

    // Source for the stock-mismatch check on a given approver — 'cp' and
    // 'ss' both source from a specific holder's actual stock (not the
    // static Company catalog), so switching to either needs the same
    // already-in-cart-but-not-in-stock-there check.
    function stockCheckUrl(choice, approver) {
        if (approver === 'cp') {
            var cpId = choice.getAttribute('data-cp-id');
            return 'get-cp-products.php?cp_id=' + encodeURIComponent(cpId) + '&product_type=<?=urlencode($productType)?>';
        }
        if (approver === 'ss') {
            return 'get-ss-products.php?product_type=<?=urlencode($productType)?>';
        }
        return null;
    }

    function onApproverChange() {
        var choice = document.querySelector('input[name="approver_choice"]:checked');
        var approver = choice ? choice.value : 'company';
        var checkUrl = stockCheckUrl(choice, approver);

        if (checkUrl && poLines.length > 0) {
            $.getJSON(checkUrl, function (data) {
                var stockMap = {};
                (data || []).forEach(function (p) { stockMap[p.product_id] = parseInt(p.available_qty) || 0; });
                var mismatched = [];
                poLines.forEach(function (l) {
                    var avail = stockMap.hasOwnProperty(l.pr_id) ? stockMap[l.pr_id] : null;
                    if (avail === null || avail < l.qty) mismatched.push({ pr_id: l.pr_id, name: l.name, qty: l.qty, avail: avail });
                });
                if (mismatched.length > 0) {
                    pendingCpSwitchChoice = choice;
                    pendingCpSwitchApprover = approver;
                    pendingCpMismatchedIds = mismatched.map(function (m) { return m.pr_id; });
                    showCpSwitchWarning(mismatched);
                } else {
                    applyApproverChange(choice, approver);
                }
            }).fail(function () {
                // Couldn't verify — let the normal switch proceed; loadCpProducts()/
                // loadSsProducts() has its own failure handling for a genuinely
                // broken fetch.
                applyApproverChange(choice, approver);
            });
            return;
        }

        applyApproverChange(choice, approver);
    }

    function showCpSwitchWarning(mismatched) {
        var list = document.getElementById('cpSwitchWarningList');
        list.innerHTML = mismatched.map(function (m) {
            var reason = (m.avail === null) ? 'Not available there' : ('Only ' + m.avail + ' in stock (need ' + m.qty + ')');
            return '<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;border:1px solid #fee2e2;background:#fef2f2;border-radius:10px;padding:10px 14px;margin-bottom:8px;">' +
                '<span>' + escHtmlPo(m.name) + ' <span class="text-muted" style="font-size:11.5px;">(Qty ' + m.qty + ')</span></span>' +
                '<span style="font-size:11px;font-weight:700;color:#991b1b;white-space:nowrap;">' + escHtmlPo(reason) + '</span>' +
            '</div>';
        }).join('');
        var modal = new bootstrap.Modal(document.getElementById('cpSwitchWarningModal'));
        modal.show();
    }

    // TP declined to drop the mismatched items — the radio never actually
    // changed in applyApproverChange(), so currentApproverEl still holds
    // whatever was active before this attempt; just re-check that exact
    // element (not a value="..." lookup — ambiguous now that multiple CP
    // radios can share value="cp").
    function cancelCpSwitch() {
        if (currentApproverEl) currentApproverEl.checked = true;
        pendingCpSwitchChoice = null;
        pendingCpSwitchApprover = null;
        pendingCpMismatchedIds = [];
        var modalEl = document.getElementById('cpSwitchWarningModal');
        var modal = bootstrap.Modal.getInstance(modalEl);
        if (modal) modal.hide();
    }

    function confirmCpSwitchRemoveItems() {
        if (!pendingCpSwitchChoice) return;
        poLines = poLines.filter(function (l) { return pendingCpMismatchedIds.indexOf(l.pr_id) === -1; });
        renderPoLines();
        var choice = pendingCpSwitchChoice;
        var approver = pendingCpSwitchApprover;
        pendingCpSwitchChoice = null;
        pendingCpSwitchApprover = null;
        pendingCpMismatchedIds = [];
        applyApproverChange(choice, approver);
        var modalEl = document.getElementById('cpSwitchWarningModal');
        var modal = bootstrap.Modal.getInstance(modalEl);
        if (modal) modal.hide();
    }

    function applyApproverChange(choice, approver) {
        currentApprover = approver;
        currentApproverEl = choice;
        // A CP-sourced order still draws from and is approved against the
        // Company advance pool — 'cp' is a stock-source tag, not a third
        // balance pool (see the PHP comment above $myCp). approver_type
        // posted to the server is therefore always 'company' or 'ss'.
        document.getElementById('approver_type_input').value = (approver === 'cp') ? 'company' : approver;

        var balKey = (approver === 'cp') ? 'company' : approver;
        var bal = advBalanceByApprover[balKey];
        if (bal === null || bal === undefined) bal = 0;
        document.getElementById('advBalanceVal').value = bal;
        document.getElementById('advBalanceDisplay').textContent = bal.toFixed(2);
        document.getElementById('advBalanceDisplay2').textContent = bal.toFixed(2);

        hasEligibleAdvanceSubmission = eligibleSubmissionByApprover[balKey].has;
        eligibleAdvanceSubmissionTotal = eligibleSubmissionByApprover[balKey].total;

        if (approver === 'cp') {
            var cpId = choice.getAttribute('data-cp-id');
            document.getElementById('preferred_cp_id_input').value = cpId;
            loadCpProducts(cpId);
            if (cpHintEl) cpHintEl.style.display = '';
        } else if (approver === 'ss') {
            document.getElementById('preferred_cp_id_input').value = '';
            loadSsProducts();
            if (cpHintEl) cpHintEl.style.display = '';
        } else {
            document.getElementById('preferred_cp_id_input').value = '';
            restoreDefaultProducts();
            if (cpHintEl) cpHintEl.style.display = 'none';
        }

        refreshPickupAvailability();
        updatePoSummary();
    }

    // Whether "pick up myself" is actually usable right now, given both the
    // Company-set pickup mode for this TP/type and which approver is
    // currently chosen — 'cp_only' only counts once the CP option is picked.
    function pickupCurrentlyAllowed() {
        // 'cp_only' covers CP OR SS — both are somewhere a TP can physically
        // collect from; only a plain Company order needs courier.
        return pickupMode === 'all' || (pickupMode === 'cp_only' && (currentApprover === 'cp' || currentApprover === 'ss'));
    }

    // Live-toggles the pickup UI whenever the approver choice changes —
    // needed because 'cp_only' mode's real availability isn't known until
    // the TP picks an approver, which happens after this page has already
    // rendered. Any line already marked "pickup" is reset to "courier" the
    // moment pickup becomes unavailable, so a cart built while CP was
    // selected can't silently keep a pickup exemption after switching to
    // Company.
    function refreshPickupAvailability() {
        var allowed = pickupCurrentlyAllowed();
        var addLineLabel = document.getElementById('po_pickup_now_label');
        var pickupBtn = document.getElementById('poPickupBtn');
        if (addLineLabel) addLineLabel.style.display = allowed ? '' : 'none';
        if (pickupBtn) pickupBtn.style.display = allowed ? '' : 'none';

        if (!allowed) {
            var pickupNowEl = document.getElementById('po_pickup_now');
            if (pickupNowEl) {
                pickupNowEl.checked = false;
                if (addLineLabel) addLineLabel.classList.remove('active');
            }
            var changed = false;
            poLines.forEach(function (l) {
                if (l.method === 'pickup') { l.method = 'courier'; changed = true; }
            });
            if (changed) { renderPoLines(); return; }
        }
        updateCourierNote();
    }

    // Swaps the product picker to only what this CP actually has in stock —
    // the TP can't request more than the CP they'll actually collect from
    // can supply. Falls back to the full catalog list on any load failure
    // rather than leaving the picker stuck on "Loading…".
    function loadCpProducts(cpId) {
        var sel = document.getElementById('pr_select');
        if (!defaultProductOptionsHtml) { defaultProductOptionsHtml = sel.innerHTML; }
        $(sel).val('').trigger('change');
        document.getElementById('po_price').value = '';
        sel.innerHTML = '<option value="">Loading…</option>';
        sel.disabled = true;
        $.getJSON('get-cp-products.php?cp_id=' + encodeURIComponent(cpId) + '&product_type=<?=urlencode($productType)?>', function (data) {
            var opts = '<option value=""></option>';
            (data || []).forEach(function (p) {
                opts += '<option value="' + p.product_id + '" data-price="' + p.rate + '" data-avail="' + p.available_qty + '" data-ppc="' + (p.packs_per_carton || 0) + '">' + escHtmlPo(p.productName) + '</option>';
            });
            sel.innerHTML = opts;
            sel.disabled = false;
            if (!data || !data.length) {
                sel.innerHTML = '<option value="">No stock available at this CP</option>';
                sel.disabled = true;
            }
        }).fail(function () {
            sel.innerHTML = defaultProductOptionsHtml;
            sel.disabled = false;
        });
    }

    function loadSsProducts() {
        var sel = document.getElementById('pr_select');
        if (!defaultProductOptionsHtml) { defaultProductOptionsHtml = sel.innerHTML; }
        $(sel).val('').trigger('change');
        document.getElementById('po_price').value = '';
        sel.innerHTML = '<option value="">Loading…</option>';
        sel.disabled = true;
        $.getJSON('get-ss-products.php?product_type=<?=urlencode($productType)?>', function (data) {
            var opts = '<option value=""></option>';
            (data || []).forEach(function (p) {
                opts += '<option value="' + p.product_id + '" data-price="' + p.rate + '" data-avail="' + p.available_qty + '" data-ppc="' + (p.packs_per_carton || 0) + '">' + escHtmlPo(p.productName) + '</option>';
            });
            sel.innerHTML = opts;
            sel.disabled = false;
            if (!data || !data.length) {
                sel.innerHTML = '<option value="">No stock available at your Super Stockist</option>';
                sel.disabled = true;
            }
        }).fail(function () {
            sel.innerHTML = defaultProductOptionsHtml;
            sel.disabled = false;
        });
    }

    function restoreDefaultProducts() {
        var sel = document.getElementById('pr_select');
        if (defaultProductOptionsHtml) {
            $(sel).val('').trigger('change');
            document.getElementById('po_price').value = '';
            sel.innerHTML = defaultProductOptionsHtml;
            sel.disabled = false;
        }
    }

    function escHtmlPo(str) {
        return $('<div>').text(str == null ? '' : str).html();
    }

    function poGrandTotal() {
        var total = 0;
        poLines.forEach(function(l) {
            total += (l.qty * l.price) - l.discAmt;
        });
        return total;
    }

    function updatePoSummary() {
        var advBalance = parseFloat(document.getElementById('advBalanceVal').value) || 0;
        var total = poGrandTotal();
        var excess = total - advBalance;

        document.getElementById('poGrandTotal').textContent = '₹' + total.toFixed(2);

        var warning = document.getElementById('poExcessWarning');
        if (excess > 0.001) {
            document.getElementById('poExcessAmount').textContent = excess.toFixed(2);
            document.getElementById('poExcessAmount2').textContent = excess.toFixed(2);
            warning.style.display = '';

            var coveredNote = document.getElementById('poAdvanceCoveredNote');
            var goToAdvanceBtn = document.getElementById('poGoToAdvanceBtn');
            if (hasEligibleAdvanceSubmission) {
                document.getElementById('poAdvanceCoveredAmt').textContent = eligibleAdvanceSubmissionTotal.toFixed(2);
                coveredNote.style.display = '';
                goToAdvanceBtn.style.display = 'none';
            } else {
                coveredNote.style.display = 'none';
                goToAdvanceBtn.style.display = '';
            }
        } else {
            warning.style.display = 'none';
        }
    }

    // Saves the current cart + delivery details into the session, then sends
    // the TP to submit an advance payment for the excess. add-advance-payment.php
    // is told to bounce back here (return_to=po) once that submission is made.
    function goToAdvancePayment() {
        if (poLines.length === 0) {
            alert('Add at least one product before submitting an advance payment.');
            return;
        }
        var total = poGrandTotal();
        var advBalance = parseFloat(document.getElementById('advBalanceVal').value) || 0;
        var excess = Math.max(0, total - advBalance);

        var useDefault = document.getElementById('useDefaultDeliveryAddress').checked;
        var payload = {
            lines: poLines,
            use_default_delivery_address: useDefault,
            custom_delivery_line1: document.getElementById('custom_delivery_line1') ? document.getElementById('custom_delivery_line1').value : '',
            custom_delivery_line2: document.querySelector('[name="custom_delivery_line2"]') ? document.querySelector('[name="custom_delivery_line2"]').value : '',
            custom_delivery_city: document.querySelector('[name="custom_delivery_city"]') ? document.querySelector('[name="custom_delivery_city"]').value : '',
            custom_delivery_district: document.querySelector('[name="custom_delivery_district"]') ? document.querySelector('[name="custom_delivery_district"]').value : '',
            custom_delivery_state: document.querySelector('[name="custom_delivery_state"]') ? document.querySelector('[name="custom_delivery_state"]').value : '',
            custom_delivery_country: document.querySelector('[name="custom_delivery_country"]') ? document.querySelector('[name="custom_delivery_country"]').value : '',
            custom_delivery_pincode: document.querySelector('[name="custom_delivery_pincode"]') ? document.querySelector('[name="custom_delivery_pincode"]').value : ''
        };

        var btn = document.getElementById('poGoToAdvanceBtn');
        btn.disabled = true;

        fetch('stash-po-draft.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (!data.success) {
                    alert(data.message || 'Could not save your order. Please try again.');
                    btn.disabled = false;
                    return;
                }
                var approver = document.getElementById('approver_type_input').value || 'company';
                window.location.href = 'add-advance-payment.php?return_to=po&amount=' + encodeURIComponent(excess.toFixed(2)) + '&approver=' + encodeURIComponent(approver) + '&type=<?=urlencode($productType)?>';
            })
            .catch(function() {
                alert('Could not reach the server — please try again.');
                btn.disabled = false;
            });
    }

    // Same stash-then-redirect pattern as goToAdvancePayment() above, sending
    // the TP to pay-courier-payment.php instead — that page recomputes the
    // required box-based fee itself from the stashed draft, never trusting
    // any amount computed here client-side.
    function goToCourierPayment() {
        if (poLines.length === 0) {
            alert('Add at least one product before paying the courier amount.');
            return;
        }

        var useDefault = document.getElementById('useDefaultDeliveryAddress').checked;
        var payload = {
            lines: poLines,
            use_default_delivery_address: useDefault,
            custom_delivery_line1: document.getElementById('custom_delivery_line1') ? document.getElementById('custom_delivery_line1').value : '',
            custom_delivery_line2: document.querySelector('[name="custom_delivery_line2"]') ? document.querySelector('[name="custom_delivery_line2"]').value : '',
            custom_delivery_city: document.querySelector('[name="custom_delivery_city"]') ? document.querySelector('[name="custom_delivery_city"]').value : '',
            custom_delivery_district: document.querySelector('[name="custom_delivery_district"]') ? document.querySelector('[name="custom_delivery_district"]').value : '',
            custom_delivery_state: document.querySelector('[name="custom_delivery_state"]') ? document.querySelector('[name="custom_delivery_state"]').value : '',
            custom_delivery_country: document.querySelector('[name="custom_delivery_country"]') ? document.querySelector('[name="custom_delivery_country"]').value : '',
            custom_delivery_pincode: document.querySelector('[name="custom_delivery_pincode"]') ? document.querySelector('[name="custom_delivery_pincode"]').value : ''
        };

        var btn = document.getElementById('poGoToCourierBtn');
        btn.disabled = true;

        fetch('stash-po-draft.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (!data.success) {
                    alert(data.message || 'Could not save your order. Please try again.');
                    btn.disabled = false;
                    return;
                }
                window.location.href = 'pay-courier-payment.php?type=<?=urlencode($productType)?>';
            })
            .catch(function() {
                alert('Could not reach the server — please try again.');
                btn.disabled = false;
            });
    }

    $(function() {
        if ($('#pr_select').length) {
            $('#pr_select').select2({ placeholder: 'Search product…', allowClear: true, width: '100%' });
        }
        toggleDeliveryFields();
        // Company defaults to checked on load — hide the pickup UI up front
        // if this TP/type's mode is 'cp_only' (only usable once CP is chosen).
        refreshPickupAvailability();

        // Restore a draft saved before being sent to add-advance-payment.php.
        var draft = <?=json_encode($poDraft)?>;
        if (draft && draft.lines && draft.lines.length) {
            poLines = draft.lines;
            renderPoLines();

            if (!draft.use_default_delivery_address) {
                document.getElementById('useDefaultDeliveryAddress').checked = false;
                toggleDeliveryFields();
                var fieldMap = {
                    custom_delivery_line1: draft.custom_delivery_line1,
                    custom_delivery_line2: draft.custom_delivery_line2,
                    custom_delivery_city: draft.custom_delivery_city,
                    custom_delivery_district: draft.custom_delivery_district,
                    custom_delivery_state: draft.custom_delivery_state,
                    custom_delivery_country: draft.custom_delivery_country,
                    custom_delivery_pincode: draft.custom_delivery_pincode
                };
                Object.keys(fieldMap).forEach(function(name) {
                    var el = document.querySelector('[name="' + name + '"]');
                    if (el && fieldMap[name]) el.value = fieldMap[name];
                });
            }
        } else {
            updatePoSummary();
        }
    });

    var courierPoolTotal = <?=json_encode($courierPoolTotal)?>;

    function validatePoLines() {
        if (poLines.length === 0) {
            alert('Add at least one product before submitting.');
            return false;
        }

        // Courtesy check only — purchase-order-action.php recomputes the
        // exact required amount for the real cart and is the actual gate.
        // This just avoids a pointless round trip when nothing's been paid.
        // Skipped entirely when every line is marked "pick up myself" —
        // there's no courier fee to pay in that case at all.
        if (cartHasCourierItems() && courierPoolTotal <= 0) {
            alert('Please pay the courier amount before submitting this order.');
            return false;
        }

        if (!document.getElementById('useDefaultDeliveryAddress').checked &&
            !document.getElementById('custom_delivery_line1').value.trim()) {
            alert('Enter a delivery address, or check "Use existing delivery address".');
            return false;
        }

        var advBalance = parseFloat(document.getElementById('advBalanceVal').value) || 0;
        var total = poGrandTotal();
        var excess = total - advBalance;

        if (excess > 0.001 && !hasEligibleAdvanceSubmission) {
            alert('Your order total exceeds your available <?=htmlspecialchars(tpProductTypeLabel($productType))?> advance balance by ₹' + excess.toFixed(2) +
                '. Please submit a <?=htmlspecialchars(tpProductTypeLabel($productType))?> advance payment for review before submitting this order.');
            return false;
        }
        return true;
    }
    </script>

    <script src="../../assets/js/tp-ai-order-agent.js"></script>
    <script>
    if (document.getElementById('pr_select')) {
        TpAiOrderAgent.init({
            flow: 'po',
            productType: <?php echo json_encode($productType); ?>,
            productSelectSelector: '#pr_select',
            qtyInputSelector: '#po_qty',
            cpIdSelector: '#preferred_cp_id_input',
            endpoint: 'ai-order-agent.php',
            // A follow-up correction for a product already in the cart
            // (e.g. "I meant 3 boxes not 3 pieces") hits addPoLine()'s own
            // "already added" guard and silently fails to update — so
            // update the existing line's qty directly here instead of
            // re-adding when the product is already present.
            onLineFilled: function (productId, qty) {
                var prIdStr = String(productId);
                for (var i = 0; i < poLines.length; i++) {
                    if (poLines[i].pr_id === prIdStr) {
                        poLines[i].qty = qty;
                        renderPoLines();
                        $('#pr_select').val('').trigger('change');
                        document.getElementById('po_qty').value = '';
                        document.getElementById('po_price').value = '';
                        document.getElementById('po_total').value = '';
                        return { ok: true };
                    }
                }
                addPoLine();
                // addPoLine() can still fail past this point (carton-multiple
                // rule, stock cap) via its own alert() + early return, with
                // nothing added — check the REAL cart state rather than
                // assuming the call succeeded just because it returned.
                var added = poLines.some(function (l) { return l.pr_id === prIdStr; });
                return added ? { ok: true } : { ok: false, reason: 'Could not add — check the quantity against carton size / stock, then add it manually.' };
            },
        });
    }
    </script>
</body>
</html>

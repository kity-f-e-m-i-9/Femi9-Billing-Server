<?php
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('territory_partner_edit');
require_once("include/GodownAccess.php");
require_once __DIR__ . '/../shared/TpProductType.php';
require_once __DIR__ . '/../shared/InvoiceShareLink.php';
require_once __DIR__ . '/../track/include/InvoiceTracking.php';
error_reporting(0);

ensureInvoiceTrackingTables($db_conn);

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
// Release the session lock before building this very large page. PHP holds it
// until the whole response is sent, so on a slow connection every other click
// by the same user queued behind it (Cloudflare 524). $_SESSION stays readable;
// writes below this line are NOT saved.
session_write_close();

// Ensure courier_charges column exists (migration)
$col = $db_conn->query("SHOW COLUMNS FROM tp_invoices LIKE 'courier_charges'");
if ($col && $col->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_invoices ADD COLUMN courier_charges DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER invoice_date");
}

// Ensure product_type column exists (migration) — mirrors the same
// self-healing check in tp-invoice-action.php / run-napkin-diaper-migration.php.
// Without this, the SELECT below (which reads tpi.product_type
// unconditionally) throws an uncaught "Unknown column" fatal on any
// environment where that migration never ran, and with error_reporting(0)
// + display_errors off in production that fatal renders as a blank white
// page instead of a visible error.
$col = $db_conn->query("SHOW COLUMNS FROM tp_invoices LIKE 'product_type'");
if ($col && $col->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_invoices ADD COLUMN product_type ENUM('napkin','diaper') NOT NULL DEFAULT 'napkin' AFTER territory_partner_id");
}

// Ensure reward-points columns exist (migration) — mirrors user_invoice /
// user_invoice_items so TP invoices can use the same enable/disable toggle
// as SS/Stockist/Distributor invoices on user-manage-invoice.php.
$col = $db_conn->query("SHOW COLUMNS FROM tp_invoices LIKE 'rwpoints_enable'");
if ($col && $col->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_invoices ADD COLUMN rwpoints_enable TINYINT(1) NOT NULL DEFAULT 1 AFTER total_amount");
}
$col = $db_conn->query("SHOW COLUMNS FROM tp_invoice_items LIKE 'rwpoints'");
if ($col && $col->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_invoice_items ADD COLUMN rwpoints DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER amount");
    // Backfill existing line items so pre-existing invoices show correct
    // points immediately instead of 0 until their next toggle.
    $db_conn->query("
        UPDATE tp_invoice_items tii
        JOIN products p ON p.id = tii.product_id
        SET tii.rwpoints = p.rwpoints * tii.quantity
    ");
}

// ── Filters ───────────────────────────────────────────────────────────────────
$filter_state_id    = (int)($_GET['state_id']    ?? 0);
// Multi-select — a company operating across several divisions can now pick
// 2-3 at once instead of filtering one at a time. Kept as a plain array of
// ints rather than a single value throughout.
$filter_location_ids = array_values(array_unique(array_filter(array_map('intval', (array)($_GET['location_id'] ?? [])))));
$filter_tp_id       = (int)($_GET['tp_id']       ?? 0);
$filter_date_from   = trim($_GET['date_from'] ?? '');
$filter_date_to     = trim($_GET['date_to']   ?? '');
$filter_type        = $_GET['type_filter'] ?? '';
if (!in_array($filter_type, ['napkin', 'diaper'], true)) $filter_type = '';
// Source = a specific Channel Partner or Company Godown the invoice was
// billed through — a distinct dimension from "Location" above, which only
// ever filters tpi.source_location_id and leaves godown-sourced invoices
// (source_location_id NULL, see the godown LEFT JOIN below) unreachable.
// Encoded as "cp:<id>" or "gd:<id>" in one dropdown/link since the two live
// in different columns (source_cp_id / source_godown_id).
$filter_src_raw = trim($_GET['src'] ?? '');
$filter_src_cp_id = 0; $filter_src_godown_id = 0;
if (preg_match('/^cp:(\d+)$/', $filter_src_raw, $m)) { $filter_src_cp_id = (int)$m[1]; }
elseif (preg_match('/^gd:(\d+)$/', $filter_src_raw, $m)) { $filter_src_godown_id = (int)$m[1]; }

// ── Filter dropdown data ───────────────────────────────────────────────────────
// States = depth-2 nodes that are ancestors of (or equal to) any source_location used in invoices
$states_res = $db_conn->query("
    SELECT DISTINCT n2.id, n2.name
    FROM partner_location_nodes n2
    WHERE n2.depth = 2
      AND n2.is_active = 1
      AND (
          n2.id IN (SELECT DISTINCT source_location_id FROM tp_invoices)
          OR n2.id IN (
              SELECT DISTINCT pln.parent_id FROM tp_invoices tpi
              JOIN partner_location_nodes pln ON pln.id = tpi.source_location_id
              WHERE pln.parent_id IS NOT NULL
          )
      )
    ORDER BY n2.name
");
$states = $states_res ? $states_res->fetch_all(MYSQLI_ASSOC) : [];

// Source locations actually used in invoices (with parent_id for cascade)
$locations_res = $db_conn->query("
    SELECT DISTINCT pln.id, pln.name, pln.parent_id, pln.depth
    FROM tp_invoices tpi
    JOIN partner_location_nodes pln ON pln.id = tpi.source_location_id
    ORDER BY pln.name
");
$locations = $locations_res ? $locations_res->fetch_all(MYSQLI_ASSOC) : [];

// Sources (Channel Partners + Godowns) that actually have invoices within
// the CURRENT date filter — scoped to the date range (not the Location/TP
// filters) so the dropdown always answers "who got invoiced in this
// period", same question the date filter itself is already answering.
$srcDateWhere = '';
$srcParams = []; $srcTypes = '';
if ($filter_date_from !== '') { $srcDateWhere .= ' AND tpi.invoice_date >= ?'; $srcParams[] = $filter_date_from; $srcTypes .= 's'; }
if ($filter_date_to   !== '') { $srcDateWhere .= ' AND tpi.invoice_date <= ?'; $srcParams[] = $filter_date_to;   $srcTypes .= 's'; }
// channel_partners.name (utf8mb4_unicode_ci) and company_godown.gname
// (utf8mb4_general_ci) have different collations — a bare UNION ALL across
// them errors with "Illegal mix of collations"; COLLATE normalizes both
// sides to the same one for ordering/comparison purposes only.
$srcSql = "
    SELECT 'cp' AS src_type, cp.id AS src_id, cp.name COLLATE utf8mb4_general_ci AS src_name, cp.cp_id AS src_code
    FROM channel_partners cp
    WHERE EXISTS (SELECT 1 FROM tp_invoices tpi WHERE tpi.source_cp_id = cp.id $srcDateWhere)
    UNION ALL
    SELECT 'gd' AS src_type, gd.id AS src_id, gd.gname COLLATE utf8mb4_general_ci AS src_name, '' AS src_code
    FROM company_godown gd
    WHERE " . godown_finance_filter_sql($db_conn, 'gd') . "
      AND EXISTS (SELECT 1 FROM tp_invoices tpi WHERE tpi.source_godown_id = gd.id $srcDateWhere)
    ORDER BY src_name
";
if ($srcParams) {
    $stmtSrc = $db_conn->prepare($srcSql);
    $stmtSrc->bind_param(str_repeat($srcTypes, 2), ...array_merge($srcParams, $srcParams));
    $stmtSrc->execute();
    $sources = $stmtSrc->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtSrc->close();
} else {
    $sources = $db_conn->query($srcSql)->fetch_all(MYSQLI_ASSOC);
}

// TPs with invoices — collect all location_ids per TP for cascade
// (company-issued only — see $where below for why)
$tp_rows_res = $db_conn->query("
    SELECT DISTINCT tp.id, tp.name, tp.tp_id AS tp_code, tpi.source_location_id
    FROM tp_invoices tpi
    JOIN territory_partners tp ON tp.id = tpi.territory_partner_id
    WHERE (tpi.source_cp_id > 0 OR tpi.source_godown_id > 0)
    ORDER BY tp.name
");
$tp_rows = $tp_rows_res ? $tp_rows_res->fetch_all(MYSQLI_ASSOC) : [];

$tps_unique    = [];   // id => [id, name, tp_code]
$tp_loc_map    = [];   // tp_id => [location_ids]
$tp_state_map  = [];   // tp_id => [state_ids]  (for state-only cascade)
$loc_state_idx = [];   // location_id => state_id
foreach ($locations as $loc) {
    $loc_state_idx[$loc['id']] = ($loc['depth'] == 2) ? $loc['id'] : (int)$loc['parent_id'];
}
foreach ($tp_rows as $row) {
    $tid = $row['id'];
    $lid = (int)$row['source_location_id'];
    if (!isset($tps_unique[$tid])) {
        $tps_unique[$tid]   = ['id' => $tid, 'name' => $row['name'], 'tp_code' => $row['tp_code']];
        $tp_loc_map[$tid]   = [];
        $tp_state_map[$tid] = [];
    }
    if (!in_array($lid, $tp_loc_map[$tid]))   $tp_loc_map[$tid][]   = $lid;
    $sid = $loc_state_idx[$lid] ?? 0;
    if ($sid && !in_array($sid, $tp_state_map[$tid])) $tp_state_map[$tid][] = $sid;
}

// ── Build main query with filters ─────────────────────────────────────────────
// Company only — a super-stockist's own TP invoices never populate
// source_cp_id/source_godown_id (see super-stockist/tp-invoice-action.php),
// so this excludes every SS-issued invoice from this company-side listing.
$where  = ['(tpi.source_cp_id > 0 OR tpi.source_godown_id > 0)'];
$params = [];
$types  = '';

if (!empty($filter_location_ids)) {
    $placeholders = implode(',', array_fill(0, count($filter_location_ids), '?'));
    $where[]  = "tpi.source_location_id IN ($placeholders)";
    foreach ($filter_location_ids as $lid) { $params[] = $lid; $types .= 'i'; }
} elseif ($filter_state_id > 0) {
    // Locations that ARE the state node, or whose parent IS the state node (old invoices only)
    $where[]  = "(pln.id IS NOT NULL AND (pln.id = ? OR pln.parent_id = ?))";
    $params[] = $filter_state_id;
    $params[] = $filter_state_id;
    $types   .= 'ii';
}

if ($filter_tp_id > 0) {
    $where[]  = "tpi.territory_partner_id = ?";
    $params[] = $filter_tp_id;
    $types   .= 'i';
}

if ($filter_date_from !== '') {
    $where[]  = "tpi.invoice_date >= ?";
    $params[] = $filter_date_from;
    $types   .= 's';
}
if ($filter_date_to !== '') {
    $where[]  = "tpi.invoice_date <= ?";
    $params[] = $filter_date_to;
    $types   .= 's';
}

if ($filter_type !== '') {
    $where[]  = "tpi.product_type = ?";
    $params[] = $filter_type;
    $types   .= 's';
}

if ($filter_src_cp_id > 0) {
    $where[]  = "tpi.source_cp_id = ?";
    $params[] = $filter_src_cp_id;
    $types   .= 'i';
} elseif ($filter_src_godown_id > 0) {
    $where[]  = "tpi.source_godown_id = ?";
    $params[] = $filter_src_godown_id;
    $types   .= 'i';
}

$where_sql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$sql = "
    SELECT tpi.id, tpi.invoice_number, tpi.invoice_date, tpi.total_amount,
           tpi.rwpoints_enable, tpi.product_type,
           COALESCE(tpi.courier_charges, 0) AS courier_charges,
           tpi.created_by, tpi.created_by_user_type, tpi.created_at,
           tpi.source_cp_id, tpi.source_godown_id,
           tp.name AS tp_name, tp.tp_id AS tp_code, tp.mobile AS tp_mobile,
           COALESCE(cp_src.name, gd.gname, pln.name) AS source_location,
           COALESCE(cp_src.name, cp_old.name) AS cp_name,
           COALESCE(cp_src.cp_id, cp_old.cp_id) AS cp_code,
           COALESCE(rcpt.collected, 0) AS courier_collected,
           po.id AS po_id, COALESCE(gstsub.total_gst_amount, 0) AS total_gst_amount
    FROM tp_invoices tpi
    JOIN territory_partners tp             ON tp.id  = tpi.territory_partner_id
    LEFT JOIN partner_location_nodes pln   ON pln.id = tpi.source_location_id
    LEFT JOIN channel_partner_locations cpl ON cpl.location_id = tpi.source_location_id
    LEFT JOIN channel_partners cp_old      ON cp_old.id = cpl.channel_partner_id
    LEFT JOIN channel_partners cp_src      ON cp_src.id = tpi.source_cp_id
    LEFT JOIN company_godown gd            ON gd.id = tpi.source_godown_id AND (" . godown_finance_filter_sql($db_conn, 'gd') . ")
    LEFT JOIN tp_purchase_orders po        ON po.tp_invoice_id = tpi.id
    LEFT JOIN (
        SELECT tp_invoice_id, SUM(amount) AS collected
        FROM tp_invoice_receipts
        GROUP BY tp_invoice_id
    ) rcpt ON rcpt.tp_invoice_id = tpi.id
    LEFT JOIN (
        -- Per-invoice GST total — same inclusive/exclusive split
        -- TpInvoiceData.php uses for the Print page's own SGST/CGST rows,
        -- aggregated here (not per-row PHP loop) so the list page doesn't
        -- run one extra query per invoice.
        SELECT tpii.tp_invoice_id,
               SUM(
                   CASE WHEN p.gst_type = 'inclusive' AND p.gst > 0
                       THEN (tpii.amount - COALESCE(tpii.discount_amount, 0))
                            - (tpii.amount - COALESCE(tpii.discount_amount, 0)) * 100 / (100 + p.gst)
                       ELSE (tpii.amount - COALESCE(tpii.discount_amount, 0)) * p.gst / 100
                   END
               ) AS total_gst_amount
        FROM tp_invoice_items tpii
        JOIN products p ON p.id = tpii.product_id
        GROUP BY tpii.tp_invoice_id
    ) gstsub ON gstsub.tp_invoice_id = tpi.id
    $where_sql
    ORDER BY tpi.created_at DESC
";

if ($params) {
    $stmt_main = $db_conn->prepare($sql);
    $stmt_main->bind_param($types, ...$params);
    $stmt_main->execute();
    $invoices = $stmt_main->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt_main->close();
} else {
    $result   = $db_conn->query($sql);
    $invoices = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

// Shipment-tracking details the Track login has entered for these invoices
// (same lookup/button as the TP's own "Track Your Order" on
// manage-purchase-orders.php) — only shown when one actually exists with a
// real tracking/AWB number.
$trackingByInvoice = [];
$invIds = array_column($invoices, 'id');
if ($invIds) {
    $trkPh = implode(',', array_fill(0, count($invIds), '?'));
    $trkStmt = $db_conn->prepare("SELECT tp_invoice_id, courier_name, tracking_number, expected_delivery_date FROM tp_invoice_tracking WHERE tp_invoice_id IN ($trkPh)");
    $trkStmt->bind_param(str_repeat('i', count($invIds)), ...$invIds);
    $trkStmt->execute();
    foreach ($trkStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $tr) {
        if (trim((string)$tr['tracking_number']) !== '') {
            $trackingByInvoice[(int)$tr['tp_invoice_id']] = $tr;
        }
    }
    $trkStmt->close();
}

$total_count  = count($invoices);
$total_amount = array_sum(array_column($invoices, 'total_amount'));
$this_month   = 0; $month_amount = 0;
$cur_ym = date('Y-m');
foreach ($invoices as $inv) {
    if (substr($inv['invoice_date'], 0, 7) === $cur_ym) { $this_month++; $month_amount += $inv['total_amount']; }
}
$i = 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TP Invoices : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/plugins/datatables/datatables.min.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        body { font-family: 'Poppins', sans-serif; }

        .stat-card { background:#fff; border-radius:10px; padding:18px 20px; box-shadow:0 2px 10px rgba(0,0,0,0.07); border-left:4px solid; margin-bottom:20px; display:flex; align-items:center; justify-content:space-between; }
        .stat-card.purple { border-color:#667eea; }
        .stat-card.green  { border-color:#10b981; }
        .stat-card.blue   { border-color:#3b82f6; }
        .stat-card.amber  { border-color:#f59e0b; }
        .stat-card h3 { font-size:22px; font-weight:700; margin:0 0 2px 0; color:#1f2937; }
        .stat-card p  { margin:0; font-size:11.5px; font-weight:600; color:#6b7280; text-transform:uppercase; letter-spacing:.5px; }
        .stat-icon { font-size:36px; opacity:.12; }
        .stat-card.purple .stat-icon { color:#667eea; }
        .stat-card.green  .stat-icon { color:#10b981; }
        .stat-card.blue   .stat-icon { color:#3b82f6; }
        .stat-card.amber  .stat-icon { color:#f59e0b; }

        .card { border-radius:10px; box-shadow:0 2px 10px rgba(0,0,0,0.07); border:none; margin-bottom:20px; }
        .card-header { background:#fff; border-bottom:1px solid #f0f0f0; border-radius:10px 10px 0 0 !important; padding:14px 20px; display:flex; align-items:center; justify-content:space-between; }
        .card-header-title { font-size:14px; font-weight:600; color:#2c3e50; margin:0; display:flex; align-items:center; gap:8px; }
        .card-header-title i { font-size:18px; color:#667eea; }

        .alert { border-radius:8px; border:none; font-size:13.5px; padding:12px 16px; }
        .alert-success { background:#f0fdf4; color:#166534; border-left:4px solid #22c55e; }
        .alert-danger  { background:#fef2f2; color:#991b1b; border-left:4px solid #ef4444; }

        .btn-add { display:inline-flex; align-items:center; gap:6px; padding:8px 18px; border-radius:7px; font-size:13px; font-weight:500; border:none; background:linear-gradient(135deg,#667eea 0%,#764ba2 100%); color:#fff; transition:all .2s; text-decoration:none; }
        .btn-add:hover { transform:translateY(-1px); box-shadow:0 4px 12px rgba(102,126,234,.4); color:#fff; }

        table#datatable1 thead th { font-size:11.5px !important; font-weight:600 !important; color:#6b7280 !important; text-transform:uppercase; letter-spacing:.5px; white-space:nowrap; }

        .action-btn { display:inline-flex; align-items:center; justify-content:center; width:30px; height:30px; border-radius:6px; transition:background .15s; text-decoration:none; }
        .action-btn.view   { color:#667eea; } .action-btn.view:hover   { background:#ede9fe; }
        .action-btn.edit   { color:#d97706; } .action-btn.edit:hover   { background:#fef3c7; }
        .action-btn.print  { color:#0369a1; } .action-btn.print:hover  { background:#e0f2fe; }
        .action-btn.delete { color:#dc2626; } .action-btn.delete:hover { background:#fee2e2; }
        .courier-chip { display:inline-block; background:#fef3c7; color:#92400e; border-radius:5px; padding:2px 8px; font-size:11px; font-weight:600; }
        .gst-hover-cell { cursor:pointer; }
        #gstTipBox { position:fixed; z-index:9999; background:#111827; color:#fff; font-size:12.5px; line-height:1.7; padding:8px 12px; border-radius:6px; box-shadow:0 4px 14px rgba(0,0,0,.3); pointer-events:none; white-space:nowrap; display:none; }
        .pay-badge { display:inline-flex; align-items:center; gap:3px; border-radius:5px; padding:3px 9px; font-size:11px; font-weight:700; text-decoration:none; white-space:nowrap; transition:opacity .15s; }
        .pay-badge:hover { opacity:.8; }
        .pay-badge.not-collected { background:#fee2e2; color:#991b1b; }
        .pay-badge.partial       { background:#fef3c7; color:#92400e; }
        .pay-badge.collected     { background:#d1fae5; color:#065f46; }
        .pay-badge.na            { background:#f3f4f6; color:#9ca3af; cursor:default; }
        .action-btn.receipt { color:#059669; } .action-btn.receipt:hover { background:#d1fae5; }
        .action-btn.cn      { color:#7c3aed; } .action-btn.cn:hover      { background:#ede9fe; }
        .action-btn.ship    { color:#92400e; } .action-btn.ship:hover    { background:#fef3c7; }
        .btn-rwpoints-toggle { border:none; background:none; padding:0; cursor:pointer; }

        .filter-card { background:linear-gradient(135deg,#667eea 0%,#764ba2 100%); color:#fff; border-radius:10px; padding:18px 20px; margin-bottom:20px; }
        .filter-card .form-label { color:#fff; font-weight:500; margin-bottom:4px; font-size:12.5px; }
        .filter-card .form-control, .filter-card select.form-control { background:rgba(255,255,255,0.95); border:none; border-radius:6px; font-size:13px; height:36px; padding:4px 10px; }
        .filter-card .btn-filter { background:#fff; color:#667eea; border:none; border-radius:6px; padding:7px 18px; font-size:13px; font-weight:600; height:36px; line-height:1; cursor:pointer; transition:all .15s; }
        .filter-card .btn-filter:hover { background:#f0f0ff; }
        .filter-card .btn-clear { background:rgba(255,255,255,0.18); color:#fff; border:1px solid rgba(255,255,255,0.4); border-radius:6px; padding:7px 14px; font-size:13px; height:36px; line-height:1; cursor:pointer; transition:all .15s; text-decoration:none; display:inline-flex; align-items:center; }
        .filter-card .btn-clear:hover { background:rgba(255,255,255,0.28); color:#fff; }
        .filter-active-badge { display:inline-block; background:#fbbf24; color:#78350f; border-radius:5px; padding:2px 8px; font-size:11px; font-weight:700; margin-left:8px; vertical-align:middle; }

        /* Checkbox multi-select dropdown — Location filter, so a company
           covering several divisions can pick 2-3 at once instead of
           filtering one at a time. */
        .ms-dropdown { position:relative; }
        .ms-dropdown-toggle { text-align:left; cursor:pointer; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .ms-dropdown-toggle::after { content:'▾'; float:right; opacity:.6; }
        .ms-dropdown-panel {
            display:none; position:absolute; top:calc(100% + 4px); left:0; z-index:50;
            background:#fff; border:1px solid #e5e7eb; border-radius:8px; min-width:100%;
            max-height:260px; overflow-y:auto; box-shadow:0 8px 24px rgba(0,0,0,.15); padding:6px 0;
        }
        .ms-dropdown-panel.open { display:block; }
        .ms-dropdown-option {
            display:flex; align-items:center; gap:8px; padding:7px 14px; font-size:13px; color:#1f2937;
            cursor:pointer; white-space:nowrap; font-weight:400;
        }
        .ms-dropdown-option:hover { background:#f3f4f6; }
        .ms-dropdown-option input { margin:0; cursor:pointer; }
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

                    <!-- Page Header -->
                    <div class="row">
                        <div class="col">
                            <div class="page-description">
                                <h1>
                                    <table class="headertble"><tr>
                                        <td>TP Invoices</td>
                                        <td><a href="add-tp-invoice" title="Create TP Invoice">&#10011;</a></td>
                                    </tr></table>
                                </h1>
                            </div>
                        </div>
                    </div>

                    <?php if (isset($_GET['success'])): ?>
                        <div class="alert alert-success mb-3">
                            <i class="material-icons-outlined" style="vertical-align:middle;font-size:17px;">check_circle</i>
                            Invoice <strong><?php echo htmlspecialchars($_GET['inv'] ?? ''); ?></strong> created successfully.
                        </div>
                    <?php endif; ?>
                    <?php if (isset($_GET['updated'])): ?>
                        <div class="alert alert-success mb-3">
                            <i class="material-icons-outlined" style="vertical-align:middle;font-size:17px;">edit</i>
                            Invoice <strong><?php echo htmlspecialchars($_GET['inv'] ?? ''); ?></strong> updated. Stock and advance balance recalculated.
                        </div>
                    <?php endif; ?>
                    <?php if (isset($_GET['deleted'])): ?>
                        <div class="alert alert-warning mb-3">
                            <i class="material-icons-outlined" style="vertical-align:middle;font-size:17px;">delete_outline</i>
                            Invoice <strong><?php echo htmlspecialchars($_GET['inv'] ?? ''); ?></strong> deleted. Stock and advance balance have been restored.
                        </div>
                    <?php endif; ?>
                    <?php if (isset($_GET['error'])): ?>
                        <div class="alert alert-danger mb-3">
                            <i class="material-icons-outlined" style="vertical-align:middle;font-size:17px;">error_outline</i>
                            An error occurred. Please try again.
                        </div>
                    <?php endif; ?>

                    <!-- Filters -->
                    <div class="filter-card">
                        <form method="GET" action="" id="filterForm">
                            <div class="row align-items-end g-2">
                                <div class="col-lg-3 col-sm-6">
                                    <label class="form-label">
                                        <i class="material-icons-outlined" style="font-size:14px;vertical-align:middle;">map</i>
                                        State
                                    </label>
                                    <select name="state_id" id="filter_state" class="form-control" onchange="cascadeLocations()">
                                        <option value="">All States</option>
                                        <?php foreach ($states as $st): ?>
                                        <option value="<?php echo htmlspecialchars((string)($st['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>" <?php echo $filter_state_id == $st['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($st['name']); ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-lg-3 col-sm-6">
                                    <label class="form-label">
                                        <i class="material-icons-outlined" style="font-size:14px;vertical-align:middle;">location_on</i>
                                        Location
                                    </label>
                                    <div class="ms-dropdown" id="filter_location_dd">
                                        <button type="button" class="form-control ms-dropdown-toggle" id="filter_location_toggle">All Locations</button>
                                        <div class="ms-dropdown-panel" id="filter_location_panel">
                                            <?php foreach ($locations as $loc): ?>
                                            <label class="ms-dropdown-option" data-parent="<?php echo (int)($loc['depth'] == 2 ? $loc['id'] : $loc['parent_id']); ?>">
                                                <input type="checkbox" name="location_id[]" value="<?php echo htmlspecialchars((string)($loc['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>"
                                                    onchange="cascadeTps()"
                                                    <?php echo in_array($loc['id'], $filter_location_ids, true) ? 'checked' : ''; ?>>
                                                <?php echo htmlspecialchars($loc['name']); ?>
                                            </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-lg-3 col-sm-6">
                                    <label class="form-label">
                                        <i class="material-icons-outlined" style="font-size:14px;vertical-align:middle;">person</i>
                                        Territory Partner
                                    </label>
                                    <select name="tp_id" id="filter_tp" class="form-control">
                                        <option value="">All TPs</option>
                                        <?php foreach ($tps_unique as $tp): ?>
                                        <option value="<?php echo htmlspecialchars((string)($tp['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>"
                                            data-locations="<?php echo implode(',', $tp_loc_map[$tp['id']]); ?>"
                                            data-states="<?php echo implode(',', $tp_state_map[$tp['id']]); ?>"
                                            <?php echo $filter_tp_id == $tp['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($tp['name']); ?> (<?php echo htmlspecialchars($tp['tp_code']); ?>)
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-lg-3 col-sm-6">
                                    <label class="form-label">
                                        <i class="material-icons-outlined" style="font-size:14px;vertical-align:middle;">event</i>
                                        Date From
                                    </label>
                                    <input type="date" name="date_from" class="form-control" value="<?php echo htmlspecialchars($filter_date_from); ?>">
                                </div>
                                <div class="col-lg-3 col-sm-6">
                                    <label class="form-label">
                                        <i class="material-icons-outlined" style="font-size:14px;vertical-align:middle;">event</i>
                                        Date To
                                    </label>
                                    <input type="date" name="date_to" class="form-control" value="<?php echo htmlspecialchars($filter_date_to); ?>">
                                </div>
                                <div class="col-lg-3 col-sm-6">
                                    <label class="form-label">
                                        <i class="material-icons-outlined" style="font-size:14px;vertical-align:middle;">category</i>
                                        Type
                                    </label>
                                    <select name="type_filter" class="form-control">
                                        <option value="">Napkin + Diaper</option>
                                        <option value="napkin" <?php echo $filter_type === 'napkin' ? 'selected' : ''; ?>>Napkin only</option>
                                        <option value="diaper" <?php echo $filter_type === 'diaper' ? 'selected' : ''; ?>>Lumi Diaper only</option>
                                    </select>
                                </div>
                                <div class="col-lg-3 col-sm-6">
                                    <label class="form-label">
                                        <i class="material-icons-outlined" style="font-size:14px;vertical-align:middle;">store</i>
                                        Source (CP / Godown)
                                    </label>
                                    <select name="src" class="form-control">
                                        <option value="">All Sources</option>
                                        <?php foreach ($sources as $src): $srcVal = $src['src_type'] . ':' . $src['src_id']; ?>
                                        <option value="<?php echo htmlspecialchars($srcVal); ?>" <?php echo $filter_src_raw === $srcVal ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($src['src_name']); ?><?php echo $src['src_code'] ? ' (' . htmlspecialchars($src['src_code']) . ')' : ''; ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-lg-3 col-sm-6">
                                    <label class="form-label" style="visibility:hidden;">.</label>
                                    <div style="display:flex;gap:8px;align-items:center;">
                                        <button type="submit" class="btn-filter">
                                            <i class="material-icons-outlined" style="font-size:15px;vertical-align:middle;">filter_list</i>
                                            Filter
                                        </button>
                                        <?php if ($filter_state_id || !empty($filter_location_ids) || $filter_tp_id || $filter_date_from || $filter_date_to || $filter_type || $filter_src_raw): ?>
                                        <a href="manage-tp-invoices" class="btn-clear">
                                            <i class="material-icons-outlined" style="font-size:14px;vertical-align:middle;margin-right:3px;">close</i>
                                            Clear
                                        </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- Stats -->
                    <div class="row">
                        <div class="col-lg-3 col-sm-6">
                            <div class="stat-card purple">
                                <div><h3><?php echo $total_count; ?></h3><p>Total Invoices</p></div>
                                <i class="material-icons-outlined stat-icon">receipt_long</i>
                            </div>
                        </div>
                        <div class="col-lg-3 col-sm-6">
                            <div class="stat-card green">
                                <div><h3>₹<?php echo inr_format($total_amount, 0); ?></h3><p>Total Value</p></div>
                                <i class="material-icons-outlined stat-icon">currency_rupee</i>
                            </div>
                        </div>
                        <div class="col-lg-3 col-sm-6">
                            <div class="stat-card blue">
                                <div><h3><?php echo $this_month; ?></h3><p>This Month</p></div>
                                <i class="material-icons-outlined stat-icon">calendar_month</i>
                            </div>
                        </div>
                        <div class="col-lg-3 col-sm-6">
                            <div class="stat-card amber">
                                <div><h3>₹<?php echo inr_format($month_amount, 0); ?></h3><p>Month Value</p></div>
                                <i class="material-icons-outlined stat-icon">trending_up</i>
                            </div>
                        </div>
                    </div>

                    <!-- Table Card -->
                    <div class="card">
                        <div class="card-header">
                            <span class="card-header-title">
                                <i class="material-icons-outlined">receipt_long</i>
                                All TP Invoices
                                <?php if ($filter_state_id || !empty($filter_location_ids) || $filter_tp_id || $filter_date_from || $filter_date_to || $filter_src_raw): ?>
                                <span class="filter-active-badge">Filtered</span>
                                <?php endif; ?>
                            </span>
                            <span style="display:flex;gap:8px;">
                                <?php
                                // Same filters currently applied to the on-screen list (state/location(s)/
                                // TP/date range/type/source) get carried straight into the export and the
                                // bulk-print page, so what's downloaded/printed always matches what's showing.
                                $exportQuery = http_build_query(array_filter([
                                    'state_id'    => $filter_state_id ?: null,
                                    'location_id' => $filter_location_ids ?: null,
                                    'tp_id'       => $filter_tp_id ?: null,
                                    'date_from'   => $filter_date_from ?: null,
                                    'date_to'     => $filter_date_to ?: null,
                                    'type_filter' => $filter_type ?: null,
                                    'src'         => $filter_src_raw ?: null,
                                ]));
                                ?>
                                <?php if ($total_count > 0): ?>
                                <a href="manage-tp-invoices-bulk-print.php?<?php echo htmlspecialchars($exportQuery); ?>" target="_blank" rel="noopener" class="btn-add" style="background:linear-gradient(135deg,#0369a1 0%,#0284c7 100%);">
                                    <i class="material-icons-outlined" style="font-size:16px;">print</i>
                                    Print All (<?php echo $total_count; ?>)
                                </a>
                                <?php endif; ?>
                                <a href="export-tp-invoices-xlsx.php?<?php echo htmlspecialchars($exportQuery); ?>" class="btn-add" style="background:linear-gradient(135deg,#10b981 0%,#059669 100%);">
                                    <i class="material-icons-outlined" style="font-size:16px;">download</i>
                                    Export Excel
                                </a>
                                <a href="add-tp-invoice" class="btn-add">
                                    <i class="material-icons" style="font-size:16px;">add</i>
                                    New Invoice
                                </a>
                            </span>
                        </div>
                        <div class="card-body">
                            <div style="overflow-x:auto;">
                                <table id="datatable1" style="width:100%;">
                                    <thead>
                                        <tr>
                                            <th>#</th>
                                            <th>Invoice #</th>
                                            <th>Territory Partner</th>
                                            <th>Source Location</th>
                                            <th>Channel Partner</th>
                                            <th>Date</th>
                                            <th>Amount (₹)</th>
                                            <th>Courier</th>
                                            <th>Payment</th>
                                            <th>Created By</th>
                                            <th>Invoiced Time</th>
                                            <th>Reward Points</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($invoices as $inv):
                                        $enc     = base64_encode($inv['id']);
                                        $courier = (float)$inv['courier_charges'];
                                        $subtotal = round((float)$inv['total_amount'] - $courier, 2);
                                    ?>
                                        <tr>
                                            <td style="color:#9ca3af;font-size:13px;"><?php echo ++$i; ?></td>
                                            <td>
                                                <code style="font-size:12px;background:#f3f4f6;padding:2px 7px;border-radius:4px;"><?php echo htmlspecialchars($inv['invoice_number']); ?></code>
                                                <?php $_invType = tpResolveProductType($inv['product_type'] ?? null); [$_tBg, $_tFg] = tpProductTypeBadgeColors($_invType); ?>
                                                <span style="font-size:10px;font-weight:700;padding:2px 7px;border-radius:9px;background:<?php echo $_tBg; ?>;color:<?php echo $_tFg; ?>;"><?php echo htmlspecialchars(tpProductTypeLabel($_invType)); ?></span>
                                            </td>
                                            <td>
                                                <span style="font-weight:600;font-size:13.5px;"><?php echo htmlspecialchars($inv['tp_name']); ?></span><br>
                                                <small style="color:#9ca3af;font-size:11px;"><?php echo htmlspecialchars($inv['tp_code']); ?></small>
                                            </td>
                                            <td style="font-size:13.5px;">
                                                <?php
                                                // Clicking the source name re-filters the whole list (and
                                                // "Print All") down to just that CP/Godown, for the currently
                                                // applied date range — same encoding as the Source dropdown above.
                                                $_srcVal = '';
                                                if ((int)($inv['source_cp_id'] ?? 0) > 0) { $_srcVal = 'cp:' . (int)$inv['source_cp_id']; }
                                                elseif ((int)($inv['source_godown_id'] ?? 0) > 0) { $_srcVal = 'gd:' . (int)$inv['source_godown_id']; }
                                                $_srcHref = htmlspecialchars('manage-tp-invoices?' . http_build_query(array_filter([
                                                    'date_from' => $filter_date_from ?: null,
                                                    'date_to'   => $filter_date_to ?: null,
                                                    'type_filter' => $filter_type ?: null,
                                                    'src'       => $_srcVal ?: null,
                                                ])));
                                                ?>
                                                <?php if ($_srcVal): ?>
                                                    <a href="<?php echo $_srcHref; ?>" style="color:#4338ca;text-decoration:none;" title="Filter to this source"><?php echo htmlspecialchars($inv['source_location']); ?></a>
                                                <?php else: ?>
                                                    <?php echo htmlspecialchars($inv['source_location']); ?>
                                                <?php endif; ?>
                                            </td>
                                            <td style="font-size:13.5px;">
                                                <?php if ($inv['cp_name']): ?>
                                                    <?php echo htmlspecialchars($inv['cp_name']); ?><br>
                                                    <small style="color:#9ca3af;font-size:11px;"><?php echo htmlspecialchars($inv['cp_code']); ?></small>
                                                <?php else: ?>
                                                    <span style="color:#d1d5db;">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="font-size:13px;color:#6b7280;"><?php echo date('d M Y', strtotime($inv['invoice_date'])); ?></td>
                                            <td>
                                                <?php
                                                // Diaper invoices only, per explicit request: hovering the
                                                // Amount shows this invoice's SGST/CGST split (half the
                                                // invoice's total GST each) without opening the invoice.
                                                $_invGst = (float)($inv['total_gst_amount'] ?? 0);
                                                $_amtStyle = 'font-weight:700;color:#10b981;font-size:13.5px;';
                                                $_amtClass = '';
                                                $_amtTip = '';
                                                if ($_invType === 'diaper' && $_invGst > 0) {
                                                    $_half = $_invGst / 2;
                                                    // A custom hover box (#gstTipBox, script at the bottom of
                                                    // this page) instead of the native `title` tooltip — the
                                                    // OS-native tooltip renders with its own system font, which
                                                    // doesn't reliably carry the ₹ glyph (showed as "?"), and
                                                    // gives no control over also showing the Amount.
                                                    $_amtTip = 'SGST: ₹' . number_format($_half, 2)
                                                        . '<br>CGST: ₹' . number_format($_half, 2)
                                                        . '<br>Amount: ₹' . inr_format($subtotal, 2);
                                                    $_amtClass = ' gst-hover-cell';
                                                    $_amtStyle .= 'cursor:pointer;border-bottom:1px dotted #10b981;';
                                                }
                                                ?>
                                                <span class="<?php echo trim($_amtClass); ?>" style="<?php echo $_amtStyle; ?>"<?php if ($_amtTip): ?> data-gst-tip="<?php echo htmlspecialchars($_amtTip, ENT_QUOTES); ?>"<?php endif; ?>>₹<?php echo inr_format($subtotal, 2); ?></span>
                                                <?php if ($courier > 0): ?>
                                                    <br><small style="color:#94a3b8;font-size:11px;">+₹<?php echo inr_format($courier, 2); ?> courier</small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($courier > 0): ?>
                                                    <span class="courier-chip">₹<?php echo inr_format($courier, 2); ?></span>
                                                <?php else: ?>
                                                    <span style="color:#d1d5db;font-size:12px;">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php
                                                $collected = (float)$inv['courier_collected'];
                                                if ($courier < 0.01):
                                                ?>
                                                    <span class="pay-badge na">N/A</span>
                                                <?php elseif ($collected <= 0): ?>
                                                    <a href="add-tp-receipt?id=<?php echo $enc; ?>" class="pay-badge not-collected" title="Add courier receipt">
                                                        <i class="material-icons-outlined" style="font-size:12px;">error_outline</i>
                                                        Not Collected
                                                    </a>
                                                <?php elseif ($collected < $courier - 0.01): ?>
                                                    <a href="add-tp-receipt?id=<?php echo $enc; ?>" class="pay-badge partial" title="Partial — add more">
                                                        <i class="material-icons-outlined" style="font-size:12px;">schedule</i>
                                                        Partial
                                                    </a>
                                                <?php else: ?>
                                                    <span class="pay-badge collected">
                                                        <i class="material-icons-outlined" style="font-size:12px;">check_circle</i>
                                                        Collected
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="font-size:13px;color:#6b7280;">
                                                <?php echo htmlspecialchars($inv['created_by']); ?>
                                                <?php if (($inv['created_by_user_type'] ?? '') === 'super_stockiest'): ?>
                                                    <br><span class="badge badge-style-bordered badge-warning" style="font-size:10px;">Super Stockist</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="white-space:nowrap;font-size:12.5px;color:#4b5563;">
                                                <?php if (!empty($inv['created_at'])): ?>
                                                <?php echo date('d M Y', strtotime($inv['created_at'])); ?><br>
                                                <span style="color:#9ca3af;"><?php echo date('h:i A', strtotime($inv['created_at'])); ?></span>
                                                <?php else: ?>
                                                —
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <form method="POST" action="update-tp-invoice-rwpermission" class="d-inline rwpoints-toggle-form" style="display:inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                                    <input type="hidden" name="invoice_enc" value="<?php echo $enc; ?>">
                                                    <input type="hidden" name="current_state" value="<?php echo (int)$inv['rwpoints_enable']; ?>">
                                                    <?php if ((int)$inv['rwpoints_enable'] === 1): ?>
                                                        <button type="button" class="btn-rwpoints-toggle" data-inv="<?php echo htmlspecialchars($inv['invoice_number']); ?>" data-action="Disable">
                                                            <span class="badge badge-style-bordered badge-success">Enable</span>
                                                        </button>
                                                    <?php else: ?>
                                                        <button type="button" class="btn-rwpoints-toggle" data-inv="<?php echo htmlspecialchars($inv['invoice_number']); ?>" data-action="Enable">
                                                            <span class="badge badge-style-bordered badge-danger">Disabled</span>
                                                        </button>
                                                    <?php endif; ?>
                                                </form>
                                            </td>
                                            <td style="white-space:nowrap;">
                                                <a href="view-tp-invoice?id=<?php echo $enc; ?>" class="action-btn view" title="View Invoice">
                                                    <i class="material-icons-outlined" style="font-size:19px;">visibility</i>
                                                </a>
                                                <a href="edit-tp-invoice?id=<?php echo $enc; ?>" class="action-btn edit" title="Edit Invoice">
                                                    <i class="material-icons-outlined" style="font-size:19px;">edit</i>
                                                </a>
                                                <a href="tp-invoice-print?id=<?php echo $enc; ?>" class="action-btn print" title="Print Invoice">
                                                    <i class="material-icons-outlined" style="font-size:19px;">print</i>
                                                </a>
                                                <?php if (!empty($inv['po_id'])): ?>
                                                <a href="shipping-label-print.php?po_id=<?php echo (int)$inv['po_id']; ?>" target="_blank" class="action-btn ship" title="Shipping Labels">
                                                    <i class="material-icons-outlined" style="font-size:19px;">label</i>
                                                </a>
                                                <?php endif; ?>
                                                <?php
                                                // No longer a raw wa.me link straight from the list — that
                                                // skipped the PDF Options dialog entirely and (like the old
                                                // Share to WhatsApp button everywhere else) only ever sent a
                                                // link, not the actual file. This icon now opens the Print
                                                // page's own "PDF / Share" dialog instead, same as
                                                // tp-invoice-print.php's button.
                                                ?>
                                                <a href="tp-invoice-print?id=<?php echo $enc; ?>#pdfShare" class="action-btn print" title="Share to WhatsApp / PDF">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="19" height="19" viewBox="0 0 24 24" fill="#25D366"><path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2 22l5.29-1.39c1.44.79 3.06 1.2 4.71 1.2h.01c5.46 0 9.9-4.45 9.9-9.9C21.91 6.45 17.5 2 12.04 2zm5.8 14.03c-.24.68-1.4 1.32-1.93 1.4-.5.08-1.13.11-1.82-.11-.42-.13-.96-.31-1.65-.61-2.9-1.25-4.79-4.17-4.94-4.36-.14-.19-1.18-1.57-1.18-3 0-1.42.75-2.12 1.02-2.41.27-.29.58-.36.78-.36.19 0 .39 0 .56.01.18.01.42-.07.66.5.24.58.83 2 .9 2.15.07.15.12.32.02.51-.1.19-.15.31-.29.48-.15.17-.31.38-.44.51-.15.15-.3.31-.13.6.17.29.76 1.25 1.63 2.02 1.12 1 2.06 1.31 2.35 1.46.29.15.46.13.63-.08.17-.21.72-.84.92-1.13.19-.29.38-.24.64-.14.26.1 1.65.78 1.94.92.29.15.48.22.55.34.07.13.07.72-.17 1.4z"/></svg>
                                                </a>
                                                <a href="tp-cnote-new?inv_id=<?php echo htmlspecialchars((string)($inv['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>" class="action-btn cn" title="TP Return Invoice">
                                                    <i class="material-icons-outlined" style="font-size:19px;">assignment_return</i>
                                                </a>
                                                <?php if ($courier > 0): ?>
                                                <a href="add-tp-receipt?id=<?php echo $enc; ?>" class="action-btn receipt" title="Courier Receipt">
                                                    <i class="material-icons-outlined" style="font-size:19px;">receipt</i>
                                                </a>
                                                <?php endif; ?>
                                                <?php if (isset($trackingByInvoice[$inv['id']])): $trk = $trackingByInvoice[$inv['id']]; ?>
                                                <button type="button" class="action-btn ship track-order-trigger"
                                                    data-invoice-id="<?php echo (int)$inv['id']; ?>"
                                                    data-invoice-number="<?php echo htmlspecialchars($inv['invoice_number'], ENT_QUOTES); ?>"
                                                    data-courier="<?php echo htmlspecialchars($trk['courier_name'] ?: '-', ENT_QUOTES); ?>"
                                                    data-tracking-no="<?php echo htmlspecialchars($trk['tracking_number'], ENT_QUOTES); ?>"
                                                    data-expected="<?php echo htmlspecialchars($trk['expected_delivery_date'] ? date('d-M-Y', strtotime($trk['expected_delivery_date'])) : '-', ENT_QUOTES); ?>"
                                                    title="Track live courier status">
                                                    <i class="material-icons-outlined" style="font-size:19px;">local_shipping</i>
                                                </button>
                                                <?php endif; ?>
                                                <form method="POST" action="delete-tp-invoice" class="d-inline delete-invoice-form" style="display:inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                                    <input type="hidden" name="invoice_enc" value="<?php echo $enc; ?>">
                                                    <button type="button"
                                                       class="action-btn delete btn-delete-invoice" title="Delete Invoice"
                                                       data-inv="<?php echo htmlspecialchars($inv['invoice_number']); ?>">
                                                        <i class="material-icons-outlined" style="font-size:19px;">delete_outline</i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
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

<!-- Track Order Modal -->
<div class="modal fade" id="trackOrderModal" tabindex="-1" aria-labelledby="trackOrderModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-md">
        <div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;">
            <div class="modal-header" style="border-bottom:1px solid #e9ecef;">
                <h6 class="modal-title" id="trackOrderModalLabel" style="font-weight:700;color:#1f2937;">
                    <i class="material-icons-outlined" style="font-size:18px;vertical-align:middle;margin-right:5px;color:#1d4ed8;">local_shipping</i>
                    Track Order — <span id="trackOrderInvoiceNumber"></span>
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="trackOrderModalBody" style="padding:18px 22px;font-size:13px;">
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
<script src="../../assets/plugins/datatables/datatables.min.js"></script>
<script src="../../assets/js/main.min.js"></script>
<script src="../../assets/js/custom.js"></script>
<script src="../../assets/js/pages/datatables.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/html2pdf.js@0.10.1/dist/html2pdf.bundle.min.js"></script>
<script src="../../assets/js/whatsapp-invoice-share.js?v=11"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.btn-delete-invoice').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var inv  = this.dataset.inv;
            var form = this.closest('form');
            Swal.fire({
                title: 'Delete ' + inv + '?',
                html: 'This will <strong>reverse all stock movements</strong> and restore the advance balance.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Yes, Delete',
                cancelButtonText: 'Cancel',
                reverseButtons: true
            }).then(function (result) {
                if (result.isConfirmed) {
                    form.submit();
                }
            });
        });
    });

    document.querySelectorAll('.btn-rwpoints-toggle').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var inv    = this.dataset.inv;
            var action = this.dataset.action;
            var form   = this.closest('form');
            Swal.fire({
                title: action + ' Reward Points?',
                html: 'Invoice <strong>' + inv + '</strong> — this will ' + action.toLowerCase() + ' reward points for this invoice.',
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#667eea',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Yes, ' + action,
                cancelButtonText: 'Cancel',
                reverseButtons: true
            }).then(function (result) {
                if (result.isConfirmed) {
                    form.submit();
                }
            });
        });
    });
});
</script>
<script>
function trkEsc(s) {
    return $('<div>').text(s == null ? '' : String(s)).html();
}

// 17Track's own location text sometimes embeds the literal characters
// "&nbsp;" as plain text (not a real HTML entity) around a "-to-"
// transfer arrow — clean that up before display, purely cosmetic.
function trkCleanLocation(s) {
    return s == null ? '' : String(s).replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();
}

// 17Track's event timestamps already carry a +05:30 offset (IST) — read
// the literal date/time digits out of the string instead of handing it
// to `new Date()`, which would re-interpret it in the browser's own
// timezone and could shift the displayed time on a non-IST machine.
function trkFmtTime(iso) {
    if (!iso) return '';
    var m = String(iso).match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/);
    if (!m) return iso;
    var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var day = m[3], mon = months[parseInt(m[2], 10) - 1], year = m[1];
    var hour = parseInt(m[4], 10), min = m[5];
    var ampm = hour >= 12 ? 'PM' : 'AM';
    var hour12 = hour % 12 || 12;
    return day + '-' + mon + '-' + year + ', ' + hour12 + ':' + min + ' ' + ampm + ' IST';
}

// Colour + icon per 17Track status code, for the Amazon/Flipkart-style
// status pill and timeline dots.
function trkStatusMeta(status) {
    var map = {
        'Delivered':          { bg: '#dcfce7', text: '#15803d', icon: '✅' },
        'OutForDelivery':     { bg: '#ffedd5', text: '#ea580c', icon: '🚚' },
        'InTransit':          { bg: '#dbeafe', text: '#1d4ed8', icon: '📦' },
        'AvailableForPickup': { bg: '#ede9fe', text: '#7c3aed', icon: '📍' },
        'InfoReceived':       { bg: '#f1f5f9', text: '#475569', icon: '🧾' },
        'NotFound':           { bg: '#f3f4f6', text: '#6b7280', icon: '❓' },
        'Expired':            { bg: '#fef3c7', text: '#b45309', icon: '⏳' },
        'DeliveryFailure':    { bg: '#fee2e2', text: '#dc2626', icon: '⚠️' },
        'Exception':          { bg: '#fee2e2', text: '#dc2626', icon: '⚠️' }
    };
    return map[status] || { bg: '#f1f5f9', text: '#475569', icon: '📦' };
}

$(document).on('click', '.track-order-trigger', function () {
    var $btn = $(this);
    var invoiceId = $btn.data('invoice-id');
    $('#trackOrderInvoiceNumber').text($btn.data('invoice-number'));

    var staticHtml = '<div style="background:#f8fafc;border-radius:10px;padding:12px 14px;margin-bottom:14px;">' +
        '<div class="d-flex justify-content-between mb-1"><span style="color:#6b7280;">Courier</span><strong>' + trkEsc($btn.data('courier')) + '</strong></div>' +
        '<div class="d-flex justify-content-between mb-1"><span style="color:#6b7280;">Tracking / AWB No.</span><strong>' + trkEsc($btn.data('tracking-no')) + '</strong></div>' +
        '<div class="d-flex justify-content-between"><span style="color:#6b7280;">Expected Delivery</span><strong>' + trkEsc($btn.data('expected')) + '</strong></div>' +
        '</div>';

    $('#trackOrderModalBody').html(staticHtml + '<div id="trackOrderLiveStatus" style="color:#6b7280;">Checking live status with courier…</div>');
    $('#trackOrderModal').modal('show');

    $.post('tp-invoice-track-check-ajax.php', { tp_invoice_id: invoiceId })
        .done(function (res) {
            var $out = $('#trackOrderLiveStatus');

            var shipFromHtml = '';
            if (res.ship_from) {
                var sf = res.ship_from;
                var sfLine = trkEsc(sf.name);
                if (sf.district) { sfLine += ' — ' + trkEsc(sf.district) + ' District'; }
                shipFromHtml = '<div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;padding:10px 12px;margin-bottom:12px;">' +
                    '<span style="color:#15803d;font-size:10.5px;font-weight:700;text-transform:uppercase;">Shipped From</span><br>' +
                    '<strong>' + sfLine + '</strong>' +
                    (sf.address ? '<br><span style="color:#6b7280;font-size:11.5px;">' + trkEsc(sf.address) + '</span>' : '') +
                    '</div>';
            }

            if (!res.success) {
                $out.html(shipFromHtml + '<span class="text-danger">' + trkEsc(res.message || 'Could not fetch live status right now.') + '</span>');
                return;
            }
            var meta = trkStatusMeta(res.status);
            var html = shipFromHtml +
                '<div style="text-align:center;padding:4px 0 6px;">' +
                    '<div style="display:inline-flex;align-items:center;gap:8px;background:' + meta.bg + ';color:' + meta.text + ';padding:8px 20px;border-radius:999px;font-weight:700;font-size:14px;">' +
                        '<span>' + meta.icon + '</span><span>' + trkEsc(res.status_label) + '</span>' +
                    '</div>' +
                    (res.carrier_name ? '<div style="color:#9ca3af;font-size:11.5px;margin-top:6px;">via ' + trkEsc(res.carrier_name) + '</div>' : '') +
                '</div>';

            // 17Track returns events newest-first; flip to oldest-first
            // (top-to-bottom journey order, current/latest step last at
            // the bottom).
            var events = (res.events && res.events.length) ? res.events.slice().reverse() : (res.latest_event ? [res.latest_event] : []);
            if (events.length) {
                html += '<div style="margin-top:14px;padding-top:12px;border-top:1px solid #e9ecef;">';
                events.forEach(function (ev, idx) {
                    var isLast = idx === events.length - 1;
                    var isCurrent = isLast;
                    var dotColor = isCurrent ? '#16a34a' : '#d1d5db';
                    html += '<div style="position:relative;padding:0 0 ' + (isLast ? '0' : '18px') + ' 22px;margin-left:5px;' +
                            (isLast ? '' : 'border-left:2px solid #e5e7eb;') + '">' +
                        '<span style="position:absolute;left:-6px;top:2px;width:11px;height:11px;border-radius:50%;background:' + dotColor + ';box-shadow:0 0 0 3px #fff;"></span>' +
                        '<div style="' + (isCurrent ? 'font-weight:700;color:#111827;' : 'color:#4b5563;') + 'font-size:13px;line-height:1.4;">' + trkEsc(ev.description) + '</div>' +
                        (ev.location ? '<div style="color:#6b7280;font-size:12px;">' + trkEsc(trkCleanLocation(ev.location)) + '</div>' : '') +
                        (ev.time ? '<div style="color:#9ca3af;font-size:11px;margin-top:1px;">' + trkEsc(trkFmtTime(ev.time)) + '</div>' : '') +
                        '</div>';
                });
                html += '</div>';
            }

            html += '<div style="margin-top:14px;padding-top:12px;border-top:1px solid #e9ecef;text-align:center;">' +
                '<div style="color:#6b7280;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;margin-bottom:6px;">Customer Care</div>' +
                '<div style="font-size:13px;color:#1f2937;">' +
                    '<a href="tel:9790824241" style="color:#1d4ed8;text-decoration:none;font-weight:600;">Deepan: 9790824241</a>' +
                    '&nbsp;&nbsp;|&nbsp;&nbsp;' +
                    '<a href="tel:9843147440" style="color:#1d4ed8;text-decoration:none;font-weight:600;">Rajesh: 9843147440</a>' +
                '</div>' +
                '</div>';

            $out.replaceWith(html);
        })
        .fail(function () {
            $('#trackOrderLiveStatus').html('<span class="text-danger">Could not reach the server.</span>');
        });
});
</script>
<script>
function getCheckedLocationIds() {
    return Array.from(document.querySelectorAll('#filter_location_panel input[type=checkbox]:checked'))
        .map(function(cb) { return parseInt(cb.value) || 0; })
        .filter(Boolean);
}

function updateLocationToggleLabel() {
    var checked = Array.from(document.querySelectorAll('#filter_location_panel input[type=checkbox]:checked'));
    var toggle = document.getElementById('filter_location_toggle');
    if (checked.length === 0) {
        toggle.textContent = 'All Locations';
    } else if (checked.length === 1) {
        toggle.textContent = checked[0].closest('.ms-dropdown-option').textContent.trim();
    } else {
        toggle.textContent = checked.length + ' Locations selected';
    }
}

function cascadeLocations() {
    var stateId = parseInt(document.getElementById('filter_state').value) || 0;

    // Show/hide location options based on selected state
    document.querySelectorAll('#filter_location_panel .ms-dropdown-option').forEach(function(label) {
        var parent = parseInt(label.dataset.parent) || 0;
        var hide = stateId > 0 && parent !== stateId;
        label.style.display = hide ? 'none' : '';
        // A now-hidden location shouldn't stay silently checked/filtering.
        if (hide) { label.querySelector('input').checked = false; }
    });

    updateLocationToggleLabel();
    cascadeTps();
}

function cascadeTps() {
    var stateId = parseInt(document.getElementById('filter_state').value) || 0;
    var locIds  = getCheckedLocationIds();
    var tpSel   = document.getElementById('filter_tp');

    Array.from(tpSel.options).forEach(function(opt) {
        if (!opt.value) return;
        var locs   = (opt.dataset.locations || '').split(',').map(Number).filter(Boolean);
        var states = (opt.dataset.states    || '').split(',').map(Number).filter(Boolean);
        if (locIds.length > 0) {
            opt.hidden = !locIds.some(function(id) { return locs.includes(id); });
        } else if (stateId > 0) {
            opt.hidden = !states.includes(stateId);
        } else {
            opt.hidden = false;
        }
    });

    // If the currently selected TP is now hidden, reset it
    var selTp = tpSel.querySelector('option:checked');
    if (selTp && selTp.value && selTp.hidden) tpSel.value = '';

    updateLocationToggleLabel();
}

// Open/close the checkbox dropdown panel, closing on an outside click.
document.getElementById('filter_location_toggle').addEventListener('click', function(e) {
    e.stopPropagation();
    document.getElementById('filter_location_panel').classList.toggle('open');
});
document.addEventListener('click', function(e) {
    var dd = document.getElementById('filter_location_dd');
    if (!dd.contains(e.target)) {
        document.getElementById('filter_location_panel').classList.remove('open');
    }
});

// Apply cascade on page load to reflect any server-side selected values
document.addEventListener('DOMContentLoaded', function() {
    cascadeLocations();
});
</script>

<div id="gstTipBox"></div>
<script>
// Diaper invoice Amount hover — SGST/CGST/Amount box. One shared box reused
// for every row (event delegation would also work, but the row count here
// is small enough that per-element listeners are simpler).
(function(){
    var box = document.getElementById('gstTipBox');
    if (!box) return;
    document.querySelectorAll('.gst-hover-cell').forEach(function(el){
        el.addEventListener('mouseenter', function(){
            box.innerHTML = el.getAttribute('data-gst-tip');
            box.style.display = 'block';
        });
        el.addEventListener('mousemove', function(e){
            box.style.left = (e.clientX + 14) + 'px';
            box.style.top = (e.clientY + 14) + 'px';
        });
        el.addEventListener('mouseleave', function(){
            box.style.display = 'none';
        });
    });
})();
</script>
</body>
</html>

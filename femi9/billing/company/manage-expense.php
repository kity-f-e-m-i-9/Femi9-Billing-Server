<?php
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('report');
require_once("include/GodownAccess.php");
error_reporting(0);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Self-migrating: same tables as add-expense.php — kept here too so this
// page works standalone even if it's ever opened before add-expense.php.
$db_conn->query("
    CREATE TABLE IF NOT EXISTS expense_imports (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        company_id INT UNSIGNED NOT NULL,
        expense_month DATE NOT NULL,
        source_filename VARCHAR(255) NOT NULL,
        group_name VARCHAR(255) DEFAULT NULL,
        period_label VARCHAR(255) DEFAULT NULL,
        total_debit DECIMAL(15,2) NOT NULL DEFAULT 0,
        total_credit DECIMAL(15,2) NOT NULL DEFAULT 0,
        net_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
        uploaded_by VARCHAR(100) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_company_month (company_id, expense_month)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
$db_conn->query("
    CREATE TABLE IF NOT EXISTS expense_import_items (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        import_id INT UNSIGNED NOT NULL,
        particulars VARCHAR(255) NOT NULL,
        debit DECIMAL(15,2) NOT NULL DEFAULT 0,
        credit DECIMAL(15,2) NOT NULL DEFAULT 0,
        net_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
        KEY idx_import (import_id),
        CONSTRAINT fk_expense_import_items_import FOREIGN KEY (import_id) REFERENCES expense_imports(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
$period_cols = $db_conn->query("SHOW COLUMNS FROM expense_imports LIKE 'period_from'");
if ($period_cols && $period_cols->num_rows === 0) {
    $db_conn->query("ALTER TABLE expense_imports ADD COLUMN period_from DATE DEFAULT NULL AFTER expense_month");
    $db_conn->query("ALTER TABLE expense_imports ADD COLUMN period_to DATE DEFAULT NULL AFTER period_from");
}
$item_date_cols = $db_conn->query("SHOW COLUMNS FROM expense_import_items LIKE 'date'");
if ($item_date_cols && $item_date_cols->num_rows === 0) {
    $db_conn->query("ALTER TABLE expense_import_items ADD COLUMN date DATE DEFAULT NULL AFTER particulars");
}
$db_conn->query("
    CREATE TABLE IF NOT EXISTS expense_categories (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        color VARCHAR(7) NOT NULL DEFAULT '#667eea',
        sort_order INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY idx_name (name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
$cat_color_cols = $db_conn->query("SHOW COLUMNS FROM expense_categories LIKE 'color'");
if ($cat_color_cols && $cat_color_cols->num_rows === 0) {
    $db_conn->query("ALTER TABLE expense_categories ADD COLUMN color VARCHAR(7) NOT NULL DEFAULT '#667eea' AFTER name");
}
$cat_sort_cols = $db_conn->query("SHOW COLUMNS FROM expense_categories LIKE 'sort_order'");
if ($cat_sort_cols && $cat_sort_cols->num_rows === 0) {
    $db_conn->query("ALTER TABLE expense_categories ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER color");
}
$item_category_cols = $db_conn->query("SHOW COLUMNS FROM expense_import_items LIKE 'category_id'");
if ($item_category_cols && $item_category_cols->num_rows === 0) {
    $db_conn->query("ALTER TABLE expense_import_items ADD COLUMN category_id INT UNSIGNED DEFAULT NULL AFTER particulars");
    $db_conn->query("ALTER TABLE expense_import_items ADD CONSTRAINT fk_expense_import_items_category FOREIGN KEY (category_id) REFERENCES expense_categories(id) ON DELETE SET NULL");
}
$expense_categories = $db_conn->query("SELECT id, name, color FROM expense_categories ORDER BY sort_order ASC, name ASC")->fetch_all(MYSQLI_ASSOC);

// Company profiles (finance-only restricted, same pattern as TP Advance Payments).
$company_profiles = $db_conn->query("SELECT id, gname FROM company_godown WHERE " . godown_finance_filter_sql($db_conn) . " ORDER BY id ASC")->fetch_all(MYSQLI_ASSOC);
$default_company_id = $company_profiles[0]['id'] ?? 0;

$filter_company = isset($_GET['company_id']) ? (int)$_GET['company_id'] : $default_company_id;
if (!is_godown_allowed($db_conn, $filter_company)) {
    $filter_company = $default_company_id;
}

// From Date / To Date range filter. Falls back to the legacy single-month
// param (still sent by expense-tracker-upload-action.php's post-upload
// redirect, so the view lands back on the month just uploaded) or, failing
// that, the current month.
$filter_from_date = $_GET['from_date'] ?? '';
$filter_to_date   = $_GET['to_date'] ?? '';
if ($filter_from_date === '' && $filter_to_date === '') {
    $legacy_month = $_GET['expense_month'] ?? date('Y-m');
    if (!preg_match('/^\d{4}-\d{2}$/', $legacy_month)) {
        $legacy_month = date('Y-m');
    }
    $filter_from_date = $legacy_month . '-01';
    $filter_to_date   = date('Y-m-t', strtotime($legacy_month . '-01'));
}

$from_ts = strtotime($filter_from_date);
$to_ts   = strtotime($filter_to_date);
if (!$from_ts || !$to_ts) {
    $filter_from_date = date('Y-m-01');
    $filter_to_date   = date('Y-m-d');
    $from_ts = strtotime($filter_from_date);
    $to_ts   = strtotime($filter_to_date);
}
if ($to_ts < $from_ts) {
    [$filter_from_date, $filter_to_date] = [$filter_to_date, $filter_from_date];
    [$from_ts, $to_ts] = [$to_ts, $from_ts];
}

// expense_imports.expense_month is always the 1st of a calendar month (one
// row per Tally upload = one month), so the day-level date range picked
// above is widened to the months it spans.
$from_month_date = date('Y-m-01', $from_ts);
$to_month_date   = date('Y-m-01', $to_ts);

$upload_msg = $_GET['msg'] ?? '';
$upload_err = $_GET['err'] ?? '';

// Uploaded batches for this company within the selected date range
$stmt = $db_conn->prepare("
    SELECT * FROM expense_imports
    WHERE company_id = ? AND expense_month BETWEEN ? AND ?
    ORDER BY expense_month DESC, created_at DESC
");
$stmt->bind_param("iss", $filter_company, $from_month_date, $to_month_date);
$stmt->execute();
$batches = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$batch_ids = array_column($batches, 'id');

// Aggregated breakdown across all batches for the month
$breakdown = [];
$category_breakdown = [];
// Individual dated transactions (populated by the date-detecting Neksomo
// upload — expense-tracker-upload-datewise-action.php; Tally-uploaded items
// have date=NULL and never appear here) shown in their own date-ordered
// list, since the whole point of that upload path is per-row dates, which
// the particulars-grouped breakdown above deliberately discards.
$dated_items = [];
if (!empty($batch_ids)) {
    $placeholders = implode(',', array_fill(0, count($batch_ids), '?'));
    $types = str_repeat('i', count($batch_ids));
    $stmt = $db_conn->prepare("
        SELECT particulars, SUM(debit) AS debit, SUM(credit) AS credit, SUM(net_amount) AS net_amount
        FROM expense_import_items
        WHERE import_id IN ($placeholders)
        GROUP BY particulars
        ORDER BY net_amount DESC
    ");
    $stmt->bind_param($types, ...$batch_ids);
    $stmt->execute();
    $breakdown = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // Category-wise totals for the same selected period — same batch scope
    // as the particulars breakdown above, just grouped by category instead.
    $stmt = $db_conn->prepare("
        SELECT COALESCE(ec.id, 0) AS category_id, COALESCE(ec.name, 'No Category') AS category_name,
               COALESCE(ec.color, '#9ca3af') AS category_color,
               SUM(ii.debit) AS debit, SUM(ii.credit) AS credit, SUM(ii.net_amount) AS net_amount, COUNT(*) AS cnt
        FROM expense_import_items ii
        LEFT JOIN expense_categories ec ON ec.id = ii.category_id
        WHERE ii.import_id IN ($placeholders)
        GROUP BY COALESCE(ec.id, 0)
        ORDER BY net_amount DESC
    ");
    $stmt->bind_param($types, ...$batch_ids);
    $stmt->execute();
    $category_breakdown = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $stmt = $db_conn->prepare("
        SELECT ii.id, ii.date, ii.particulars, ii.debit, ii.credit, ii.net_amount,
               ec.id AS category_id, ec.name AS category_name, ec.color AS category_color
        FROM expense_import_items ii
        LEFT JOIN expense_categories ec ON ec.id = ii.category_id
        WHERE ii.import_id IN ($placeholders) AND ii.date IS NOT NULL
        ORDER BY ii.date DESC, ii.id DESC
    ");
    $stmt->bind_param($types, ...$batch_ids);
    $stmt->execute();
    $dated_items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

$total_debit = array_sum(array_column($batches, 'total_debit'));
$total_credit = array_sum(array_column($batches, 'total_credit'));
$total_net = array_sum(array_column($batches, 'net_amount'));
$upload_count = count($batches);

// "Search" (Date range + Category) — same day-accurate date matching as
// expense-export-xlsx.php's own query, filtered by category when picked, so
// what's shown here on-page is exactly what "Download Excel" (same form,
// same values) would export.
$filter_category_raw = trim((string)($_GET['category_id'] ?? ''));
$search_cat_sql = '';
$search_cat_params = [];
$search_cat_types = '';
if ($filter_category_raw === 'none') {
    $search_cat_sql = ' AND ii.category_id IS NULL';
} elseif ($filter_category_raw !== '' && ctype_digit($filter_category_raw)) {
    $search_cat_sql = ' AND ii.category_id = ?';
    $search_cat_params[] = (int)$filter_category_raw;
    $search_cat_types = 'i';
}

$category_search_rows = [];
$category_search_active = ($filter_category_raw !== '');
$stmt = $db_conn->prepare("
    SELECT COALESCE(ii.date, ei.expense_month) AS display_date,
           ec.name AS category_name, ec.color AS category_color,
           ii.particulars, ii.debit, ii.credit, ii.net_amount
    FROM expense_import_items ii
    JOIN expense_imports ei ON ei.id = ii.import_id
    LEFT JOIN expense_categories ec ON ec.id = ii.category_id
    WHERE ei.company_id = ?
      AND (
            (ii.date IS NOT NULL AND ii.date BETWEEN ? AND ?)
         OR (ii.date IS NULL AND ei.expense_month BETWEEN DATE_FORMAT(?, '%Y-%m-01') AND DATE_FORMAT(?, '%Y-%m-01'))
      )
      {$search_cat_sql}
    ORDER BY display_date ASC, ii.id ASC
");
$search_types = 'issss' . $search_cat_types;
$search_params = array_merge([$filter_company, $filter_from_date, $filter_to_date, $filter_from_date, $filter_to_date], $search_cat_params);
$stmt->bind_param($search_types, ...$search_params);
$stmt->execute();
$category_search_rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$i = 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Manage Expense : <?php echo $business_name; ?></title>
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
    <!--[if lt IE 9]>
    <script src="https://oss.maxcdn.com/html5shiv/3.7.3/html5shiv.min.js"></script>
    <script src="https://oss.maxcdn.com/respond/1.4.2/respond.min.js"></script>
    <![endif]-->
    <style>
        .filter-card { background: linear-gradient(135deg,#667eea 0%,#764ba2 100%); color:#fff; border-radius:10px; padding:20px; margin-bottom:20px; }
        .filter-card .form-label { color:#fff; font-weight:500; margin-bottom:5px; }
        .filter-card .form-control, .filter-card select { background:rgba(255,255,255,0.95); border:none; border-radius:6px; }
        .stats-card { background:#fff; border-radius:10px; padding:18px 20px; margin-bottom:20px; box-shadow:0 2px 8px rgba(0,0,0,0.06); border-left:4px solid #667eea; }
        .stats-card h3 { font-size:26px; font-weight:700; margin:0; color:#667eea; }
        .stats-card p { margin:4px 0 0 0; color:#6b7280; font-size:13px; font-weight:500; }
        .cat-pill { display:inline-flex; align-items:center; gap:5px; padding:2px 9px; border-radius:12px; font-size:12px; font-weight:600; white-space:nowrap; }
        .cat-dot { width:8px; height:8px; border-radius:50%; display:inline-block; flex-shrink:0; }
        .upload-card { background:#fff; border-radius:10px; padding:20px; margin-bottom:20px; box-shadow:0 2px 8px rgba(0,0,0,0.06); border-left:4px solid #10b981; }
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
                                    <table class="headertble"><tr>
                                        <td>Manage Expense</td>
                                    </tr></table>
                                </h1>
                            </div>
                        </div>
                    </div>

                    <?php if ($upload_msg): ?>
                    <div class="alert alert-success"><?php echo htmlspecialchars($upload_msg); ?></div>
                    <?php endif; ?>
                    <?php if ($upload_err): ?>
                    <div class="alert alert-danger"><?php echo htmlspecialchars($upload_err); ?></div>
                    <?php endif; ?>

                    <!-- Stats -->
                    <div class="row">
                        <div class="col-lg-3 col-md-6">
                            <div class="stats-card">
                                <h3>₹<?php echo inr_format($total_net, 2); ?></h3>
                                <p>Total Expense (Net)</p>
                            </div>
                        </div>
                        <div class="col-lg-3 col-md-6">
                            <div class="stats-card">
                                <h3>₹<?php echo inr_format($total_debit, 2); ?></h3>
                                <p>Total Debit</p>
                            </div>
                        </div>
                        <div class="col-lg-3 col-md-6">
                            <div class="stats-card">
                                <h3>₹<?php echo inr_format($total_credit, 2); ?></h3>
                                <p>Total Credit</p>
                            </div>
                        </div>
                        <div class="col-lg-3 col-md-6">
                            <div class="stats-card">
                                <h3><?php echo $upload_count; ?></h3>
                                <p>Files Uploaded</p>
                            </div>
                        </div>
                    </div>

                    <!-- Filters -->
                    <div class="row">
                        <div class="col-12">
                            <div class="filter-card">
                                <form method="GET" action="">
                                    <div class="row g-2 align-items-end">
                                        <div class="col-md-2">
                                            <label class="form-label">From Date</label>
                                            <input type="date" name="from_date" class="form-control" value="<?php echo htmlspecialchars($filter_from_date); ?>" max="<?php echo date('Y-m-d'); ?>">
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label">To Date</label>
                                            <input type="date" name="to_date" class="form-control" value="<?php echo htmlspecialchars($filter_to_date); ?>" max="<?php echo date('Y-m-d'); ?>">
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label">Company Profile</label>
                                            <select name="company_id" class="form-control">
                                                <?php foreach ($company_profiles as $cp): ?>
                                                <option value="<?php echo htmlspecialchars((string)($cp['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>" <?php echo $filter_company == $cp['id'] ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($cp['gname']); ?>
                                                </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-3 d-flex gap-2">
                                            <button type="submit" class="btn btn-light font-weight-bold">
                                                <i class="material-icons" style="vertical-align:middle;font-size:17px;">filter_list</i> View
                                            </button>
                                            <a href="manage-expense" class="btn" style="background:rgba(255,255,255,0.2);color:#fff;border:1px solid rgba(255,255,255,0.5);">
                                                <i class="material-icons" style="vertical-align:middle;font-size:17px;">refresh</i> Reset
                                            </a>
                                        </div>
                                    </div>
                                    <small class="d-block mt-2" style="opacity:.85;">Expense data is uploaded per calendar month, so this range is widened to cover every month it touches.</small>
                                </form>
                            </div>
                        </div>
                    </div>

                    <!-- Search by Category -->
                    <div class="row">
                        <div class="col-12">
                            <div class="upload-card" style="border-left-color:#f59e0b;">
                                <h6 style="color:#f59e0b;"><i class="material-icons" style="vertical-align:middle;">search</i> Search by Category</h6>
                                <form method="GET" action="manage-expense">
                                    <input type="hidden" name="company_id" value="<?php echo (int)$filter_company; ?>">
                                    <div class="row g-2 align-items-end">
                                        <div class="col-md-3">
                                            <label class="form-label">From Date</label>
                                            <input type="date" name="from_date" class="form-control" value="<?php echo htmlspecialchars($filter_from_date); ?>" max="<?php echo date('Y-m-d'); ?>">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label">To Date</label>
                                            <input type="date" name="to_date" class="form-control" value="<?php echo htmlspecialchars($filter_to_date); ?>" max="<?php echo date('Y-m-d'); ?>">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label">Category</label>
                                            <select name="category_id" class="form-control">
                                                <option value="">All Categories</option>
                                                <?php foreach ($expense_categories as $ec): ?>
                                                <option value="<?php echo (int)$ec['id']; ?>" <?php echo $filter_category_raw === (string)$ec['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($ec['name']); ?></option>
                                                <?php endforeach; ?>
                                                <option value="none" <?php echo $filter_category_raw === 'none' ? 'selected' : ''; ?>>(No Category)</option>
                                            </select>
                                        </div>
                                        <div class="col-md-3 d-flex gap-2">
                                            <button type="submit" class="btn font-weight-bold" style="background:#f59e0b;color:#fff;flex:1;">
                                                <i class="material-icons" style="vertical-align:middle;font-size:17px;">filter_list</i> Search
                                            </button>
                                            <button type="submit" formaction="expense-export-xlsx.php" formtarget="_blank" class="btn btn-light" title="Download this search as Excel">
                                                <i class="material-icons" style="vertical-align:middle;font-size:17px;">download</i>
                                            </button>
                                        </div>
                                    </div>
                                    <small class="text-muted d-block mt-2">Pick a date range and (optionally) a category, then Search to see the matching entries below — Download gives the exact same entries as an Excel file.</small>
                                </form>

                                <?php if ($category_search_active): ?>
                                <div style="overflow-x:auto;margin-top:16px;">
                                    <table id="categorySearchTable" style="width:100%;">
                                        <thead>
                                            <tr>
                                                <th>Date</th>
                                                <th>Category</th>
                                                <th>Particulars</th>
                                                <th class="text-right">Debit (₹)</th>
                                                <th class="text-right">Credit (₹)</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                        <?php if (empty($category_search_rows)): ?>
                                            <tr><td colspan="5" class="text-center text-muted">No expense entries found for this date range / category.</td></tr>
                                        <?php endif; ?>
                                        <?php foreach ($category_search_rows as $row): ?>
                                            <tr>
                                                <td><?php echo date('d M Y', strtotime($row['display_date'])); ?></td>
                                                <td>
                                                    <?php if (!empty($row['category_name'])): ?>
                                                    <span class="cat-pill" style="background:<?php echo htmlspecialchars($row['category_color']); ?>22;color:<?php echo htmlspecialchars($row['category_color']); ?>;border:1px solid <?php echo htmlspecialchars($row['category_color']); ?>55;">
                                                        <span class="cat-dot" style="background:<?php echo htmlspecialchars($row['category_color']); ?>;"></span><?php echo htmlspecialchars($row['category_name']); ?>
                                                    </span>
                                                    <?php else: ?>
                                                    <span class="text-muted">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?php echo htmlspecialchars($row['particulars']); ?></td>
                                                <td class="text-right"><?php echo inr_format($row['debit'], 2); ?></td>
                                                <td class="text-right"><?php echo inr_format($row['credit'], 2); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                        <?php if (!empty($category_search_rows)): ?>
                                        <tfoot>
                                            <tr>
                                                <td colspan="3">Total</td>
                                                <td class="text-right"><?php echo inr_format(array_sum(array_column($category_search_rows, 'debit')), 2); ?></td>
                                                <td class="text-right"><?php echo inr_format(array_sum(array_column($category_search_rows, 'credit')), 2); ?></td>
                                            </tr>
                                        </tfoot>
                                        <?php endif; ?>
                                    </table>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Uploaded Files -->
                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header"><h5 class="card-title">Uploaded Files</h5></div>
                                <div class="card-body">
                                    <div style="overflow-x:auto;">
                                        <table id="datatable1" style="width:100%;">
                                            <thead>
                                                <tr>
                                                    <th>#</th>
                                                    <th>File Name</th>
                                                    <th>Debit (₹)</th>
                                                    <th>Credit (₹)</th>
                                                    <th>Net Amount (₹)</th>
                                                    <th>Uploaded By</th>
                                                    <th>Uploaded At</th>
                                                    <th>Actions</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                            <?php if (empty($batches)): ?>
                                                <tr><td colspan="8" class="text-center text-muted">No files uploaded for this period yet.</td></tr>
                                            <?php endif; ?>
                                            <?php foreach ($batches as $b): $i++; ?>
                                                <tr>
                                                    <td><?php echo $i; ?></td>
                                                    <td><?php echo htmlspecialchars($b['source_filename']); ?>
                                                        <?php if (!empty($b['period_from']) && !empty($b['period_to'])): ?>
                                                        <br><small class="text-muted"><?php echo date('d M Y', strtotime($b['period_from'])); ?> &ndash; <?php echo date('d M Y', strtotime($b['period_to'])); ?></small>
                                                        <?php elseif ($b['period_label']): ?>
                                                        <br><small class="text-muted"><?php echo htmlspecialchars($b['period_label']); ?></small>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-right"><?php echo inr_format($b['total_debit'], 2); ?></td>
                                                    <td class="text-right"><?php echo inr_format($b['total_credit'], 2); ?></td>
                                                    <td class="text-right font-weight-bold"><?php echo inr_format($b['net_amount'], 2); ?></td>
                                                    <td><?php echo htmlspecialchars($b['uploaded_by']); ?></td>
                                                    <td><?php echo date('d/m/Y h:i A', strtotime($b['created_at'])); ?></td>
                                                    <td>
                                                        <button type="button" class="btn btn-sm btn-danger btn-action delete-batch-btn" data-id="<?php echo htmlspecialchars((string)($b['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>" title="Delete Upload">
                                                            <i class="material-icons" style="font-size:16px;vertical-align:middle;">delete</i>
                                                        </button>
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

                    <!-- Dated Expense Entries (per-transaction, from the date-detecting upload) -->
                    <?php if (!empty($dated_items)): ?>
                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header"><h5 class="card-title">Expense Entries by Date</h5></div>
                                <div class="card-body">
                                    <div style="overflow-x:auto;">
                                        <table id="datedExpenseTable" style="width:100%;">
                                            <thead>
                                                <tr>
                                                    <th>Date</th>
                                                    <th>Category</th>
                                                    <th>Particulars</th>
                                                    <th class="text-right">Debit (₹)</th>
                                                    <th class="text-right">Credit (₹)</th>
                                                    <th class="text-right">Net Amount (₹)</th>
                                                    <th>Actions</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                            <?php foreach ($dated_items as $row): ?>
                                                <tr>
                                                    <td><?php echo date('d M Y', strtotime($row['date'])); ?></td>
                                                    <td>
                                                        <?php if (!empty($row['category_name'])): ?>
                                                        <span class="cat-pill" style="background:<?php echo htmlspecialchars($row['category_color']); ?>22;color:<?php echo htmlspecialchars($row['category_color']); ?>;border:1px solid <?php echo htmlspecialchars($row['category_color']); ?>55;">
                                                            <span class="cat-dot" style="background:<?php echo htmlspecialchars($row['category_color']); ?>;"></span><?php echo htmlspecialchars($row['category_name']); ?>
                                                        </span>
                                                        <?php else: ?>
                                                        <span class="text-muted">—</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?php echo htmlspecialchars($row['particulars']); ?></td>
                                                    <td class="text-right"><?php echo inr_format($row['debit'], 2); ?></td>
                                                    <td class="text-right"><?php echo inr_format($row['credit'], 2); ?></td>
                                                    <td class="text-right font-weight-bold"><?php echo inr_format($row['net_amount'], 2); ?></td>
                                                    <td>
                                                        <button type="button" class="btn btn-sm btn-danger btn-action delete-item-btn" data-id="<?php echo htmlspecialchars((string)($row['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>" title="Delete Entry">
                                                            <i class="material-icons" style="font-size:16px;vertical-align:middle;">delete</i>
                                                        </button>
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
                    <?php endif; ?>

                    <!-- Category-wise Breakdown -->
                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header"><h5 class="card-title">Category-wise Breakdown (selected period, all uploads combined)</h5></div>
                                <div class="card-body">
                                    <div style="overflow-x:auto;">
                                        <table id="categoryBreakdownTable" style="width:100%;">
                                            <thead>
                                                <tr>
                                                    <th>Category</th>
                                                    <th class="text-right">Entries</th>
                                                    <th class="text-right">Debit (₹)</th>
                                                    <th class="text-right">Credit (₹)</th>
                                                    <th class="text-right">Net Amount (₹)</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                            <?php if (empty($category_breakdown)): ?>
                                                <tr><td colspan="5" class="text-center text-muted">No expense data for this period yet.</td></tr>
                                            <?php endif; ?>
                                            <?php foreach ($category_breakdown as $row): ?>
                                                <tr>
                                                    <td>
                                                        <span class="cat-pill" style="background:<?php echo htmlspecialchars($row['category_color']); ?>22;color:<?php echo htmlspecialchars($row['category_color']); ?>;border:1px solid <?php echo htmlspecialchars($row['category_color']); ?>55;">
                                                            <span class="cat-dot" style="background:<?php echo htmlspecialchars($row['category_color']); ?>;"></span><?php echo htmlspecialchars($row['category_name']); ?>
                                                        </span>
                                                    </td>
                                                    <td class="text-right"><?php echo (int)$row['cnt']; ?></td>
                                                    <td class="text-right"><?php echo inr_format($row['debit'], 2); ?></td>
                                                    <td class="text-right"><?php echo inr_format($row['credit'], 2); ?></td>
                                                    <td class="text-right font-weight-bold"><?php echo inr_format($row['net_amount'], 2); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                            <?php if (!empty($category_breakdown)): ?>
                                            <tfoot>
                                                <tr>
                                                    <td>Total</td>
                                                    <td class="text-right"><?php echo array_sum(array_column($category_breakdown, 'cnt')); ?></td>
                                                    <td class="text-right"><?php echo inr_format($total_debit, 2); ?></td>
                                                    <td class="text-right"><?php echo inr_format($total_credit, 2); ?></td>
                                                    <td class="text-right"><?php echo inr_format($total_net, 2); ?></td>
                                                </tr>
                                            </tfoot>
                                            <?php endif; ?>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Expense Breakdown -->
                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header"><h5 class="card-title">Expense Breakdown (selected period, all uploads combined)</h5></div>
                                <div class="card-body">
                                    <div style="overflow-x:auto;">
                                        <table id="datatable2" style="width:100%;">
                                            <thead>
                                                <tr>
                                                    <th>Particulars</th>
                                                    <th>Debit (₹)</th>
                                                    <th>Credit (₹)</th>
                                                    <th>Net Amount (₹)</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                            <?php if (empty($breakdown)): ?>
                                                <tr><td colspan="4" class="text-center text-muted">No expense data for this period yet.</td></tr>
                                            <?php endif; ?>
                                            <?php foreach ($breakdown as $row): ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars($row['particulars']); ?></td>
                                                    <td class="text-right"><?php echo inr_format($row['debit'], 2); ?></td>
                                                    <td class="text-right"><?php echo inr_format($row['credit'], 2); ?></td>
                                                    <td class="text-right font-weight-bold"><?php echo inr_format($row['net_amount'], 2); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                            <?php if (!empty($breakdown)): ?>
                                            <tfoot>
                                                <tr>
                                                    <td>Total</td>
                                                    <td class="text-right"><?php echo inr_format($total_debit, 2); ?></td>
                                                    <td class="text-right"><?php echo inr_format($total_credit, 2); ?></td>
                                                    <td class="text-right"><?php echo inr_format($total_net, 2); ?></td>
                                                </tr>
                                            </tfoot>
                                            <?php endif; ?>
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
<script>
$(document).ready(function () {
    // Own DataTable init (not the shared datatable1-4 ids in
    // assets/js/pages/datatables.js) — #datatable3's scrollX:true config
    // was cloning the header into a separate scroll table whose column
    // widths didn't line up with the body, misaligning the ₹ headers
    // against their right-aligned values below them.
    if ($('#datedExpenseTable').length) {
        $('#datedExpenseTable').DataTable({
            order: [[0, 'desc']]
        });
    }

    $('#datatable1').on('click', '.delete-batch-btn', function () {
        const id = $(this).data('id');
        if (!confirm('Delete this uploaded file and all its expense line items? This cannot be undone.')) {
            return;
        }
        const btn = $(this);
        btn.prop('disabled', true);
        $.post('expense-tracker-delete-action.php', {
            id: id,
            csrf_token: '<?php echo htmlspecialchars((string)($_SESSION['csrf_token']), ENT_QUOTES, 'ISO-8859-1', false); ?>'
        })
        .done(function (response) {
            if (response.success) {
                window.location.reload();
            } else {
                alert('Error: ' + (response.message || 'Failed to delete'));
                btn.prop('disabled', false);
            }
        })
        .fail(function () {
            alert('Error deleting upload. Please try again.');
            btn.prop('disabled', false);
        });
    });

    $('#datedExpenseTable').on('click', '.delete-item-btn', function () {
        const id = $(this).data('id');
        if (!confirm('Delete this expense entry? This cannot be undone.')) {
            return;
        }
        const btn = $(this);
        btn.prop('disabled', true);
        $.post('expense-tracker-delete-item-action.php', {
            item_id: id,
            csrf_token: '<?php echo htmlspecialchars((string)($_SESSION['csrf_token']), ENT_QUOTES, 'ISO-8859-1', false); ?>'
        })
        .done(function (response) {
            if (response.success) {
                window.location.reload();
            } else {
                alert('Error: ' + (response.message || 'Failed to delete'));
                btn.prop('disabled', false);
            }
        })
        .fail(function () {
            alert('Error deleting entry. Please try again.');
            btn.prop('disabled', false);
        });
    });
});
</script>
</body>
</html>

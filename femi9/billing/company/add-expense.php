<?php
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('report');
require_once("include/GodownAccess.php");
error_reporting(0);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Self-migrating: create expense tracker tables if they don't exist yet.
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

// Self-migrating: add the exact period each upload covers (Tally exports are
// often for a custom accounting period, not a calendar month — e.g. 16th to
// 15th). expense_month is kept in sync (= period_from's month) so the
// existing month-bucketed queries in manage-expense.php and mis-report.php's
// net profit calc keep working unchanged.
$period_cols = $db_conn->query("SHOW COLUMNS FROM expense_imports LIKE 'period_from'");
if ($period_cols && $period_cols->num_rows === 0) {
    $db_conn->query("ALTER TABLE expense_imports ADD COLUMN period_from DATE DEFAULT NULL AFTER expense_month");
    $db_conn->query("ALTER TABLE expense_imports ADD COLUMN period_to DATE DEFAULT NULL AFTER period_from");
}

// Self-migrating: per-row date, populated by the Neksomo date-detecting
// upload (expense-tracker-upload-datewise-action.php) — each transaction
// keeps its own date instead of only the batch-level period_from/period_to.
// NULL for items uploaded via the Tally Group Summary path, which has no
// per-row date to begin with.
$item_date_cols = $db_conn->query("SHOW COLUMNS FROM expense_import_items LIKE 'date'");
if ($item_date_cols && $item_date_cols->num_rows === 0) {
    $db_conn->query("ALTER TABLE expense_import_items ADD COLUMN date DATE DEFAULT NULL AFTER particulars");
}

// Self-migrating: expense categories — set from Quick Entry's Category
// column (type-in-Excel-grid flow only; the file-upload paths don't have a
// per-row category to begin with). A shared list across every company
// profile, managed from the "Manage Categories" modal on this page.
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

// Neksomo gets a different upload flow: instead of picking one date range
// for the whole file (today's Tally Group Summary upload), it uploads a
// plain per-transaction list (Date, Particulars, Amount) and every row's own
// date drives which month it lands in — see expense-tracker-upload-datewise-action.php.
$__viewerType = get_login_usertype($db_conn);
$is_neksomo_upload = ($__viewerType === 'neksomo');

// Company profiles (finance-only restricted, same pattern as TP Advance Payments).
$company_profiles = $db_conn->query("SELECT id, gname FROM company_godown WHERE " . godown_finance_filter_sql($db_conn) . " ORDER BY id ASC")->fetch_all(MYSQLI_ASSOC);
$default_company_id = $company_profiles[0]['id'] ?? 0;

$filter_company = isset($_GET['company_id']) ? (int)$_GET['company_id'] : $default_company_id;
if (!is_godown_allowed($db_conn, $filter_company)) {
    $filter_company = $default_company_id;
}

// From/To Date used only to prefill the Tally upload form's date range —
// defaults to the current month.
$filter_from_date = $_GET['from_date'] ?? date('Y-m-01');
$filter_to_date   = $_GET['to_date']   ?? date('Y-m-d');
if (!strtotime($filter_from_date)) { $filter_from_date = date('Y-m-01'); }
if (!strtotime($filter_to_date))   { $filter_to_date   = date('Y-m-d'); }

$upload_msg = $_GET['msg'] ?? '';
$upload_err = $_GET['err'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Add Expense : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <!--[if lt IE 9]>
    <script src="https://oss.maxcdn.com/html5shiv/3.7.3/html5shiv.min.js"></script>
    <script src="https://oss.maxcdn.com/respond/1.4.2/respond.min.js"></script>
    <![endif]-->
    <style>
        #mcCategoryBody .mc-swatch { width:16px; height:16px; border-radius:4px; display:inline-block; vertical-align:middle; margin-right:8px; border:1px solid rgba(0,0,0,0.1); }
        .mc-add-row .form-control-color { width:44px; height:38px; padding:3px; flex-shrink:0; }
        .mc-move-stack { display:flex; flex-direction:column; width:26px; border:1px solid #e1e0d9; border-radius:6px; overflow:hidden; }
        .mc-move-stack .mc-move { border:none; background:#fff; color:#6b7280; line-height:1; padding:0; height:19px; display:flex; align-items:center; justify-content:center; cursor:pointer; }
        .mc-move-stack .mc-move:first-child { border-bottom:1px solid #e1e0d9; }
        .mc-move-stack .mc-move:hover { background:#f3f4f6; color:#667eea; }
        .mc-move-stack .mc-move .material-icons { font-size:18px; }
        .upload-card { background:#fff; border-radius:10px; padding:20px; margin-bottom:20px; box-shadow:0 2px 8px rgba(0,0,0,0.06); border-left:4px solid #10b981; }
        .upload-card h6 { color:#10b981; font-weight:700; }
        .qe-grid th { background:#f7f7f6; font-weight:600; color:#52514e; padding:6px 8px; text-align:left; border-bottom:1px solid #e1e0d9; font-size:11px; text-transform:uppercase; }
        .qe-grid td { padding:4px 6px; }
        .qe-remove-row { padding:2px 6px; }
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
                                        <td>Add Expense</td>
                                    </tr></table>
                                </h1>
                            </div>
                        </div>
                    </div>

                    <?php if ($upload_msg): ?>
                    <div class="alert alert-success"><?php echo htmlspecialchars($upload_msg); ?>
                        &nbsp;<a href="manage-expense">View in Manage Expense &rarr;</a>
                    </div>
                    <?php endif; ?>
                    <?php if ($upload_err): ?>
                    <div class="alert alert-danger"><?php echo htmlspecialchars($upload_err); ?></div>
                    <?php endif; ?>

                    <!-- Quick Entry — type rows directly, like a small Excel sheet, no file needed -->
                    <div class="row">
                        <div class="col-12">
                            <div class="upload-card" style="border-left-color:#667eea;">
                                <div class="d-flex justify-content-between align-items-center">
                                    <h6 style="color:#667eea;margin-bottom:0;"><i class="material-icons" style="vertical-align:middle;">grid_on</i> Quick Entry — Type Expenses (No File Needed)</h6>
                                    <button type="button" class="btn btn-sm btn-light" data-bs-toggle="modal" data-bs-target="#manageCategoriesModal">
                                        <i class="material-icons" style="font-size:16px;vertical-align:-3px;">settings</i> Manage Categories
                                    </button>
                                </div>
                                <form method="POST" action="expense-tracker-quick-entry-action.php" id="quickEntryForm">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <div class="row g-2 mb-2">
                                        <div class="col-md-4">
                                            <label class="form-label">Company Profile</label>
                                            <select name="company_id" class="form-control" required>
                                                <?php foreach ($company_profiles as $cp): ?>
                                                <option value="<?php echo htmlspecialchars((string)($cp['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>" <?php echo $filter_company == $cp['id'] ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($cp['gname']); ?>
                                                </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                    <div style="overflow-x:auto;">
                                        <table class="qe-grid" id="qeGrid" style="width:100%;border-collapse:collapse;">
                                            <thead>
                                                <tr>
                                                    <th style="width:150px;">Date</th>
                                                    <th style="width:180px;">Category</th>
                                                    <th>Particulars</th>
                                                    <th style="width:160px;">Amount (₹)</th>
                                                    <th style="width:40px;"></th>
                                                </tr>
                                            </thead>
                                            <tbody id="qeGridBody">
                                                <?php for ($qi = 0; $qi < 6; $qi++): ?>
                                                <tr>
                                                    <td><input type="date" name="date[]" class="form-control form-control-sm" max="<?php echo date('Y-m-d'); ?>" value="<?php echo date('Y-m-d'); ?>"></td>
                                                    <td>
                                                        <select name="category_id[]" class="form-control form-control-sm qe-category-select">
                                                            <option value="">— None —</option>
                                                            <?php foreach ($expense_categories as $ec): ?>
                                                            <option value="<?php echo (int)$ec['id']; ?>" data-color="<?php echo htmlspecialchars($ec['color']); ?>"><?php echo htmlspecialchars($ec['name']); ?></option>
                                                            <?php endforeach; ?>
                                                            <option value="__add__">+ Add Category</option>
                                                        </select>
                                                    </td>
                                                    <td><input type="text" name="particulars[]" class="form-control form-control-sm" placeholder="What was this expense for?" maxlength="255"></td>
                                                    <td><input type="number" name="amount[]" class="form-control form-control-sm" step="0.01" placeholder="e.g. 1500"></td>
                                                    <td class="text-center"><button type="button" class="btn btn-sm text-danger qe-remove-row" title="Remove row"><i class="material-icons" style="font-size:18px;">close</i></button></td>
                                                </tr>
                                                <?php endfor; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center mt-2">
                                        <button type="button" class="btn btn-sm btn-light" id="qeAddRow">
                                            <i class="material-icons" style="font-size:16px;vertical-align:-3px;">add</i> Add Row
                                        </button>
                                        <button type="submit" class="btn btn-success">
                                            <i class="material-icons" style="vertical-align:middle;">save</i> Save All Rows
                                        </button>
                                    </div>
                                    <small class="text-muted d-block mt-2">Type one expense per row — Date, what it was for, and the Amount — and click Save All Rows. Blank rows are ignored. Each row's own month is picked automatically, same as uploading a file; entries for the same month accumulate.</small>
                                </form>
                            </div>
                        </div>
                    </div>

                    <!-- Upload -->
                    <div class="row">
                        <div class="col-12">
                            <div class="upload-card">
                                <h6><i class="material-icons" style="vertical-align:middle;">upload_file</i> Upload Expense List (Date, Particulars, Amount)</h6>
                                <form method="POST" action="expense-tracker-upload-datewise-action.php" enctype="multipart/form-data">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <div class="row g-2 align-items-end">
                                        <div class="col-md-4">
                                            <label class="form-label">Company Profile</label>
                                            <select name="company_id" class="form-control" required>
                                                <?php foreach ($company_profiles as $cp): ?>
                                                <option value="<?php echo htmlspecialchars((string)($cp['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>" <?php echo $filter_company == $cp['id'] ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($cp['gname']); ?>
                                                </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-5">
                                            <label class="form-label">Expense File (.xlsx/.xls/.csv)</label>
                                            <input type="file" name="expense_file" class="form-control" accept=".xlsx,.xls,.csv" required>
                                        </div>
                                        <div class="col-md-3">
                                            <button type="submit" class="btn btn-success">
                                                <i class="material-icons" style="vertical-align:middle;">cloud_upload</i> Upload
                                            </button>
                                        </div>
                                    </div>
                                    <small class="text-muted d-block mt-2">No date range needed — each row's own Date column decides which month it's booked under. Expected columns: Date, Particulars (or Description/Narration), Amount. Just type your expenses into an Excel/CSV sheet with these column headers and upload it here. Rows spanning several months are automatically split into one entry per month.</small>
                                </form>
                            </div>
                        </div>
                    </div>

                    <?php if (!$is_neksomo_upload): ?>
                    <!-- Tally upload — kept as an additional option for whoever already has a Tally export; not required for the simple Excel upload above. -->
                    <div class="row">
                        <div class="col-12">
                            <div class="upload-card">
                                <h6><i class="material-icons" style="vertical-align:middle;">upload_file</i> Upload Tally Group Summary (Expenses)</h6>
                                <form method="POST" action="expense-tracker-upload-action.php" enctype="multipart/form-data">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <div class="row g-2 align-items-end">
                                        <div class="col-md-2">
                                            <label class="form-label">From Date</label>
                                            <input type="date" name="from_date" class="form-control" value="<?php echo htmlspecialchars($filter_from_date); ?>" max="<?php echo date('Y-m-d'); ?>" required>
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label">To Date</label>
                                            <input type="date" name="to_date" class="form-control" value="<?php echo htmlspecialchars($filter_to_date); ?>" max="<?php echo date('Y-m-d'); ?>" required>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label">Company Profile</label>
                                            <select name="company_id" class="form-control" required>
                                                <?php foreach ($company_profiles as $cp): ?>
                                                <option value="<?php echo htmlspecialchars((string)($cp['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>" <?php echo $filter_company == $cp['id'] ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($cp['gname']); ?>
                                                </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label">Tally Excel File (.xlsx/.xls)</label>
                                            <input type="file" name="tally_file" class="form-control" accept=".xlsx,.xls" required>
                                        </div>
                                        <div class="col-md-2">
                                            <button type="submit" class="btn btn-success">
                                                <i class="material-icons" style="vertical-align:middle;">cloud_upload</i> Upload
                                            </button>
                                        </div>
                                    </div>
                                    <small class="text-muted d-block mt-2">Export a "Group Summary" report from Tally (e.g. Indirect Expenses) as Excel and upload it here, matching whatever period the export covers (needn't be a full calendar month). Re-uploading for a period that falls in the same month adds to existing totals — it does not replace them.</small>
                                </form>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                </div>
            </div>
        </div>
    </div>
</div>

<!-- Manage Categories modal -->
<div class="modal fade" id="manageCategoriesModal" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Manage Categories</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex gap-2 mb-3 mc-add-row">
                    <input type="color" id="mcNewCategoryColor" class="form-control form-control-color" value="#667eea" title="Pick a color">
                    <input type="text" id="mcNewCategoryName" class="form-control" placeholder="New category name">
                    <button type="button" class="btn btn-primary flex-shrink-0" id="mcAddBtn">Add</button>
                </div>
                <small class="text-muted d-block mb-2">Use the arrows to reorder — this is the order shown in every Category dropdown.</small>
                <table class="table table-sm align-middle" id="mcCategoryTable">
                    <thead><tr><th style="width:36px;"></th><th>Name</th><th style="width:90px;" class="text-end">Actions</th></tr></thead>
                    <tbody id="mcCategoryBody">
                        <?php foreach ($expense_categories as $ec): ?>
                        <tr data-id="<?php echo (int)$ec['id']; ?>">
                            <td>
                                <div class="mc-move-stack">
                                    <button type="button" class="mc-move mc-move-up" title="Move up"><i class="material-icons">arrow_drop_up</i></button>
                                    <button type="button" class="mc-move mc-move-down" title="Move down"><i class="material-icons">arrow_drop_down</i></button>
                                </div>
                            </td>
                            <td class="mc-name" data-color="<?php echo htmlspecialchars($ec['color']); ?>">
                                <span class="mc-swatch" style="background:<?php echo htmlspecialchars($ec['color']); ?>;"></span><span class="mc-name-text"><?php echo htmlspecialchars($ec['name']); ?></span>
                            </td>
                            <td class="text-end">
                                <button type="button" class="btn btn-sm text-primary mc-edit" title="Rename / recolor"><i class="material-icons" style="font-size:16px;">edit</i></button>
                                <button type="button" class="btn btn-sm text-danger mc-delete" title="Delete"><i class="material-icons" style="font-size:16px;">delete</i></button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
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
function qeCategoryOptionsHtml() {
    var html = '<option value="">— None —</option>';
    var first = document.querySelector('#qeGridBody .qe-category-select');
    if (first) {
        first.querySelectorAll('option').forEach(function (opt) {
            if (opt.value !== '' && opt.value !== '__add__') {
                html += '<option value="' + opt.value + '" data-color="' + (opt.dataset.color || '') + '">' + opt.textContent + '</option>';
            }
        });
    }
    html += '<option value="__add__">+ Add Category</option>';
    return html;
}

document.getElementById('qeAddRow').addEventListener('click', function () {
    var body = document.getElementById('qeGridBody');
    var tr = document.createElement('tr');
    tr.innerHTML = '<td><input type="date" name="date[]" class="form-control form-control-sm" max="<?php echo date('Y-m-d'); ?>" value="<?php echo date('Y-m-d'); ?>"></td>'
        + '<td><select name="category_id[]" class="form-control form-control-sm qe-category-select">' + qeCategoryOptionsHtml() + '</select></td>'
        + '<td><input type="text" name="particulars[]" class="form-control form-control-sm" placeholder="What was this expense for?" maxlength="255"></td>'
        + '<td><input type="number" name="amount[]" class="form-control form-control-sm" step="0.01" placeholder="e.g. 1500"></td>'
        + '<td class="text-center"><button type="button" class="btn btn-sm text-danger qe-remove-row" title="Remove row"><i class="material-icons" style="font-size:18px;">close</i></button></td>';
    body.appendChild(tr);
});

document.getElementById('qeGridBody').addEventListener('click', function (e) {
    var btn = e.target.closest('.qe-remove-row');
    if (!btn) return;
    var body = document.getElementById('qeGridBody');
    if (body.rows.length > 1) {
        btn.closest('tr').remove();
    } else {
        btn.closest('tr').querySelectorAll('input').forEach(function (inp) { inp.value = ''; });
    }
});

function qeAddCategoryOptionEverywhere(id, name, color) {
    document.querySelectorAll('.qe-category-select').forEach(function (sel) {
        var opt = document.createElement('option');
        opt.value = String(id);
        opt.textContent = name;
        opt.dataset.color = color;
        sel.insertBefore(opt, sel.querySelector('option[value="__add__"]'));
    });
    var mcBody = document.getElementById('mcCategoryBody');
    var tr = document.createElement('tr');
    tr.setAttribute('data-id', id);
    tr.innerHTML = '<td><div class="mc-move-stack">'
        + '<button type="button" class="mc-move mc-move-up" title="Move up"><i class="material-icons">arrow_drop_up</i></button>'
        + '<button type="button" class="mc-move mc-move-down" title="Move down"><i class="material-icons">arrow_drop_down</i></button></div></td>'
        + '<td class="mc-name" data-color="' + color + '"><span class="mc-swatch" style="background:' + color + ';"></span><span class="mc-name-text">' + name.replace(/</g, '&lt;') + '</span></td>'
        + '<td class="text-end"><button type="button" class="btn btn-sm text-primary mc-edit" title="Rename / recolor"><i class="material-icons" style="font-size:16px;">edit</i></button>'
        + '<button type="button" class="btn btn-sm text-danger mc-delete" title="Delete"><i class="material-icons" style="font-size:16px;">delete</i></button></td>';
    mcBody.appendChild(tr);
}

function qeUpdateCategoryEverywhere(id, name, color) {
    document.querySelectorAll('.qe-category-select option[value="' + id + '"]').forEach(function (opt) {
        opt.textContent = name;
        opt.dataset.color = color;
    });
    var row = document.querySelector('#mcCategoryBody tr[data-id="' + id + '"]');
    if (row) {
        row.querySelector('.mc-name-text').textContent = name;
        row.querySelector('.mc-swatch').style.background = color;
        row.querySelector('.mc-name').dataset.color = color;
    }
}

function qeSendReorder() {
    var ids = Array.from(document.querySelectorAll('#mcCategoryBody tr')).map(function (tr) { return tr.getAttribute('data-id'); });
    $.post('expense-category-action.php', {
        action: 'reorder',
        ids: ids,
        csrf_token: '<?php echo htmlspecialchars((string)($_SESSION['csrf_token']), ENT_QUOTES, 'ISO-8859-1', false); ?>'
    }).fail(function () {
        alert('Error saving new order. Please try again.');
    });
}

document.addEventListener('change', function (e) {
    if (!e.target.classList || !e.target.classList.contains('qe-category-select')) return;
    if (e.target.value !== '__add__') return;
    var sel = e.target;
    var name = prompt('New category name:');
    if (!name || !name.trim()) {
        sel.value = '';
        return;
    }
    name = name.trim();
    var color = '#' + (Math.floor(Math.random() * 0xffffff)).toString(16).padStart(6, '0');
    $.post('expense-category-action.php', {
        action: 'add',
        name: name,
        color: color,
        csrf_token: '<?php echo htmlspecialchars((string)($_SESSION['csrf_token']), ENT_QUOTES, 'ISO-8859-1', false); ?>'
    }).done(function (response) {
        if (response.success) {
            qeAddCategoryOptionEverywhere(response.id, response.name, response.color);
            sel.value = String(response.id);
        } else {
            alert('Error: ' + (response.message || 'Could not add category'));
            sel.value = '';
        }
    }).fail(function () {
        alert('Error adding category. Please try again.');
        sel.value = '';
    });
});

document.getElementById('mcAddBtn').addEventListener('click', function () {
    var input = document.getElementById('mcNewCategoryName');
    var colorInput = document.getElementById('mcNewCategoryColor');
    var name = input.value.trim();
    if (!name) return;
    $.post('expense-category-action.php', {
        action: 'add',
        name: name,
        color: colorInput.value,
        csrf_token: '<?php echo htmlspecialchars((string)($_SESSION['csrf_token']), ENT_QUOTES, 'ISO-8859-1', false); ?>'
    }).done(function (response) {
        if (response.success) {
            qeAddCategoryOptionEverywhere(response.id, response.name, response.color);
            input.value = '';
            colorInput.value = '#667eea';
        } else {
            alert('Error: ' + (response.message || 'Could not add category'));
        }
    }).fail(function () {
        alert('Error adding category. Please try again.');
    });
});

document.getElementById('mcCategoryBody').addEventListener('click', function (e) {
    var tr = e.target.closest('tr');
    if (!tr) return;
    var id = tr.getAttribute('data-id');

    if (e.target.closest('.mc-move-up')) {
        var prev = tr.previousElementSibling;
        if (prev) {
            tr.parentNode.insertBefore(tr, prev);
            qeSendReorder();
        }
        return;
    }

    if (e.target.closest('.mc-move-down')) {
        var next = tr.nextElementSibling;
        if (next) {
            tr.parentNode.insertBefore(next, tr);
            qeSendReorder();
        }
        return;
    }

    if (e.target.closest('.mc-edit')) {
        var nameCell = tr.querySelector('.mc-name');
        var nameTextEl = tr.querySelector('.mc-name-text');
        var newName = prompt('Rename category:', nameTextEl.textContent);
        if (newName === null) return;
        newName = newName.trim();
        if (!newName) return;
        var currentColor = nameCell.dataset.color || '#667eea';
        var newColor = prompt('Color (hex, e.g. #ff9900):', currentColor);
        if (newColor === null) return;
        newColor = newColor.trim();
        if (!/^#[0-9a-fA-F]{6}$/.test(newColor)) newColor = currentColor;
        if (newName === nameTextEl.textContent && newColor === currentColor) return;

        $.post('expense-category-action.php', {
            action: 'rename',
            id: id,
            name: newName,
            color: newColor,
            csrf_token: '<?php echo htmlspecialchars((string)($_SESSION['csrf_token']), ENT_QUOTES, 'ISO-8859-1', false); ?>'
        }).done(function (response) {
            if (response.success) {
                qeUpdateCategoryEverywhere(id, response.name, response.color);
            } else {
                alert('Error: ' + (response.message || 'Could not rename category'));
            }
        }).fail(function () {
            alert('Error renaming category. Please try again.');
        });
    }

    if (e.target.closest('.mc-delete')) {
        if (!confirm('Delete this category? Existing entries using it will keep their amounts but lose the category label.')) return;
        $.post('expense-category-action.php', {
            action: 'delete',
            id: id,
            csrf_token: '<?php echo htmlspecialchars((string)($_SESSION['csrf_token']), ENT_QUOTES, 'ISO-8859-1', false); ?>'
        }).done(function (response) {
            if (response.success) {
                tr.remove();
                document.querySelectorAll('.qe-category-select option[value="' + id + '"]').forEach(function (opt) {
                    if (opt.selected) opt.closest('select').value = '';
                    opt.remove();
                });
            } else {
                alert('Error: ' + (response.message || 'Could not delete category'));
            }
        }).fail(function () {
            alert('Error deleting category. Please try again.');
        });
    }
});
</script>
</body>
</html>

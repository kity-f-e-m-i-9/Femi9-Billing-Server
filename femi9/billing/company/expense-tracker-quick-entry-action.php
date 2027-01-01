<?php
/**
 * Expense Tracker — Quick Entry (type rows directly, like a small Excel sheet)
 *
 * Same destination as the Date/Particulars/Amount file upload
 * (expense-tracker-upload-datewise-action.php): one expense_imports batch per
 * calendar month found among the typed rows, with per-row dates preserved in
 * expense_import_items so day-accurate report ranges (mis-report.php) keep
 * working exactly like an uploaded file would. This just skips the file
 * entirely — rows come straight from a POSTed table instead of a parsed
 * spreadsheet.
 */
session_name('femi9_company_sess');
session_start();

include("checksession.php"); require_once("include/PermissionCheck.php"); requirePermission('report');
include("config.php");
require_once("include/GodownAccess.php");

function redirect_back_qe($params) {
    $query = http_build_query(array_merge([
        'company_id' => $_POST['company_id'] ?? '',
    ], $params));
    header("Location: manage-expense.php?$query");
    exit;
}

if (empty($_SESSION['LOGIN_USER_ID'])) {
    redirect_back_qe(['err' => 'Please login first']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect_back_qe(['err' => 'Invalid request method']);
}

if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== ($_SESSION['csrf_token'] ?? '')) {
    redirect_back_qe(['err' => 'Security validation failed']);
}

$company_id = (int)($_POST['company_id'] ?? 0);
if ($company_id <= 0 || !is_godown_allowed($db_conn, $company_id)) {
    redirect_back_qe(['err' => 'Invalid or unauthorized company profile']);
}

$dates       = $_POST['date'] ?? [];
$categoryIds = $_POST['category_id'] ?? [];
$particulars = $_POST['particulars'] ?? [];
$amounts     = $_POST['amount'] ?? [];
$rowCount    = max(count($dates), count($particulars), count($amounts));

$transactions = [];
$skipped = 0;
for ($i = 0; $i < $rowCount; $i++) {
    $rawDate = trim((string)($dates[$i] ?? ''));
    $rawDesc = trim((string)($particulars[$i] ?? ''));
    $rawAmt  = trim((string)($amounts[$i] ?? ''));
    $rawCat  = trim((string)($categoryIds[$i] ?? ''));

    if ($rawDate === '' && $rawDesc === '' && $rawAmt === '') {
        continue; // fully blank row — not a mistake, just an unused grid row
    }

    // Grid's <input type="date"> always posts ISO Y-m-d, no ambiguity to
    // resolve (unlike a pasted/typed spreadsheet cell).
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate)) {
        $skipped++;
        continue;
    }
    if ($rawAmt === '' || !is_numeric($rawAmt) || (float)$rawAmt == 0.0) {
        $skipped++;
        continue;
    }

    $amount = (float)$rawAmt;
    $transactions[] = [
        'date' => $rawDate,
        'category_id' => ($rawCat !== '' && ctype_digit($rawCat)) ? (int)$rawCat : null,
        'particulars' => $rawDesc !== '' ? $rawDesc : 'Expense',
        'debit' => $amount > 0 ? $amount : 0.0,
        'credit' => $amount < 0 ? -$amount : 0.0,
        'net_amount' => $amount,
    ];
}

if (empty($transactions)) {
    redirect_back_qe(['err' => 'No valid rows — each row needs a Date and a non-zero Amount.']);
}

// Group by month — one expense_imports batch per month found, same as the
// file-upload action, so re-running Quick Entry for the same month
// accumulates into that month's existing total instead of replacing it.
$by_month = [];
foreach ($transactions as $t) {
    $month_key = substr($t['date'], 0, 7);
    $by_month[$month_key][] = $t;
}

mysqli_begin_transaction($db_conn);
try {
    $uploaded_by = $_SESSION['LOGIN_USER'] ?? '';
    $overall_from = null;
    $overall_to = null;

    $batch_stmt = $db_conn->prepare("
        INSERT INTO expense_imports
            (company_id, expense_month, period_from, period_to, source_filename, group_name, period_label, total_debit, total_credit, net_amount, uploaded_by)
        VALUES (?, ?, ?, ?, 'Quick Entry', NULL, NULL, ?, ?, ?, ?)
    ");
    $item_stmt = $db_conn->prepare("
        INSERT INTO expense_import_items (import_id, date, category_id, particulars, debit, credit, net_amount)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");

    foreach ($by_month as $month_key => $items) {
        $itemDates = array_column($items, 'date');
        $period_from = min($itemDates);
        $period_to   = max($itemDates);
        $expense_month = $month_key . '-01';

        $total_debit  = array_sum(array_column($items, 'debit'));
        $total_credit = array_sum(array_column($items, 'credit'));
        $net_amount   = $total_debit - $total_credit;

        $batch_stmt->bind_param(
            "isssddds",
            $company_id, $expense_month, $period_from, $period_to,
            $total_debit, $total_credit, $net_amount, $uploaded_by
        );
        $batch_stmt->execute();
        $import_id = $batch_stmt->insert_id;

        foreach ($items as $item) {
            $item_stmt->bind_param(
                "isisddd",
                $import_id, $item['date'], $item['category_id'], $item['particulars'], $item['debit'], $item['credit'], $item['net_amount']
            );
            $item_stmt->execute();
        }

        if ($overall_from === null || $period_from < $overall_from) $overall_from = $period_from;
        if ($overall_to === null || $period_to > $overall_to) $overall_to = $period_to;
    }
    $batch_stmt->close();
    $item_stmt->close();

    mysqli_commit($db_conn);
} catch (Exception $e) {
    mysqli_rollback($db_conn);
    error_log("Expense tracker (quick entry) save error: " . $e->getMessage());
    redirect_back_qe(['err' => 'Failed to save expense data: ' . $e->getMessage()]);
}

$month_count = count($by_month);
$msg = count($transactions) . " expense entries across {$month_count} month" . ($month_count > 1 ? 's' : '') . " saved successfully";
if ($skipped > 0) {
    $msg .= " ({$skipped} row" . ($skipped > 1 ? 's' : '') . " skipped — missing date or amount)";
}

redirect_back_qe([
    'msg' => $msg,
    'from_date' => $overall_from,
    'to_date' => $overall_to,
]);

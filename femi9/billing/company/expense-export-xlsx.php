<?php
// Excel export of expense_import_items for a company, date range and
// (optionally) a single category — built for expense-tracker.php's
// "Download Excel" card. Same day-accurate date-matching convention as
// mis-report.php's Expense KPI: a row's own date is matched against the
// exact From/To range when present; undated rows (Tally Group Summary
// upload, no per-row date) fall back to the coarser expense_month bucket
// so nothing uploaded silently drops out.
declare(strict_types=1);
ini_set('display_errors', '1');
error_reporting(E_ALL);
set_time_limit(300);
ini_set('memory_limit', '512M');

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

require_once("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('report');
require_once("config.php");
require_once("include/GodownAccess.php");

$autoloadPath = '../../vendor/autoload.php';
if (!file_exists($autoloadPath)) { die("Composer autoload not found: " . $autoloadPath); }
require_once $autoloadPath;

$company_id = (int)($_GET['company_id'] ?? 0);
if ($company_id <= 0 || !is_godown_allowed($db_conn, $company_id)) {
    die("Invalid or unauthorized company profile");
}

$from = trim($_GET['from_date'] ?? '') ?: date('Y-m-01');
$to   = trim($_GET['to_date']   ?? '') ?: date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $from = date('Y-m-01'); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   { $to   = date('Y-m-d'); }
if (strtotime($from) > strtotime($to)) { [$from, $to] = [$to, $from]; }

$category_filter = trim((string)($_GET['category_id'] ?? ''));
$category_label  = 'All Categories';
$cat_sql = '';
if ($category_filter === 'none') {
    $cat_sql = ' AND ii.category_id IS NULL';
    $category_label = 'No Category';
} elseif ($category_filter !== '' && ctype_digit($category_filter)) {
    $cat_id = (int)$category_filter;
    $cat_sql = ' AND ii.category_id = ' . $cat_id;
    $catRow = $db_conn->query("SELECT name FROM expense_categories WHERE id = {$cat_id}")->fetch_assoc();
    if ($catRow) { $category_label = $catRow['name']; }
}

$company_row = $db_conn->query("SELECT gname FROM company_godown WHERE id = {$company_id}")->fetch_assoc();
$company_name = $company_row['gname'] ?? '';

$stmt = $db_conn->prepare("
    SELECT COALESCE(ii.date, ei.expense_month) AS display_date,
           ec.name AS category_name,
           ii.particulars, ii.debit, ii.credit, ii.net_amount
    FROM expense_import_items ii
    JOIN expense_imports ei ON ei.id = ii.import_id
    LEFT JOIN expense_categories ec ON ec.id = ii.category_id
    WHERE ei.company_id = ?
      AND (
            (ii.date IS NOT NULL AND ii.date BETWEEN ? AND ?)
         OR (ii.date IS NULL AND ei.expense_month BETWEEN DATE_FORMAT(?, '%Y-%m-01') AND DATE_FORMAT(?, '%Y-%m-01'))
      )
      {$cat_sql}
    ORDER BY display_date ASC, ii.id ASC
");
$stmt->bind_param("issss", $company_id, $from, $to, $from, $to);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Expenses');

$title = 'Expenses — ' . $company_name . ' — ' . $category_label . ' (' . date('d-M-Y', strtotime($from)) . ' to ' . date('d-M-Y', strtotime($to)) . ')';
$sheet->mergeCells('A1:F1');
$sheet->setCellValue('A1', $title);
$sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
$sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

$headers = ['S.No', 'Date', 'Category', 'Particulars', 'Debit', 'Credit'];
$col = 'A';
foreach ($headers as $h) {
    $sheet->setCellValue($col . '2', $h);
    $col++;
}
$sheet->getStyle('A2:F2')->getFont()->setBold(true);
$sheet->getStyle('A2:F2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E2F3');
$sheet->getStyle('A2:F2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);

$r = 3;
$sno = 1;
$totalDebit = 0.0;
$totalCredit = 0.0;
foreach ($rows as $row) {
    $sheet->setCellValue("A$r", $sno);
    $sheet->setCellValue("B$r", date('d-M-Y', strtotime($row['display_date'])));
    $sheet->setCellValue("C$r", $row['category_name'] ?? '—');
    $sheet->setCellValue("D$r", $row['particulars']);
    $sheet->setCellValue("E$r", (float)$row['debit']);
    $sheet->setCellValue("F$r", (float)$row['credit']);
    $totalDebit  += (float)$row['debit'];
    $totalCredit += (float)$row['credit'];
    $sno++;
    $r++;
}
$lastDataRow = $r - 1;

$sheet->setCellValue("D$r", 'Total');
$sheet->getStyle("D$r")->getFont()->setBold(true);
$sheet->setCellValue("E$r", $totalDebit);
$sheet->setCellValue("F$r", $totalCredit);
$sheet->getStyle("E$r:F$r")->getFont()->setBold(true);
$sheet->getStyle("E$r:F$r")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('92D050');

$sheet->getColumnDimension('A')->setWidth(8);
$sheet->getColumnDimension('B')->setWidth(14);
$sheet->getColumnDimension('C')->setWidth(20);
$sheet->getColumnDimension('D')->setWidth(40);
$sheet->getColumnDimension('E')->setWidth(16);
$sheet->getColumnDimension('F')->setWidth(16);

$sheet->getStyle("E3:F$r")->getNumberFormat()->setFormatCode('#,##0.00');
$sheet->getStyle("A2:F$r")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
$sheet->freezePane('A3');
if ($lastDataRow >= 3) {
    $sheet->setAutoFilter('A2:F' . $lastDataRow);
}

if (empty($rows)) {
    $sheet->setCellValue('A3', 'No expense entries found for this date range / category.');
}

$filename = 'Expenses_' . preg_replace('/[^A-Za-z0-9]+/', '_', $company_name) . '_' . date('Ymd', strtotime($from)) . '_to_' . date('Ymd', strtotime($to)) . '.xlsx';
if (ob_get_length()) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');

$writer = new XlsxWriter($spreadsheet);
$writer->setPreCalculateFormulas(false);
$writer->save('php://output');
exit;

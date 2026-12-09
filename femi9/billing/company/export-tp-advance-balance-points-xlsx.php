<?php
// Excel export: TP-wise Advance Paid vs TP Invoice Value vs Balance, with a
// Points column showing the GBC Sales Points the Balance value itself would
// earn (balance / 100 — same "Sales Points" formula used everywhere else in
// the GBC program). User-requested, 2026-12-09, data up to 30-11-2026.
// Total Advance Paid = SUM(tp_advance_payments.amount), deleted_at IS NULL.
// TP Invoice Value   = SUM(tp_invoices.total_amount).
// Total Balance Value = SUM(tp_advance_payments.balance_amount) — the TP's
//   own remaining/unused advance wallet balance, same figure
//   manage-tp-advance-payments.php's "Total Balance" card shows (NOT a plain
//   Paid-minus-Invoice subtraction — a different, unrelated number; same
//   convention already established in export-tp-paid-vs-billed-by-zone.php).
// Napkin Balance / Diaper Balance = the same balance_amount sum, split by
// tp_advance_payments.product_type ('napkin'/'diaper') — 2026-12-09,
// user-requested — the two always add up to Total Balance Value exactly.
// Date range defaults to all-time through 30-Nov-2026, overridable via
// ?from=YYYY-MM-DD&to=YYYY-MM-DD.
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
require_once("include/PermissionCheck.php"); requirePermission('ms');
require_once("config.php");

$autoloadPath = '../../vendor/autoload.php';
if (!file_exists($autoloadPath)) { die("Composer autoload not found: " . $autoloadPath); }
require_once $autoloadPath;

$from = trim($_GET['from'] ?? '') ?: '2000-01-01';
$to   = trim($_GET['to']   ?? '') ?: '2026-11-30';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $from = '2000-01-01'; }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   { $to   = '2026-11-30'; }

$tps = $db_conn->query("
    SELECT id, tp_id AS tp_code, name, mobile
    FROM territory_partners
    WHERE deleted_at IS NULL
    ORDER BY name
")->fetch_all(MYSQLI_ASSOC);

$rows = [];
foreach ($tps as $tp) {
    $tpId = (int)$tp['id'];

    $paidRow = $db_conn->query("
        SELECT COALESCE(SUM(amount), 0) AS amt
        FROM tp_advance_payments
        WHERE territory_partner_id = $tpId AND deleted_at IS NULL
          AND payment_date BETWEEN '$from' AND '$to'
    ")->fetch_assoc();
    $paid = (float)$paidRow['amt'];

    $billedRow = $db_conn->query("
        SELECT COALESCE(SUM(total_amount), 0) AS amt
        FROM tp_invoices
        WHERE territory_partner_id = $tpId
          AND invoice_date BETWEEN '$from' AND '$to'
    ")->fetch_assoc();
    $billed = (float)$billedRow['amt'];

    $balanceRow = $db_conn->query("
        SELECT COALESCE(SUM(balance_amount), 0) AS amt
        FROM tp_advance_payments
        WHERE territory_partner_id = $tpId AND deleted_at IS NULL
          AND payment_date BETWEEN '$from' AND '$to'
    ")->fetch_assoc();
    $balance = (float)$balanceRow['amt'];

    $napkinBalanceRow = $db_conn->query("
        SELECT COALESCE(SUM(balance_amount), 0) AS amt
        FROM tp_advance_payments
        WHERE territory_partner_id = $tpId AND deleted_at IS NULL
          AND product_type = 'napkin'
          AND payment_date BETWEEN '$from' AND '$to'
    ")->fetch_assoc();
    $napkinBalance = (float)$napkinBalanceRow['amt'];

    $diaperBalanceRow = $db_conn->query("
        SELECT COALESCE(SUM(balance_amount), 0) AS amt
        FROM tp_advance_payments
        WHERE territory_partner_id = $tpId AND deleted_at IS NULL
          AND product_type = 'diaper'
          AND payment_date BETWEEN '$from' AND '$to'
    ")->fetch_assoc();
    $diaperBalance = (float)$diaperBalanceRow['amt'];

    // Skip a TP with zero activity in this span entirely — avoids a workbook
    // full of blank 0.00/0.00/0.00/0.00 rows for TPs who never paid advance.
    if ($paid == 0.0 && $billed == 0.0 && $balance == 0.0) { continue; }

    $points = $balance / 100.0;

    $rows[] = [
        'tp_code'       => $tp['tp_code'] ?? ('TP #' . $tpId),
        'name'          => $tp['name'] ?? ('TP #' . $tpId),
        'mobile'        => $tp['mobile'] ?? '',
        'paid'          => $paid,
        'billed'        => $billed,
        'napkinBalance' => $napkinBalance,
        'diaperBalance' => $diaperBalance,
        'balance'       => $balance,
        'points'        => $points,
    ];
}

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('TP Advance vs Balance Points');

$title = 'TP Advance Paid vs Invoice Value vs Balance (' . date('d-M-Y', strtotime($from)) . ' to ' . date('d-M-Y', strtotime($to)) . ')';
$sheet->mergeCells('A1:J1');
$sheet->setCellValue('A1', $title);
$sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
$sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

$headers = ['S.No', 'TP ID', 'TP Name', 'TP Number', 'Total Advance Amount Paid', 'TP Invoice Value', 'Napkin Balance', 'Diaper Balance', 'Total Balance Value', 'Balance Value Points'];
$col = 'A';
foreach ($headers as $h) {
    $sheet->setCellValue($col . '2', $h);
    $col++;
}
$sheet->getStyle('A2:J2')->getFont()->setBold(true);
$sheet->getStyle('A2:J2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E2F3');
$sheet->getStyle('A2:J2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);

$r = 3;
$sno = 1;
$totalPaid = 0.0; $totalBilled = 0.0; $totalNapkinBalance = 0.0; $totalDiaperBalance = 0.0; $totalBalance = 0.0; $totalPoints = 0.0;
foreach ($rows as $row) {
    $sheet->setCellValue("A$r", $sno);
    $sheet->setCellValue("B$r", $row['tp_code']);
    $sheet->setCellValue("C$r", $row['name']);
    $sheet->setCellValue("D$r", $row['mobile']);
    $sheet->setCellValue("E$r", $row['paid']);
    $sheet->setCellValue("F$r", $row['billed']);
    $sheet->setCellValue("G$r", $row['napkinBalance']);
    $sheet->setCellValue("H$r", $row['diaperBalance']);
    $sheet->setCellValue("I$r", $row['balance']);
    $sheet->setCellValue("J$r", $row['points']);
    $totalPaid          += $row['paid'];
    $totalBilled        += $row['billed'];
    $totalNapkinBalance += $row['napkinBalance'];
    $totalDiaperBalance += $row['diaperBalance'];
    $totalBalance       += $row['balance'];
    $totalPoints        += $row['points'];
    $sno++;
    $r++;
}
$lastDataRow = $r - 1;

$sheet->setCellValue("C$r", 'Total');
$sheet->getStyle("C$r")->getFont()->setBold(true);
$sheet->setCellValue("E$r", $totalPaid);
$sheet->setCellValue("F$r", $totalBilled);
$sheet->setCellValue("G$r", $totalNapkinBalance);
$sheet->setCellValue("H$r", $totalDiaperBalance);
$sheet->setCellValue("I$r", $totalBalance);
$sheet->setCellValue("J$r", $totalPoints);
$sheet->getStyle("E$r:J$r")->getFont()->setBold(true);
$sheet->getStyle("E$r:J$r")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('92D050');

$sheet->getColumnDimension('A')->setWidth(8);
$sheet->getColumnDimension('B')->setWidth(14);
$sheet->getColumnDimension('C')->setWidth(28);
$sheet->getColumnDimension('D')->setWidth(16);
foreach (['E', 'F', 'G', 'H', 'I', 'J'] as $c) { $sheet->getColumnDimension($c)->setWidth(20); }

$sheet->getStyle("E3:J$r")->getNumberFormat()->setFormatCode('#,##0.00');
$sheet->getStyle("A2:J$r")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
$sheet->freezePane('A3');
$sheet->setAutoFilter('A2:J' . $lastDataRow);

if (empty($rows)) {
    $sheet->setCellValue('A3', 'No Territory Partners with any Advance/Invoice activity found for this date range.');
}

$filename = 'TP_Advance_vs_Balance_Points_' . date('Y-m-d') . '.xlsx';
if (ob_get_length()) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');

$writer = new XlsxWriter($spreadsheet);
$writer->setPreCalculateFormulas(false);
$writer->save('php://output');
exit;

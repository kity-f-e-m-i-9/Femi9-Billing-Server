<?php
// 10% Referral TPs report (company-only) — 2026-12-08, user-requested.
// Lists every territory_partners row with referral_percentage = 10, each
// TP's own lifetime napkin purchase value (tp_invoices, product_type='napkin'
// — same napkin-only convention tp-wallet-referral-calculator.php's
// getTpNetPurchase() uses for commission eligibility, just without a date
// range here since the user asked for the TP's overall purchase value, not
// a month-scoped one), the referring TP's own name/code, and status
// (active/inactive/deleted).
declare(strict_types=1);
ini_set('display_errors', '1');
error_reporting(E_ALL);
set_time_limit(300);
ini_set('memory_limit', '512M');

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

require_once("checksession.php");
require_once("config.php");

$autoloadPath = '../../vendor/autoload.php';
if (!file_exists($autoloadPath)) { die("Composer autoload not found: " . $autoloadPath); }
require_once $autoloadPath;
require_once __DIR__ . '/../shared/SafeSpreadsheetBinder.php';
\PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new FemiSafeValueBinder());

$tps = [];
$res = $db_conn->query("
    SELECT id, tp_id, name, mobile, referral_id, is_active, deleted_at
    FROM territory_partners
    WHERE referral_percentage = 10
    ORDER BY name ASC
");
while ($r = $res->fetch_assoc()) { $tps[] = $r; }

// Referrer TP name/code lookup, batched (referral_id stores the referrer's
// own tp_id display code — same convention territory-partner-action.php
// writes it with).
$referrerIds = array_values(array_unique(array_filter(array_column($tps, 'referral_id'))));
$referrerMap = [];
if (!empty($referrerIds)) {
    $placeholders = implode(',', array_fill(0, count($referrerIds), '?'));
    $types = str_repeat('s', count($referrerIds));
    $stmt = $db_conn->prepare("SELECT tp_id, name FROM territory_partners WHERE tp_id IN ($placeholders)");
    $stmt->bind_param($types, ...$referrerIds);
    $stmt->execute();
    $rr = $stmt->get_result();
    while ($row = $rr->fetch_assoc()) { $referrerMap[$row['tp_id']] = $row['name']; }
    $stmt->close();
}

// Lifetime napkin purchase value per TP (internal id), batched in one query.
$napkinPurchaseMap = [];
$allInternalIds = array_column($tps, 'id');
if (!empty($allInternalIds)) {
    $placeholders = implode(',', array_fill(0, count($allInternalIds), '?'));
    $types = str_repeat('i', count($allInternalIds));
    $stmt = $db_conn->prepare("
        SELECT territory_partner_id, COALESCE(SUM(total_amount), 0) AS total
        FROM tp_invoices
        WHERE territory_partner_id IN ($placeholders) AND product_type = 'napkin'
        GROUP BY territory_partner_id
    ");
    $stmt->bind_param($types, ...$allInternalIds);
    $stmt->execute();
    $pr = $stmt->get_result();
    while ($row = $pr->fetch_assoc()) { $napkinPurchaseMap[(int)$row['territory_partner_id']] = (float)$row['total']; }
    $stmt->close();
}

$rows = [];
foreach ($tps as $tp) {
    $status = $tp['deleted_at'] !== null ? 'Deleted' : ((int)$tp['is_active'] === 1 ? 'Active' : 'Inactive');
    $referrerName = $referrerMap[$tp['referral_id']] ?? '';
    $napkinPurchase = $napkinPurchaseMap[(int)$tp['id']] ?? 0.0;
    $rows[] = [
        $tp['name'],
        $tp['tp_id'],
        round($napkinPurchase, 2),
        $referrerName,
        $tp['referral_id'],
        $status,
    ];
}

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('10% Referral TPs');

$headers = ['TP Name', 'TP ID', 'Napkin Purchase Value', 'Referred By (TP Name)', 'Referred By (TP ID)', 'Status'];
foreach ($headers as $i => $label) {
    $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
    $sheet->setCellValue("{$col}1", $label);
}
$lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers));
$sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
    'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF2563EB']],
    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'wrapText' => true],
]);
$sheet->getRowDimension(1)->setRowHeight(26);

$r = 2;
foreach ($rows as $row) {
    foreach ($row as $i => $val) {
        $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
        $sheet->setCellValue("{$col}{$r}", $val);
    }
    $sheet->getStyle("C{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
    $r++;
}
$lastRow = $r - 1;
if ($lastRow >= 1) { $sheet->setAutoFilter("A1:{$lastCol}{$lastRow}"); }
$sheet->freezePane('A2');
foreach (range('A', $lastCol) as $col) { $sheet->getColumnDimension($col)->setWidth(24); }

while (ob_get_level() > 0) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="referral-10pct-tps-' . date('Y-m-d') . '.xlsx"');
header('Cache-Control: max-age=0');
$writer = new XlsxWriter($spreadsheet);
$writer->save('php://output');
exit;

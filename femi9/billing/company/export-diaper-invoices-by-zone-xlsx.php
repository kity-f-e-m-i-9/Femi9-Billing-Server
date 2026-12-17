<?php
// Excel export: Diaper-only Shop Invoice amount per Territory Partner, one
// sheet per Zone (partner_zones), plus a final "Total" sheet combining every
// zone into one flat list — user-requested ad-hoc report, 2026-12-15.
// Diaper Invoice Amount = SUM(user_invoice_items.total) for this TP's own
// shop invoices (ui.from_user_type='territory_partner', ui.to_user_type='shop')
// whose product is category='diaper', in the date range — same definition
// marketing/dashboard.php's own "diaper_total" per-invoice figure already
// uses (real Diaper line items only, never "total minus napkin", so a
// Courier Charge or other non-product line never leaks into this number).
// Date range defaults to November 2026 (01-Nov-2026 to 30-Nov-2026), per the
// user's own ask; overridable via ?from=YYYY-MM-DD&to=YYYY-MM-DD.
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
require_once __DIR__ . '/include/PartnerZones.php';

$autoloadPath = '../../vendor/autoload.php';
if (!file_exists($autoloadPath)) { die("Composer autoload not found: " . $autoloadPath); }
require_once $autoloadPath;

$from = trim($_GET['from'] ?? '') ?: '2026-11-01';
$to   = trim($_GET['to']   ?? '') ?: '2026-11-30';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $from = '2026-11-01'; }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   { $to   = '2026-11-30'; }

ensurePartnerZonesTables($db_conn);
$zones = getAllZonesWithCounts($db_conn);

function fetchDiaperRowForExport(mysqli $db_conn, int $tpId, string $from, string $to): ?array {
    $tp = $db_conn->query("SELECT name, mobile, tp_id, COALESCE(NULLIF(assigned_district,''), branch_district) AS district FROM territory_partners WHERE id = $tpId")->fetch_assoc();
    if (!$tp) { return null; }

    $row = $db_conn->query("
        SELECT COUNT(DISTINCT ui.inv_id) AS cnt, COALESCE(SUM(uii.total), 0) AS amt
        FROM user_invoice ui
        JOIN user_invoice_items uii ON uii.inv_id = ui.inv_id
        JOIN products p ON p.id = uii.pr_id AND p.category = 'diaper'
        WHERE ui.from_user_type = 'territory_partner' AND ui.to_user_type = 'shop'
          AND ui.from_user_id = $tpId
          AND ui.`date` BETWEEN '$from' AND '$to'
    ")->fetch_assoc();

    $count  = (int)($row['cnt'] ?? 0);
    $amount = (float)($row['amt'] ?? 0);
    if ($count === 0 && $amount <= 0) { return null; } // skip TPs with zero Diaper activity this range

    return [
        'name'     => $tp['name'] ?: ('TP #' . $tpId),
        'code'     => $tp['tp_id'] ?? '',
        'mobile'   => $tp['mobile'] ?? '',
        'district' => $tp['district'] ?? '',
        'count'    => $count,
        'amount'   => $amount,
    ];
}

function writeDiaperSheet(Spreadsheet $spreadsheet, string $title, array $rows, int $sheetIdx, bool $withZoneColumn, string $amountHeaderLabel): void {
    $sheet = $spreadsheet->createSheet($sheetIdx);
    $safeName = substr(preg_replace('/[\[\]\*\/\\\\\?\:]/', '', $title), 0, 31) ?: ('Sheet' . $sheetIdx);
    $sheet->setTitle($safeName);

    $lastCol = $withZoneColumn ? 'H' : 'G';
    $sheet->mergeCells("A1:{$lastCol}1");
    $sheet->setCellValue('A1', $title);
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
    $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

    $headers = ['S.No', 'TP Name', 'TP Code', 'Mobile', 'District'];
    if ($withZoneColumn) { $headers[] = 'Zone'; }
    $headers[] = 'Diaper Invoice Count';
    $headers[] = $amountHeaderLabel;

    $col = 'A';
    foreach ($headers as $h) {
        $sheet->setCellValue($col . '2', $h);
        $col++;
    }
    $sheet->getStyle("A2:{$lastCol}2")->getFont()->setBold(true);
    $sheet->getStyle("A2:{$lastCol}2")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E2F3');
    $sheet->getStyle("A2:{$lastCol}2")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);

    $r = 3;
    $lastDataRow = $r - 1;
    $totalCount = 0; $totalAmount = 0.0;
    $sno = 1;
    foreach ($rows as $row) {
        $c = 'A';
        $sheet->setCellValue($c++ . $r, $sno++);
        $sheet->setCellValue($c++ . $r, $row['name']);
        $sheet->setCellValue($c++ . $r, $row['code']);
        $sheet->setCellValue($c++ . $r, $row['mobile']);
        $sheet->setCellValue($c++ . $r, $row['district']);
        if ($withZoneColumn) { $sheet->setCellValue($c++ . $r, $row['zone']); }
        $sheet->setCellValue($c++ . $r, $row['count']);
        $sheet->setCellValue($c . $r, $row['amount']);
        $totalCount  += $row['count'];
        $totalAmount += $row['amount'];
        $lastDataRow = $r;
        $r++;
    }

    $totalLabelCol = $withZoneColumn ? 'E' : 'D';
    $countCol = $withZoneColumn ? 'G' : 'F';
    $amountCol = $withZoneColumn ? 'H' : 'G';
    $sheet->setCellValue("{$totalLabelCol}{$r}", 'Total');
    $sheet->getStyle("{$totalLabelCol}{$r}")->getFont()->setBold(true);
    $sheet->setCellValue("{$countCol}{$r}", $totalCount);
    $sheet->setCellValue("{$amountCol}{$r}", $totalAmount);
    $sheet->getStyle("{$countCol}{$r}:{$amountCol}{$r}")->getFont()->setBold(true);
    $sheet->getStyle("{$countCol}{$r}:{$amountCol}{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('92D050');

    foreach (range('A', $lastCol) as $c) { $sheet->getColumnDimension($c)->setWidth(20); }
    $sheet->getColumnDimension('B')->setWidth(28);
    $sheet->getStyle("{$amountCol}3:{$amountCol}{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
    $sheet->getStyle("A2:{$lastCol}{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $sheet->freezePane('A3');

    // Filter dropdowns on every header column (District, and Zone too on the
    // combined Total sheet) — scoped to just the real TP rows, not the Total
    // row below. 2026-12-15, user-requested.
    $sheet->setAutoFilter("A2:{$lastCol}{$lastDataRow}");
}

$amountHeaderLabel = 'Diaper Invoice Amount (' . date('d-M-Y', strtotime($from)) . ' to ' . date('d-M-Y', strtotime($to)) . ')';

$spreadsheet = new Spreadsheet();
$spreadsheet->removeSheetByIndex(0);

$seenTpIds = [];
$allRowsFlat = []; // for the combined "Total" sheet, with each row's own zone name attached
$sheetIdx = 0;
foreach ($zones as $z) {
    $zoneId = (int)$z['id'];
    $tpIds = getZoneTpIds($db_conn, $zoneId, false);
    if (empty($tpIds)) { continue; }
    $rows = [];
    foreach ($tpIds as $tpId) {
        $seenTpIds[(int)$tpId] = true;
        $row = fetchDiaperRowForExport($db_conn, (int)$tpId, $from, $to);
        if ($row === null) { continue; }
        $rows[] = $row;
        $flatRow = $row;
        $flatRow['zone'] = $z['name'];
        $allRowsFlat[] = $flatRow;
    }
    if (empty($rows)) { continue; } // skip a zone with zero Diaper activity this range, same as its TPs above
    usort($rows, fn($a, $b) => strcmp($a['name'], $b['name']));
    writeDiaperSheet($spreadsheet, $z['name'], $rows, $sheetIdx, false, $amountHeaderLabel);
    $sheetIdx++;
}

// Active TPs not covered by any zone — own sheet, so nobody is silently dropped.
$allActive = $db_conn->query("SELECT id FROM territory_partners WHERE is_active = 1 AND deleted_at IS NULL")->fetch_all(MYSQLI_ASSOC);
$unmapped = [];
foreach ($allActive as $r) {
    $id = (int)$r['id'];
    if (isset($seenTpIds[$id])) { continue; }
    $row = fetchDiaperRowForExport($db_conn, $id, $from, $to);
    if ($row === null) { continue; }
    $unmapped[] = $row;
    $flatRow = $row;
    $flatRow['zone'] = 'No Zone Assigned';
    $allRowsFlat[] = $flatRow;
}
if (!empty($unmapped)) {
    usort($unmapped, fn($a, $b) => strcmp($a['name'], $b['name']));
    writeDiaperSheet($spreadsheet, 'No Zone Assigned', $unmapped, $sheetIdx, false, $amountHeaderLabel);
    $sheetIdx++;
}

// Combined "Total" sheet — every TP from every zone (and unassigned) in one
// flat list, with its own Zone column, so the Diaper picture for the whole
// company is visible without flipping between sheets. 2026-12-15,
// user-requested ("innoru sheet la total ah ellamey podu" — put everything's
// total in another sheet).
usort($allRowsFlat, function ($a, $b) {
    $z = strcmp($a['zone'], $b['zone']);
    return $z !== 0 ? $z : strcmp($a['name'], $b['name']);
});
writeDiaperSheet($spreadsheet, 'Total', $allRowsFlat, $sheetIdx, true, $amountHeaderLabel);
$sheetIdx++;

if ($sheetIdx === 0) {
    // Nothing to show — still produce a valid, openable workbook rather than
    // a broken/empty file.
    $spreadsheet->createSheet(0)->setCellValue('A1', 'No Diaper invoices found in this date range.');
}

$spreadsheet->setActiveSheetIndex(0);

$filename = 'Diaper_Invoices_by_Zone_' . date('Y-m-d') . '.xlsx';
if (ob_get_length()) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');

$writer = new XlsxWriter($spreadsheet);
$writer->setPreCalculateFormulas(false);
$writer->save('php://output');
exit;

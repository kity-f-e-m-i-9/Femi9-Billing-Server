<?php
// Excel export for company/district-active-tp-target-report.php — user
// asked for the "Export Excel" button on the live page itself (2026-12-09;
// the report was previously screen-only with no download option at all).
// Shares its exact filtering/day-count logic with the screen page via
// shared/DistrictActiveTpTarget.php so both always agree.
declare(strict_types=1);
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
include("config.php");
ini_set('display_errors', '1');
error_reporting(E_ALL);
set_time_limit(300);
ini_set('memory_limit', '512M');

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

$autoloadPath = '../../vendor/autoload.php';
if (!file_exists($autoloadPath)) { die("Composer autoload not found: " . $autoloadPath); }
require_once $autoloadPath;
require_once __DIR__ . '/../shared/SafeSpreadsheetBinder.php';
\PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new FemiSafeValueBinder());
require_once __DIR__ . '/../shared/DistrictActiveTpTarget.php';

$from_date = datrValidateDate($_GET['from_date'] ?? null, '2026-11-01');
$to_date   = datrValidateDate($_GET['to_date'] ?? null, '2026-11-30');
if (strtotime($from_date) > strtotime($to_date)) {
    [$from_date, $to_date] = [$to_date, $from_date];
}
$period_start = $from_date . ' 00:00:00';
$period_end   = $to_date . ' 23:59:59';

$report = datrComputeReport($db_conn, $period_start, $period_end);
$byDistrict = $report['byDistrict'];
$grandTpCount = $report['grandTpCount'];
$grandTotalTarget = $report['grandTotalTarget'];

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('District Active TP Target');

$headers = ['District Name', 'TPs Active This District', 'S.No', 'TP Name', 'TP Code', 'Target Amount (This District)', 'Active Days (in range)'];
foreach ($headers as $i => $label) {
    $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
    $sheet->setCellValue("{$col}1", $label);
}
$lastCol = 'G';
$sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
    'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF2563EB']],
    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'wrapText' => true],
]);
$sheet->getRowDimension(1)->setRowHeight(26);

$r = 2;
foreach ($byDistrict as $d) {
    $districtStartRow = $r;
    $sno = 0;
    foreach ($d['tps'] as $t) {
        $sno++;
        $sheet->setCellValue("A{$r}", $d['name']);
        $sheet->setCellValue("B{$r}", count($d['tps']));
        $sheet->setCellValue("C{$r}", $sno);
        $sheet->setCellValue("D{$r}", $t['tp_name']);
        $sheet->setCellValue("E{$r}", $t['tp_code']);
        $sheet->setCellValue("F{$r}", round((float)$t['tp_district_target'], 2));
        $sheet->setCellValue("G{$r}", (int)$t['active_days']);
        $r++;
    }
    $sheet->setCellValue("D{$r}", 'District Total');
    $sheet->setCellValue("F{$r}", round($d['total_target'], 2));
    $sheet->getStyle("D{$r}:{$lastCol}{$r}")->getFont()->setBold(true);
    $sheet->getStyle("D{$r}:{$lastCol}{$r}")->applyFromArray(['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFE2E8F0']]]);
    if (count($d['tps']) > 1) {
        $sheet->mergeCells("A{$districtStartRow}:A" . ($r - 1));
        $sheet->mergeCells("B{$districtStartRow}:B" . ($r - 1));
    }
    $r++;
}

$sheet->setCellValue("A{$r}", 'GRAND TOTAL');
$sheet->setCellValue("B{$r}", $grandTpCount);
$sheet->setCellValue("F{$r}", round($grandTotalTarget, 2));
$sheet->getStyle("A{$r}:{$lastCol}{$r}")->applyFromArray([
    'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1E293B']],
]);

$lastRow = $r;
$sheet->getStyle("F2:F{$lastRow}")->getNumberFormat()->setFormatCode('#,##0.00');
if ($lastRow >= 1) { $sheet->setAutoFilter("A1:{$lastCol}1"); }
$sheet->freezePane('A2');
foreach (['A' => 22, 'B' => 14, 'C' => 8, 'D' => 28, 'E' => 12, 'F' => 24, 'G' => 20] as $col => $w) {
    $sheet->getColumnDimension($col)->setWidth($w);
}

while (ob_get_level() > 0) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="district-active-tp-target-' . $from_date . '-to-' . $to_date . '.xlsx"');
header('Cache-Control: max-age=0');
$writer = new XlsxWriter($spreadsheet);
$writer->save('php://output');
exit;

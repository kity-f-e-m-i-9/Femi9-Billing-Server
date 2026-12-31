<?php
// TP "Placeholder" Logins — user-requested (2026-12-31): a quick one-off
// list of Territory Partner logins that are NOT named after a real
// individual TP, but instead carry a "(COMPANY)" or "(<District Name>)"
// suffix in their own `name` field — i.e. a generic login the company
// itself operates (or one disambiguated/labelled by district rather than
// by the actual person), as opposed to a normal named TP. Detected purely
// by pattern on `territory_partners.name` (bracketed suffix), confirmed
// against this session's real data: 2 "(COMPANY)" + 9 "(District)" matches,
// all currently active.
declare(strict_types=1);
ini_set('display_errors', '1');
error_reporting(E_ALL);

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;

require_once("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
require_once("config.php");

$autoloadPath = '../../vendor/autoload.php';
if (!file_exists($autoloadPath)) { die("Composer autoload not found: " . $autoloadPath); }
require_once $autoloadPath;

$companyLogins = [];
$res = $db_conn->query("
    SELECT tp.id, tp.tp_id AS tp_code, tp.name, tp.mobile,
           COALESCE(NULLIF(tp.assigned_district,''), tp.branch_district) AS district,
           tp.is_active
    FROM territory_partners tp
    WHERE tp.deleted_at IS NULL
      AND (tp.name LIKE '%(COMPANY)%' OR tp.name LIKE '%( COMPANY)%' OR tp.name LIKE '%(COMPANY )%')
    ORDER BY tp.name ASC
");
while ($r = $res->fetch_assoc()) { $companyLogins[] = $r; }

$districtLogins = [];
$res2 = $db_conn->query("
    SELECT DISTINCT tp.id, tp.tp_id AS tp_code, tp.name, tp.mobile,
           COALESCE(NULLIF(tp.assigned_district,''), tp.branch_district) AS district,
           dn.name AS matched_district, tp.is_active
    FROM territory_partners tp
    JOIN partner_location_nodes dn ON dn.depth = 3 AND tp.name LIKE CONCAT('%(%', dn.name, '%)%')
    WHERE tp.deleted_at IS NULL
    ORDER BY tp.name ASC
");
while ($r = $res2->fetch_assoc()) { $districtLogins[] = $r; }

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Placeholder Logins');

$headerFill = ['type' => Fill::FILL_SOLID, 'color' => ['rgb' => '4472C4']];
$thinBorder = ['borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D1D5DB']]]];

function tplHeaderRow($sheet, int $row, string $label, array $headerFill): void {
    $sheet->setCellValue("A{$row}", $label);
    $sheet->mergeCells("A{$row}:E{$row}");
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(13);
}

function tplColumnHeaders($sheet, int $row, array $headerFill): void {
    $cols = ['TP ID', 'Name', 'Mobile', 'District', 'Active'];
    foreach ($cols as $i => $label) {
        $cell = chr(65 + $i) . $row;
        $sheet->setCellValue($cell, $label);
        $sheet->getStyle($cell)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle($cell)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('4472C4');
    }
}

$row = 1;
tplHeaderRow($sheet, $row, 'Company Login (name has "(COMPANY)" suffix) — ' . count($companyLogins) . ' TP(s)', $headerFill);
$row += 2;
tplColumnHeaders($sheet, $row, $headerFill);
$row++;
foreach ($companyLogins as $r) {
    $sheet->setCellValue("A{$row}", $r['tp_code']);
    $sheet->setCellValue("B{$row}", $r['name']);
    $sheet->setCellValue("C{$row}", $r['mobile']);
    $sheet->setCellValue("D{$row}", $r['district']);
    $sheet->setCellValue("E{$row}", $r['is_active'] == 1 ? 'Yes' : 'No');
    $sheet->getStyle("A{$row}:E{$row}")->applyFromArray($thinBorder);
    $row++;
}

$row += 2;
tplHeaderRow($sheet, $row, 'District Login (name has "(District Name)" suffix) — ' . count($districtLogins) . ' TP(s)', $headerFill);
$row += 2;
tplColumnHeaders($sheet, $row, $headerFill);
$row++;
foreach ($districtLogins as $r) {
    $sheet->setCellValue("A{$row}", $r['tp_code']);
    $sheet->setCellValue("B{$row}", $r['name']);
    $sheet->setCellValue("C{$row}", $r['mobile']);
    $sheet->setCellValue("D{$row}", $r['district']);
    $sheet->setCellValue("E{$row}", $r['is_active'] == 1 ? 'Yes' : 'No');
    $sheet->getStyle("A{$row}:E{$row}")->applyFromArray($thinBorder);
    $row++;
}

foreach (range('A', 'E') as $col) {
    $sheet->getColumnDimension($col)->setAutoSize(true);
}

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="TP_Placeholder_Logins_' . date('Y-m-d') . '.xlsx"');
header('Cache-Control: max-age=0');
$writer = new XlsxWriter($spreadsheet);
$writer->save('php://output');
exit;

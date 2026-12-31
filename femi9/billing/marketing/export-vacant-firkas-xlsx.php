<?php
// Excel export for the "Vacant Firkas" drill-down modal on marketing/dashboard.php.
// Same scope (own assigned District/Division nodes + every DM below, BFS,
// same as dashboard.php's $statsScopeIds) and the same getMsNodeVacantFirkas()
// query dashboard.php's own modal uses, so this can never silently disagree
// with what the modal shows. District column has AutoFilter so it can be
// filtered in Excel the same way the modal's own dropdown does on-screen.
// 2026-12-25, user request.
declare(strict_types=1);

ini_set('display_errors', '1');
error_reporting(E_ALL);
set_time_limit(120);
ini_set('memory_limit', '256M');

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

require_once __DIR__ . '/../shared/db-helpers.php';
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php";
requirePortalPageAccess($db_conn, "marketing", (int)$Login_user_IDvl, "dashboard", "view");
include("config.php");
require_once __DIR__ . '/include/AssignedLocations.php';
require_once __DIR__ . '/include/MsDistrictScope.php';

$autoloadPath = __DIR__ . '/../../vendor/autoload.php';
if (!file_exists($autoloadPath)) {
    die("Composer autoload not found: " . $autoloadPath);
}
require_once $autoloadPath;
require_once __DIR__ . '/../shared/SafeSpreadsheetBinder.php';
\PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new FemiSafeValueBinder());

$msId = (int)$Login_user_IDvl;

// Same scope-build as dashboard.php lines ~91-93 and ~226-256 (own target
// scope nodes + BFS down through every level for every District Manager
// below, merged and deduped) — kept minimal here since the export doesn't
// need any of dashboard.php's achieved/target card numbers, only the scope
// id list getMsNodeVacantFirkas() itself needs.
$scopeNodes    = getMsAssignedTargetScopeNodes($db_conn, $msId);
$scopeIds      = array_column($scopeNodes, 'id');
$districtNames = array_column($scopeNodes, 'name');
$districtLabel = !empty($districtNames) ? implode(', ', $districtNames) : 'No District Assigned';

$teamScopeIds = [];
$_staffRows = $db_conn->query("
    SELECT ms.id, ms.manager_id, tl.level_name
    FROM marketing_staff ms
    LEFT JOIN marketing_team_levels tl ON tl.id = ms.team_level_id
    WHERE ms.deleted_at IS NULL AND ms.account_status = 'active'
")->fetch_all(MYSQLI_ASSOC);
$_byManager = [];
foreach ($_staffRows as $row) {
    $_byManager[$row['manager_id'] ? (int)$row['manager_id'] : 0][] = $row;
}
$_queue = [$msId];
$_dmCandidates = [];
while (!empty($_queue)) {
    $_cur = array_shift($_queue);
    foreach ($_byManager[$_cur] ?? [] as $_child) {
        if (stripos($_child['level_name'] ?? '', 'District') !== false) {
            $_dmCandidates[] = $_child;
        }
        $_queue[] = (int)$_child['id'];
    }
}
foreach ($_dmCandidates as $_dm) {
    $_dmScopeIds = array_column(getMsAssignedTargetScopeNodes($db_conn, (int)$_dm['id']), 'id');
    $teamScopeIds = array_merge($teamScopeIds, $_dmScopeIds);
}
$statsScopeIds = !empty($_dmCandidates) ? array_values(array_unique(array_merge($scopeIds, $teamScopeIds))) : $scopeIds;

$vacantFirkas = getMsNodeVacantFirkas($db_conn, $statsScopeIds, $districtLabel);
// District-wise, highest target first within each district.
usort($vacantFirkas, function ($a, $b) {
    $d = strcmp($a['district_name'], $b['district_name']);
    return $d !== 0 ? $d : ((float)$b['target_amount'] <=> (float)$a['target_amount']);
});

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Vacant Firkas');

$headers = ['A' => 'District', 'B' => 'Firka', 'C' => 'Target Amount'];
$lastCol = 'C';

$sheet->mergeCells("A1:{$lastCol}1");
$sheet->setCellValue('A1', 'Vacant Firkas — ' . $districtLabel);
$sheet->getStyle('A1')->applyFromArray([
    'font' => ['bold' => true, 'size' => 12, 'color' => ['argb' => 'FFFFFFFF']],
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF667EEA']],
    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
]);
$sheet->getRowDimension(1)->setRowHeight(26);

foreach ($headers as $col => $label) {
    $sheet->setCellValue("{$col}2", $label);
}
$sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
    'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF2563EB']],
]);

$rowNum = 3;
$totalTarget = 0.0;
foreach ($vacantFirkas as $vf) {
    $sheet->setCellValue("A{$rowNum}", $vf['district_name']);
    $sheet->setCellValue("B{$rowNum}", $vf['firka_name']);
    $sheet->setCellValue("C{$rowNum}", (float)$vf['target_amount']);
    $totalTarget += (float)$vf['target_amount'];
    $rowNum++;
}
$lastDataRow = $rowNum - 1;

if ($lastDataRow >= 3) {
    $sheet->setAutoFilter("A2:{$lastCol}{$lastDataRow}");
    $sheet->getStyle("C3:C{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0');

    $sheet->setCellValue("A{$rowNum}", 'Total (' . count($vacantFirkas) . ' vacant Firka(s))');
    $sheet->mergeCells("A{$rowNum}:B{$rowNum}");
    $sheet->setCellValue("C{$rowNum}", $totalTarget);
    $sheet->getStyle("A{$rowNum}:{$lastCol}{$rowNum}")->applyFromArray([
        'font' => ['bold' => true],
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF3F4F6']],
    ]);
    $sheet->getStyle("C{$rowNum}")->getNumberFormat()->setFormatCode('#,##0');
}

$sheet->getColumnDimension('A')->setWidth(22);
$sheet->getColumnDimension('B')->setWidth(28);
$sheet->getColumnDimension('C')->setWidth(18);
$sheet->freezePane('A3');

while (ob_get_level() > 0) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="vacant-firkas-' . date('Y-m-d') . '.xlsx"');
header('Cache-Control: max-age=0');
$writer = new XlsxWriter($spreadsheet);
$writer->save('php://output');
exit;

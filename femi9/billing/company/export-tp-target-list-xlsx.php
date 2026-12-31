<?php
// Excel export: ONE row per active Territory Partner (not per Firka) —
// a TP with 5 Firkas used to repeat its name 5 times; now every Firka this
// TP holds is combined into a single cell, joined by " - ", with a new
// Firka Count column. 2026-12-28, user-requested ("tp name 5 times
// varathu... oru time than name varanum, firka column la 5 firka name
// - pottu venum, firka count nu column venum"). Target Amount is now the
// SUM across all of this TP's Firkas (same total territory-partner/
// dashboard.php's own $totalTarget computes).
ob_start();
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

@include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('territory_partner');
@include("config.php");

if (!isset($_SESSION) || !isset($db_conn)) {
    ob_end_clean();
    header('Content-Type: text/plain; charset=utf-8');
    echo "Session or database error. Please try again.";
    exit;
}

try {
    require_once __DIR__ . '/../../../vendor/autoload.php';
} catch (Exception $e) {
    ob_end_clean();
    header('Content-Type: text/plain; charset=utf-8');
    echo "Excel library not found. Please install PhpSpreadsheet.";
    exit;
}

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

function xlsx_set(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $colIndex, int $row, $value): void {
    $sheet->setCellValue(Coordinate::stringFromColumnIndex($colIndex) . $row, $value);
}

mysqli_set_charset($db_conn, 'utf8mb4');
// Default (1024) truncates GROUP_CONCAT silently for a TP with many/long
// Firka names — raised well above anything realistic here.
$db_conn->query("SET SESSION group_concat_max_len = 1000000");

// node_district: for every location node, the name of its own District
// ancestor (depth = 3) — same depth convention CustomReportDefinitions.php's
// tp_paid_vs_billed data source pins (DISTRICT layer), confirmed via
// idx_pln_depth. Every real TP assignment lives at depth = 6 (Firka).
$sql = "
    WITH RECURSIVE node_district AS (
        SELECT id, name AS district_name FROM partner_location_nodes WHERE depth = 3
        UNION ALL
        SELECT c.id, nd.district_name
        FROM partner_location_nodes c
        JOIN node_district nd ON c.parent_id = nd.id
    )
    SELECT
        tp.name          AS tp_name,
        tp.tp_id         AS tp_no,
        tp.company_name  AS tp_company_name,
        GROUP_CONCAT(DISTINCT nd.district_name ORDER BY nd.district_name SEPARATOR ' - ') AS district_names,
        GROUP_CONCAT(pln.name ORDER BY pln.name SEPARATOR ' - ') AS firka_names,
        tp.mobile        AS mobile,
        SUM(pln.target_amount) AS target_amount,
        COUNT(*)         AS firka_count
    FROM territory_partner_locations tpl
    JOIN territory_partners tp ON tp.id = tpl.territory_partner_id
    JOIN partner_location_nodes pln ON pln.id = tpl.location_id AND pln.depth = 6
    JOIN node_district nd ON nd.id = pln.id
    WHERE tp.is_active = 1 AND tp.deleted_at IS NULL
    GROUP BY tp.id
    ORDER BY tp.name
";
$result = $db_conn->query($sql);
if (!$result) {
    ob_end_clean();
    header('Content-Type: text/plain; charset=utf-8');
    echo "Query error: " . $db_conn->error;
    exit;
}
$rows = $result->fetch_all(MYSQLI_ASSOC);

try {
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('TP Target List');

    $sheet->setCellValue('A1', 'Territory Partner / Firka / Target Amount List (' . date('d-M-Y') . ')');
    $sheet->mergeCells('A1:H1');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

    $headers = ['Name', 'TP NO', 'NAME', 'DISTRCT', 'FIRKA', 'MOBILE NUMBER', 'TARGET AMOUNT', 'FIRKA COUNT'];
    $headerRow = 3;
    foreach ($headers as $i => $h) {
        xlsx_set($sheet, $i + 1, $headerRow, $h);
    }
    $lastCol = count($headers);
    $headerRange = Coordinate::stringFromColumnIndex(1) . $headerRow . ':' . Coordinate::stringFromColumnIndex($lastCol) . $headerRow;
    $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
    $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('4472C4');
    $sheet->getStyle($headerRange)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $sheet->getStyle($headerRange)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);

    $row = $headerRow + 1;
    foreach ($rows as $r) {
        xlsx_set($sheet, 1, $row, $r['tp_name']);
        xlsx_set($sheet, 2, $row, $r['tp_no']);
        xlsx_set($sheet, 3, $row, $r['tp_company_name']);
        xlsx_set($sheet, 4, $row, $r['district_names']);
        xlsx_set($sheet, 5, $row, $r['firka_names']);
        xlsx_set($sheet, 6, $row, $r['mobile']);
        xlsx_set($sheet, 7, $row, (float)$r['target_amount']);
        xlsx_set($sheet, 8, $row, (int)$r['firka_count']);
        $row++;
    }
    $lastRow = $row - 1;

    if ($lastRow >= $headerRow + 1) {
        $dataRange = Coordinate::stringFromColumnIndex(1) . ($headerRow + 1) . ':' . Coordinate::stringFromColumnIndex($lastCol) . $lastRow;
        $sheet->getStyle($dataRange)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle('G' . ($headerRow + 1) . ':G' . $lastRow)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->setAutoFilter($headerRange);
    }

    for ($ci = 1; $ci <= $lastCol; $ci++) {
        $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($ci))->setAutoSize(true);
    }

    ob_end_clean();
    $filename = 'TP_Target_List_' . date('Y-m-d') . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
} catch (Exception $e) {
    ob_end_clean();
    header('Content-Type: text/plain; charset=utf-8');
    echo "Export error: " . $e->getMessage();
    exit;
}

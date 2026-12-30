<?php
// Excel export, 3 sheets, each summed across every godown (company's own
// packaging/stock tracking is per-godown, but this report is deliberately
// a single company-wide total per item per the user's request):
//   1. Carton Boxes — carton_box_types (include/CartonBoxes.php), NOT tied
//      to a specific product (one carton type can box several products).
//   2. Covers — product_covers (include/ProductCovers.php), the per-pack
//      wrapper, one row per product.
//   3. Product Stock — the actual finished-goods packet stock (`stock`
//      table, user_type='company'), one row per product.
ob_start();
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

@include("checksession.php");
require_once("include/GodownAccess.php");
require_once("include/CartonBoxes.php");
require_once("include/ProductCovers.php");
@include("config.php");

if (!isset($_SESSION) || !isset($db_conn)) {
    ob_end_clean();
    header('Content-Type: text/plain; charset=utf-8');
    echo "Session or database error. Please try again.";
    exit;
}

// Same access scope as Manage Cartons / Manage Covers — this report is
// just those two features' own numbers rolled up, plus product stock.
$__usertype = get_login_usertype($db_conn);
if (!in_array($__usertype, ['neksomo', 'admin', 'stockviewer'], true)) {
    ob_end_clean();
    header('Location: dashboard.php');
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

function xlsx_build_sheet(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $title, array $headers, array $rows, array $numericCols = []): void {
    $sheet->setCellValue('A1', $title . ' (' . date('d-M-Y') . ') — all godowns combined');
    $lastCol = count($headers);
    $sheet->mergeCells(Coordinate::stringFromColumnIndex(1) . '1:' . Coordinate::stringFromColumnIndex($lastCol) . '1');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);

    $headerRow = 3;
    foreach ($headers as $i => $h) {
        xlsx_set($sheet, $i + 1, $headerRow, $h);
    }
    $headerRange = Coordinate::stringFromColumnIndex(1) . $headerRow . ':' . Coordinate::stringFromColumnIndex($lastCol) . $headerRow;
    $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
    $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('4472C4');
    $sheet->getStyle($headerRange)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $sheet->getStyle($headerRange)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);

    $row = $headerRow + 1;
    foreach ($rows as $r) {
        foreach ($r as $ci => $val) {
            xlsx_set($sheet, $ci + 1, $row, $val);
        }
        $row++;
    }
    $lastRow = $row - 1;

    if ($lastRow >= $headerRow + 1) {
        $dataRange = Coordinate::stringFromColumnIndex(1) . ($headerRow + 1) . ':' . Coordinate::stringFromColumnIndex($lastCol) . $lastRow;
        $sheet->getStyle($dataRange)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        foreach ($numericCols as $ci) {
            $col = Coordinate::stringFromColumnIndex($ci + 1);
            $sheet->getStyle($col . ($headerRow + 1) . ':' . $col . $lastRow)->getNumberFormat()->setFormatCode('#,##0');
        }
        $sheet->setAutoFilter($headerRange);
    }

    for ($ci = 1; $ci <= $lastCol; $ci++) {
        $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($ci))->setAutoSize(true);
    }
}

mysqli_set_charset($db_conn, 'utf8mb4');

// ── Sheet 1: Carton Boxes — summed across every godown, per carton type ────
$cartonRows = get_all_carton_boxes($db_conn);
$cartonTotals = []; // cartonTypeName => [received, used, damaged]
foreach ($cartonRows as $c) {
    $name = $c['cartonTypeName'];
    if (!isset($cartonTotals[$name])) $cartonTotals[$name] = [0, 0, 0];
    $cartonTotals[$name][0] += $c['received_qty'];
    $cartonTotals[$name][1] += $c['used_qty'];
    $cartonTotals[$name][2] += $c['damaged_qty'];
}
ksort($cartonTotals);
$cartonSheetRows = [];
foreach ($cartonTotals as $name => $t) {
    $cartonSheetRows[] = [$name, $t[0], $t[1], $t[2], $t[0] - $t[1] - $t[2]];
}

// ── Sheet 2: Covers — summed across every godown, per product ──────────────
$coverRows = get_all_product_covers($db_conn);
$coverTotals = []; // productName => [received, used, damaged]
foreach ($coverRows as $c) {
    $name = $c['productName'];
    if (!isset($coverTotals[$name])) $coverTotals[$name] = [0, 0, 0];
    $coverTotals[$name][0] += $c['received_qty'];
    $coverTotals[$name][1] += $c['used_qty'];
    $coverTotals[$name][2] += $c['damaged_qty'];
}
ksort($coverTotals);
$coverSheetRows = [];
foreach ($coverTotals as $name => $t) {
    $coverSheetRows[] = [$name, $t[0], $t[1], $t[2], $t[0] - $t[1] - $t[2]];
}

// ── Sheet 3: Product Stock — finished packets, summed across every godown ──
// Mirrors include/DatewiseStockReport.php's datewiseTodayClosingByProduct():
// the live `stock` table (user_type='company') is the trusted source for
// current on-hand packet stock, same convention used throughout the app.
$stockRes = $db_conn->query(
    "SELECT p.productName, SUM(s.closing_qty) qty
     FROM stock s JOIN products p ON p.id = s.product_id
     WHERE s.user_type='company'
     GROUP BY s.product_id
     ORDER BY p.productName"
);
$stockSheetRows = [];
if ($stockRes) {
    while ($r = $stockRes->fetch_assoc()) {
        $stockSheetRows[] = [$r['productName'], (int)$r['qty']];
    }
}

try {
    $spreadsheet = new Spreadsheet();

    $sheet1 = $spreadsheet->getActiveSheet();
    $sheet1->setTitle('Carton Boxes');
    xlsx_build_sheet($sheet1, 'Carton Box Stock', ['Carton Type', 'Received', 'Used', 'Damaged', 'Balance'], $cartonSheetRows, [1, 2, 3, 4]);

    $sheet2 = $spreadsheet->createSheet(1);
    $sheet2->setTitle('Covers');
    xlsx_build_sheet($sheet2, 'Cover (Per-Pack Wrapper) Stock', ['Product', 'Received', 'Used', 'Damaged', 'Balance'], $coverSheetRows, [1, 2, 3, 4]);

    $sheet3 = $spreadsheet->createSheet(2);
    $sheet3->setTitle('Product Stock (Packets)');
    xlsx_build_sheet($sheet3, 'Product Stock (Finished Packets)', ['Product', 'Closing Stock (Packets)'], $stockSheetRows, [1]);

    $spreadsheet->setActiveSheetIndex(0);

    ob_end_clean();
    $filename = 'Carton_Cover_Product_Stock_' . date('Y-m-d') . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
} catch (Exception $e) {
    ob_end_clean();
    header('Content-Type: text/plain; charset=utf-8');
    echo "Export error: " . $e->getMessage();
}
exit;

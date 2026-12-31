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
// Every combined number carries a cell comment (hover/click the little red
// corner marker) showing the per-warehouse breakdown that made it up, e.g.
// "G1 = 1,000" / "R1 = 1,300" / "Total = 2,300" — per explicit request, so
// the single combined figure isn't a black box.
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
use PhpOffice\PhpSpreadsheet\Comment;
use PhpOffice\PhpSpreadsheet\RichText\RichText;

function xlsx_set(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $colIndex, int $row, $value): void {
    $sheet->setCellValue(Coordinate::stringFromColumnIndex($colIndex) . $row, $value);
}

// Attaches a breakdown note ("G1 = 1,000" / "R1 = 1,300" / "Total = 2,300")
// to one cell — $breakdown is [label => value], already per-warehouse/
// per-godown. Skipped entirely when there's only one contributor (nothing
// to break down) or none at all (zero row).
function xlsx_add_breakdown_comment(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $colIndex, int $row, array $breakdown, int $total): void {
    $breakdown = array_filter($breakdown, fn($v) => $v != 0);
    if (count($breakdown) < 2) return;
    ksort($breakdown);
    $lines = [];
    foreach ($breakdown as $label => $val) {
        $lines[] = $label . ' = ' . number_format($val);
    }
    $lines[] = 'Total = ' . number_format($total);

    $coord = Coordinate::stringFromColumnIndex($colIndex) . $row;
    $comment = $sheet->getComment($coord);
    $comment->setWidth('180pt');
    $comment->setHeight('100pt');
    $richText = $comment->getText();
    foreach ($lines as $i => $line) {
        if ($i > 0) $richText->createTextRun("\n");
        $run = $richText->createTextRun($line);
        if ($i === count($lines) - 1) $run->getFont()->setBold(true);
    }
}

function xlsx_build_sheet(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $title, array $headers, array $rows, array $numericCols = []): void {
    $sheet->setCellValue('A1', $title . ' (' . date('d-M-Y') . ') — all godowns combined (excl. Staging Company)');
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
        // Each row entry is either a plain scalar, or ['value' => x, 'breakdown' => [...]]
        // for a cell that should carry a per-warehouse breakdown comment.
        foreach ($r as $ci => $cell) {
            if (is_array($cell)) {
                xlsx_set($sheet, $ci + 1, $row, $cell['value']);
                xlsx_add_breakdown_comment($sheet, $ci + 1, $row, $cell['breakdown'], (int)$cell['value']);
            } else {
                xlsx_set($sheet, $ci + 1, $row, $cell);
            }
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

// Warehouse code (e.g. "R1", "G1") is the preferred breakdown label since
// it's shorter and matches what Manage Covers/Cartons already show per row;
// falls back to the godown's own name when a row has no warehouse_id.
$godownNamesById = [];
foreach ($db_conn->query("SELECT id, gname FROM company_godown")->fetch_all(MYSQLI_ASSOC) as $g) {
    $godownNamesById[(int) $g['id']] = $g['gname'];
}
$warehouseCodesById = [];
foreach ($db_conn->query("SELECT id, code FROM warehouses")->fetch_all(MYSQLI_ASSOC) as $wh) {
    $warehouseCodesById[(int) $wh['id']] = $wh['code'];
}
function xlsx_breakdown_label(array $godownNamesById, array $warehouseCodesById, int $godownId, ?int $warehouseId): string {
    if ($warehouseId && isset($warehouseCodesById[$warehouseId])) return $warehouseCodesById[$warehouseId];
    return $godownNamesById[$godownId] ?? ('Godown #' . $godownId);
}

// "Staging Company" is a test/dev godown, not a real warehouse — excluded
// from this report per explicit request (2026-12-30: its numbers were
// dwarfing every real godown's, e.g. 999,900 of a product's 1,013,841
// total packets, after the user noticed the figures looked implausible).
$excludedGodownIds = [];
foreach ($db_conn->query("SELECT id FROM company_godown WHERE gname = 'Staging Company'")->fetch_all(MYSQLI_ASSOC) as $g) {
    $excludedGodownIds[] = (int) $g['id'];
}

// ── Sheet 1: Carton Boxes — summed across every godown, per carton type ────
$cartonRows = get_all_carton_boxes($db_conn);
$cartonTotals = [];     // cartonTypeName => [received, used, damaged]
$cartonBreakdown = [];  // cartonTypeName => ['received' => [label=>val], 'used' => [...], 'damaged' => [...], 'balance' => [...]]
foreach ($cartonRows as $c) {
    if (in_array($c['company_godown_id'], $excludedGodownIds, true)) continue;
    $name = $c['cartonTypeName'];
    $label = xlsx_breakdown_label($godownNamesById, $warehouseCodesById, $c['company_godown_id'], $c['warehouse_id']);
    if (!isset($cartonTotals[$name])) {
        $cartonTotals[$name] = [0, 0, 0];
        $cartonBreakdown[$name] = ['received' => [], 'used' => [], 'damaged' => [], 'balance' => []];
    }
    $cartonTotals[$name][0] += $c['received_qty'];
    $cartonTotals[$name][1] += $c['used_qty'];
    $cartonTotals[$name][2] += $c['damaged_qty'];
    $cartonBreakdown[$name]['received'][$label] = ($cartonBreakdown[$name]['received'][$label] ?? 0) + $c['received_qty'];
    $cartonBreakdown[$name]['used'][$label]     = ($cartonBreakdown[$name]['used'][$label] ?? 0) + $c['used_qty'];
    $cartonBreakdown[$name]['damaged'][$label]  = ($cartonBreakdown[$name]['damaged'][$label] ?? 0) + $c['damaged_qty'];
    $cartonBreakdown[$name]['balance'][$label]  = ($cartonBreakdown[$name]['balance'][$label] ?? 0) + $c['balance'];
}
ksort($cartonTotals);
$cartonSheetRows = [];
foreach ($cartonTotals as $name => $t) {
    $bd = $cartonBreakdown[$name];
    $cartonSheetRows[] = [
        $name,
        ['value' => $t[0], 'breakdown' => $bd['received']],
        ['value' => $t[1], 'breakdown' => $bd['used']],
        ['value' => $t[2], 'breakdown' => $bd['damaged']],
        ['value' => $t[0] - $t[1] - $t[2], 'breakdown' => $bd['balance']],
    ];
}

// ── Sheet 2: Covers — summed across every godown, per product ──────────────
$coverRows = get_all_product_covers($db_conn);
$coverTotals = [];
$coverBreakdown = [];
foreach ($coverRows as $c) {
    if (in_array($c['company_godown_id'], $excludedGodownIds, true)) continue;
    $name = $c['productName'];
    $label = xlsx_breakdown_label($godownNamesById, $warehouseCodesById, $c['company_godown_id'], $c['warehouse_id']);
    if (!isset($coverTotals[$name])) {
        $coverTotals[$name] = [0, 0, 0];
        $coverBreakdown[$name] = ['received' => [], 'used' => [], 'damaged' => [], 'balance' => []];
    }
    $coverTotals[$name][0] += $c['received_qty'];
    $coverTotals[$name][1] += $c['used_qty'];
    $coverTotals[$name][2] += $c['damaged_qty'];
    $coverBreakdown[$name]['received'][$label] = ($coverBreakdown[$name]['received'][$label] ?? 0) + $c['received_qty'];
    $coverBreakdown[$name]['used'][$label]     = ($coverBreakdown[$name]['used'][$label] ?? 0) + $c['used_qty'];
    $coverBreakdown[$name]['damaged'][$label]  = ($coverBreakdown[$name]['damaged'][$label] ?? 0) + $c['damaged_qty'];
    $coverBreakdown[$name]['balance'][$label]  = ($coverBreakdown[$name]['balance'][$label] ?? 0) + $c['balance'];
}
ksort($coverTotals);
$coverSheetRows = [];
foreach ($coverTotals as $name => $t) {
    $bd = $coverBreakdown[$name];
    $coverSheetRows[] = [
        $name,
        ['value' => $t[0], 'breakdown' => $bd['received']],
        ['value' => $t[1], 'breakdown' => $bd['used']],
        ['value' => $t[2], 'breakdown' => $bd['damaged']],
        ['value' => $t[0] - $t[1] - $t[2], 'breakdown' => $bd['balance']],
    ];
}

// ── Sheet 3: Product Stock — finished packets, summed across every godown ──
// Mirrors include/DatewiseStockReport.php's datewiseTodayClosingByProduct():
// the live `stock` table (user_type='company') is the trusted source for
// current on-hand packet stock, same convention used throughout the app.
$stockRes = $db_conn->query(
    "SELECT p.productName, s.user_id godown_id, s.warehouse_id, SUM(s.closing_qty) qty
     FROM stock s JOIN products p ON p.id = s.product_id
     WHERE s.user_type='company'
     GROUP BY s.product_id, s.user_id, s.warehouse_id
     ORDER BY p.productName"
);
$stockTotals = [];     // productName => qty
$stockBreakdown = [];  // productName => [label=>qty]
if ($stockRes) {
    while ($r = $stockRes->fetch_assoc()) {
        if (in_array((int)$r['godown_id'], $excludedGodownIds, true)) continue;
        $name = $r['productName'];
        $label = xlsx_breakdown_label($godownNamesById, $warehouseCodesById, (int)$r['godown_id'], $r['warehouse_id'] !== null ? (int)$r['warehouse_id'] : null);
        $stockTotals[$name] = ($stockTotals[$name] ?? 0) + (int)$r['qty'];
        $stockBreakdown[$name][$label] = ($stockBreakdown[$name][$label] ?? 0) + (int)$r['qty'];
    }
}
ksort($stockTotals);
$stockSheetRows = [];
foreach ($stockTotals as $name => $qty) {
    $stockSheetRows[] = [$name, ['value' => $qty, 'breakdown' => $stockBreakdown[$name]]];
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

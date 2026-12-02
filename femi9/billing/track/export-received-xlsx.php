<?php
// Excel export of the Track "Received" page's current tab (Pending
// Review/Accepted/Rejected) — same query as received.php, today only (that
// page itself has no date range, so the export doesn't either). 2026-12-02,
// user request.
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
require_once __DIR__ . '/../shared/TpProductType.php';

$autoloadPath = '../../vendor/autoload.php';
if (!file_exists($autoloadPath)) { die("Composer autoload not found: " . $autoloadPath); }
require_once $autoloadPath;
require_once __DIR__ . '/../shared/SafeSpreadsheetBinder.php';
\PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new FemiSafeValueBinder());

date_default_timezone_set("Asia/Kolkata");
$today = date("Y-m-d");
$from_date = $_GET['from_date'] ?? $today;
$to_date   = $_GET['to_date']   ?? $today;
if (strtotime($from_date) > strtotime($to_date)) { [$from_date, $to_date] = [$to_date, $from_date]; }

$statusFilter = in_array($_GET['status'] ?? '', ['pending_review', 'accepted', 'rejected'], true) ? $_GET['status'] : 'pending_review';

$stmt = $db_conn->prepare("
    SELECT c.total_boxes, c.total_covers, c.required_amount, c.detected_amount,
           c.status, c.rejection_reason, c.created_at,
           po.id AS po_id, po.product_type,
           tp.tp_id AS tp_code, tp.name AS tp_name
    FROM tp_courier_payments c
    JOIN tp_purchase_orders po ON po.id = c.po_id
    JOIN territory_partners tp ON tp.id = po.territory_partner_id
    WHERE po.order_date BETWEEN ? AND ? AND c.status = ?
    ORDER BY c.created_at DESC
");
$stmt->bind_param('sss', $from_date, $to_date, $statusFilter);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$poIds = array_values(array_unique(array_column($rows, 'po_id')));
$productsByPo = [];
if (!empty($poIds)) {
    $placeholders = implode(',', array_fill(0, count($poIds), '?'));
    $types = str_repeat('i', count($poIds));
    $pStmt = $db_conn->prepare("
        SELECT i.po_id, p.productName, i.qty
        FROM tp_purchase_order_items i
        JOIN products p ON p.id = i.product_id
        WHERE i.po_id IN ($placeholders)
        ORDER BY i.id
    ");
    $pStmt->bind_param($types, ...$poIds);
    $pStmt->execute();
    foreach ($pStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $pr) {
        $productsByPo[$pr['po_id']][] = $pr['productName'] . ' (' . $pr['qty'] . ')';
    }
    $pStmt->close();
}

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$statusLabel = ['pending_review' => 'Pending Review', 'accepted' => 'Accepted', 'rejected' => 'Rejected'][$statusFilter];
$sheet->setTitle($statusLabel);

$headers = ['S.No', 'TP ID', 'TP Name', 'Product Type', 'Products', 'Boxes', 'Covers', 'Courier Amount', 'Detected Amount', 'Status', 'Date/Time', 'Rejection Reason'];
foreach ($headers as $i => $label) {
    $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
    $sheet->setCellValue("{$col}1", $label);
}
$lastCol = 'L';
$sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
    'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF2563EB']],
    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'wrapText' => true],
]);
$sheet->getRowDimension(1)->setRowHeight(24);

$r = 2;
$sno = 1;
foreach ($rows as $row) {
    $sheet->setCellValue("A{$r}", $sno++);
    $sheet->setCellValue("B{$r}", $row['tp_code']);
    $sheet->setCellValue("C{$r}", $row['tp_name']);
    $sheet->setCellValue("D{$r}", tpProductTypeLabel($row['product_type']));
    $sheet->setCellValue("E{$r}", implode(', ', $productsByPo[$row['po_id']] ?? []));
    $sheet->setCellValue("F{$r}", (int)$row['total_boxes']);
    $sheet->setCellValue("G{$r}", (int)$row['total_covers']);
    $sheet->setCellValue("H{$r}", (float)$row['required_amount']);
    $sheet->setCellValue("I{$r}", $row['detected_amount'] !== null ? (float)$row['detected_amount'] : '');
    $sheet->setCellValue("J{$r}", $statusLabel);
    $sheet->setCellValue("K{$r}", date('d-m-Y h:i A', strtotime($row['created_at'])));
    $sheet->setCellValue("L{$r}", $row['status'] === 'rejected' ? ($row['rejection_reason'] ?? '') : '');
    $r++;
}
$lastRow = $r - 1;
if ($lastRow >= 1) { $sheet->setAutoFilter("A1:{$lastCol}{$lastRow}"); }
$sheet->freezePane('A2');
foreach (['A' => 7, 'B' => 12, 'C' => 22, 'D' => 14, 'E' => 32, 'F' => 8, 'G' => 8, 'H' => 15, 'I' => 15, 'J' => 14, 'K' => 18, 'L' => 28] as $col => $width) {
    $sheet->getColumnDimension($col)->setWidth($width);
}

while (ob_get_level() > 0) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="track-received-' . $statusFilter . '-' . $from_date . '-to-' . $to_date . '.xlsx"');
header('Cache-Control: max-age=0');
$writer = new XlsxWriter($spreadsheet);
$writer->save('php://output');
exit;

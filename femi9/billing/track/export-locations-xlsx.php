<?php
// Excel export of the Track dashboard's "Locations" modal (S.No/TP ID/TP
// Name/Location/Box Count), same date-range as the dashboard. 2026-12-01,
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

$poStmt = $db_conn->prepare("
    SELECT po.id, po.territory_partner_id, tp.tp_id AS tp_code, tp.name AS tp_name, tp.assigned_district
    FROM tp_purchase_orders po
    JOIN territory_partners tp ON tp.id = po.territory_partner_id
    WHERE po.order_date BETWEEN ? AND ?
");
$poStmt->bind_param('ss', $from_date, $to_date);
$poStmt->execute();
$rangePos = $poStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$poStmt->close();

$tpLocationRows = [];
foreach ($rangePos as $p) {
    $tpId = (int)$p['territory_partner_id'];
    if (!isset($tpLocationRows[$tpId])) {
        $tpLocationRows[$tpId] = [
            'tp_code'         => $p['tp_code'],
            'tp_name'         => $p['tp_name'],
            'district'        => $p['assigned_district'] ?: 'Unknown',
            'box_count'       => 0,
            'received_amount' => 0.0,
        ];
    }
}

$poIds = array_column($rangePos, 'id');
if (!empty($poIds)) {
    $placeholders = implode(',', array_fill(0, count($poIds), '?'));
    $types = str_repeat('i', count($poIds));
    $boxStmt = $db_conn->prepare("
        SELECT po_id, MIN(total_boxes) AS total_boxes FROM tp_courier_payments
        WHERE po_id IN ($placeholders)
        GROUP BY po_id
    ");
    $boxStmt->bind_param($types, ...$poIds);
    $boxStmt->execute();
    $boxesByPoId = [];
    foreach ($boxStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $b) {
        $boxesByPoId[(int)$b['po_id']] = (int)$b['total_boxes'];
    }
    $boxStmt->close();

    $recvStmt = $db_conn->prepare("
        SELECT po_id, COALESCE(SUM(detected_amount), 0) AS total FROM tp_courier_payments
        WHERE po_id IN ($placeholders) AND status = 'accepted'
        GROUP BY po_id
    ");
    $recvStmt->bind_param($types, ...$poIds);
    $recvStmt->execute();
    $acceptedAmtByPoId = [];
    foreach ($recvStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $a) {
        $acceptedAmtByPoId[(int)$a['po_id']] = (float)$a['total'];
    }
    $recvStmt->close();

    foreach ($rangePos as $p) {
        $tpId = (int)$p['territory_partner_id'];
        $poId = (int)$p['id'];
        $tpLocationRows[$tpId]['box_count'] += $boxesByPoId[$poId] ?? 0;
        $tpLocationRows[$tpId]['received_amount'] += $acceptedAmtByPoId[$poId] ?? 0.0;
    }
}

uasort($tpLocationRows, function ($a, $b) {
    return [$a['district'], $a['tp_name']] <=> [$b['district'], $b['tp_name']];
});

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Locations');

$headers = ['S.No', 'TP ID', 'TP Name', 'Location', 'Box Count', 'Received Amount'];
foreach ($headers as $i => $label) {
    $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
    $sheet->setCellValue("{$col}1", $label);
}
$sheet->getStyle('A1:F1')->applyFromArray([
    'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF2563EB']],
    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'wrapText' => true],
]);
$sheet->getRowDimension(1)->setRowHeight(24);

$r = 2;
$sno = 1;
foreach ($tpLocationRows as $row) {
    $sheet->setCellValue("A{$r}", $sno++);
    $sheet->setCellValue("B{$r}", $row['tp_code']);
    $sheet->setCellValue("C{$r}", $row['tp_name']);
    $sheet->setCellValue("D{$r}", $row['district']);
    $sheet->setCellValue("E{$r}", $row['box_count']);
    $sheet->setCellValue("F{$r}", $row['received_amount']);
    $r++;
}
$lastRow = $r - 1;
if ($lastRow >= 1) { $sheet->setAutoFilter("A1:F{$lastRow}"); }
$sheet->freezePane('A2');
foreach (['A' => 8, 'B' => 14, 'C' => 26, 'D' => 20, 'E' => 12, 'F' => 16] as $col => $width) {
    $sheet->getColumnDimension($col)->setWidth($width);
}

while (ob_get_level() > 0) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="track-locations-' . $from_date . '-to-' . $to_date . '.xlsx"');
header('Cache-Control: max-age=0');
$writer = new XlsxWriter($spreadsheet);
$writer->save('php://output');
exit;

<?php
// DM Get Order -> Conversion within 48 Hours (company-only), 2026-12-09
// user-requested: for each DM, how many Get Orders were placed, how many of
// those actually got converted into a real invoice, and of the converted
// ones, how many turned into an invoice within 48 hours of being placed.
// ?from=&to= (YYYY-MM-DD) override the date range; default = current month
// to date.
declare(strict_types=1);
ini_set('display_errors', '1');
error_reporting(E_ALL);
set_time_limit(300);
ini_set('memory_limit', '512M');

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;

require_once("checksession.php");
require_once("config.php");

$autoloadPath = '../../vendor/autoload.php';
if (!file_exists($autoloadPath)) { die("Composer autoload not found: " . $autoloadPath); }
require_once $autoloadPath;
require_once __DIR__ . '/../shared/SafeSpreadsheetBinder.php';
\PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new FemiSafeValueBinder());

function validateDate_dgo48(?string $d, string $default): string {
    if (empty($d)) return $default;
    $ts = strtotime($d);
    return ($ts === false) ? $default : date('Y-m-d', $ts);
}
$from_date = validateDate_dgo48($_GET['from'] ?? null, date('Y-m-01'));
$to_date   = validateDate_dgo48($_GET['to'] ?? null, date('Y-m-d'));
if (strtotime($from_date) > strtotime($to_date)) { [$from_date, $to_date] = [$to_date, $from_date]; }

// Product price map (outlet_price) — same formula as
// marketing/export-manage-orders-xlsx.php's own Get Order value calc:
// qty x outlet_price x (1 - line discount%).
$productPriceMap = [];
$r = $db_conn->query("SELECT id, outlet_price FROM products");
while ($row = $r->fetch_assoc()) { $productPriceMap[(int)$row['id']] = (float)$row['outlet_price']; }

// Every DM Get Order placed in range (new_order='yes'), per line.
$orderLines = []; // order_id => ['ms_id'=>, 'order_date'=>, 'value'=>]
$fromEsc = $db_conn->real_escape_string($from_date);
$toEsc   = $db_conn->real_escape_string($to_date);
$res = $db_conn->query("
    SELECT order_id, ms_id, order_date, pr_id, qty, discount_percentage
    FROM ms_orders
    WHERE new_order='yes' AND order_date BETWEEN '$fromEsc' AND '$toEsc'
");
while ($row = $res->fetch_assoc()) {
    $oid = $row['order_id'];
    if (!isset($orderLines[$oid])) {
        $orderLines[$oid] = ['ms_id' => (int)$row['ms_id'], 'order_date' => $row['order_date'], 'value' => 0.0];
    }
    $qty   = (int)$row['qty'];
    $price = $productPriceMap[(int)$row['pr_id']] ?? 0.0;
    $disc  = (float)($row['discount_percentage'] ?? 0);
    $orderLines[$oid]['value'] += $qty * $price * (1 - $disc / 100);
}

$orderIds = array_keys($orderLines);
$perDm = [];
$dmMeta = [];

if (!empty($orderIds)) {
    $oidListEsc = "'" . implode("','", array_map(fn($v) => $db_conn->real_escape_string($v), $orderIds)) . "'";

    // TP-fulfilled conversions — exact placed_at (tp_orders.created_at) and
    // exact converted_at (tp_orders.invoiced_at).
    $tpConv = [];
    $r = $db_conn->query("
        SELECT order_id, created_at, invoiced_at
        FROM tp_orders
        WHERE order_id IN ($oidListEsc) AND invoiced_inv_id IS NOT NULL AND invoiced_inv_id != '' AND invoiced_at IS NOT NULL
    ");
    while ($row = $r->fetch_assoc()) {
        $tpConv[$row['order_id']] = ['placed_at' => $row['created_at'], 'converted_at' => $row['invoiced_at']];
    }

    // CP/Company-direct conversions (company/ms-order-invoice-add.php) — no
    // staging table with an exact placed-at timestamp on this path, so
    // placed_at is approximated as the start (00:00:00) of the order's own
    // order_date; converted_at (user_invoice.created_at) is exact.
    $cpConv = [];
    $r = $db_conn->query("
        SELECT source_ms_order_id, MIN(created_at) AS converted_at
        FROM user_invoice
        WHERE source_ms_order_id IN ($oidListEsc)
        GROUP BY source_ms_order_id
    ");
    while ($row = $r->fetch_assoc()) {
        $cpConv[$row['source_ms_order_id']] = $row['converted_at'];
    }

    foreach ($orderLines as $oid => $info) {
        $msId = $info['ms_id'];
        if (!isset($perDm[$msId])) {
            $perDm[$msId] = [
                'get_order_count' => 0, 'get_order_value' => 0.0,
                'converted_count' => 0, 'converted_value' => 0.0,
                'conv48_count' => 0, 'conv48_value' => 0.0,
            ];
        }
        $perDm[$msId]['get_order_count']++;
        $perDm[$msId]['get_order_value'] += $info['value'];

        $convertedAt = null; $placedAt = null;
        if (isset($tpConv[$oid])) {
            $placedAt = $tpConv[$oid]['placed_at'];
            $convertedAt = $tpConv[$oid]['converted_at'];
        } elseif (isset($cpConv[$oid])) {
            $placedAt = $info['order_date'] . ' 00:00:00';
            $convertedAt = $cpConv[$oid];
        }

        if ($convertedAt !== null) {
            $perDm[$msId]['converted_count']++;
            $perDm[$msId]['converted_value'] += $info['value'];
            $hoursDiff = (strtotime($convertedAt) - strtotime($placedAt)) / 3600;
            if ($hoursDiff >= 0 && $hoursDiff <= 48) {
                $perDm[$msId]['conv48_count']++;
                $perDm[$msId]['conv48_value'] += $info['value'];
            }
        }
    }

    $idList = implode(',', array_keys($perDm));
    if ($idList !== '') {
        $r = $db_conn->query("SELECT id, ms_name, ms_mobile FROM marketing_staff WHERE id IN ($idList)");
        while ($row = $r->fetch_assoc()) { $dmMeta[(int)$row['id']] = $row; }
    }
}

// Highest Get Order Value first.
uksort($perDm, function ($a, $b) use ($perDm) {
    return $perDm[$b]['get_order_value'] <=> $perDm[$a]['get_order_value'];
});

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('DM Get Order 48h');

$headers = ['S.No', 'DM ID', 'DM Name', 'Mobile', 'Get Order Count', 'Get Order Value',
            'Converted Count', 'Converted Value', 'Converted within 48h - Count',
            'Converted within 48h - Value', '% Converted within 48h (of Converted)'];
$cols = range('A', 'K');
foreach ($headers as $i => $h) { $sheet->setCellValue($cols[$i] . '1', $h); }
$headerRange = 'A1:K1';
$sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('4C1D95');
$sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');

$rowNum = 2; $sno = 1;
$grand = ['get_order_count' => 0, 'get_order_value' => 0.0, 'converted_count' => 0,
          'converted_value' => 0.0, 'conv48_count' => 0, 'conv48_value' => 0.0];
foreach ($perDm as $msId => $d) {
    $name   = $dmMeta[$msId]['ms_name'] ?? '(unknown)';
    $mobile = $dmMeta[$msId]['ms_mobile'] ?? '';
    $pct = $d['converted_count'] > 0 ? round($d['conv48_count'] / $d['converted_count'] * 100, 1) : 0;
    $vals = [
        $sno, $msId, $name, $mobile,
        $d['get_order_count'], round($d['get_order_value'], 2),
        $d['converted_count'], round($d['converted_value'], 2),
        $d['conv48_count'], round($d['conv48_value'], 2), $pct,
    ];
    foreach ($vals as $i => $v) { $sheet->setCellValue($cols[$i] . $rowNum, $v); }
    foreach ($grand as $k => $v) { $grand[$k] += $d[$k]; }
    $rowNum++; $sno++;
}

// Total row.
$sheet->setCellValue('A' . $rowNum, 'TOTAL');
$sheet->mergeCells('A' . $rowNum . ':D' . $rowNum);
$sheet->setCellValue('E' . $rowNum, $grand['get_order_count']);
$sheet->setCellValue('F' . $rowNum, round($grand['get_order_value'], 2));
$sheet->setCellValue('G' . $rowNum, $grand['converted_count']);
$sheet->setCellValue('H' . $rowNum, round($grand['converted_value'], 2));
$sheet->setCellValue('I' . $rowNum, $grand['conv48_count']);
$sheet->setCellValue('J' . $rowNum, round($grand['conv48_value'], 2));
$totalPct = $grand['converted_count'] > 0 ? round($grand['conv48_count'] / $grand['converted_count'] * 100, 1) : 0;
$sheet->setCellValue('K' . $rowNum, $totalPct);
$sheet->getStyle('A' . $rowNum . ':K' . $rowNum)->getFont()->setBold(true);

foreach ($cols as $c) { $sheet->getColumnDimension($c)->setWidth(20); }
$sheet->setAutoFilter($headerRange);
$sheet->freezePane('A2');

// Notes sheet — explains the methodology + the one precision caveat.
$noteSheet = $spreadsheet->createSheet();
$noteSheet->setTitle('Notes');
$noteSheet->setCellValue('A1', 'DM Get Order -> Conversion within 48 Hours Report');
$noteSheet->setCellValue('A2', 'Date range: ' . date('d-m-Y', strtotime($from_date)) . ' to ' . date('d-m-Y', strtotime($to_date)));
$noteSheet->setCellValue('A3', 'Get Order Count/Value = every DM Get Order placed (new_order=yes); value = qty x product outlet_price x (1 - line discount%), same formula Manage Orders export uses.');
$noteSheet->setCellValue('A4', 'Converted = the order eventually became a real invoice (via a Territory Partner, or directly via Channel Partner/Company).');
$noteSheet->setCellValue('A5', 'Converted within 48h = time from order placed to invoice created was <= 48 hours.');
$noteSheet->setCellValue('A6', 'Precision note: for TP-fulfilled orders, both placed time and converted time are exact (tp_orders.created_at / invoiced_at). For Channel Partner / Company-direct orders, placed time is approximated as the start (00:00:00) of the order date, since that path has no exact order-placed timestamp stored anywhere -- the converted time itself is still exact (user_invoice.created_at).');
$noteSheet->getColumnDimension('A')->setWidth(120);
$noteSheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);

$spreadsheet->setActiveSheetIndex(0);

while (ob_get_level() > 0) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="dm-get-order-48h-conversion-' . $from_date . '-to-' . $to_date . '.xlsx"');
header('Cache-Control: max-age=0');
$writer = new XlsxWriter($spreadsheet);
$writer->save('php://output');
exit;

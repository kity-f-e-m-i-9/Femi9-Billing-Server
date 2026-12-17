<?php
// South Zone, ASM HARIPRAKASH. P (ms_id=18) -- one Excel sheet per District
// under his team, date-wise: how many Get Orders each DM logged that day,
// which TP(s) each day's Get Orders were assigned to (ms_orders.tp_id,
// directly -- no need to go through tp_orders for this), how many of those
// Get Orders are already converted to a real invoice (+ that invoice's live
// amount), and the No Order count for the same day.
//
// Scope: getMsSubtreeIds($db_conn, 18) -- every DM reporting (directly or
// through another ASM) under Hariprakash. Districts are each DM's own
// marketing_staff_locations assignment (depth=3 node); a DM covering 2+
// districts (e.g. Arun / ms_id=49 -> Nagapattinam + Karaikal) is listed in
// full under each of their districts' own sheets -- same "show it everywhere
// it applies" convention already used for multi-district TPs elsewhere in
// this codebase, not a double-count of any real total (there is no combined
// grand total row across districts here).
//
// Converted Count/Value: same definition as company/asm-dm-order-
// conversion-export.php -- a Get Order only converts once it has a matching
// tp_orders row (assigned_by_ms_id) whose invoiced_inv_id is set, and that
// invoice is still live (not deleted/voided). Grouped per (ms_id, order_date)
// using the Get Order's OWN date, not the invoice's date, since the ask was
// "date wise" against when the DM logged the order.
ob_start();
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

@include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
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

require_once __DIR__ . '/../marketing/include/TeamSubtree.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

function xlsx_set(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $colIndex, int $row, $value): void {
    $sheet->setCellValue(Coordinate::stringFromColumnIndex($colIndex) . $row, $value);
}
function excelSafeSheetName(string $name, array &$usedNames): string {
    $clean = trim(preg_replace('/[:\\\\\/\?\*\[\]]/', ' ', $name));
    if ($clean === '') { $clean = 'Sheet'; }
    $base = mb_substr($clean, 0, 31);
    $final = $base;
    $n = 2;
    while (isset($usedNames[mb_strtolower($final)])) {
        $suffix = ' (' . $n . ')';
        $final = mb_substr($base, 0, 31 - mb_strlen($suffix)) . $suffix;
        $n++;
    }
    $usedNames[mb_strtolower($final)] = true;
    return $final;
}

$HARI_MS_ID = 18;
$from = trim($_GET['from'] ?? '') ?: '2026-12-01';
$to   = trim($_GET['to']   ?? '') ?: date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $from = '2026-12-01'; }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   { $to = date('Y-m-d'); }

// ---- Subtree DMs under Hariprakash --------------------------------------
$subtree = getMsSubtreeIds($db_conn, $HARI_MS_ID);
$dmIds = array_values(array_filter($subtree, fn($id) => (int)$id !== $HARI_MS_ID));

$dmNameById = [];
if (!empty($dmIds)) {
    $idList = implode(',', array_map('intval', $dmIds));
    $r = $db_conn->query("SELECT id, ms_name FROM marketing_staff WHERE id IN ($idList) AND deleted_at IS NULL");
    while ($row = $r->fetch_assoc()) { $dmNameById[(int)$row['id']] = trim($row['ms_name']); }
}
$dmIds = array_values(array_intersect($dmIds, array_keys($dmNameById)));

// ---- Each DM's own district(s) (depth=3 scope node) ---------------------
$districtsByDm = []; // ms_id => [district_name, ...]
if (!empty($dmIds)) {
    $idList = implode(',', array_map('intval', $dmIds));
    $r = $db_conn->query(
        "SELECT l.ms_id, n.name FROM marketing_staff_locations l
         JOIN partner_location_nodes n ON n.id = l.location_id
         WHERE l.ms_id IN ($idList) AND n.depth = 3
         ORDER BY n.name"
    );
    while ($row = $r->fetch_assoc()) {
        $districtsByDm[(int)$row['ms_id']][] = $row['name'];
    }
}
$allDistrictNames = [];
foreach ($districtsByDm as $names) { foreach ($names as $n) { $allDistrictNames[$n] = true; } }
$allDistrictNames = array_keys($allDistrictNames);
sort($allDistrictNames, SORT_STRING | SORT_FLAG_CASE);

// ---- Per (ms_id, order_date): Get Order count, No Order count -----------
$rowsByMsDate = []; // "$msId|$date" => ['get'=>0,'no'=>0,'tp_ids'=>[], 'conv_cnt'=>0, 'conv_amt'=>0.0]
function dmKey($msId, $date) { return $msId . '|' . $date; }

if (!empty($dmIds)) {
    $idList = implode(',', array_map('intval', $dmIds));

    $r = $db_conn->query(
        "SELECT ms_id, order_date, new_order, COUNT(DISTINCT order_id) c
         FROM ms_orders
         WHERE ms_id IN ($idList) AND order_date BETWEEN '$from' AND '$to'
         GROUP BY ms_id, order_date, new_order"
    );
    while ($row = $r->fetch_assoc()) {
        $k = dmKey((int)$row['ms_id'], $row['order_date']);
        if (!isset($rowsByMsDate[$k])) { $rowsByMsDate[$k] = ['ms_id'=>(int)$row['ms_id'],'date'=>$row['order_date'],'get'=>0,'no'=>0,'tp_ids'=>[],'conv_cnt'=>0,'conv_amt'=>0.0,'conv_shops'=>[],'notconv_shops'=>[]]; }
        if ($row['new_order'] === 'yes') { $rowsByMsDate[$k]['get'] = (int)$row['c']; }
        else { $rowsByMsDate[$k]['no'] = (int)$row['c']; }
    }

    // TP(s) assigned per (ms_id, date) -- ms_orders.tp_id directly.
    $r2 = $db_conn->query(
        "SELECT DISTINCT ms_id, order_date, tp_id
         FROM ms_orders
         WHERE ms_id IN ($idList) AND new_order='yes' AND tp_id IS NOT NULL AND tp_id <> 0
           AND order_date BETWEEN '$from' AND '$to'"
    );
    $tpIdsNeeded = [];
    $pending = [];
    while ($row = $r2->fetch_assoc()) {
        $k = dmKey((int)$row['ms_id'], $row['order_date']);
        if (!isset($rowsByMsDate[$k])) { $rowsByMsDate[$k] = ['ms_id'=>(int)$row['ms_id'],'date'=>$row['order_date'],'get'=>0,'no'=>0,'tp_ids'=>[],'conv_cnt'=>0,'conv_amt'=>0.0,'conv_shops'=>[],'notconv_shops'=>[]]; }
        $tpId = (int)$row['tp_id'];
        $rowsByMsDate[$k]['tp_ids'][$tpId] = true;
        $tpIdsNeeded[$tpId] = true;
    }
    $tpNameById = [];
    if (!empty($tpIdsNeeded)) {
        $tpList = implode(',', array_keys($tpIdsNeeded));
        $r3 = $db_conn->query("SELECT id, name, tp_id FROM territory_partners WHERE id IN ($tpList)");
        while ($row = $r3->fetch_assoc()) {
            $tpNameById[(int)$row['id']] = trim($row['name']) . ' (' . $row['tp_id'] . ')';
        }
    }

    // Per-order shop name, so conversion status can be shown shop-wise too.
    $r5 = $db_conn->query(
        "SELECT DISTINCT o.ms_id, o.order_date, o.order_id, o.shop_id
         FROM ms_orders o
         WHERE o.ms_id IN ($idList) AND o.new_order = 'yes'
           AND o.order_date BETWEEN '$from' AND '$to'"
    );
    $shopIdByOrderKey = []; // "ms|date|order_id" => shop_id
    $shopIdsNeeded = [];
    while ($row = $r5->fetch_assoc()) {
        $ok = $row['ms_id'] . '|' . $row['order_date'] . '|' . $row['order_id'];
        $shopIdByOrderKey[$ok] = (int)$row['shop_id'];
        if ((int)$row['shop_id'] > 0) { $shopIdsNeeded[(int)$row['shop_id']] = true; }
    }
    $shopNameById = [];
    if (!empty($shopIdsNeeded)) {
        $shopList = implode(',', array_keys($shopIdsNeeded));
        $rs = $db_conn->query("SELECT id, name FROM shop WHERE id IN ($shopList)");
        while ($row = $rs->fetch_assoc()) { $shopNameById[(int)$row['id']] = trim($row['name']); }
    }

    // Converted: Get Order -> tp_orders (assigned_by_ms_id-less join via
    // order_id, same as asm-dm-order-conversion-export.php) -> invoiced_inv_id
    // -> live user_invoice total, grouped by the Get Order's own date. Also
    // tracked per order_id (not just per invoice id) so each individual
    // order's own shop can be marked Converted vs Not Converted.
    $r4 = $db_conn->query(
        "SELECT DISTINCT o.ms_id, o.order_date, o.order_id, t.invoiced_inv_id
         FROM ms_orders o JOIN tp_orders t ON t.order_id = o.order_id
         WHERE o.ms_id IN ($idList) AND o.new_order = 'yes'
           AND o.order_date BETWEEN '$from' AND '$to'
           AND t.invoiced_inv_id IS NOT NULL AND t.invoiced_inv_id <> ''"
    );
    $invIdsByKey = [];
    $allInvIds = [];
    $invIdByOrderKey = []; // "ms|date|order_id" => invoiced_inv_id
    while ($row = $r4->fetch_assoc()) {
        $k = dmKey((int)$row['ms_id'], $row['order_date']);
        // Dedupe per (key, invoice id) -- a Get Order's multiple product
        // lines (same order_id) can all map to tp_orders rows that share
        // the SAME invoiced_inv_id; without this, one real invoice gets
        // counted/summed once per line instead of once overall.
        $invIdsByKey[$k][$row['invoiced_inv_id']] = true;
        $allInvIds[$row['invoiced_inv_id']] = true;
        $invIdByOrderKey[$row['ms_id'] . '|' . $row['order_date'] . '|' . $row['order_id']] = $row['invoiced_inv_id'];
    }
    $liveInvById = [];
    if (!empty($allInvIds)) {
        $placeholders = implode(',', array_fill(0, count($allInvIds), '?'));
        $types = str_repeat('s', count($allInvIds));
        $ids = array_keys($allInvIds);
        $stmt = $db_conn->prepare("SELECT inv_id, total FROM user_invoice WHERE inv_id IN ($placeholders) AND deleted_at IS NULL AND voided_at IS NULL");
        $stmt->bind_param($types, ...$ids);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) { $liveInvById[$row['inv_id']] = (float)$row['total']; }
        $stmt->close();
    }
    foreach ($invIdsByKey as $k => $invIds) {
        if (!isset($rowsByMsDate[$k])) { continue; }
        foreach (array_keys($invIds) as $invId) {
            if (isset($liveInvById[$invId])) {
                $rowsByMsDate[$k]['conv_cnt']++;
                $rowsByMsDate[$k]['conv_amt'] += $liveInvById[$invId];
            }
        }
    }

    // Shop-wise split, counted per real order (order_id), not per invoice --
    // every order's shop goes into Converted or Not Converted for its
    // (ms_id, date) row, based on whether ITS OWN invoiced_inv_id (if any)
    // resolved to a still-live invoice above. conv_cnt/conv_amt above are
    // invoice-based (so a single invoice covering 2+ orders isn't double-
    // counted in the ₹ total); these two are plain per-order counts, which
    // is what "order count" means for the Converted/Not Converted columns.
    foreach ($shopIdByOrderKey as $ok => $shopId) {
        [$msId, $date, $orderId] = explode('|', $ok, 3);
        $k = dmKey((int)$msId, $date);
        if (!isset($rowsByMsDate[$k])) { continue; }
        $shopName = $shopNameById[$shopId] ?? ('Shop#' . $shopId);
        $invId = $invIdByOrderKey[$ok] ?? null;
        $isConverted = $invId !== null && isset($liveInvById[$invId]);
        if ($isConverted) {
            $rowsByMsDate[$k]['conv_shops'][$shopName] = true;
            $rowsByMsDate[$k]['conv_order_cnt'] = ($rowsByMsDate[$k]['conv_order_cnt'] ?? 0) + 1;
        } else {
            $rowsByMsDate[$k]['notconv_shops'][$shopName] = true;
            $rowsByMsDate[$k]['notconv_order_cnt'] = ($rowsByMsDate[$k]['notconv_order_cnt'] ?? 0) + 1;
        }
    }
}

ob_end_clean();

// ---- Build per-district row lists ----------------------------------------
$rowsByDistrict = [];
foreach ($districtsByDm as $msId => $distNames) {
    foreach ($distNames as $distName) {
        if (!isset($rowsByDistrict[$distName])) { $rowsByDistrict[$distName] = []; }
    }
}
foreach ($rowsByMsDate as $k => $r) {
    if ($r['get'] === 0 && $r['no'] === 0) { continue; }
    $msId = $r['ms_id'];
    $distNamesForDm = $districtsByDm[$msId] ?? ['No District Assigned'];
    $tpNames = [];
    foreach (array_keys($r['tp_ids']) as $tpId) { $tpNames[] = $tpNameById[$tpId] ?? ('TP#' . $tpId); }
    sort($tpNames, SORT_STRING | SORT_FLAG_CASE);
    $convShopNames = array_keys($r['conv_shops']);
    $notConvShopNames = array_keys($r['notconv_shops']);
    sort($convShopNames, SORT_STRING | SORT_FLAG_CASE);
    sort($notConvShopNames, SORT_STRING | SORT_FLAG_CASE);
    $built = [
        'date' => $r['date'],
        'dm_name' => $dmNameById[$msId] ?? ('ms#' . $msId),
        'get' => $r['get'],
        'tp_names' => implode(', ', $tpNames),
        'no' => $r['no'],
        'conv_cnt' => $r['conv_order_cnt'] ?? 0,
        'conv_amt' => $r['conv_amt'],
        'conv_shops' => implode(', ', $convShopNames),
        'notconv_cnt' => $r['notconv_order_cnt'] ?? 0,
        'notconv_shops' => implode(', ', $notConvShopNames),
    ];
    foreach ($distNamesForDm as $distName) {
        if (!isset($rowsByDistrict[$distName])) { $rowsByDistrict[$distName] = []; }
        $rowsByDistrict[$distName][] = $built;
    }
}
foreach ($rowsByDistrict as &$rows) {
    usort($rows, function ($a, $b) {
        $c = strcmp($a['date'], $b['date']);
        return $c !== 0 ? $c : strcmp($a['dm_name'], $b['dm_name']);
    });
}
unset($rows);

function writeDistrictSheet(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $heading, array $rows): void {
    $sheet->setCellValue('A1', $heading);

    $headerRow = 3;
    $columns = [
        'Date', 'District Manager', 'Get Order Count', 'TP(s) Assigned', 'No Order Count',
        'Converted (Count)', 'Converted Shops', 'Converted Amount (₹)',
        'Not Converted (Count)', 'Not Converted Shops',
    ];
    $col = 1;
    foreach ($columns as $c) { xlsx_set($sheet, $col, $headerRow, $c); $col++; }
    $lastCol = $col - 1;
    $sheet->mergeCells('A1:' . Coordinate::stringFromColumnIndex($lastCol) . '1');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);

    $headerRange = Coordinate::stringFromColumnIndex(1) . $headerRow . ':' . Coordinate::stringFromColumnIndex($lastCol) . $headerRow;
    $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
    $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('4472C4');
    $sheet->getStyle($headerRange)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $sheet->getStyle($headerRange)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);

    $row = $headerRow + 1;
    $totGet = 0; $totNo = 0; $totConvCnt = 0; $totConvAmt = 0.0; $totNotConvCnt = 0;
    foreach ($rows as $r) {
        xlsx_set($sheet, 1, $row, date('d-m-Y', strtotime($r['date'])));
        xlsx_set($sheet, 2, $row, $r['dm_name']);
        xlsx_set($sheet, 3, $row, $r['get']);
        xlsx_set($sheet, 4, $row, $r['tp_names']);
        xlsx_set($sheet, 5, $row, $r['no']);
        xlsx_set($sheet, 6, $row, $r['conv_cnt']);
        xlsx_set($sheet, 7, $row, $r['conv_shops']);
        xlsx_set($sheet, 8, $row, $r['conv_amt']);
        xlsx_set($sheet, 9, $row, $r['notconv_cnt']);
        xlsx_set($sheet, 10, $row, $r['notconv_shops']);
        $sheet->getStyle('H' . $row)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle('C' . $row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('C6EFCE');
        $sheet->getStyle('E' . $row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFC7CE');
        $sheet->getStyle('F' . $row . ':H' . $row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('BDD7EE');
        $sheet->getStyle('I' . $row . ':J' . $row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFEB9C');
        $totGet += $r['get']; $totNo += $r['no']; $totConvCnt += $r['conv_cnt']; $totConvAmt += $r['conv_amt']; $totNotConvCnt += $r['notconv_cnt'];
        $row++;
    }
    if ($row > $headerRow + 1) {
        $dataRange = 'A' . ($headerRow + 1) . ':' . Coordinate::stringFromColumnIndex($lastCol) . ($row - 1);
        $sheet->getStyle($dataRange)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        xlsx_set($sheet, 1, $row, 'Total');
        xlsx_set($sheet, 3, $row, $totGet);
        xlsx_set($sheet, 5, $row, $totNo);
        xlsx_set($sheet, 6, $row, $totConvCnt);
        xlsx_set($sheet, 8, $row, $totConvAmt);
        xlsx_set($sheet, 9, $row, $totNotConvCnt);
        $sheet->getStyle('H' . $row)->getNumberFormat()->setFormatCode('#,##0.00');
        $totalRange = 'A' . $row . ':' . Coordinate::stringFromColumnIndex($lastCol) . $row;
        $sheet->getStyle($totalRange)->getFont()->setBold(true);
        $sheet->getStyle($totalRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('A9D08E');
        $sheet->getStyle($totalRange)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $row++;
    } else {
        xlsx_set($sheet, 1, $row, 'No Get Order / No Order activity in this date range.');
    }

    foreach (range(1, $lastCol) as $ci) {
        $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($ci))->setAutoSize(true);
    }
    $sheet->freezePane('A' . ($headerRow + 1));
    $sheet->setAutoFilter('A' . $headerRow . ':' . Coordinate::stringFromColumnIndex($lastCol) . max($headerRow, $row - 1));
}

try {
    $today = date('Y-m-d');

    require_once __DIR__ . '/../shared/SafeSpreadsheetBinder.php'; \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new FemiSafeValueBinder());
    $spreadsheet = new Spreadsheet();
    $spreadsheet->removeSheetByIndex(0);

    $usedSheetNames = [];
    $fromLabel = date('d-m-Y', strtotime($from));
    $toLabel = date('d-m-Y', strtotime($to));
    foreach ($allDistrictNames as $distName) {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle(excelSafeSheetName($distName, $usedSheetNames));
        $heading = 'South Zone — ASM: HARIPRAKASH. P — District: ' . $distName . ' | ' . $fromLabel . ' to ' . $toLabel;
        writeDistrictSheet($sheet, $heading, $rowsByDistrict[$distName] ?? []);
    }
    if ($spreadsheet->getSheetCount() === 0) {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('No Data');
        $sheet->setCellValue('A1', 'No districts found for this ASM.');
    }
    $spreadsheet->setActiveSheetIndex(0);

    $filename = "Hariprakash_SouthZone_DM_Orders_{$today}.xlsx";
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    header('Pragma: public');

    $writer = new Xlsx($spreadsheet);
    $writer->setPreCalculateFormulas(false);
    $writer->save('php://output');
} catch (Exception $e) {
    header('Content-Type: text/plain; charset=utf-8');
    echo "Error generating Excel file: " . $e->getMessage();
    error_log("Excel generation error: " . $e->getMessage());
}

exit;

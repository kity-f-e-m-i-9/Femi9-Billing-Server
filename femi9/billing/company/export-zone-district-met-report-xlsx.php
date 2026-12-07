<?php
// Zone -> District rollup (2026-12-03 user ask, 2026-12-04 widened to show
// everyone, not just "Met") — one Excel PER ZONE (`?zone_id=` GET param
// selects which), one SHEET PER DISTRICT inside that zone, each district
// sheet listing EVERY TP/Stockist with a Status column (Met/Not Met), in 3
// stacked sections on the same sheet:
//   1. Territory Partner — Jul-Nov 2026 flat 5-month target vs purchase
//      (same definition as export-tp-cumulative-target-xlsx.php Sheet 1)
//   2. Territory Partner — June 2026 Join, June-only check
//      (same definition as that file's Sheet 2)
//   3. Stockist — June 2026 Target vs Napkin Purchase
//      (same definition as export-stockist-tp-june-target-xlsx.php)
// A TP assigned to more than one district is listed under EVERY one of
// their districts (their own combined target/purchase figure is shown as-is
// each time — this is rare, confirmed only ~3 TPs in the whole system are
// multi-district).
//
// Usage: ?zone_id=1 (see the zone list printed when zone_id is omitted or
// invalid). Districts come from partner_zones/partner_zone_districts.
declare(strict_types=1);
ini_set('display_errors', '1');
error_reporting(E_ALL);
set_time_limit(300);
ini_set('memory_limit', '512M');

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

require_once("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
require_once("config.php");

$autoloadPath = '../../vendor/autoload.php';
if (!file_exists($autoloadPath)) { die("Composer autoload not found: " . $autoloadPath); }
require_once $autoloadPath;
require_once("include/PartnerZones.php");
ensurePartnerZonesTables($db_conn);

// ============================================================================
// Resolve zone + its districts, or list all zones if zone_id missing/invalid
// ============================================================================
$zoneId = isset($_GET['zone_id']) ? (int)$_GET['zone_id'] : 0;

$zoneRow = null;
if ($zoneId > 0) {
    $stmt = $db_conn->prepare("SELECT id, name FROM partner_zones WHERE id = ?");
    $stmt->bind_param('i', $zoneId);
    $stmt->execute();
    $zoneRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

if (!$zoneRow) {
    header('Content-Type: text/plain; charset=utf-8');
    echo "Give a valid ?zone_id=. Available zones:\n\n";
    $res = $db_conn->query("SELECT id, name FROM partner_zones ORDER BY id");
    while ($r = $res->fetch_assoc()) {
        echo $r['id'] . " = " . $r['name'] . "  ->  ?zone_id=" . $r['id'] . "\n";
    }
    exit;
}

$zoneDistricts = []; // district name (as stored in partner_location_nodes) list for this zone
$stmt = $db_conn->prepare("
    SELECT pln.name AS dn
    FROM partner_zone_districts pzd
    INNER JOIN partner_location_nodes pln ON pln.id = pzd.district_node_id
    WHERE pzd.zone_id = ?
    ORDER BY pln.name
");
$stmt->bind_param('i', $zoneId);
$stmt->execute();
$res = $stmt->get_result();
while ($r = $res->fetch_assoc()) { $zoneDistricts[] = $r['dn']; }
$stmt->close();

if (empty($zoneDistricts)) {
    header('Content-Type: text/plain; charset=utf-8');
    echo "Zone '" . $zoneRow['name'] . "' (id={$zoneId}) has no districts assigned in partner_zone_districts.";
    exit;
}

// ============================================================================
// SECTION 1 — Territory Partner, Jul-Nov 2026 flat 5-month (Met only)
// Same formula as export-tp-cumulative-target-xlsx.php Sheet 1.
// ============================================================================
$period_start = '2026-07-01';
$period_end   = '2026-11-30';

function monthsCovered_zd(string $joinDate, string $periodEnd): int {
    $joinMonthStart = date('Y-m-01', strtotime($joinDate));
    $endMonthStart  = date('Y-m-01', strtotime($periodEnd));
    $months = 0;
    $cursor = strtotime($joinMonthStart);
    $endTs  = strtotime($endMonthStart);
    while ($cursor <= $endTs) { $months++; $cursor = strtotime('+1 month', $cursor); }
    return $months;
}

// 2026-12-03 user correction: "purchase" (tp_invoices) replaced with
// "Total Advance" everywhere in this report — how much the TP actually
// PAID as advance for Napkin (tp_advance_payments, product_type='napkin'),
// same basis now used in export-tp-cumulative-target-xlsx.php.
function tpTotalPurchase_zd(mysqli $db_conn, int $tpId, string $spanStart, string $spanEnd): float {
    $stmt = $db_conn->prepare("
        SELECT COALESCE(SUM(amount), 0) AS total FROM tp_advance_payments
        WHERE territory_partner_id = ? AND product_type = 'napkin' AND deleted_at IS NULL
          AND payment_date BETWEEN ? AND ?
    ");
    $stmt->bind_param('iss', $tpId, $spanStart, $spanEnd);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (float)$row['total'];
}

$tps = [];
$res = $db_conn->query("
    SELECT tp.id, tp.tp_id AS tp_code, tp.name, tp.mobile, tp.is_active, tp.created_at,
           GROUP_CONCAT(DISTINCT district.name ORDER BY district.name SEPARATOR ', ') AS district_names,
           COALESCE(SUM(leaf.target_amount), 0) AS monthly_target
    FROM territory_partners tp
    LEFT JOIN territory_partner_locations tpl ON tpl.territory_partner_id = tp.id
    LEFT JOIN partner_location_nodes leaf     ON leaf.id = tpl.location_id
    LEFT JOIN partner_location_nodes taluk    ON taluk.id = leaf.parent_id
    LEFT JOIN partner_location_nodes division ON division.id = taluk.parent_id
    LEFT JOIN partner_location_nodes district ON district.id = division.parent_id
    WHERE tp.deleted_at IS NULL
    GROUP BY tp.id
    HAVING monthly_target > 0
");
while ($r = $res->fetch_assoc()) { $tps[] = $r; }

$flatMonths = monthsCovered_zd($period_start, $period_end);
$juneStart = '2026-06-01';
$juneEnd   = '2026-06-30';

$tpJulNovMetRows = [];   // Section 1
$tpJuneMetRows   = [];   // Section 2
foreach ($tps as $t) {
    $joinDate = $t['created_at'];
    if (empty($joinDate) || strtotime($joinDate) > strtotime($period_end)) { continue; }
    $districtNames = array_filter(array_map('trim', explode(',', (string)$t['district_names'])));

    $totalTarget = (float)$t['monthly_target'] * $flatMonths;
    $purchased   = tpTotalPurchase_zd($db_conn, (int)$t['id'], $period_start, $period_end);
    if ($totalTarget > 0) {
        $pct = round($purchased / $totalTarget * 100, 1);
        $met = $purchased >= $totalTarget;
        $tpJulNovMetRows[] = [
            'name' => $t['name'], 'code' => $t['tp_code'], 'mobile' => $t['mobile'],
            'districts' => $districtNames, 'target' => $totalTarget, 'purchased' => $purchased, 'pct' => $pct,
            'status' => $met ? 'Met' : 'Not Met',
        ];
    }

    if (strtotime($joinDate) >= strtotime($juneStart) && strtotime($joinDate) <= strtotime($juneEnd)) {
        $juneTarget = (float)$t['monthly_target'];
        $junePurchased = tpTotalPurchase_zd($db_conn, (int)$t['id'], $juneStart, $juneEnd);
        if ($juneTarget > 0) {
            $pct = round($junePurchased / $juneTarget * 100, 1);
            $met = $junePurchased >= $juneTarget;
            $tpJuneMetRows[] = [
                'name' => $t['name'], 'code' => $t['tp_code'], 'mobile' => $t['mobile'],
                'districts' => $districtNames, 'target' => $juneTarget, 'purchased' => $junePurchased, 'pct' => $pct,
                'status' => $met ? 'Met' : 'Not Met',
            ];
        }
    }
}

// ============================================================================
// SECTION 3 — Stockist, June 2026 (Met only)
// 2026-12-03 user correction: "purchase" (user_invoice_items) replaced
// with "Total Advance" — advance_payments, from_user_type='stockiest'.
// Stockists only ever deal in Napkin (confirmed: zero Diaper rows anywhere
// in user_invoice_items for to_user_type='stockiest') and this table has
// no product_type/category column, so no extra filter needed.
// ============================================================================
function stockistNapkinPurchase_zd(mysqli $db_conn, string $tempId, string $monthStart, string $monthEnd): float {
    $stmt = $db_conn->prepare("
        SELECT COALESCE(SUM(amount), 0) AS total FROM advance_payments
        WHERE from_user_type = 'stockiest' AND from_user_id = ? AND deleted_at IS NULL
          AND payment_date BETWEEN ? AND ?
    ");
    $stmt->bind_param('sss', $tempId, $monthStart, $monthEnd);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (float)$row['total'];
}

$stockists = [];
$resSt = $db_conn->query("
    SELECT s.temp_id, s.name, s.mobile_number, d.dist_name,
           COALESCE(sc.target_amount, 0) AS monthly_target
    FROM stockiest s
    LEFT JOIN stockist_referral sr ON sr.stockist_id = s.temp_id
    LEFT JOIN stockist_category sc ON sc.id = sr.st_cat_id
    LEFT JOIN district d ON d.id = s.district_id
    WHERE s.deleted_at IS NULL
    HAVING monthly_target > 0
");
while ($r = $resSt->fetch_assoc()) { $stockists[] = $r; }

$stockistMetRows = [];
foreach ($stockists as $s) {
    $target    = (float)$s['monthly_target'];
    $purchased = stockistNapkinPurchase_zd($db_conn, $s['temp_id'], $juneStart, $juneEnd);
    if ($target > 0) {
        $pct = round($purchased / $target * 100, 1);
        $met = $purchased >= $target;
        $stockistMetRows[] = [
            'name' => $s['name'], 'code' => $s['temp_id'], 'mobile' => $s['mobile_number'],
            'district' => trim((string)($s['dist_name'] ?? '')), 'target' => $target, 'purchased' => $purchased, 'pct' => $pct,
            'status' => $met ? 'Met' : 'Not Met',
        ];
    }
}

// 2026-12-04 user ask: within each section, sort rows highest % Achieved first.
usort($tpJulNovMetRows, fn($a, $b) => $b['pct'] <=> $a['pct']);
usort($tpJuneMetRows,   fn($a, $b) => $b['pct'] <=> $a['pct']);
usort($stockistMetRows, fn($a, $b) => $b['pct'] <=> $a['pct']);

// ============================================================================
// WRITE ONE WORKBOOK, ONE SHEET PER DISTRICT IN THIS ZONE
// ============================================================================
function writeSectionTable(Spreadsheet $spreadsheet, $sheet, int &$row, string $sectionTitle, array $rows, array $headers, callable $rowMapper): void {
    $sheet->setCellValue("A{$row}", $sectionTitle);
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(12);
    $row++;

    $headerRow = $row;
    $col = 'A';
    foreach ($headers as $h) { $sheet->setCellValue($col . $headerRow, $h); $col++; }
    $lastCol = chr(ord('A') + count($headers) - 1);
    $sheet->getStyle("A{$headerRow}:{$lastCol}{$headerRow}")->getFont()->setBold(true);
    $sheet->getStyle("A{$headerRow}:{$lastCol}{$headerRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E2F3');
    $row++;

    if (empty($rows)) {
        $sheet->setCellValue("A{$row}", 'No records for this district.');
        $sheet->getStyle("A{$row}")->getFont()->setItalic(true);
        $row++;
    } else {
        foreach ($rows as $r) {
            $col = 'A';
            foreach ($rowMapper($r) as $v) { $sheet->setCellValue($col . $row, $v); $col++; }
            $row++;
        }
    }
    $row++; // blank separator row
}

$spreadsheet = new Spreadsheet();
$spreadsheet->removeSheetByIndex(0);

$sheetIdx = 0;
foreach ($zoneDistricts as $districtName) {
    $districtKeyLower = strtolower(trim($districtName));

    $tp1 = array_values(array_filter($tpJulNovMetRows, function ($r) use ($districtKeyLower) {
        foreach ($r['districts'] as $d) { if (strtolower($d) === $districtKeyLower) return true; }
        return false;
    }));
    $tp2 = array_values(array_filter($tpJuneMetRows, function ($r) use ($districtKeyLower) {
        foreach ($r['districts'] as $d) { if (strtolower($d) === $districtKeyLower) return true; }
        return false;
    }));
    $st = array_values(array_filter($stockistMetRows, function ($r) use ($districtKeyLower) {
        return strtolower($r['district']) === $districtKeyLower;
    }));

    $sheet = $spreadsheet->createSheet($sheetIdx);
    $safeName = substr(preg_replace('/[\[\]\*\/\\\\\?\:]/', '', $districtName), 0, 31) ?: ('District' . $sheetIdx);
    $sheet->setTitle($safeName);

    $sheet->setCellValue('A1', 'Zone: ' . $zoneRow['name'] . '  |  District: ' . $districtName);
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
    $row = 3;

    writeSectionTable(
        $spreadsheet, $sheet, $row,
        'Territory Partner - Jul-Nov 2026',
        $tp1,
        ['TP Name', 'TP Code', 'Mobile', 'Target', 'Total Advance', '% Achieved', 'Status'],
        fn($r) => [$r['name'], $r['code'], $r['mobile'], $r['target'], $r['purchased'], $r['pct'] . '%', $r['status']]
    );
    writeSectionTable(
        $spreadsheet, $sheet, $row,
        'Territory Partner - June 2026 Join, June Check',
        $tp2,
        ['TP Name', 'TP Code', 'Mobile', 'Target', 'Total Advance', '% Achieved', 'Status'],
        fn($r) => [$r['name'], $r['code'], $r['mobile'], $r['target'], $r['purchased'], $r['pct'] . '%', $r['status']]
    );
    writeSectionTable(
        $spreadsheet, $sheet, $row,
        'Stockist - June 2026',
        $st,
        ['Stockist Name', 'Stockist Code', 'Mobile', 'Target', 'Total Advance', '% Achieved', 'Status'],
        fn($r) => [$r['name'], $r['code'], $r['mobile'], $r['target'], $r['purchased'], $r['pct'] . '%', $r['status']]
    );

    foreach (['A','B','C','D','E','F','G'] as $c) { $sheet->getColumnDimension($c)->setWidth(22); }
    $sheet->freezePane('A4');
    $sheetIdx++;
}

$spreadsheet->setActiveSheetIndex(0);

$safeZoneName = preg_replace('/[^A-Za-z0-9]+/', '_', $zoneRow['name']);
$filename = 'Zone_' . $safeZoneName . '_District_Met_Report.xlsx';
if (ob_get_length()) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');

$writer = new XlsxWriter($spreadsheet);
$writer->setPreCalculateFormulas(false);
$writer->save('php://output');
exit;

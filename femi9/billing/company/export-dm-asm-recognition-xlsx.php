<?php
// DM & ASM Monthly Performance Recognition Categories — user request
// 2026-12-21 (pasted category list): ranks every active DM/ASM/Zone for the
// 7 award categories the company gave, each as its own sheet with a Rank
// column and the top 3 rows gold/silver/bronze highlighted. Reuses the SAME
// Napkin(Femi9)/Diaper(Lumi9) Achieved definitions and TP/district scoping
// export-dm-performance-xlsx.php and marketing/include/KpiDataPrep.php
// already use (district-scoped TP Invoice Amount for Napkin "Femi9" —
// TP-direct + Get-Order-converted for Diaper "Lumi9") — not a second,
// independently-maintained copy of that logic.
//
// Sheets (?from_date/?to_date for the 5 month-to-date sheets, default
// 1st-of-month..today; ?week_from/?week_to for the 2 "This Week" sheets,
// default last 10 days..today):
//   1. DM - Combined Sales (Femi9+Lumi9)
//   2. DM - Femi9 Achievement %
//   3. DM - Femi9 Sales Value
//   4. ASM - Lumi9 Achievement (Zone-wise)
//   5. ASM - Femi9 Achievement (Zone-wise)
//   6. This Week - Top 3 DM (Lumi9)
//   7. This Week - Top 3 Zone (Lumi9)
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

require_once __DIR__ . '/include/PartnerZones.php';
require_once __DIR__ . '/../marketing/include/AssignedLocations.php';
require_once __DIR__ . '/../marketing/include/MsDistrictScope.php';
require_once __DIR__ . '/../marketing/include/TpInvoiceAmount.php';

function rxValidateDate(?string $date, string $default): string {
    if (empty($date)) return $default;
    $ts = strtotime($date);
    return ($ts === false) ? $default : date('Y-m-d', $ts);
}
$fromDate = rxValidateDate($_GET['from_date'] ?? null, date('Y-m-01'));
$toDate   = rxValidateDate($_GET['to_date'] ?? null, date('Y-m-d'));
if ($fromDate > $toDate) { [$fromDate, $toDate] = [$toDate, $fromDate]; }

$weekFrom = rxValidateDate($_GET['week_from'] ?? null, date('Y-m-d', strtotime('-9 days')));
$weekTo   = rxValidateDate($_GET['week_to'] ?? null, date('Y-m-d'));
if ($weekFrom > $weekTo) { [$weekFrom, $weekTo] = [$weekTo, $weekFrom]; }

// Napkin+Diaper achieved for one TP set, filtered by the SAME "invoice's own
// resolved district NAME is one of this ms_id's own assigned district names"
// rule marketing/dashboard.php's own "Napkin/Diaper Invoice Amount" tiles use
// (dashboard.php ~line 988-1063) — LEFT JOIN shop (not STRAIGHT_JOIN), so an
// invoice whose to_user_id has no matching `shop` row still counts (via the
// single-district-TP fallback name), same as that tile does. This is
// deliberately NOT getTpInvoiceAmountForDistricts()/getTpDiaperInvoiceAmount
// ForDistricts() (TpInvoiceAmount.php) — those inner-join shop and so drop
// such an invoice entirely; they're what Target/Achievement-% KPIs use
// instead. 2026-12-21, user-reported: an orphaned invoice with no shop row
// (TP's own district still resolved it to ERODE) made this file disagree
// with the dashboard tile by exactly that invoice's amount (LOGESH A, ₹2,280).
function rxAchievedForDashboardTiles($db_conn, array $tpIds, array $districtNames, string $from, string $to): array {
    if (empty($tpIds) || empty($districtNames)) { return ['napkin' => 0.0, 'diaper' => 0.0]; }
    $idList = implode(',', array_map('intval', $tpIds));
    $fallbackCase = buildSingleDistrictFallbackCaseSql($db_conn, $tpIds);
    $stmt = $db_conn->prepare("
        SELECT COALESCE(fd.name, idn.name) AS inv_district,
               COALESCE((
                   SELECT SUM(uii.total) FROM user_invoice_items uii
                   JOIN products p ON p.id = uii.pr_id
                   WHERE uii.inv_id = ui.inv_id AND p.category = 'napkin'
               ), 0) AS napkin_total,
               COALESCE((
                   SELECT SUM(uii.total) FROM user_invoice_items uii
                   JOIN products p ON p.id = uii.pr_id
                   WHERE uii.inv_id = ui.inv_id AND p.category = 'diaper'
               ), 0) AS diaper_total
        FROM user_invoice ui
        JOIN territory_partners tp ON tp.id = ui.from_user_id
        LEFT JOIN shop s ON s.temp_id = ui.to_user_id
        LEFT JOIN partner_location_nodes idn ON idn.id = COALESCE(ui.invoice_district_id, s.district_id) AND idn.depth = 3
        LEFT JOIN partner_location_nodes fd ON fd.id = $fallbackCase
        WHERE ui.from_user_type='territory_partner' AND ui.to_user_type='shop' AND ui.from_user_id IN ($idList)
          AND ui.`date` BETWEEN ? AND ?
    ");
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $namesLower = array_map('mb_strtolower', $districtNames);
    $napkin = 0.0; $diaper = 0.0;
    foreach ($rows as $r) {
        if (in_array(mb_strtolower($r['inv_district'] ?? ''), $namesLower, true)) {
            $napkin += (float)$r['napkin_total'];
            $diaper += (float)$r['diaper_total'];
        }
    }
    return ['napkin' => $napkin, 'diaper' => $diaper];
}

// Per-ms_id Napkin(Femi9)/Diaper(Lumi9) achieved + target, for one date
// range — the single building block every DM/ASM sheet below rolls up.
function rxMsFigures($db_conn, int $msId, string $from, string $to): array {
    $scopeNodes = getMsAssignedTargetScopeNodes($db_conn, $msId);
    if (empty($scopeNodes)) {
        return ['target' => 0.0, 'napkin' => 0.0, 'diaper' => 0.0, 'districts' => []];
    }
    $scopeIds = array_column($scopeNodes, 'id');
    $target = (float)(getMsNodeTargetAndFirkaStats($db_conn, $scopeIds)['district_total_target'] ?? 0);
    $tpIds = getMsNodeTpIds($db_conn, $scopeIds, true);
    $districtNames = array_column(getMsAssignedDistricts($db_conn, $msId), 'name');
    if (empty($tpIds) || empty($districtNames)) {
        return ['target' => $target, 'napkin' => 0.0, 'diaper' => 0.0, 'districts' => $districtNames];
    }
    $achieved = rxAchievedForDashboardTiles($db_conn, $tpIds, $districtNames, $from, $to);
    return ['target' => $target, 'napkin' => $achieved['napkin'], 'diaper' => $achieved['diaper'], 'districts' => $districtNames];
}

// ── Org tree (every active DM + ASM) ────────────────────────────────────
$staffRows = $db_conn->query("
    SELECT id, ms_name, manager_id, team_level_id
    FROM marketing_staff
    WHERE account_status = 'active' AND deleted_at IS NULL AND team_level_id IN (2,3)
    ORDER BY ms_name ASC
")->fetch_all(MYSQLI_ASSOC);
$byManager = [];
foreach ($staffRows as $row) {
    $mgrKey = $row['manager_id'] ? (int)$row['manager_id'] : 0;
    $byManager[$mgrKey][] = $row;
}
$allIds = array_map(fn($r) => (int)$r['id'], $staffRows);

// ── Zone lookup — which partner_zones zone an ms_id's own districts mostly
// fall into (by district-name overlap), same name-matching PartnerZones.php
// / marketing/dashboard.php's own Zone-wise Target Rollup already use.
ensurePartnerZonesTables($db_conn);
$allZones = $db_conn->query("SELECT id, name FROM partner_zones ORDER BY name ASC")->fetch_all(MYSQLI_ASSOC);
$zoneDistrictNamesById = [];
foreach ($allZones as $z) {
    $zoneDistrictNamesById[(int)$z['id']] = array_map(
        fn($n) => mb_strtolower(trim($n)),
        getZoneDistrictNames($db_conn, (int)$z['id'])
    );
}
function rxBestZoneName(array $districtNames, array $allZones, array $zoneDistrictNamesById): string {
    $own = array_map(fn($n) => mb_strtolower(trim($n)), $districtNames);
    $best = null; $bestCount = 0;
    foreach ($allZones as $z) {
        $zid = (int)$z['id'];
        $overlap = count(array_intersect($own, $zoneDistrictNamesById[$zid] ?? []));
        if ($overlap > $bestCount) { $bestCount = $overlap; $best = $z['name']; }
    }
    return $best ?? '-';
}

// ── Pull figures for every DM/ASM for the month-to-date range ───────────
$figuresByMsId = [];
$districtsByMsId = [];
foreach ($allIds as $id) {
    $f = rxMsFigures($db_conn, $id, $fromDate, $toDate);
    $figuresByMsId[$id] = $f;
    $districtsByMsId[$id] = $f['districts'];
}

// Every DM id under an ASM (recursive, though in practice one level deep —
// $byManager only has team_level_id IN (2,3) rows).
function rxCollectDescendantIds(int $id, array $byManager): array {
    $ids = [];
    foreach (($byManager[$id] ?? []) as $child) {
        $cid = (int)$child['id'];
        $ids[] = $cid;
        $ids = array_merge($ids, rxCollectDescendantIds($cid, $byManager));
    }
    return $ids;
}

// ASM-level Target/Achieved — merges the ASM's OWN scope nodes with every
// DM-below-them's own scope nodes, DEDUPED, then computes target/TP-set/
// achieved ONCE on that merged set — the exact same "statsScopeIds" pattern
// marketing/dashboard.php uses for an ASM's own dashboard
// (array_unique(array_merge($scopeIds, $teamScopeIds)), ~line 334). This is
// NOT "ASM's own target + sum of each DM's own target": an ASM is very often
// assigned the SAME districts her own DMs are individually assigned within,
// so adding them separately double/triple-counts that district's target —
// confirmed 2026-12-21 (Hariprakash P's own dashboard showed Napkin Target
// ₹31,05,000 for his 9 districts; the old sum-of-child-targets version of
// this sheet showed ₹55,90,000 for the same ASM/date range).
function rxAsmMergedFigures($db_conn, int $asmId, array $byManager, string $from, string $to): array {
    $ownNodes = getMsAssignedTargetScopeNodes($db_conn, $asmId);
    $mergedScopeIds = array_column($ownNodes, 'id');
    foreach (rxCollectDescendantIds($asmId, $byManager) as $dmId) {
        $dmNodes = getMsAssignedTargetScopeNodes($db_conn, $dmId);
        $mergedScopeIds = array_merge($mergedScopeIds, array_column($dmNodes, 'id'));
    }
    $mergedScopeIds = array_values(array_unique($mergedScopeIds));
    if (empty($mergedScopeIds)) {
        return ['target' => 0.0, 'napkin' => 0.0, 'diaper' => 0.0];
    }
    $target = (float)(getMsNodeTargetAndFirkaStats($db_conn, $mergedScopeIds)['district_total_target'] ?? 0);
    $tpIds = getMsNodeTpIds($db_conn, $mergedScopeIds, true);
    $districtIds = districtIdsFromScopeNodeIds($db_conn, $mergedScopeIds);
    $districtNames = [];
    if (!empty($districtIds)) {
        $didList = implode(',', array_map('intval', $districtIds));
        $resDn = $db_conn->query("SELECT name FROM partner_location_nodes WHERE id IN ($didList) AND depth = 3");
        while ($r = $resDn->fetch_assoc()) { $districtNames[] = $r['name']; }
    }
    if (empty($tpIds) || empty($districtNames)) {
        return ['target' => $target, 'napkin' => 0.0, 'diaper' => 0.0];
    }
    $achieved = rxAchievedForDashboardTiles($db_conn, $tpIds, $districtNames, $from, $to);
    return ['target' => $target, 'napkin' => $achieved['napkin'], 'diaper' => $achieved['diaper']];
}

// Pull figures for the "This Week" range separately (different window).
$weekFiguresByMsId = [];
foreach ($allIds as $id) {
    $weekFiguresByMsId[$id] = rxMsFigures($db_conn, $id, $weekFrom, $weekTo);
}

// ── Spreadsheet scaffolding — ranked sheet with Rank column + gold/silver/
// bronze highlight on rows 1-3, same header-fill/freeze-pane/autofilter
// conventions as export-dm-performance-xlsx.php's writeSheet().
$spreadsheet = new Spreadsheet();
$HEADER_FILL = '2563EB';
$NUMFMT = '#,##0.00';
$MEDALS = ['FFFFD700', 'FFC0C0C0', 'FFCD7F32']; // gold, silver, bronze

function rxWriteRankedSheet($sheet, string $title, array $headers, array $rows, int $sortCol, string $numFmt, string $headerFill, array $medals): void {
    usort($rows, fn($a, $b) => $b[$sortCol] <=> $a[$sortCol]);

    $sheet->setTitle($title);
    $allHeaders = array_merge(['Rank'], $headers);
    foreach ($allHeaders as $i => $label) {
        $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
        $sheet->setCellValue("{$col}1", $label);
    }
    $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($allHeaders));
    $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
        'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF' . $headerFill]],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'wrapText' => true],
    ]);
    $sheet->getRowDimension(1)->setRowHeight(26);

    $r = 2;
    foreach ($rows as $rank0 => $row) {
        $rank = $rank0 + 1;
        $sheet->setCellValue("A{$r}", $rank);
        foreach ($row as $i => $val) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 2);
            $sheet->setCellValue("{$col}{$r}", $val);
            if ($i === $sortCol && is_numeric($val)) {
                $sheet->getStyle("{$col}{$r}")->getNumberFormat()->setFormatCode($numFmt);
            }
        }
        if ($rank <= 3) {
            $sheet->getStyle("A{$r}:{$lastCol}{$r}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $medals[$rank - 1]]],
            ]);
        }
        $r++;
    }
    $lastRow = $r - 1;
    if ($lastRow >= 1) { $sheet->setAutoFilter("A1:{$lastCol}{$lastRow}"); }
    $sheet->freezePane('B2');
    $sheet->getColumnDimension('A')->setWidth(8);
    $sheet->getColumnDimension('B')->setWidth(26);
    foreach (range('C', $lastCol) as $col) { $sheet->getColumnDimension($col)->setWidth(22); }
}

// ── Sheet 1: DM - Combined Sales Value (Femi9 + Lumi9) ──────────────────
$rows1 = [];
foreach ($staffRows as $row) {
    if ((int)$row['team_level_id'] !== 3) { continue; }
    $id = (int)$row['id'];
    $f = $figuresByMsId[$id];
    $combined = $f['napkin'] + $f['diaper'];
    $rows1[] = [$row['ms_name'], implode(', ', $districtsByMsId[$id]), round($f['napkin'], 2), round($f['diaper'], 2), round($combined, 2)];
}
$sheet1 = $spreadsheet->getActiveSheet();
rxWriteRankedSheet($sheet1, 'DM Combined Sales', ['DM Name', 'Districts', 'Femi9 (Napkin)', 'Lumi9 (Diaper)', 'Combined Value'], $rows1, 4, $NUMFMT, $HEADER_FILL, $MEDALS);

// ── Sheet 2: DM - Highest Femi9 Sales Achievement (%) ───────────────────
$rows2 = [];
foreach ($staffRows as $row) {
    if ((int)$row['team_level_id'] !== 3) { continue; }
    $id = (int)$row['id'];
    $f = $figuresByMsId[$id];
    $pct = $f['target'] > 0 ? round(($f['napkin'] / $f['target']) * 100, 2) : 0.0;
    $rows2[] = [$row['ms_name'], implode(', ', $districtsByMsId[$id]), round($f['target'], 2), round($f['napkin'], 2), $pct];
}
$sheet2 = $spreadsheet->createSheet();
rxWriteRankedSheet($sheet2, 'DM Femi9 Achievement %', ['DM Name', 'Districts', 'Femi9 Target', 'Femi9 Achieved', 'Achievement %'], $rows2, 4, $NUMFMT, $HEADER_FILL, $MEDALS);

// ── Sheet 3: DM - Highest Femi9 Monthly Sales Achievement Value ─────────
$rows3 = [];
foreach ($staffRows as $row) {
    if ((int)$row['team_level_id'] !== 3) { continue; }
    $id = (int)$row['id'];
    $f = $figuresByMsId[$id];
    $rows3[] = [$row['ms_name'], implode(', ', $districtsByMsId[$id]), round($f['target'], 2), round($f['napkin'], 2)];
}
$sheet3 = $spreadsheet->createSheet();
rxWriteRankedSheet($sheet3, 'DM Femi9 Sales Value', ['DM Name', 'Districts', 'Femi9 Target', 'Femi9 Achieved Value'], $rows3, 3, $NUMFMT, $HEADER_FILL, $MEDALS);

// ── Sheet 4/5: ASM - Highest Lumi9 / Femi9 Sales Achievement (Zone-wise) ─
$rows4 = []; $rows5 = [];
foreach ($staffRows as $row) {
    if ((int)$row['team_level_id'] !== 2) { continue; }
    $id = (int)$row['id'];
    $sum = rxAsmMergedFigures($db_conn, $id, $byManager, $fromDate, $toDate);
    $zoneName = rxBestZoneName($districtsByMsId[$id] ?? [], $allZones, $zoneDistrictNamesById);
    $diaperPct = 0.0; // Diaper has no per-zone target in this system; ranked by value.
    $napkinPct = $sum['target'] > 0 ? round(($sum['napkin'] / $sum['target']) * 100, 2) : 0.0;
    $rows4[] = [$row['ms_name'], $zoneName, round($sum['diaper'], 2)];
    $rows5[] = [$row['ms_name'], $zoneName, round($sum['target'], 2), round($sum['napkin'], 2), $napkinPct];
}
$sheet4 = $spreadsheet->createSheet();
rxWriteRankedSheet($sheet4, 'ASM Lumi9 Zone-wise', ['ASM Name', 'Zone', 'Lumi9 Achieved Value'], $rows4, 2, $NUMFMT, $HEADER_FILL, $MEDALS);
$sheet5 = $spreadsheet->createSheet();
rxWriteRankedSheet($sheet5, 'ASM Femi9 Zone-wise', ['ASM Name', 'Zone', 'Femi9 Target', 'Femi9 Achieved', 'Achievement %'], $rows5, 4, $NUMFMT, $HEADER_FILL, $MEDALS);

// ── Sheet 6: This Week - Top 3 DM (Lumi9) ───────────────────────────────
$rows6 = [];
foreach ($staffRows as $row) {
    if ((int)$row['team_level_id'] !== 3) { continue; }
    $id = (int)$row['id'];
    $f = $weekFiguresByMsId[$id];
    $rows6[] = [$row['ms_name'], implode(', ', $districtsByMsId[$id]), round($f['diaper'], 2)];
}
$sheet6 = $spreadsheet->createSheet();
rxWriteRankedSheet($sheet6, 'Week Top DM Lumi9', ['DM Name', 'Districts', 'Lumi9 Value (' . $weekFrom . ' to ' . $weekTo . ')'], $rows6, 2, $NUMFMT, $HEADER_FILL, $MEDALS);

// ── Sheet 7: This Week - Top 3 Zone (Lumi9) — zone's own TP set (every TP
// whose assigned_district falls in that zone), not the ASM-subtree
// approximation sheets 4/5 use, so a zone still counts every TP in it
// regardless of current DM/ASM staffing — same rule marketing/dashboard.php's
// own Zone-wise Target Rollup already applies to Target.
$rows7 = [];
foreach ($allZones as $z) {
    $zoneId = (int)$z['id'];
    $zoneDistrictIds = getZoneDistrictNodeIds($db_conn, $zoneId);
    $zoneTpIds = getZoneTpIds($db_conn, $zoneId, true);
    $diaper = (empty($zoneDistrictIds) || empty($zoneTpIds)) ? 0.0 : getTpDiaperInvoiceAmountForDistricts($db_conn, $zoneTpIds, $zoneDistrictIds, $weekFrom, $weekTo);
    $rows7[] = [$z['name'], round($diaper, 2)];
}
$sheet7 = $spreadsheet->createSheet();
rxWriteRankedSheet($sheet7, 'Week Top Zone Lumi9', ['Zone', 'Lumi9 Value (' . $weekFrom . ' to ' . $weekTo . ')'], $rows7, 1, $NUMFMT, $HEADER_FILL, $MEDALS);

$spreadsheet->setActiveSheetIndex(0);

while (ob_get_level() > 0) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="dm-asm-recognition-' . $fromDate . '-to-' . $toDate . '.xlsx"');
header('Cache-Control: max-age=0');
$writer = new XlsxWriter($spreadsheet);
$writer->save('php://output');
exit;

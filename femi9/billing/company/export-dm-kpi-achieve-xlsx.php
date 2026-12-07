<?php
// DM KPI — Weekly Target Achievement (Q) + Early Month Target Achievement (V)
// live-data export — 2026-12-07, user-requested. Their own master "DM KPI
// Report" workbook (a hand-built scorecard, District Sales Target / District
// Over-Achievement / Weekly Target / Early Month Target Ach / etc. per the
// company's "KPI Structure - District Manager" PDF) had these two columns
// blank for almost every district, and the user explicitly asked NOT to use
// this machine's local XAMPP DB (known to drift from live — see CLAUDE.md) to
// fill them, but to get a page they can run on the live server itself so the
// numbers are real. Row order/district list/DM names below are copied
// verbatim from that workbook so the output lines up with it row-for-row.
//
// Definitions, per the PDF + the user's own clarification this session:
//   - "Prod Ach" / district turnover = napkin-only TP Invoice Amount
//     (territory_partner -> shop, category='napkin'), same district
//     attribution rule as marketing/include/TpInvoiceAmount.php
//     (COALESCE(invoice_district_id, shop.district_id), with the
//     single-district-TP override for a TP whose shop.district_id has gone
//     stale after a Firka reassignment) — just rooted at a plain district
//     name here instead of a TP-id/ms-id set, since this report is one row
//     per district, not per DM-subtree.
//   - Weekly Target Achievement: the month is split into 4 fixed chunks
//     (Weekly Plan = Target/4); a week counts as "Done" if that week's own
//     achieved amount is >= 95% of Weekly Plan. "Weeks Achieved" is the count
//     of such weeks (0-4) — this is column Q in the user's sheet.
//   - Early Month Target Achievement: the day in the range the district's
//     cumulative achieved first reaches the full Target; scored by how many
//     days BEFORE the last day of the range that happened — 1 day
//     before=1, 2=2, 3=3, 4+ days before=5 (bonus, no "4" tier) — this is
//     column V in the user's sheet. Never reached in range = 0.
declare(strict_types=1);
ini_set('display_errors', '1');
error_reporting(E_ALL);
set_time_limit(300);
ini_set('memory_limit', '512M');

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

// TEMP diagnostic wrapper (2026-12-07) — registered BEFORE anything else now
// (an earlier version of this file registered these AFTER checksession.php/
// config.php/requirePermission(), so a fatal in any of those three never got
// caught by either the handler or the shutdown function — exactly what was
// happening: requirePermission('ms') was being called without ever requiring
// include/PermissionCheck.php, the file that actually defines it, unlike
// every other company/export-*.php page. That's a fatal "call to undefined
// function" on live, fast and silent, before this diagnostic code even
// existed yet in memory — explains the quick, blank, unlogged 500s).
set_error_handler(function($errno, $errstr, $errfile, $errline) {
    if (!(error_reporting() & $errno)) { return false; }
    throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
});
register_shutdown_function(function() {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) { header('Content-Type: text/plain'); }
        echo "FATAL: {$e['message']} in {$e['file']}:{$e['line']}\n";
    }
});

try {

require_once("checksession.php");
require_once("config.php");
require_once("include/PermissionCheck.php");
requirePermission('ms');

$autoloadPath = '../../vendor/autoload.php';
if (!file_exists($autoloadPath)) { die("Composer autoload not found: " . $autoloadPath); }
require_once $autoloadPath;
require_once __DIR__ . '/../shared/SafeSpreadsheetBinder.php';
require_once __DIR__ . '/../marketing/include/MsDistrictScope.php';
require_once __DIR__ . '/../marketing/include/TpInvoiceAmount.php';
\PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new FemiSafeValueBinder());

function validateDate_dmkpi(?string $d, string $fallback): string {
    if ($d && DateTime::createFromFormat('Y-m-d', $d) !== false) { return $d; }
    return $fallback;
}
$from = validateDate_dmkpi($_GET['from'] ?? null, date('Y-m-01'));
$to   = validateDate_dmkpi($_GET['to'] ?? null, date('Y-m-t'));

// [sheet district name (as typed in the user's workbook) => ASM / DM name], in the
// user's own sheet row order. Blank DM/ASM = the workbook left that row's DM
// blank (vacant/no DM assigned at the time the sheet was built) — still
// computed, since the district's own achievement doesn't depend on a named DM.
$rows = [
    ['CHENNAI','DURAIMURUGAN','PRABHU'],
    ['RANIPET','DURAIMURUGAN','MURALI SELVAM'],
    ['TIRUVALLUR','DURAIMURUGAN',''],
    ['CHENGALPATTU','DURAIMURUGAN','PRAKASHRAJ'],
    ['KANCHEEPURAM','DURAIMURUGAN',''],
    ['CUDDLORE','ARAVINDAN','PRABHAKAR'],
    ['MAILADUTHURAI','ARAVINDAN',''],
    ['TIRUVANNAMALAI','ARAVINDAN','MADAVAN'],
    ['TIRUPATTUR','ARAVINDAN','Vijaykumar'],
    ['VELLORE','ARAVINDAN',''],
    ['VILLUPURAM','ARAVINDAN',''],
    ['PONDICHERRY','ARAVINDAN',''],
    ['KALLAKURICHI','ARAVINDAN',''],
    ['ERODE','HEAD OFFICE','LOKESH'],
    ['SALEM','HEAD OFFICE','MURUGAN'],
    ['COIMBATORE','HEAD OFFICE','THAYALAPRABHU'],
    ['TIRUPPUR','HEAD OFFICE','ARAVINDSAMY'],
    ['KARUR','HEAD OFFICE','JEGAN'],
    ['DHARMAPURI','HEAD OFFICE','SENTHIL'],
    ['KRISHNAGIRI','HEAD OFFICE',''],
    ['NAMAKKAL','HEAD OFFICE','MEGANATHAN'],
    ['THE NILAGIRIS','HEAD OFFICE',''],
    ['PERAMPALUR','HARIPRAKASH','NIRMAL'],
    ['TRICHY','HARIPRAKASH',''],
    ['ARIYALUR','HARIPRAKASH',''],
    ['DHINDUGUL','HARIPRAKASH','MOHAMED RABIK'],
    ['TIRUVARUR','HARIPRAKASH',''],
    ['PUDUKOTTAI','HARIPRAKASH','SIVA'],
    ['TANJAVUR','HARIPRAKASH',''],
    ['NAGAPATTINAM','HARIPRAKASH','ARUN'],
    ['CARAIKAL','SAMUTHIRAPANDI',''],
    ['THENI','SAMUTHIRAPANDI','VETRIVEL MURUGAN'],
    ['VIRUTHUNAGAR','SAMUTHIRAPANDI',''],
    ['SIVAGANGAI','SAMUTHIRAPANDI','RAJA'],
    ['RAMNATHAPURAM','SAMUTHIRAPANDI',''],
    ['MADURAI','SAMUTHIRAPANDI','MAIDEEN'],
    ['TENKASI','SAMUTHIRAPANDI','ANAND'],
    ['THOOTHUKUDI','SAMUTHIRAPANDI','KUMARAN'],
    ['THIRUNELVELI','SAMUTHIRAPANDI','ESAKKI MUTHU'],
    ['KANNIYAKUMARI','SAMUTHIRAPANDI','NATARAJAn'],
];

// Sheet spelling -> real partner_location_nodes district name
$aliases = [
    'KANCHEEPURAM' => 'KANCHIPURAM', 'CUDDLORE' => 'CUDDALORE',
    'MAILADUTHURAI' => 'MAYILADUTHURAI', 'TIRUPATTUR' => 'TIRUPATHUR',
    'VILLUPURAM' => 'VILUPPURAM', 'THE NILAGIRIS' => 'THE NILGRIS',
    'PERAMPALUR' => 'PERAMBALUR', 'PUDUKOTTAI' => 'PUDUKKOTTAI',
    'TANJAVUR' => 'THANJAVUR', 'RAMNATHAPURAM' => 'RAMANATHAPURAM',
    'DHINDUGUL' => 'DINDIGUL', 'VIRUTHUNAGAR' => 'VIRUDHUNAGAR',
    'THIRUNELVELI' => 'TIRUNELVELI', 'KANNIYAKUMARI' => 'KANNIYAKUMARI',
    'CARAIKAL' => 'KARAIKAL',
];

function dmkpiResolveRealDistrictName($sheetName, $aliases): string {
    return $aliases[$sheetName] ?? $sheetName;
}

// Resolves EVERY district's own id (depth=3) in a SINGLE query, keyed by
// lower(trim(name)) — replaces the earlier one-query-per-district version.
// Why this matters: the very first version of this file ran a per-row
// correlated subquery (cheap locally, silently killed on live at real data
// scale — see the note further down). The FIX for that swapped in the
// project's own getTpInvoiceAmountByDateForDistricts(), but still called it
// (plus getMsDistrictTargetAndFirkaStats(), 3 more queries each) once PER
// DISTRICT — 40 districts x ~4-5 heavy STRAIGHT_JOIN/recursive-CTE queries
// each is still ~160-200 live queries end-to-end, still enough to blow past
// this shared host's own process/CPU time limit (not a PHP error — a
// LiteSpeed/Apache-level kill of the whole PHP process, which explains why
// NEITHER the per-folder error_log NOR cPanel's Errors tool ever showed
// anything: the process never got to run its own error handler). Batched
// everything below into a small, fixed number of queries (resolve ids once,
// one query for ALL districts' targets, one query for ALL districts' daily
// amounts) so total DB round trips stay in the single digits regardless of
// how many district rows the sheet has.
function dmkpiResolveDistrictIds($db_conn, array $realNames): array {
    $out = [];
    if (empty($realNames)) { return $out; }
    $lower = array_values(array_unique(array_map(fn($n) => mb_strtolower(trim($n)), $realNames)));
    $ph = implode(',', array_fill(0, count($lower), '?'));
    $types = str_repeat('s', count($lower));
    $stmt = $db_conn->prepare("SELECT id, LOWER(TRIM(name)) AS nm FROM partner_location_nodes WHERE depth = 3 AND LOWER(TRIM(name)) IN ($ph)");
    $stmt->bind_param($types, ...$lower);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) { $out[$r['nm']] = (int)$r['id']; }
    $stmt->close();
    return $out;
}

// Target totals for EVERY district in one query (same WITH RECURSIVE walk
// getMsDistrictTargetAndFirkaStats() does, just rooted at all the district
// ids at once, tagged with dt.root_id, and GROUP BY'd — instead of calling
// that function 40 times).
function dmkpiBatchTargets($db_conn, array $districtIds): array {
    $out = [];
    foreach ($districtIds as $id) { $out[(int)$id] = 0.0; }
    $ids = array_values(array_unique(array_map('intval', $districtIds)));
    if (empty($ids)) { return $out; }
    $ph = implode(',', $ids);
    $res = $db_conn->query("
        WITH RECURSIVE district_tree AS (
            SELECT id, id AS root_id FROM partner_location_nodes WHERE depth = 3 AND id IN ($ph)
            UNION ALL
            SELECT n.id, dt.root_id FROM partner_location_nodes n JOIN district_tree dt ON n.parent_id = dt.id
        )
        SELECT dt.root_id, COALESCE(SUM(pln.target_amount),0) AS total_target
        FROM partner_location_nodes pln
        JOIN partner_location_layers pll ON pll.depth = pln.depth
        JOIN district_tree dt ON dt.id = pln.id
        WHERE pll.is_tp_filter_enabled = 1 AND pln.is_active = 1
        GROUP BY dt.root_id
    ");
    while ($r = $res->fetch_assoc()) { $out[(int)$r['root_id']] = (float)$r['total_target']; }
    return $out;
}

// Daily napkin TP Invoice Amount for EVERY district in one query — same
// scoping rule as marketing/include/TpInvoiceAmount.php's
// getTpInvoiceAmountByDateForDistricts() (COALESCE single-district-TP
// fallback, then COALESCE(invoice_district_id, shop.district_id)), just with
// an extra GROUP BY on the resolved district id so all 40 districts come
// back in one pass instead of one query each.
function dmkpiBatchDailyAmounts($db_conn, array $tpIds, array $districtIds, string $from, string $to): array {
    $out = [];
    foreach ($districtIds as $id) { $out[(int)$id] = []; }
    if (empty($tpIds) || empty($districtIds)) { return $out; }
    ensureTpInvoiceAmountIndexes($db_conn);
    $tpList   = implode(',', array_map('intval', $tpIds));
    $distList = implode(',', array_values(array_unique(array_map('intval', $districtIds))));
    $fallback = buildSingleDistrictFallbackCaseSql($db_conn, $tpIds);
    $stmt = $db_conn->prepare("
        SELECT COALESCE($fallback, rd.id) AS dist_id, ui.`date` AS d, COALESCE(SUM(uii.total),0) AS amt
        FROM user_invoice ui
        STRAIGHT_JOIN shop s ON s.temp_id = ui.to_user_id
        STRAIGHT_JOIN user_invoice_items uii ON uii.inv_id = ui.inv_id
        STRAIGHT_JOIN products p ON p.id = uii.pr_id
        LEFT JOIN partner_location_nodes rd ON rd.id = COALESCE(ui.invoice_district_id, s.district_id) AND rd.depth = 3
        WHERE ui.from_user_type='territory_partner' AND ui.to_user_type='shop'
          AND ui.from_user_id IN ($tpList)
          AND ui.`date` BETWEEN ? AND ?
          AND COALESCE($fallback, rd.id) IN ($distList)
          AND p.category = 'napkin'
        GROUP BY dist_id, ui.`date`
    ");
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $did = (int)$r['dist_id'];
        if (!isset($out[$did])) { $out[$did] = []; }
        $out[$did][$r['d']] = (float)$r['amt'];
    }
    $stmt->close();
    return $out;
}

// Splits [$from,$to] into 4 near-equal chunks by day count (same "flat /4"
// convention the user's own sheet already uses for Weekly Plan = Target/4).
function dmkpiFourWeekRanges(string $from, string $to): array {
    $start = new DateTime($from);
    $end = new DateTime($to);
    $totalDays = (int)$start->diff($end)->days + 1;
    $base = intdiv($totalDays, 4);
    $extra = $totalDays % 4;
    $ranges = [];
    $cursor = clone $start;
    for ($i = 0; $i < 4; $i++) {
        $len = $base + ($i < $extra ? 1 : 0);
        $wStart = clone $cursor;
        $wEnd = (clone $cursor)->modify('+' . ($len - 1) . ' days');
        $ranges[] = [$wStart->format('Y-m-d'), $wEnd->format('Y-m-d')];
        $cursor = (clone $wEnd)->modify('+1 day');
    }
    return $ranges;
}

$db_conn->query("SET SESSION group_concat_max_len = 100000");

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('DM KPI Weekly+EarlyMonth');

$headers = ['S.No','ASM','District','DM','Target','Prod Ach (Month)','Weekly Plan',
    'Week1 Ach','Week2 Ach','Week3 Ach','Week4 Ach','Weeks Achieved (Q)',
    'Target Crossed On','Days Before Month-End','Early Month Score (V)','Match Note'];
$col = 'A';
foreach ($headers as $h) { $sheet->setCellValue($col . '1', $h); $col++; }
$sheet->getStyle('A1:P1')->getFont()->setBold(true);
$sheet->getStyle('A1:P1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('2269F5');
$sheet->getStyle('A1:P1')->getFont()->getColor()->setRGB('FFFFFF');

$weekRanges = dmkpiFourWeekRanges($from, $to);
$lastDay = (int)(new DateTime($to))->format('j');

// All active TPs, fetched once — getTpInvoiceAmountByDateForDistricts()
// builds its single-district-TP fallback CASE from this set in PHP (one
// pass over an array), not a SQL correlated subquery, so this stays cheap
// no matter how many districts we loop over below.
$allTpIds = [];
$tpRes = $db_conn->query("SELECT id FROM territory_partners WHERE deleted_at IS NULL");
while ($tr = $tpRes->fetch_assoc()) { $allTpIds[] = (int)$tr['id']; }

// Batch EVERYTHING up front — one id-resolution query, one target query, one
// daily-amount query, covering all 40 districts at once (see the long note
// above dmkpiResolveDistrictIds()). The per-row loop below is then pure PHP
// array lookups, no DB calls at all.
$realNames = [];
foreach ($rows as [$sheetDistrict, , ]) { $realNames[] = dmkpiResolveRealDistrictName($sheetDistrict, $aliases); }
$nameToId = dmkpiResolveDistrictIds($db_conn, $realNames);
$allDistIds = array_values(array_unique(array_values($nameToId)));
$targetsByDist = dmkpiBatchTargets($db_conn, $allDistIds);
$dailyByDist = dmkpiBatchDailyAmounts($db_conn, $allTpIds, $allDistIds, $from, $to);

$r = 2;
$sno = 1;
foreach ($rows as [$sheetDistrict, $asm, $dm]) {
    $realName = dmkpiResolveRealDistrictName($sheetDistrict, $aliases);
    $distId = $nameToId[mb_strtolower(trim($realName))] ?? null;
    $target = $distId !== null ? ($targetsByDist[$distId] ?? 0.0) : 0.0;
    $daily = $distId !== null ? ($dailyByDist[$distId] ?? []) : [];
    $monthTotal = array_sum($daily);
    $weeklyPlan = $target > 0 ? $target / 4 : 0.0;

    $weekTotals = [];
    $weeksAchieved = 0;
    foreach ($weekRanges as $wr) {
        $sum = 0.0;
        foreach ($daily as $d => $amt) { if ($d >= $wr[0] && $d <= $wr[1]) { $sum += $amt; } }
        $weekTotals[] = round($sum, 2);
        if ($weeklyPlan > 0 && $sum >= 0.95 * $weeklyPlan) { $weeksAchieved++; }
    }

    ksort($daily);
    $running = 0.0;
    $crossedOn = null;
    foreach ($daily as $d => $amt) {
        $running += $amt;
        if ($target > 0 && $running >= $target) { $crossedOn = $d; break; }
    }
    $daysBefore = null;
    $earlyScore = 0;
    if ($crossedOn !== null) {
        $crossedDay = (int)(new DateTime($crossedOn))->format('j');
        $daysBefore = $lastDay - $crossedDay;
        if ($daysBefore >= 4) { $earlyScore = 5; }
        elseif ($daysBefore === 3) { $earlyScore = 3; }
        elseif ($daysBefore === 2) { $earlyScore = 2; }
        elseif ($daysBefore === 1) { $earlyScore = 1; }
        else { $earlyScore = 0; }
    }

    $sheet->setCellValue("A$r", $sno++);
    $sheet->setCellValue("B$r", $asm);
    $sheet->setCellValue("C$r", $sheetDistrict);
    $sheet->setCellValue("D$r", $dm);
    $sheet->setCellValue("E$r", $target);
    $sheet->setCellValue("F$r", round($monthTotal, 2));
    $sheet->setCellValue("G$r", round($weeklyPlan, 2));
    $sheet->setCellValue("H$r", $weekTotals[0]);
    $sheet->setCellValue("I$r", $weekTotals[1]);
    $sheet->setCellValue("J$r", $weekTotals[2]);
    $sheet->setCellValue("K$r", $weekTotals[3]);
    $sheet->setCellValue("L$r", $weeksAchieved);
    $sheet->setCellValue("M$r", $crossedOn ?? 'Not reached');
    $sheet->setCellValue("N$r", $daysBefore ?? '-');
    $sheet->setCellValue("O$r", $earlyScore);
    $sheet->setCellValue("P$r", $realName !== $sheetDistrict ? "Matched to '$realName'" : '');
    $r++;
}

foreach (range('A','P') as $c) { $sheet->getColumnDimension($c)->setAutoSize(true); }
$sheet->freezePane('A2');
$sheet->setAutoFilter("A1:P" . ($r - 1));

$filename = 'dm-kpi-weekly-earlymonth-' . $from . '_to_' . $to . '.xlsx';
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="' . $filename . '"');
header('Cache-Control: max-age=0');
$writer = new XlsxWriter($spreadsheet);
$writer->save('php://output');
exit;

} catch (\Throwable $e) {
    if (!headers_sent()) { header('Content-Type: text/plain'); }
    echo "EXCEPTION: " . get_class($e) . ": " . $e->getMessage() . "\n";
    echo $e->getFile() . ":" . $e->getLine() . "\n";
    echo $e->getTraceAsString() . "\n";
    exit;
}

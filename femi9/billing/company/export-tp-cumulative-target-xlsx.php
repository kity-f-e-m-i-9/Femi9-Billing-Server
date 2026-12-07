<?php
// TP Cumulative Target vs Purchase — user-requested (2026-12-02), then
// RE-SPECIFIED by the user on 2026-12-03 after seeing the first version's
// "Joined Before Jul 2026" sheet (June joiners were shown with "Months
// Counted = 6", counted from their own June join month through November) —
// the user explicitly said this is wrong: June-joined TPs should be folded
// into the SAME flat 5-month (Jul-Nov) target/purchase check as everyone
// else in Sheet 1 ("avana ellamey july to november la 5 montha target
// amount la vathiduvanga" — put all of them under the July-November
// 5-month target), with June itself checked SEPARATELY as its own
// standalone 1-month sheet.
//
// Final two sheets (flat periods, NOT per-TP join-month-cumulative):
//   1. "Jul-Nov 2026 Target vs Purchase" — EVERY active TP that already
//      existed by period_end (regardless of whether they joined in June or
//      within Jul-Nov) — Total Target = Monthly Target x Months Counted
//      (fixed span length, same for everyone), Total Purchase = napkin
//      tp_invoices purchase over that same flat [period_start, period_end]
//      span.
//   2. "June 2026 Join — June Only Check" — only TPs whose own join month
//      is June 2026 (confirmed: every TP who joined before July 2026 joined
//      in June specifically, nothing earlier) — a separate, standalone
//      1-month check: June's own target vs June's own purchase only, not
//      folded into the 5-month span above.
//
// Override via ?period_start=YYYY-MM-DD&period_end=YYYY-MM-DD for sheet 1's
// span if this needs to be re-run for a different window later; defaults
// match this request. Sheet 2's June window is fixed (2026-06-01 to
// 2026-06-30) since it specifically checks the June join cohort.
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

function validateDate_tct(?string $d, string $default): string {
    if (empty($d)) return $default;
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : $default;
}

$period_start = validateDate_tct($_GET['period_start'] ?? null, '2026-07-01');
$period_end   = validateDate_tct($_GET['period_end'] ?? null, '2026-11-30');
if (strtotime($period_start) > strtotime($period_end)) {
    [$period_start, $period_end] = [$period_end, $period_start];
}

// Every TP's fixed monthly target (SUM of target_amount across every Firka
// assigned to them — same definition tp-target-achievers-report.php uses),
// plus their own join date. Deactivated TPs are deliberately NOT excluded
// (only soft-deleted ones are) — see file header comment.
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
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $tps[(int)$r['id']] = [
            'name'            => $r['name'],
            'tp_code'         => $r['tp_code'],
            'mobile'          => $r['mobile'],
            'is_active'       => (int)$r['is_active'],
            'created_at'      => $r['created_at'],
            'district_names'  => $r['district_names'] ?: '',
            'monthly_target'  => (float)$r['monthly_target'],
        ];
    }
}

// Total PURCHASE amount per TP, across a date span — this is what the TP
// bought FROM the company (tp_invoices, same table/definition
// TpRewardPointsData.php's own Purchase Points uses), NOT what the TP sold
// onward to shops. 2026-12-02 user correction (twice): (1) "purchase" means
// stock that moved TO the TP — counts whether the source was the Company's
// own godown OR a Channel Partner (source_godown_id vs source_cp_id both
// count, tp_invoices doesn't care which for this purpose); (2) NAPKIN-ONLY —
// tp_invoices.product_type is a direct enum per invoice (never mixed, unlike
// a Shop Invoice), so this is a plain WHERE filter, no correlated subquery
// needed.
// 2026-12-03 user correction: "purchase" (tp_invoices) replaced with
// "Total Advance" — how much the TP has actually PAID as advance for
// Napkin (tp_advance_payments, product_type='napkin'), over the same span,
// not how much stock moved to them. Matches company/manage-tp-advance-payments.php's
// own Amount column/filter convention (napkin vs diaper split via product_type).
function tpTotalPurchase(mysqli $db_conn, int $tpId, string $spanStart, string $spanEnd): float {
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

// Number of whole calendar months from $joinDate's own month through
// $periodEnd's own month, inclusive (e.g. join month = period end month -> 1).
function monthsCovered(string $joinDate, string $periodEnd): int {
    $joinMonthStart = date('Y-m-01', strtotime($joinDate));
    $endMonthStart  = date('Y-m-01', strtotime($periodEnd));
    $months = 0;
    $cursor = strtotime($joinMonthStart);
    $endTs  = strtotime($endMonthStart);
    while ($cursor <= $endTs) {
        $months++;
        $cursor = strtotime('+1 month', $cursor);
    }
    return $months;
}

// Sheet 1 — flat span, same for every TP regardless of join month.
$flatMonths = monthsCovered($period_start, $period_end);
$sheet1Rows = [];

// Sheet 2 — June 2026 join cohort only, checked against June alone.
$juneStart = '2026-06-01';
$juneEnd   = '2026-06-30';
$sheet2Rows = [];

foreach ($tps as $tpId => $t) {
    $joinDate = $t['created_at'];
    if (empty($joinDate) || strtotime($joinDate) > strtotime($period_end)) { continue; } // joined after the window — not yet applicable

    $totalTarget = $t['monthly_target'] * $flatMonths;
    $purchased = tpTotalPurchase($db_conn, $tpId, $period_start, $period_end);

    $sheet1Rows[] = array_merge($t, [
        'tp_id'         => $tpId,
        'months'        => $flatMonths,
        'total_target'  => $totalTarget,
        'purchased'     => $purchased,
        'balance'       => $totalTarget - $purchased,
        'pct'           => $totalTarget > 0 ? round($purchased / $totalTarget * 100, 1) : 0.0,
        'met'           => $purchased >= $totalTarget,
    ]);

    if (strtotime($joinDate) >= strtotime($juneStart) && strtotime($joinDate) <= strtotime($juneEnd)) {
        $juneTarget = $t['monthly_target'] * 1;
        $junePurchased = tpTotalPurchase($db_conn, $tpId, $juneStart, $juneEnd);
        $sheet2Rows[] = array_merge($t, [
            'tp_id'         => $tpId,
            'months'        => 1,
            'total_target'  => $juneTarget,
            'purchased'     => $junePurchased,
            'balance'       => $juneTarget - $junePurchased,
            'pct'           => $juneTarget > 0 ? round($junePurchased / $juneTarget * 100, 1) : 0.0,
            'met'           => $junePurchased >= $juneTarget,
        ]);
    }
}

usort($sheet1Rows, fn($a, $b) => strtotime($a['created_at']) <=> strtotime($b['created_at']));
usort($sheet2Rows, fn($a, $b) => strtotime($a['created_at']) <=> strtotime($b['created_at']));

function writeTpSheet(Spreadsheet $spreadsheet, string $title, string $subtitle, array $rows, int $sheetIdx): void {
    $nameColLabel = 'TP Name'; $codeColLabel = 'TP Code'; $purchaseColLabel = 'Total Advance (Napkin)';
    $sheet = $spreadsheet->createSheet($sheetIdx);
    $safeName = substr(preg_replace('/[\[\]\*\/\\\\\?\:]/', '', $title), 0, 31) ?: ('Sheet' . $sheetIdx);
    $sheet->setTitle($safeName);

    $sheet->mergeCells('A1:M1');
    $sheet->setCellValue('A1', $title);
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
    $sheet->mergeCells('A2:M2');
    $sheet->setCellValue('A2', $subtitle);
    $sheet->getStyle('A2')->getFont()->setItalic(true)->setSize(10);

    $headers = ['S.No', $nameColLabel, $codeColLabel, 'Mobile', 'District(s)', 'Join Date', 'Status',
                'Months Counted', 'Monthly Target', 'Total Target (for span)', $purchaseColLabel,
                'Balance', '% Achieved'];
    $col = 'A';
    foreach ($headers as $h) { $sheet->setCellValue($col . '3', $h); $col++; }
    $sheet->getStyle('A3:M3')->getFont()->setBold(true);
    $sheet->getStyle('A3:M3')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E2F3');
    $sheet->getStyle('A3:M3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);

    $r = 4;
    $lastDataRow = $r - 1;
    $sno = 0;
    foreach ($rows as $row) {
        $sno++;
        $sheet->setCellValue("A$r", $sno);
        $sheet->setCellValue("B$r", $row['name']);
        $sheet->setCellValue("C$r", $row['tp_code']);
        $sheet->setCellValue("D$r", $row['mobile']);
        $sheet->setCellValue("E$r", $row['district_names']);
        $sheet->setCellValue("F$r", date('d-m-Y', strtotime($row['created_at'])));
        $sheet->setCellValue("G$r", $row['is_active'] ? 'Active' : 'Inactive');
        $sheet->setCellValue("H$r", $row['months']);
        $sheet->setCellValue("I$r", $row['monthly_target']);
        $sheet->setCellValue("J$r", $row['total_target']);
        $sheet->setCellValue("K$r", $row['purchased']);
        $sheet->setCellValue("L$r", $row['balance']);
        $sheet->setCellValue("M$r", $row['met'] ? ('Met (' . $row['pct'] . '%)') : ('Not Met (' . $row['pct'] . '%)'));
        $lastDataRow = $r;
        $r++;
    }

    if (empty($rows)) {
        $sheet->mergeCells("A4:M4");
        $sheet->setCellValue('A4', 'No Territory Partners in this group.');
        $sheet->getStyle('A4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $lastDataRow = 4;
    }

    foreach (['A','B','C','D','E','F','G','H','I','J','K','L','M'] as $c) { $sheet->getColumnDimension($c)->setWidth(18); }
    $sheet->getColumnDimension('B')->setWidth(24);
    $sheet->getColumnDimension('E')->setWidth(26);
    if (!empty($rows)) {
        $sheet->getStyle("I4:L$lastDataRow")->getNumberFormat()->setFormatCode('#,##0.00');
    }
    $sheet->getStyle("A3:M$lastDataRow")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $sheet->freezePane('A4');
    if (!empty($rows)) {
        $sheet->setAutoFilter('A3:M' . $lastDataRow);
    }
}

$spreadsheet = new Spreadsheet();
$spreadsheet->removeSheetByIndex(0);

$periodLabel = date('d M Y', strtotime($period_start)) . ' to ' . date('d M Y', strtotime($period_end));
writeTpSheet(
    $spreadsheet,
    'Jul-Nov 2026 Target vs Purchase',
    'Every active TP already existing by ' . date('d M Y', strtotime($period_end)) . ' — flat ' . $flatMonths . '-month span (' . $periodLabel . '), same for everyone regardless of actual join month. Total Target = Monthly Target x ' . $flatMonths . ', Total Advance = NAPKIN-ONLY advance payment amount paid by the TP (tp_advance_payments, product_type=napkin) over this same ' . $periodLabel . ' span.',
    $sheet1Rows,
    0
);
writeTpSheet(
    $spreadsheet,
    'June 2026 Join - June Check',
    'TPs who joined in June 2026 specifically — a separate standalone 1-month check: June\'s own Target vs June\'s own NAPKIN-ONLY Purchase only (not folded into the 5-month span in the sheet above).',
    $sheet2Rows,
    1
);
$spreadsheet->setActiveSheetIndex(0);

$filename = 'TP_Cumulative_Target_' . str_replace('-', '', $period_start) . '_to_' . str_replace('-', '', $period_end) . '.xlsx';
if (ob_get_length()) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');

$writer = new XlsxWriter($spreadsheet);
$writer->setPreCalculateFormulas(false);
$writer->save('php://output');
exit;

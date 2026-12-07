<?php
// Second Excel (2026-12-03 user ask) — a single-month (default June 2026)
// Target vs Napkin Purchase check, two sheets:
//   1. Stockist   — stockist_category.target_amount vs this Stockist's own
//      NAPKIN-ONLY purchase that month (whether sourced from their Super
//      Stockist or directly from Company — both count, same "doesn't matter
//      which source" convention as the TP report).
//   2. Territory Partner — same check, TP's own monthly target (summed
//      across their assigned Firkas) vs their NAPKIN-ONLY purchase
//      (tp_invoices, Company-sourced or CP-sourced both count) for that
//      same month.
// This is deliberately separate from export-tp-cumulative-target-xlsx.php
// (per user's explicit ask not to keep mixing Stockist changes into that
// TP-only file) — single month, not a cumulative-since-join span.
//
// Override via ?month=YYYY-MM if this needs to be re-run for a different
// month later; default matches this request (June 2026).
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

function validateMonth_stpjt(?string $m, string $default): string {
    if (empty($m)) return $default;
    return preg_match('/^\d{4}-\d{2}$/', $m) ? $m : $default;
}

$month      = validateMonth_stpjt($_GET['month'] ?? null, '2026-06');
$monthStart = $month . '-01';
$monthEnd   = date('Y-m-t', strtotime($monthStart));
$monthLabel = date('F Y', strtotime($monthStart));

// Self-migrating index — same fix already applied once for this lookup
// pattern elsewhere; user_invoice_items had no index covering to_user_id at
// all, making a per-stockist/per-TP lookup loop ~0.85s EACH (5+ minutes for
// ~380 stockists) instead of near-instant.
$_uiiIdxCheck = $db_conn->query("SHOW INDEX FROM user_invoice_items WHERE Key_name = 'idx_uii_touser_lookup'");
if ($_uiiIdxCheck && $_uiiIdxCheck->num_rows === 0) {
    $db_conn->query("ALTER TABLE user_invoice_items ADD INDEX idx_uii_touser_lookup (to_user_type, to_user_id, date)");
}

// ============================================================================
// SHEET 1 — Stockist: Target Amount vs Napkin Purchase for the month
// ============================================================================
// 2026-12-03 user correction: "purchase" (user_invoice_items) replaced
// with "Total Advance" — how much the Stockist has actually PAID as
// advance (advance_payments, from_user_type='stockiest'). Stockists only
// ever deal in Napkin (confirmed: zero Diaper rows anywhere in
// user_invoice_items for to_user_type='stockiest') — this table has no
// product_type/category column at all, so no extra filter is needed.
function stockistNapkinPurchase(mysqli $db_conn, string $tempId, string $monthStart, string $monthEnd): float {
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
    SELECT s.temp_id, s.name, s.mobile_number, s.account_status,
           d.dist_name,
           COALESCE(sc.target_amount, 0) AS monthly_target
    FROM stockiest s
    LEFT JOIN stockist_referral sr ON sr.stockist_id = s.temp_id
    LEFT JOIN stockist_category sc ON sc.id = sr.st_cat_id
    LEFT JOIN district d ON d.id = s.district_id
    WHERE s.deleted_at IS NULL
    HAVING monthly_target > 0
");
if ($resSt) { while ($r = $resSt->fetch_assoc()) { $stockists[] = $r; } }

$stockistRows = [];
foreach ($stockists as $s) {
    $target    = (float)$s['monthly_target'];
    $purchased = stockistNapkinPurchase($db_conn, $s['temp_id'], $monthStart, $monthEnd);
    $stockistRows[] = [
        'name'      => $s['name'],
        'code'      => $s['temp_id'],
        'mobile'    => $s['mobile_number'],
        'district'  => $s['dist_name'] ?: '',
        'is_active' => (strtolower($s['account_status']) === 'active') ? 1 : 0,
        'target'    => $target,
        'purchased' => $purchased,
        'balance'   => $target - $purchased,
        'pct'       => $target > 0 ? round($purchased / $target * 100, 1) : 0.0,
        'met'       => $purchased >= $target,
    ];
}
usort($stockistRows, fn($a, $b) => $b['purchased'] <=> $a['purchased']);

// ============================================================================
// SHEET 2 — Territory Partner: Target Amount vs Napkin Purchase for the month
// ============================================================================
// 2026-12-03 user correction: same "Total Advance" basis as the Stockist
// sheet above — tp_advance_payments (product_type='napkin'), not tp_invoices.
function tpNapkinPurchaseMonth(mysqli $db_conn, int $tpId, string $monthStart, string $monthEnd): float {
    $stmt = $db_conn->prepare("
        SELECT COALESCE(SUM(amount), 0) AS total FROM tp_advance_payments
        WHERE territory_partner_id = ? AND product_type = 'napkin' AND deleted_at IS NULL
          AND payment_date BETWEEN ? AND ?
    ");
    $stmt->bind_param('iss', $tpId, $monthStart, $monthEnd);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (float)$row['total'];
}

$tps = [];
$resTp = $db_conn->query("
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
if ($resTp) { while ($r = $resTp->fetch_assoc()) { $tps[] = $r; } }

$tpRows = [];
foreach ($tps as $t) {
    // Not yet onboarded by this month — not applicable this month.
    if (empty($t['created_at']) || strtotime($t['created_at']) > strtotime($monthEnd)) { continue; }
    $target    = (float)$t['monthly_target'];
    $purchased = tpNapkinPurchaseMonth($db_conn, (int)$t['id'], $monthStart, $monthEnd);
    $tpRows[] = [
        'name'      => $t['name'],
        'code'      => $t['tp_code'],
        'mobile'    => $t['mobile'],
        'district'  => $t['district_names'] ?: '',
        'is_active' => (int)$t['is_active'],
        'target'    => $target,
        'purchased' => $purchased,
        'balance'   => $target - $purchased,
        'pct'       => $target > 0 ? round($purchased / $target * 100, 1) : 0.0,
        'met'       => $purchased >= $target,
    ];
}
usort($tpRows, fn($a, $b) => $b['purchased'] <=> $a['purchased']);

// ============================================================================
// WRITE WORKBOOK
// ============================================================================
function writeMonthTargetSheet(Spreadsheet $spreadsheet, string $title, string $subtitle, array $rows, int $sheetIdx, string $nameColLabel, string $codeColLabel): void {
    $sheet = $spreadsheet->createSheet($sheetIdx);
    $safeName = substr(preg_replace('/[\[\]\*\/\\\\\?\:]/', '', $title), 0, 31) ?: ('Sheet' . $sheetIdx);
    $sheet->setTitle($safeName);

    $sheet->mergeCells('A1:J1');
    $sheet->setCellValue('A1', $title);
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
    $sheet->mergeCells('A2:J2');
    $sheet->setCellValue('A2', $subtitle);
    $sheet->getStyle('A2')->getFont()->setItalic(true)->setSize(10);

    $headers = ['S.No', $nameColLabel, $codeColLabel, 'Mobile', 'District(s)', 'Status',
                'Monthly Target', 'Total Advance (Napkin, this month)', 'Balance', '% Achieved'];
    $col = 'A';
    foreach ($headers as $h) { $sheet->setCellValue($col . '3', $h); $col++; }
    $sheet->getStyle('A3:J3')->getFont()->setBold(true);
    $sheet->getStyle('A3:J3')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E2F3');
    $sheet->getStyle('A3:J3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);

    $r = 4;
    $lastDataRow = $r - 1;
    $sno = 0;
    foreach ($rows as $row) {
        $sno++;
        $sheet->setCellValue("A$r", $sno);
        $sheet->setCellValue("B$r", $row['name']);
        $sheet->setCellValue("C$r", $row['code']);
        $sheet->setCellValue("D$r", $row['mobile']);
        $sheet->setCellValue("E$r", $row['district']);
        $sheet->setCellValue("F$r", $row['is_active'] ? 'Active' : 'Inactive');
        $sheet->setCellValue("G$r", $row['target']);
        $sheet->setCellValue("H$r", $row['purchased']);
        $sheet->setCellValue("I$r", $row['balance']);
        $sheet->setCellValue("J$r", $row['met'] ? ('Met (' . $row['pct'] . '%)') : ('Not Met (' . $row['pct'] . '%)'));
        $lastDataRow = $r;
        $r++;
    }

    if (empty($rows)) {
        $sheet->mergeCells("A4:J4");
        $sheet->setCellValue('A4', 'No rows for this month.');
        $sheet->getStyle('A4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $lastDataRow = 4;
    }

    foreach (['A','B','C','D','E','F','G','H','I','J'] as $c) { $sheet->getColumnDimension($c)->setWidth(18); }
    $sheet->getColumnDimension('B')->setWidth(24);
    $sheet->getColumnDimension('E')->setWidth(26);
    if (!empty($rows)) {
        $sheet->getStyle("G4:I$lastDataRow")->getNumberFormat()->setFormatCode('#,##0.00');
    }
    $sheet->getStyle("A3:J$lastDataRow")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $sheet->freezePane('A4');
    if (!empty($rows)) {
        $sheet->setAutoFilter('A3:J' . $lastDataRow);
    }
}

$spreadsheet = new Spreadsheet();
$spreadsheet->removeSheetByIndex(0);

writeMonthTargetSheet(
    $spreadsheet,
    'Stockist',
    'Stockist Target vs Total Advance — ' . $monthLabel . '. Target = stockist_category.target_amount, Total Advance = NAPKIN advance payment amount paid by this Stockist that month (advance_payments, from_user_type=stockiest).',
    $stockistRows,
    0,
    'Stockist Name',
    'Stockist Code'
);
writeMonthTargetSheet(
    $spreadsheet,
    'Territory Partner',
    'Territory Partner Target vs Total Advance — ' . $monthLabel . '. Target = sum of target_amount across this TP\'s assigned Firkas, Total Advance = NAPKIN advance payment amount paid that month (tp_advance_payments, product_type=napkin).',
    $tpRows,
    1,
    'TP Name',
    'TP Code'
);

$spreadsheet->setActiveSheetIndex(0);

$filename = 'Stockist_TP_Target_' . str_replace('-', '', $month) . '.xlsx';
if (ob_get_length()) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');

$writer = new XlsxWriter($spreadsheet);
$writer->setPreCalculateFormulas(false);
$writer->save('php://output');
exit;

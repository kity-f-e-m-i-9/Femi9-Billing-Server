<?php
// Excel export: Customer Invoices ("Invoice - Customer" screen, `invoice`/
// `invoice_items` tables — these are the Walk-in Customer sales, customer_id=0
// meaning no named customer picked, same "Walking Customer" label
// customer-user-manage-invoice.php itself already shows) formatted to match
// the user's own manually-maintained "WALKIN CUSTOMER - 2026 TO 2027" sheet:
// one block per invoice date (header + one row per invoice that date +
// a TOTAL row summing each product's quantity column), 2026-12-11 ask.
//
// Product/size columns are NOT a fixed list — built dynamically from
// whichever products actually have invoiced qty inside the selected date
// range (per explicit user instruction: "product ku invoice pottu iruntha
// natha product varattum illaina venam" — show a product's column only if
// it was actually invoiced in this range).
//
// Billing Rate = invoice_items.amount (per-unit price) for each product on
// that invoice, in item-insertion order, joined with "/" when an invoice has
// more than one product — matches the sheet's own "190/163/186" convention.
// Remarks = receipt.receipt_remarks for that invoice's receipt row, if any.
// Location / State / Transaction Number are NOT tracked anywhere in this
// system for a plain Customer (the `customers` table only has a free-text
// `address` field, no state/district/transaction columns) — Location is
// filled from that address text as a best-effort; State and Transaction
// Number are left blank for the user to fill in by hand.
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
require_once("include/PermissionCheck.php"); requirePermission('cus');
require_once("config.php");

$autoloadPath = '../../vendor/autoload.php';
if (!file_exists($autoloadPath)) { die("Composer autoload not found: " . $autoloadPath); }
require_once $autoloadPath;
require_once __DIR__ . '/../shared/SafeSpreadsheetBinder.php';
\PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new FemiSafeValueBinder());

$from = trim($_GET['from'] ?? '') ?: date('Y-m-01');
$to   = trim($_GET['to']   ?? '') ?: date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $from = date('Y-m-01'); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   { $to   = date('Y-m-d'); }

// ---- 1. Invoices in range -------------------------------------------------
$invStmt = mysqli_prepare($db_conn,
    "SELECT id, inv_id, inv_number, customer_id, date, sub_total, discount, total
     FROM invoice
     WHERE user_type = ? AND status = 'confirmed' AND deleted_at IS NULL
       AND date BETWEEN ? AND ?
     ORDER BY date ASC, id ASC"
);
mysqli_stmt_bind_param($invStmt, "sss", $Login_user_TYPEvl, $from, $to);
mysqli_stmt_execute($invStmt);
$invoices = mysqli_stmt_get_result($invStmt)->fetch_all(MYSQLI_ASSOC);
mysqli_stmt_close($invStmt);

// ---- 2. Items (+ product names) for every invoice in range ---------------
$itemsByInv = [];      // inv_id => [ ['pr_id'=>, 'productName'=>, 'qty'=>, 'amount'=>], ... ] (item-insertion order)
$productCols = [];     // pr_id => productName  (only products actually invoiced in this range)

if ($invoices) {
    $invIds = array_unique(array_map(static fn($r) => $r['inv_id'], $invoices));
    $placeholders = implode(',', array_fill(0, count($invIds), '?'));
    $types = str_repeat('s', count($invIds));

    $itemsSql = "SELECT ii.inv_id, ii.pr_id, ii.qty, ii.amount, p.productName, p.id AS prod_order
                 FROM invoice_items ii
                 JOIN products p ON p.id = ii.pr_id
                 WHERE ii.deleted_at IS NULL AND ii.inv_id IN ($placeholders)
                 ORDER BY ii.inv_id ASC, ii.id ASC";
    $itemsStmt = mysqli_prepare($db_conn, $itemsSql);
    mysqli_stmt_bind_param($itemsStmt, $types, ...$invIds);
    mysqli_stmt_execute($itemsStmt);
    $itemRows = mysqli_stmt_get_result($itemsStmt)->fetch_all(MYSQLI_ASSOC);
    mysqli_stmt_close($itemsStmt);

    foreach ($itemRows as $it) {
        $itemsByInv[$it['inv_id']][] = $it;
        $productCols[(int)$it['pr_id']] = $it['productName'];
    }
    // Stable column order = product catalog id order (not first-seen order).
    ksort($productCols, SORT_NUMERIC);
}

// ---- 3. Customers referenced in range -------------------------------------
$customersById = [];
$custIds = array_values(array_unique(array_filter(array_map(static fn($r) => (int)$r['customer_id'], $invoices))));
if ($custIds) {
    $placeholders = implode(',', array_fill(0, count($custIds), '?'));
    $types = str_repeat('i', count($custIds));
    $custStmt = mysqli_prepare($db_conn, "SELECT id, name, mobile, address FROM customers WHERE id IN ($placeholders)");
    mysqli_stmt_bind_param($custStmt, $types, ...$custIds);
    mysqli_stmt_execute($custStmt);
    foreach (mysqli_stmt_get_result($custStmt)->fetch_all(MYSQLI_ASSOC) as $c) {
        $customersById[(int)$c['id']] = $c;
    }
    mysqli_stmt_close($custStmt);
}

// ---- 4. Receipt remarks (Remarks column) ----------------------------------
$remarksByInv = [];
if ($invoices) {
    $invIds = array_unique(array_map(static fn($r) => $r['inv_id'], $invoices));
    $placeholders = implode(',', array_fill(0, count($invIds), '?'));
    $types = str_repeat('s', count($invIds));
    $recStmt = mysqli_prepare($db_conn, "SELECT receiptid, receipt_remarks FROM receipt WHERE receiptid IN ($placeholders)");
    mysqli_stmt_bind_param($recStmt, $types, ...$invIds);
    mysqli_stmt_execute($recStmt);
    foreach (mysqli_stmt_get_result($recStmt)->fetch_all(MYSQLI_ASSOC) as $rc) {
        $remarksByInv[$rc['receiptid']] = $rc['receipt_remarks'];
    }
    mysqli_stmt_close($recStmt);
}

// ---- 5. Group invoices by date --------------------------------------------
$byDate = [];
foreach ($invoices as $inv) {
    $byDate[$inv['date']][] = $inv;
}
ksort($byDate);

// ---- 6. Build the workbook -------------------------------------------------
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('WALKIN CUSTOMER');

$fixedHeaders = ['S.No', 'DATE', 'INVOICE NO', 'Total', 'BILLING RATE', 'NAME', 'Location', 'STATE', 'PHONE NO'];
$tailHeaders  = ['REMARKS', 'TRANSACTION NUMBER'];
$productColIds = array_keys($productCols);
$headers = array_merge($fixedHeaders, array_values($productCols), $tailHeaders);
$numCols = count($headers);

function colLetter(int $idx): string {
    // 0-based column index -> Excel column letter(s)
    $letter = '';
    $idx++;
    while ($idx > 0) {
        $rem = ($idx - 1) % 26;
        $letter = chr(65 + $rem) . $letter;
        $idx = intdiv($idx - 1, 26);
    }
    return $letter;
}
// setCellValueByColumnAndRow() doesn't exist on this PhpSpreadsheet version
// (removed in 2.x) — use coordinate strings instead, same effect.
function setCellIdx($sheet, int $col0, int $row, $value): void {
    $sheet->setCellValue(colLetter($col0) . $row, $value);
}
$lastColLetter = colLetter($numCols - 1);

$title = 'WALKIN CUSTOMER — Invoice Report (' . date('d-M-Y', strtotime($from)) . ' to ' . date('d-M-Y', strtotime($to)) . ')';
$sheet->mergeCells('A1:' . $lastColLetter . '1');
$sheet->setCellValue('A1', $title);
$sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
$sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

$r = 3;
$grandTotalByCol = array_fill_keys($productColIds, 0);
$grandInvoiceCount = 0;

if (empty($byDate)) {
    $sheet->setCellValue('A3', 'No confirmed Customer Invoices found for this date range.');
} else {
    foreach ($byDate as $date => $rowsForDate) {
        // Header row for this date's block
        $col = 0;
        foreach ($headers as $h) {
            setCellIdx($sheet, $col, $r, $h);
            $col++;
        }
        $sheet->getStyle("A$r:{$lastColLetter}$r")->getFont()->setBold(true);
        $sheet->getStyle("A$r:{$lastColLetter}$r")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E2F3');
        $sheet->getStyle("A$r:{$lastColLetter}$r")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);
        $r++;

        $sno = 1;
        $subTotalByCol = array_fill_keys($productColIds, 0);

        foreach ($rowsForDate as $inv) {
            $custId = (int)$inv['customer_id'];
            $cust = $customersById[$custId] ?? null;
            $name = $custId !== 0 && $cust ? $cust['name'] : 'Walking Customer';
            $phone = $custId !== 0 && $cust ? $cust['mobile'] : '';
            $location = $custId !== 0 && $cust ? $cust['address'] : '';

            $items = $itemsByInv[$inv['inv_id']] ?? [];
            $qtyByCol = array_fill_keys($productColIds, 0);
            $rates = [];
            foreach ($items as $it) {
                $qtyByCol[(int)$it['pr_id']] = (int)$it['qty'];
                $rates[] = (string)(int)round((float)$it['amount']);
            }
            foreach ($qtyByCol as $pid => $q) { $subTotalByCol[$pid] += $q; $grandTotalByCol[$pid] += $q; }
            $billingRate = implode('/', $rates);

            $col = 0;
            setCellIdx($sheet, $col, $r, $sno); $col++;
            setCellIdx($sheet, $col, $r, date('d-m-Y', strtotime($inv['date']))); $col++;
            setCellIdx($sheet, $col, $r, $inv['inv_number']); $col++;
            setCellIdx($sheet, $col, $r, (float)$inv['total']); $col++;
            setCellIdx($sheet, $col, $r, $billingRate); $col++;
            setCellIdx($sheet, $col, $r, $name); $col++;
            setCellIdx($sheet, $col, $r, $location); $col++;
            setCellIdx($sheet, $col, $r, ''); $col++; // STATE — not tracked, fill manually
            setCellIdx($sheet, $col, $r, $phone); $col++;
            foreach ($productColIds as $pid) {
                $q = $qtyByCol[$pid];
                setCellIdx($sheet, $col, $r, $q > 0 ? $q : '-');
                $col++;
            }
            setCellIdx($sheet, $col, $r, $remarksByInv[$inv['inv_id']] ?? ''); $col++;
            setCellIdx($sheet, $col, $r, ''); $col++; // TRANSACTION NUMBER — not tracked

            $sno++;
            $r++;
            $grandInvoiceCount++;
        }

        // TOTAL row for this date's block — only the product qty columns are summed,
        // matching the user's own sheet (other columns left blank on the TOTAL row).
        setCellIdx($sheet, 0, $r, 'TOTAL');
        $sheet->getStyle("A$r")->getFont()->setBold(true);
        $col = count($fixedHeaders);
        foreach ($productColIds as $pid) {
            $sum = $subTotalByCol[$pid];
            setCellIdx($sheet, $col, $r, $sum > 0 ? $sum : '-');
            $col++;
        }
        $sheet->getStyle("A$r:{$lastColLetter}$r")->getFont()->setBold(true);
        $sheet->getStyle("A$r:{$lastColLetter}$r")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FCE4D6');
        $r++;
        $r++; // one blank row between date blocks
    }
}

// Column widths
$sheet->getColumnDimension('A')->setWidth(6);
$sheet->getColumnDimension('B')->setWidth(12);
$sheet->getColumnDimension('C')->setWidth(16);
$sheet->getColumnDimension('D')->setWidth(12);
$sheet->getColumnDimension('E')->setWidth(14);
$sheet->getColumnDimension('F')->setWidth(22);
$sheet->getColumnDimension('G')->setWidth(22);
$sheet->getColumnDimension('H')->setWidth(10);
$sheet->getColumnDimension('I')->setWidth(14);
foreach ($productColIds as $i => $pid) {
    $sheet->getColumnDimension(colLetter(count($fixedHeaders) + $i))->setWidth(12);
}
$sheet->getColumnDimension(colLetter($numCols - 2))->setWidth(20);
$sheet->getColumnDimension(colLetter($numCols - 1))->setWidth(20);

$lastRow = $r - 1;
if ($lastRow >= 3) {
    $sheet->getStyle("A3:{$lastColLetter}{$lastRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
}
$sheet->freezePane('A3');

$filename = 'WALKIN_CUSTOMER_' . date('Y-m-d') . '.xlsx';
if (ob_get_length()) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');

$writer = new XlsxWriter($spreadsheet);
$writer->setPreCalculateFormulas(false);
$writer->save('php://output');
exit;

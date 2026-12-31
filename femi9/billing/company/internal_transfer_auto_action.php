<?php
include("checksession.php"); require_once("include/PermissionCheck.php"); requireAnyPermission(['internal_transfer','stock_transfers']);
require_once("include/GodownAccess.php");
require_once("include/StockService.php");
require_once("include/NeksomoStockBridge.php");
require_once("include/AutoTransferDemand.php");
include("config.php");
include("RemoveSpecialChar.php");

error_reporting(0);

// Internal Stock Transfer is a finance-only area.
$__usertype = get_login_usertype($db_conn);
if ($__usertype !== 'finance') {
    header("Location: dashboard.php");
    exit;
}

// Manual internal transfers use a free-typed inv_number following a fixed
// per-leg convention observed in real data: "G/<FY>/<seq>" for Neksomo ->
// Healthcare, "S/<FY>/<seq>" for Healthcare -> LLP, FY as "26-27" (Apr-Mar),
// seq an increasing integer per prefix+FY (not reset mid-year). This
// generates the next number in that same series instead of reusing the
// internal AUTO... tempid as the invoice number.
function next_internal_transfer_invoice_number(mysqli $db, string $prefix): string
{
    $month = (int) date('n');
    $year  = (int) date('Y');
    $fy = ($month >= 4)
        ? substr((string) $year, -2) . '-' . substr((string) ($year + 1), -2)
        : substr((string) ($year - 1), -2) . '-' . substr((string) $year, -2);

    $pattern = $prefix . '/' . $fy . '/%';
    $stmt = $db->prepare(
        "SELECT MAX(CAST(SUBSTRING_INDEX(inv_number, '/', -1) AS UNSIGNED)) AS max_seq
         FROM internal_transfer_invoice WHERE inv_number LIKE ?"
    );
    $stmt->bind_param('s', $pattern);
    $stmt->execute();
    $maxSeq = (int) ($stmt->get_result()->fetch_assoc()['max_seq'] ?? 0);
    $stmt->close();

    return $prefix . '/' . $fy . '/' . ($maxSeq + 1);
}

$productIds = $_REQUEST['product_id'] ?? [];
$qtyArr     = $_REQUEST['qty'] ?? [];
$rate1Arr   = $_REQUEST['rate1'] ?? []; // Neksomo -> Healthcare rate, entered on this page
$rate2Arr   = $_REQUEST['rate2'] ?? []; // Healthcare -> LLP rate, entered on this page
// Each leg's physical warehouse, per row — Neksomo, Healthcare, and LLP can
// each hold stock across more than one warehouse, so Source/Intermediate/
// Destination are independently submitted and trusted per row.
$warehouseSourceArr       = $_REQUEST['warehouse_source'] ?? [];
$warehouseIntermediateArr = $_REQUEST['warehouse_intermediate'] ?? [];
$warehouseDestArr         = $_REQUEST['warehouse_dest'] ?? [];

// Which specific orders the user unchecked in the Order Breakdown / View
// All Orders popups (see internal_transfer_auto.php's collectExcludedSourceIds())
// — a flat list of "tp:<po_id>:<product_id>" / "cp:<po_id>:<product_id>" /
// "ot:<tempid>:<product_id>" strings. Without this, the marking loop below
// had no way to know which order the user meant to leave out, and could
// mark a DIFFERENT (non-excluded) order "transferred" instead — silently
// mislabeling it as fulfilled when its stock never actually moved, while
// the order the user genuinely wanted to skip stays wrongly outstanding.
// $excludedSourceIds is validated as a flat array of strings only; never
// trusted beyond that shape.
$excludedSourceIds = [];
$rawExcluded = json_decode((string) ($_REQUEST['excluded_source_ids'] ?? '[]'), true);
if (is_array($rawExcluded)) {
    foreach ($rawExcluded as $sid) {
        if (is_string($sid)) { $excludedSourceIds[$sid] = true; }
    }
}

if (!is_array($productIds) || count($productIds) === 0) {
    $_SESSION['errorMessage'] = "No products submitted.";
    echo "<script>window.location='internal_transfer_auto?invalid';</script>";
    exit;
}

$neksomoId    = get_neksomo_godown_id($db_conn);
$healthcareId = resolve_godown_id_by_gname($db_conn, 'FEMI HEALTH CARE');
$llpId        = resolve_godown_id_by_gname($db_conn, 'FEMI NAYAN LLP');

if (!$neksomoId || !$healthcareId || !$llpId) {
    $_SESSION['errorMessage'] = "Required company profiles not found.";
    echo "<script>window.location='internal_transfer_auto?misconfigured';</script>";
    exit;
}

// Same authorization gate internal_transfer_action.php applies to the two
// godowns a manual transfer names — the three fixed godowns this feature
// always moves through are no different, so a company user not allowed to
// touch one of them can't use this shortcut to bypass that.
if (!is_godown_allowed($db_conn, (int)$neksomoId) || !is_godown_allowed($db_conn, (int)$healthcareId) || !is_godown_allowed($db_conn, (int)$llpId)) {
    $_SESSION['errorMessage'] = "You are not authorized to use this company profile.";
    echo "<script>window.location='internal_transfer_auto?unauthorized';</script>";
    exit;
}

$rows = [];
foreach ($productIds as $i => $rawPid) {
    $pid   = (int) $rawPid;
    $qty   = (int) RemoveSpecialChar($qtyArr[$i] ?? '0');
    $rate1 = (float) ($rate1Arr[$i] ?? 0);
    $rate2 = (float) ($rate2Arr[$i] ?? 0);
    $sourceWarehouseId       = filter_var($warehouseSourceArr[$i] ?? '', FILTER_VALIDATE_INT) ?: null;
    $intermediateWarehouseId = filter_var($warehouseIntermediateArr[$i] ?? '', FILTER_VALIDATE_INT) ?: null;
    $destWarehouseId         = filter_var($warehouseDestArr[$i] ?? '', FILTER_VALIDATE_INT) ?: null;
    if ($pid <= 0 || $qty <= 0) continue;
    $rows[] = [
        'pid' => $pid, 'qty' => $qty, 'rate1' => $rate1, 'rate2' => $rate2,
        'source_warehouse_id' => $sourceWarehouseId,
        'intermediate_warehouse_id' => $intermediateWarehouseId,
        'dest_warehouse_id' => $destWarehouseId,
    ];
}

if (empty($rows)) {
    $_SESSION['errorMessage'] = "No valid quantities submitted.";
    echo "<script>window.location='internal_transfer_auto?invalid';</script>";
    exit;
}

$stockService = new StockService($db_conn);
$createdBy    = $_SESSION['LOGIN_USER'] ?? 'system';

// Unchecking a line in the Order Breakdown / View All Orders modals only
// ever adjusts the qty number for THIS transfer run — it's a same-run
// adjustment, not a "skip this order today" decision. An order left out
// this way simply isn't part of $legTwoQty below, so it's never marked
// 'transferred' and naturally reappears as outstanding demand the very
// next time Auto Transfer runs, same day or not. No skip-table row is
// written for it (contrast with reason='transferred' below, which really
// must persist — that one reflects stock that has actually moved).
$username     = htmlspecialchars(strip_tags(trim($_SESSION['LOGIN_USER'] ?? '')), ENT_QUOTES, 'UTF-8');
$usertype     = htmlspecialchars(strip_tags(trim($Login_user_TYPEvl ?? '')), ENT_QUOTES, 'UTF-8');
$date         = date('Y-m-d');

$tempidBase = 'AUTO' . date('YmdHis') . str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT);
$tempid1 = $tempidBase . '-N1'; // Neksomo -> Healthcare
$tempid2 = $tempidBase . '-N2'; // Healthcare -> LLP

$cappedRows = [];

$db_conn->begin_transaction();

try {
    // Generated inside the same transaction as the inserts that consume
    // them, so the MAX-based lookup sees any number this same batch has
    // already claimed.
    $invNumber1 = next_internal_transfer_invoice_number($db_conn, 'G'); // Neksomo -> Healthcare
    $invNumber2 = next_internal_transfer_invoice_number($db_conn, 'S'); // Healthcare -> LLP

    $stmtInvChk = $db_conn->prepare("SELECT COUNT(*) AS n FROM internal_transfer_invoice WHERE tempid = ?");
    $stmtInvIns = $db_conn->prepare(
        "INSERT INTO internal_transfer_invoice (tempid, inv_id, inv_number, courier_charges)
         VALUES (?, '0', ?, '0')"
    );
    $stmtProdIns = $db_conn->prepare(
        "INSERT INTO internal_transfer
             (tempid, send_from, send_to, date, product_id, qty, price, discount,
              sub_total, gst, gst_type, taxable_value, gst_amount, total, hsn, username, usertype)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmtProd = $db_conn->prepare("SELECT gst, gst_type, hsn FROM products WHERE id = ?");

    /**
     * Writes one internal_transfer_invoice (once per tempid) + one
     * internal_transfer row, then performs the StockService
     * transferOut/transferIn pair. Returns ['qty' => actual qty moved,
     * 'available' => stock available at this leg's source at commit time]
     * — actual qty may be less than requested $qty if stock is insufficient
     * at commit time (re-validated here, never trusting the popup's
     * earlier snapshot); 'available' lets the caller build a specific
     * "why was this short" reason instead of just reporting the shortfall
     * number.
     */
    $writeLeg = function (
        string $tempid, string $invNumber, string $sendFrom, string $sendTo, int $pid, int $qty, float $rate,
        ?int $sourceWarehouseId, ?int $destWarehouseId
    ) use (
        $db_conn, $stockService, $createdBy, $username, $usertype, $date,
        $stmtInvChk, $stmtInvIns, $stmtProdIns, $stmtProd, $Login_user_TYPEvl
    ): array {
        $available = (int) ($stockService->getClosingQty($pid, $Login_user_TYPEvl, $sendFrom, $sourceWarehouseId) ?? 0);
        $actualQty = min($qty, $available);
        if ($actualQty <= 0) return ['qty' => 0, 'available' => $available];

        $stmtProd->bind_param('i', $pid);
        $stmtProd->execute();
        $prod = $stmtProd->get_result()->fetch_assoc();
        if (!$prod) return ['qty' => 0, 'available' => $available];

        $gst      = (float) $prod['gst'];
        $gstType  = ($prod['gst_type'] === 'inclusive') ? 'inclusive' : 'exclusive';
        $hsn      = $prod['hsn'];
        $subTotal = $rate * $actualQty;

        if ($gstType === 'inclusive') {
            $total         = $subTotal;
            $taxableValue  = number_format($total / (1 + $gst / 100), 2, '.', '');
            $gstAmount     = number_format($total - $taxableValue, 2, '.', '');
        } else {
            $taxableValue = number_format($subTotal, 2, '.', '');
            $gstAmount    = number_format($subTotal * $gst / 100, 2, '.', '');
            $total        = (float) $taxableValue + (float) $gstAmount;
        }

        $stmtInvChk->bind_param('s', $tempid);
        $stmtInvChk->execute();
        if ((int) $stmtInvChk->get_result()->fetch_assoc()['n'] === 0) {
            $stmtInvIns->bind_param('ss', $tempid, $invNumber);
            $stmtInvIns->execute();
        }

        $disc = 0.0;
        $stmtProdIns->bind_param(
            'ssssiiddddsssssss',
            $tempid, $sendFrom, $sendTo, $date, $pid, $actualQty,
            $rate, $disc, $subTotal, $gst, $gstType, $taxableValue, $gstAmount, $total, $hsn,
            $username, $usertype
        );
        $stmtProdIns->execute();

        $outResult = $stockService->transferOut(
            $pid, $Login_user_TYPEvl, $sendFrom, $actualQty,
            'transfer', $tempid, $createdBy, true, $sourceWarehouseId
        );
        $stockService->transferIn(
            $pid, $Login_user_TYPEvl, $sendTo, $actualQty,
            'transfer', $tempid, $createdBy, true,
            $outResult['consumed_rate'] ?? null, $destWarehouseId
        );

        return ['qty' => $actualQty, 'available' => $available];
    };

    $stmtProdName = $db_conn->prepare("SELECT productName FROM products WHERE id = ?");

    foreach ($rows as $row) {
        $pid = $row['pid'];
        $requestedQty = $row['qty'];

        // Snapshot which orders are currently behind this product's demand
        // BEFORE moving stock, so they can be marked covered afterward —
        // tp_purchase_orders.status / ot_sales_invoice.status / wa_po_
        // purchase_orders.status stay 'waiting'/'draft' even after a
        // successful transfer (by design, per the spec — fulfilling a PO
        // is still a separate manual step), so without this a second
        // Transfer Now click would re-count and re-move the same demand.
        $contributingOrders = get_auto_transfer_breakdown_for_product($db_conn, $pid, $llpId);

        // Each leg's endpoint warehouse is independently user-selected:
        // Leg 1 moves Neksomo's Source Godown stock into Healthcare's
        // Intermediate Godown; Leg 2 moves that same Intermediate Godown
        // stock into LLP's Destination Godown. Healthcare's own warehouse
        // (Intermediate) is Leg 1's destination AND Leg 2's source — it's
        // one picker, not two, since it's the single physical place that
        // leg's stock actually sits between the two hops.
        $legOne    = $writeLeg($tempid1, $invNumber1, (string) $neksomoId, (string) $healthcareId, $pid, $requestedQty, $row['rate1'], $row['source_warehouse_id'], $row['intermediate_warehouse_id']);
        $legOneQty = $legOne['qty'];

        $legTwoQty = 0;
        if ($legOneQty > 0) {
            $legTwo    = $writeLeg($tempid2, $invNumber2, (string) $healthcareId, (string) $llpId, $pid, $legOneQty, $row['rate2'], $row['intermediate_warehouse_id'], $row['dest_warehouse_id']);
            $legTwoQty = $legTwo['qty'];
        }

        // Popup-friendly shortfall detail — WHY this product came up short,
        // not just by how much. Recorded for a full skip (legOneQty <= 0)
        // too, which previously vanished from $cappedRows entirely via the
        // old bare `continue`, silently under-reporting how many products
        // never moved at all.
        if ($legTwoQty < $requestedQty) {
            $stmtProdName->bind_param('i', $pid);
            $stmtProdName->execute();
            $productName = $stmtProdName->get_result()->fetch_assoc()['productName'] ?? "Product #$pid";

            if ($legOneQty < $requestedQty) {
                $reason = "Insufficient stock in Neksomo (only {$legOne['available']} available, needed $requestedQty)";
            } else {
                $reason = "Insufficient stock in Healthcare after receiving from Neksomo (only {$legTwo['available']} available)";
            }

            $cappedRows[] = [
                'product_name' => $productName,
                'requested'    => $requestedQty,
                'transferred'  => $legTwoQty,
                'shortfall'    => $requestedQty - $legTwoQty,
                'reason'       => $reason,
            ];
        }

        if ($legOneQty <= 0) continue;

        save_auto_transfer_default_rate($db_conn, $pid, $row['rate1'], $row['rate2'], $createdBy);

        // Credits each contributing order with however much of its own
        // (already-remaining) qty actually fit within what was really
        // moved ($legTwoQty) — TP orders claim their share first (real,
        // completable purchase orders), then CP, then OT drafts get
        // whatever's left over. Unlike before, an order that doesn't get
        // FULLY covered this run is now given PARTIAL credit instead of
        // none at all — record_auto_transfer_partial() permanently bumps
        // that order line's own transferred_qty, so next time (today or
        // any later day) it correctly shows only its own remainder as
        // still required, not its full original qty again. Walking each
        // source's own list in order and stopping once $remaining hits 0
        // means an order past that point is left untouched (0 credited),
        // so it stays fully outstanding.
        //
        // Orders the user explicitly unchecked in the Order Breakdown /
        // View All Orders popups ($excludedSourceIds) are skipped entirely
        // here — never credited and never allowed to consume from
        // $remaining. Without this, the walk had no idea which order the
        // popups' checkboxes referred to (that choice was never part of
        // the submitted product_id[]/qty[] totals) and could credit the
        // WRONG order purely by PO-id order, leaving the order the user
        // actually meant to exclude falsely shown as (partly) fulfilled
        // while the one they wanted transferred stayed untouched.
        // Shop (DM Get Order invoices) deliberately excluded from this walk —
        // user request, 2026-11-17: "Transfer Now" (this TP/CP/OT
        // replenishment action) must never touch Shop Invoice stock at all,
        // not even when a replenishment run happens to bring in enough for
        // both. Shop Invoices only ever release via their own dedicated
        // "Release Shop Invoice Stock" button/action
        // (release-shop-invoice-stock-action.php), which checks each
        // invoice's own warehouse's current stock independently — including
        // whatever this replenishment just brought into LLP. Any stock this
        // run pulls in on Shop's behalf (it's still part of $available/
        // $legTwoQty's sizing) simply sits in LLP until that separate button
        // is clicked; OT picks up whatever Shop would otherwise have claimed
        // here, same lowest-priority-last ordering as before.
        // SS (Superstockist drafts) walks alongside OT in this same loop,
        // same lowest-priority tier — UNLIKE Shop, SS is NOT excluded here:
        // its eventual "Confirm" click (company/user-manage-invoice.php)
        // checks CURRENT stock at confirm time, same as OT's own confirm
        // step, so transferred_qty bookkeeping here is purely an internal
        // "don't double-count already-satisfied demand" optimization, not
        // something the Confirm step itself depends on (2026-12-29).
        $remaining = $legTwoQty;
        foreach (['tp', 'cp', 'ot', 'ss'] as $sourceType) {
            foreach ($contributingOrders[$sourceType] as $order) {
                if ($remaining <= 0) { break 2; } // nothing left to credit to any further order, any source
                if (isset($excludedSourceIds[$order['source_id']])) { continue; }
                $orderQty = (int) $order['qty']; // already this line's own REMAINING qty (qty - transferred_qty), not its full original
                if ($orderQty <= 0) continue;
                $creditQty = min($orderQty, $remaining);
                $remaining -= $creditQty;
                $sourceRef = substr($order['source_id'], strlen($sourceType) + 1); // strip "tp:"/"cp:"/"ot:"/"ss:" prefix
                record_auto_transfer_partial($db_conn, $sourceType, $sourceRef, $creditQty, $createdBy, $tempid2);
            }
        }
    }

    $stmtInvChk->close();
    $stmtInvIns->close();
    $stmtProdIns->close();
    $stmtProd->close();
    $stmtProdName->close();

    $db_conn->commit();
} catch (StockException $e) {
    $db_conn->rollback();
    $_SESSION['errorMessage'] = "Stock error: " . $e->getMessage();
    echo "<script>window.location='internal_transfer_auto?InvalidStock&&AlertStockError';</script>";
    exit;
} catch (\Throwable $e) {
    $db_conn->rollback();
    error_log("internal_transfer_auto_action error: " . $e->getMessage());
    $_SESSION['errorMessage'] = "An error occurred. Please try again.";
    echo "<script>window.location='internal_transfer_auto?saveerror';</script>";
    exit;
}

$_SESSION['sucMessage'] = "Auto transfer complete (Neksomo->Healthcare: $invNumber1, Healthcare->LLP: $invNumber2).";
// Rendered as its own detailed popup (product / requested / transferred /
// short by / reason) on internal_transfer_manage.php — replaces the old
// plain-text "Capped: ..." sentence, which only gave a total shortfall
// number with no explanation of which leg ran short and why.
if (!empty($cappedRows)) {
    $_SESSION['autoTransferShortfalls'] = json_encode($cappedRows);
}
echo "<script>window.location='internal_transfer_manage';</script>";

<?php
include("checksession.php"); require_once("include/PermissionCheck.php"); requireAnyPermission(['ss','st','dt','sdt','shop','cus','stock_request','ot_channels','debit_note','manage_return','demo_free','report','payment_entry','manage_payment_entry','territory_partner']);
include("config.php");
require_once("include/StockService.php");

$returnid       = base64_decode($_REQUEST['returnid'] ?? '');
$urlname        = preg_replace('/[^A-Za-z0-9_\-\/]/', '', (string)($_REQUEST['urlname'] ?? 'stock_return_pending'));
$updatestatus   = $_REQUEST['updatestatus'] ?? '';
$createdBy      = $_SESSION['LOGIN_USER'] ?? 'system';
$stockService   = new StockService($db_conn);

if (empty($returnid)) {
    die("Error: return ID required");
}

// ── Update damaged qty (accept path only) ────────────────────────────────────
if ($updatestatus === 'accept' && !empty($_REQUEST['rtnid'])) {
    $rtnids       = explode(',', implode(',', (array)$_REQUEST['rtnid']));
    $damaged_qtys = explode(',', implode(',', (array)$_REQUEST['damaged_qty']));
    foreach ($rtnids as $idx => $rid) {
        $rid = (int)$rid;
        $dmg = (int)($damaged_qtys[$idx] ?? 0);
        if (!$rid) continue;
        $s = $db_conn->prepare(
            "UPDATE user_return_stock_items SET damaged_qty = ? WHERE id = ?"
        );
        $s->bind_param('ii', $dmg, $rid);
        $s->execute();
        $s->close();
    }
}

// ── Load return header ────────────────────────────────────────────────────────
$stmt = $db_conn->prepare(
    "SELECT * FROM user_return_stock WHERE returnid = ? AND deleted_at IS NULL"
);
$stmt->bind_param('s', $returnid);
$stmt->execute();
$returnHeader = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$returnHeader) {
    die("Return not found: $returnid");
}

// Idempotency guard — don't process if already accepted or rejected
if ($returnHeader['status'] !== 'pending') {
    echo "<script>window.location='".preg_replace('/[^A-Za-z0-9_\-\/]/','',$urlname)."?updatedsuccess';</script>";
    exit;
}

$fromusertype = $returnHeader['from_usertype'];
$fromuserid   = $returnHeader['from_userid'];
$to_usertype  = $returnHeader['to_usertype'];
$to_userid    = $returnHeader['to_userid'];
$total_amount = (int)$returnHeader['total'];

// ── Load return items ─────────────────────────────────────────────────────────
$stmt = $db_conn->prepare(
    "SELECT * FROM user_return_stock_items WHERE returnid = ? AND status = 'pending' AND deleted_at IS NULL"
);
$stmt->bind_param('s', $returnid);
$stmt->execute();
$items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ─────────────────────────────────────────────────────────────────────────────
// REJECT — return refused, restore buyer's stock
// ─────────────────────────────────────────────────────────────────────────────
if ($updatestatus === 'reject') {

    $db_conn->begin_transaction();
    try {
        foreach ($items as $item) {
            $prid = (int) $item['prid'];
            $qty  = (int) $item['qty'];

            // Restore buyer's returnqty ↓ and closing_qty ↑
            $stockService->rejectReturn(
                $prid, $fromusertype, $fromuserid,
                $qty, $returnid, $createdBy,
                true // externalTransaction
            );

            $s = $db_conn->prepare(
                "UPDATE user_return_stock_items SET status = 'reject'
                  WHERE returnid = ? AND prid = ?"
            );
            $s->bind_param('si', $returnid, $prid);
            $s->execute();
            $s->close();
        }

        // Decrement credit balance if it was recorded
        $s = $db_conn->prepare(
            "SELECT credit_amount FROM return_credit
              WHERE usertype = ? AND userid = ?"
        );
        $s->bind_param('ss', $fromusertype, $fromuserid);
        $s->execute();
        $creditRow = $s->get_result()->fetch_assoc();
        $s->close();

        if ($creditRow) {
            $newCredit = max(0, (int)$creditRow['credit_amount'] - $total_amount);
            $s = $db_conn->prepare(
                "UPDATE return_credit SET credit_amount = ?
                  WHERE usertype = ? AND userid = ?"
            );
            $s->bind_param('iss', $newCredit, $fromusertype, $fromuserid);
            $s->execute();
            $s->close();
        }

        $s = $db_conn->prepare(
            "UPDATE user_return_stock SET status = 'reject' WHERE returnid = ?"
        );
        $s->bind_param('s', $returnid);
        $s->execute();
        $s->close();

        $db_conn->commit();

    } catch (\Throwable $e) {
        $db_conn->rollback();
        error_log("return-action reject error: " . $e->getMessage());
        die("Return rejection failed. Please try again.");
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// ACCEPT — return approved, credit stock back to receiver (to_user = company)
//           AND remove returned goods from the sender's (from_user) ledger
// ─────────────────────────────────────────────────────────────────────────────
if ($updatestatus === 'accept') {

    // Stock must come back to wherever it originally went out from — the
    // same godown AND the same warehouse the original invoice used (2026-12-29,
    // user correction: "enna godown la irunthu product pogutho anga than stock
    // varum" — not a fixed destination). The godown part (to_usertype/to_userid)
    // is already correct as inherited from the return header. The warehouse
    // isn't on user_return_stock at all, so resolve it from the original
    // invoice: user_return_stock.invnumber actually stores that invoice's
    // inv_id (confirmed against real data), which joins straight to
    // user_invoice.inv_id/warehouse_id. Older invoices predating warehouse
    // tracking have a null warehouse_id there too — in that case just fall
    // back to today's existing warehouse-less (null) behavior.
    $returnToUsertype  = $to_usertype;
    $returnToUserid    = $to_userid;
    $returnWarehouseId = null;
    $invStmt = $db_conn->prepare("SELECT warehouse_id FROM user_invoice WHERE inv_id = ? LIMIT 1");
    $invStmt->bind_param('s', $returnHeader['invnumber']);
    $invStmt->execute();
    $origInvoice = $invStmt->get_result()->fetch_assoc();
    $invStmt->close();
    if ($origInvoice && !empty($origInvoice['warehouse_id'])) {
        $returnWarehouseId = (int) $origInvoice['warehouse_id'];
    }

    $db_conn->begin_transaction();
    try {
        foreach ($items as $item) {
            $prid = (int) $item['prid'];
            $qty  = (int) $item['qty'];

            // acceptReturn() requires an existing stock row at the exact
            // (product, user, warehouse) triple — unlike credit(), it never
            // auto-creates one. A product may never have been stocked at
            // this exact warehouse before; seed a zero row so routing the
            // return to the original invoice's own warehouse doesn't fail
            // the whole accept with a missing-row error.
            if ($returnWarehouseId !== null) {
                $seedCheck = $db_conn->prepare(
                    "SELECT 1 FROM stock WHERE product_id = ? AND user_type = ? AND user_id = ? AND warehouse_id = ? LIMIT 1"
                );
                $seedCheck->bind_param('issi', $prid, $returnToUsertype, $returnToUserid, $returnWarehouseId);
                $seedCheck->execute();
                $exists = $seedCheck->get_result()->fetch_assoc();
                $seedCheck->close();
                if (!$exists) {
                    $seedIns = $db_conn->prepare(
                        "INSERT INTO stock
                            (product_id, opening_qty, opening_date, input_qty, sales_qty,
                             sent_qty, returnqty, closing_qty, user_type, user_id, warehouse_id, updated_at)
                         VALUES (?, 0, CURDATE(), 0, 0, 0, 0, 0, ?, ?, ?, NOW())"
                    );
                    $seedIns->bind_param('issi', $prid, $returnToUsertype, $returnToUserid, $returnWarehouseId);
                    $seedIns->execute();
                    $seedIns->close();
                }
            }

            // Credit receiver's input_qty ↑ and closing_qty ↑ (goods physically returned)
            $acceptResult = $stockService->acceptReturn(
                $prid, $returnToUsertype, $returnToUserid,
                $qty, $returnid, $createdBy,
                true, // externalTransaction
                $returnWarehouseId
            );
            if (empty($acceptResult['success'])) {
                throw new \RuntimeException(
                    "Stock credit failed for product {$prid} (to {$to_usertype}/{$to_userid}): "
                    . ($acceptResult['reason'] ?? 'unknown reason')
                );
            }

            // Remove buyer's (from_user) credited stock — they physically handed goods back
            // (input_qty ↓, closing_qty ↓).  Only applies when buyer maintains a ledger.
            if (in_array($fromusertype, StockService::STOCK_MAINTAINING_TYPES, true)) {
                $stockService->reverseCredit(
                    $prid, $fromusertype, $fromuserid,
                    $qty, 'return', $returnid, $createdBy,
                    true // externalTransaction
                );
            }

            $s = $db_conn->prepare(
                "UPDATE user_return_stock_items SET status = 'accept'
                  WHERE returnid = ? AND prid = ?"
            );
            $s->bind_param('si', $returnid, $prid);
            $s->execute();
            $s->close();
        }

        $s = $db_conn->prepare(
            "UPDATE user_return_stock SET status = 'accept' WHERE returnid = ?"
        );
        $s->bind_param('s', $returnid);
        $s->execute();
        $s->close();

        $db_conn->commit();

    } catch (\Throwable $e) {
        $db_conn->rollback();
        error_log("return-action accept error: " . $e->getMessage());
        die("Return acceptance failed. Please try again.");
    }
}

echo "<script>window.location='".preg_replace('/[^A-Za-z0-9_\-\/]/','',$urlname)."?updatedsuccess';</script>";
?>

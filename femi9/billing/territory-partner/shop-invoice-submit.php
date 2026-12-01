<?php
include("checksession.php");
include("config.php");
require_once 'include/invoice-reward-integration.php';
error_reporting(0);
date_default_timezone_set("Asia/Kolkata");

if (!isset($_REQUEST['invoice-submit'])) { header("Location: shop-manage-invoice.php"); exit; }

// Distinguishes an expected "fix your input" failure (bad invoice number)
// from an unexpected DB/system error — the two need different redirects.
class InvoiceNumberError extends \Exception {}

$invoice_id     = $_REQUEST['invoice_id'] ?? '';
$SubTotal       = (float)($_REQUEST['SubTotal']       ?? 0);
$discount       = (float)($_REQUEST['discount']       ?? 0);
$roundoff       = (float)($_REQUEST['roundoff']       ?? 0);
$courier        = (float)($_REQUEST['courier_charges']?? 0);
$total_amount   = round($SubTotal - $discount + $courier);
$tp_id          = (int)$Login_user_IDvl;
$created_by     = $_SESSION['LOGIN_USER'] ?? 'system';

// A draft can only be submitted with a date inside the allowed window; an
// already-submitted invoice may keep the date it has.
require_once 'include/InvoiceDateWindow.php';
$check_date = !empty($_REQUEST['update_invoice_date'])
    ? date("Y-m-d", strtotime($_REQUEST['update_invoice_date']))
    : tpInvoiceSavedDate($db_conn, 'user_invoice', $invoice_id);
if (!tpInvoiceDateOk($db_conn, 'user_invoice', $invoice_id, $check_date, $tp_id)) {
    $_SESSION['errorMessage'] = tpInvoiceDateError();
    header("Location: shop-invoice-add.php?InvoiceID=" . base64_encode($invoice_id) . "&invuser=shop&action=" . urlencode($_SESSION['ACTIONEDIT'] ?? ''));
    exit;
}

$db_conn->begin_transaction();
try {

    // Update invoice date if editing
    if (!empty($_REQUEST['update_invoice_date'])) {
        $upd_date = date("Y-m-d", strtotime($_REQUEST['update_invoice_date']));
        $s = $db_conn->prepare("UPDATE user_invoice SET date=? WHERE inv_id=? AND from_user_type=? AND from_user_id=?");
        $s->bind_param('sssi', $upd_date, $invoice_id, $Login_user_TYPEvl, $tp_id);
        $s->execute(); $s->close();
        $s = $db_conn->prepare("UPDATE user_invoice_items SET date=? WHERE inv_id=? AND from_user_type=? AND from_user_id=?");
        $s->bind_param('sssi', $upd_date, $invoice_id, $Login_user_TYPEvl, $tp_id);
        $s->execute(); $s->close();
    }

    $s = $db_conn->prepare("SELECT * FROM user_invoice WHERE inv_id=? LIMIT 1");
    $s->bind_param('s', $invoice_id);
    $s->execute();
    $inv = $s->get_result()->fetch_assoc();
    $s->close();

    // order-to-invoice.php creates invoices with inv_number stamped equal to
    // inv_id as a placeholder — shop-invoice-add.php shows a real "Invoice
    // Number *" field for those, submitted as part of this same form. Validate
    // and save it here, before anything else, so a duplicate/missing number
    // blocks the whole submit (no stock deduction, no receipt) rather than
    // silently going through with the placeholder.
    if ($inv && $inv['inv_number'] === $inv['inv_id']) {
        $new_inv_number = trim($_REQUEST['invnumber'] ?? '');
        if ($new_inv_number === '') {
            throw new InvoiceNumberError('Enter an invoice number before submitting.');
        }
        $s = $db_conn->prepare(
            "SELECT COUNT(*) AS n FROM user_invoice WHERE inv_number=? AND from_user_type=? AND from_user_id=? AND inv_id<>?"
        );
        $s->bind_param('ssss', $new_inv_number, $Login_user_TYPEvl, $tp_id, $invoice_id);
        $s->execute();
        $dupCount = (int)$s->get_result()->fetch_assoc()['n'];
        $s->close();
        if ($dupCount > 0) {
            throw new InvoiceNumberError('That invoice number already exists. Choose a different one.');
        }
        $s = $db_conn->prepare("UPDATE user_invoice SET inv_number=? WHERE inv_id=?");
        $s->bind_param('ss', $new_inv_number, $invoice_id);
        $s->execute(); $s->close();
        $inv['inv_number'] = $new_inv_number;
    }

    // Reverse any existing ledger entries before deducting fresh.
    // Idempotent: correct on first submit, re-submit, and edit.
    // FOR UPDATE prevents concurrent double-submit from restoring the same entries twice.
    $s = $db_conn->prepare(
        "SELECT product_id, qty FROM territory_partner_stock_ledger
         WHERE territory_partner_id=? AND ref_type='tp_invoice' AND ref_id=? FOR UPDATE"
    );
    $s->bind_param('is', $tp_id, $invoice_id);
    $s->execute();
    $prevEntries = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();

    foreach ($prevEntries as $le) {
        $s = $db_conn->prepare("UPDATE territory_partner_stock SET closing_qty=closing_qty+? WHERE territory_partner_id=? AND product_id=?");
        $s->bind_param('iii', $le['qty'], $tp_id, $le['product_id']);
        $s->execute(); $s->close();
    }
    if ($prevEntries) {
        $s = $db_conn->prepare("DELETE FROM territory_partner_stock_ledger WHERE territory_partner_id=? AND ref_type='tp_invoice' AND ref_id=?");
        $s->bind_param('is', $tp_id, $invoice_id);
        $s->execute(); $s->close();
    }

    // Fetch all invoice items
    $s = $db_conn->prepare("SELECT pr_id, qty FROM user_invoice_items WHERE inv_id=? AND from_user_type=? AND from_user_id=?");
    $s->bind_param('ssi', $invoice_id, $Login_user_TYPEvl, $tp_id);
    $s->execute();
    $items = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();

    // Deduct stock per item — FOR UPDATE prevents TOCTOU race on closing_qty
    foreach ($items as $item) {
        $prid = (int)$item['pr_id'];
        $qty  = (int)$item['qty'];

        $s = $db_conn->prepare("SELECT closing_qty FROM territory_partner_stock WHERE territory_partner_id=? AND product_id=? FOR UPDATE");
        $s->bind_param('ii', $tp_id, $prid);
        $s->execute();
        $before = (int)($s->get_result()->fetch_assoc()['closing_qty'] ?? 0);
        $s->close();

        $after = max(0, $before - $qty);

        $s = $db_conn->prepare("UPDATE territory_partner_stock SET closing_qty=? WHERE territory_partner_id=? AND product_id=?");
        $s->bind_param('iii', $after, $tp_id, $prid);
        $s->execute(); $s->close();

        $s = $db_conn->prepare(
            "INSERT INTO territory_partner_stock_ledger
             (territory_partner_id, product_id, action, qty, qty_before, qty_after, ref_type, ref_id, note, created_by)
             VALUES (?, ?, 'deduct', ?, ?, ?, 'tp_invoice', ?, 'shop invoice', ?)"
        );
        $s->bind_param('iiiiiss', $tp_id, $prid, $qty, $before, $after, $invoice_id, $created_by);
        $s->execute(); $s->close();
    }

    // Update invoice totals
    $s = $db_conn->prepare(
        "UPDATE user_invoice SET sub_total=?,discount=?,total=?,roundoff=?,courier_charges=?
         WHERE inv_id=? AND from_user_type=? AND from_user_id=?"
    );
    $s->bind_param('dddddssi', $SubTotal, $discount, $total_amount, $roundoff, $courier, $invoice_id, $Login_user_TYPEvl, $tp_id);
    $s->execute(); $s->close();

    // Insert/update receipt
    $receivedamount  = (float)($_REQUEST['receivedamount']  ?? 0);
    $receipt_method  = $_REQUEST['receipt_method']           ?? '';
    $receipt_remarks = htmlspecialchars(strip_tags($_REQUEST['receipt_remarks'] ?? ''), ENT_QUOTES, 'UTF-8');
    $receiptdate     = $inv['date'] ?? date("Y-m-d");
    $to_utype        = $inv['to_user_type'] ?? 'shop';
    $to_uid          = $inv['to_user_id']   ?? '';
    $from_utype      = $inv['from_user_type'] ?? $Login_user_TYPEvl;
    $from_uid        = $inv['from_user_id']   ?? (string)$Login_user_IDvl;

    $s = $db_conn->prepare("SELECT id,received FROM receipt WHERE inv_id=? AND (payment_type IS NULL OR payment_type != 'credit_note') LIMIT 1");
    $s->bind_param('s', $invoice_id);
    $s->execute();
    $existingReceipt = $s->get_result()->fetch_assoc();
    $s->close();

    // Whether this invoice was ever actually submitted before THIS call — the
    // real signal for "first submission" vs "re-editing an already-submitted
    // invoice". NOT the same as $_SESSION['ACTIONEDIT'] !== 'edit': a field
    // order (order-to-invoice.php) always redirects into shop-invoice-add.php
    // with action=edit even on its very first submission, so that flag alone
    // wrongly looked like a re-edit and skipped the reward below.
    $isFirstSubmission = !$existingReceipt;

    if ($existingReceipt) {
        $new_received   = (float)$existingReceipt['received'] + $receivedamount;
        $new_receivable = round($total_amount - $new_received);
        $rcpt_id        = (int)$existingReceipt['id'];
        $s = $db_conn->prepare("UPDATE receipt SET received=?,receivable=?,invoice_amount=?,receipt_method=?,receipt_remarks=? WHERE id=?");
        $s->bind_param('dddssi', $new_received, $new_receivable, $total_amount, $receipt_method, $receipt_remarks, $rcpt_id);
        $s->execute(); $s->close();
    } else {
        $receivable = round($total_amount - $receivedamount);
        $s = $db_conn->prepare(
            "INSERT INTO receipt (receiptid,inv_id,invoice_amount,received,receivable,date,
             from_user_type,from_user_id,to_user_type,to_user_id,receipt_method,receipt_remarks)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)"
        );
        // receiptid=s, inv_id=s, invoice_amount=d, received=d, receivable=d,
        // date=s, from_user_type=s, from_user_id=s, to_user_type=s, to_user_id=s,
        // receipt_method=s, receipt_remarks=s  (12 params)
        $s->bind_param('ssdddsssssss',
            $invoice_id, $invoice_id, $total_amount, $receivedamount, $receivable,
            $receiptdate, $from_utype, $from_uid, $to_utype, $to_uid,
            $receipt_method, $receipt_remarks
        );
        $s->execute(); $s->close();
    }

    $db_conn->commit();

} catch (InvoiceNumberError $e) {
    $db_conn->rollback();
    $_SESSION['errorMessage'] = $e->getMessage();
    header("Location: shop-invoice-add.php?InvoiceID=" . base64_encode($invoice_id) . "&invuser=shop&action=edit");
    exit;
} catch (\Throwable $e) {
    $db_conn->rollback();
    error_log('[TP shop-invoice-submit] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    $_SESSION['errorMessage'] = "An error occurred while submitting the invoice. Please try again.";
    header("Location: shop-manage-invoice.php?submiterror");
    exit;
}

if ($isFirstSubmission) {
    $invoice_number = $inv['inv_number'] ?? '';
    $rewardResult = checkAndAwardDailyReward(
        $db_conn,
        $Login_user_TYPEvl,
        $Login_user_IDvl,
        $invoice_id,
        $invoice_number
    );
    if (isset($rewardResult['success']) && $rewardResult['success']) {
        $_SESSION['reward_notification'] = $rewardResult;
    }
    if (!$rewardResult['success'] && !isset($rewardResult['already_rewarded'])) {
        error_log("Daily Reward Error: " . ($rewardResult['message'] ?? 'Unknown error'));
    }
}

unset($_SESSION['ACTIONEDIT']);
echo "<script>window.location='shop-invoice-print.php?invoiceid=" . base64_encode($invoice_id) . "';</script>";

<?php
include("checksession.php");
include("config.php");
error_reporting(0);

// Undoes a "Not Convert" (void) — mirrors void-order.php's own checks in
// reverse. Lets a TP take back a shop they'd marked Not Converted (e.g. the
// shop changed their mind) so it falls back into the normal Pending list and
// can be invoiced (or Not Converted again) like any other open order.
// 2026-12-26, user-requested, alongside a new "Not Converted" filter on
// manage-orders.php that this button lives next to.

$order_id = $_REQUEST['order_id'] ?? '';
$tp_id    = (int)$Login_user_IDvl;

if ($order_id === '') {
    header('Location: manage-orders.php');
    exit;
}

$stmt = $db_conn->prepare(
    "SELECT id, new_order, invoiced_inv_id, voided_at FROM tp_orders WHERE order_id=? AND tp_id=?"
);
$stmt->bind_param('si', $order_id, $tp_id);
$stmt->execute();
$lines = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

if (empty($lines)) {
    $_SESSION['errorMessage'] = "Order not found.";
    header('Location: manage-orders.php');
    exit;
}
if (empty($lines[0]['voided_at'])) {
    $_SESSION['errorMessage'] = "This order was not marked Not Converted.";
    header('Location: manage-orders.php');
    exit;
}
if (!empty($lines[0]['invoiced_inv_id'])) {
    // Shouldn't happen (void-order.php itself refuses to void an already-
    // invoiced order), but guard anyway rather than silently reconverting
    // something that's already past that stage.
    $_SESSION['errorMessage'] = "This order already has an invoice — nothing to reconvert.";
    header('Location: manage-orders.php');
    exit;
}

$stmtUn = $db_conn->prepare(
    "UPDATE tp_orders SET voided_at=NULL, voided_by_user_type=NULL, voided_by_user_id=NULL, void_reason=NULL WHERE order_id=? AND tp_id=?"
);
$stmtUn->bind_param('si', $order_id, $tp_id);
$stmtUn->execute();
$stmtUn->close();

$_SESSION['successMessage'] = "Order moved back to Pending.";
header('Location: manage-orders.php');
exit;

<?php
// Saves the editable "Courier Amount" shown on Track dashboard's own "Auto
// Later Pay" worklist. Same tp_purchase_orders.manual_courier_note_amount
// column company/tp-today-orders.php's own equivalent tab writes — this is
// just Track's own session-gated entry point to the same field. 2026-12-02,
// user request.
include("checksession.php");
include("config.php");
error_reporting(0);
header('Content-Type: application/json');

$poId = (int)($_POST['po_id'] ?? 0);
$amountRaw = $_POST['amount'] ?? '';

if ($poId <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid order.']);
    exit;
}

$amount = ($amountRaw === '') ? null : (float)$amountRaw;
if ($amount !== null && ($amount < 0 || !is_finite($amount))) {
    echo json_encode(['success' => false, 'message' => 'Enter a valid amount.']);
    exit;
}

$_check = $db_conn->query("SHOW COLUMNS FROM tp_purchase_orders LIKE 'manual_courier_note_amount'");
if ($_check && $_check->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_purchase_orders ADD COLUMN manual_courier_note_amount DECIMAL(12,2) NULL DEFAULT NULL");
}

$stmt = $db_conn->prepare("UPDATE tp_purchase_orders SET manual_courier_note_amount = ? WHERE id = ? AND courier_resolution_method = 'auto_later_pay'");
$stmt->bind_param('di', $amount, $poId);
$stmt->execute();
$ok = $stmt->error === '';
$stmt->close();

echo json_encode(['success' => $ok]);

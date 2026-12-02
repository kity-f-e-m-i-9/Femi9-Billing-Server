<?php
// Saves the company-side "manual courier note" amount shown on
// tp-today-orders.php's "Converted — No Courier Accepted" tab. Pure
// bookkeeping only — never touches tp_courier_payments, never affects
// Track's Received Amount or any official total. 2026-12-02, user request.
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('territory_partner_edit');
error_reporting(0);
header('Content-Type: application/json');

$poId = (int)($_POST['po_id'] ?? 0);
$amountRaw = $_POST['amount'] ?? '';

if ($poId <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid order.']);
    exit;
}

$amount = ($amountRaw === '' ) ? null : (float)$amountRaw;
if ($amount !== null && ($amount < 0 || !is_finite($amount))) {
    echo json_encode(['success' => false, 'message' => 'Enter a valid amount.']);
    exit;
}

$_check = $db_conn->query("SHOW COLUMNS FROM tp_purchase_orders LIKE 'manual_courier_note_amount'");
if ($_check && $_check->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_purchase_orders ADD COLUMN manual_courier_note_amount DECIMAL(12,2) NULL DEFAULT NULL AFTER excess_amount");
}

$stmt = $db_conn->prepare("UPDATE tp_purchase_orders SET manual_courier_note_amount = ? WHERE id = ?");
$stmt->bind_param('di', $amount, $poId);
$stmt->execute();
$ok = $stmt->affected_rows >= 0 && $stmt->error === '';
$stmt->close();

echo json_encode(['success' => $ok]);

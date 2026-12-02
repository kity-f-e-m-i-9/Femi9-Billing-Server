<?php
// Save endpoint for dm-order-view.php's qty edit. Scope-checked to
// assigned_cp_id = this CP's own id; refuses an already-invoiced order.
// CP edits are qty-only (never price -- that's Company's own capability,
// see company/ms-order-edit-action.php).
include("checksession.php");
include("config.php");
require_once(__DIR__ . '/../shared/MsOrderEdits.php');
require_once(__DIR__ . '/../shared/TpProductType.php');
header('Content-Type: application/json');
error_reporting(0);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}

$cpId = (int)$Login_user_IDvl;
$order_id = $_POST['order_id'] ?? '';
$reason = trim($_POST['reason'] ?? '');
$qtyRaw = $_POST['qty'] ?? [];
$newProductsRaw = $_POST['new_products'] ?? [];

if ($order_id === '' || !is_array($qtyRaw) || $reason === '') {
    echo json_encode(['success' => false, 'error' => 'Invalid request']);
    exit;
}

// Scope check -- this order must actually belong to this CP.
$stmtChk = $db_conn->prepare("SELECT 1 FROM ms_orders WHERE order_id = ? AND assigned_cp_id = ? LIMIT 1");
$stmtChk->bind_param('si', $order_id, $cpId);
$stmtChk->execute();
$owns = $stmtChk->get_result()->fetch_assoc();
$stmtChk->close();
if (!$owns) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'This order is not assigned to you.']);
    exit;
}

if (msOrderIsInvoiced($db_conn, $order_id)) {
    echo json_encode(['success' => false, 'error' => 'This order has already been invoiced and can no longer be edited.']);
    exit;
}

$qtyChanges = [];
foreach ($qtyRaw as $prId => $qty) {
    $qtyChanges[(int)$prId] = (int)$qty;
}

// New product lines a CP can add to the order (2026-12-01, user request) --
// must stay the SAME Napkin/Diaper category as the order's own existing
// products ("napkin na napkin thaan, diaper na diaper thaan" -- same rule
// already enforced on marketing/add_order.php's own cart). Never trust the
// client-side dropdown filter alone.
$newLines = [];
if (is_array($newProductsRaw) && !empty($newProductsRaw)) {
    $existingPrIdsStmt = $db_conn->prepare("SELECT pr_id FROM ms_orders WHERE order_id = ?");
    $existingPrIdsStmt->bind_param('s', $order_id);
    $existingPrIdsStmt->execute();
    $existingPrIds = array_column($existingPrIdsStmt->get_result()->fetch_all(MYSQLI_ASSOC), 'pr_id');
    $existingPrIdsStmt->close();

    $orderType = tpProductTypeOfProducts($db_conn, $existingPrIds);
    if ($orderType['mixed'] || $orderType['type'] === null) {
        echo json_encode(['success' => false, 'error' => 'Could not determine this order\'s product type -- cannot add a new product.']);
        exit;
    }

    $newPrIds = [];
    foreach ($newProductsRaw as $np) {
        $prId = (int)($np['pr_id'] ?? 0);
        $qty = (int)($np['qty'] ?? 0);
        if ($prId > 0 && $qty > 0) { $newPrIds[] = $prId; }
    }
    if (!empty($newPrIds)) {
        $newType = tpProductTypeOfProducts($db_conn, $newPrIds);
        if ($newType['mixed'] || $newType['type'] !== $orderType['type']) {
            echo json_encode(['success' => false, 'error' => 'The product(s) you\'re adding must be the same type (' . tpProductTypeLabel($orderType['type']) . ') as the rest of this order.']);
            exit;
        }
        foreach ($newProductsRaw as $np) {
            $prId = (int)($np['pr_id'] ?? 0);
            $qty = (int)($np['qty'] ?? 0);
            if ($prId > 0 && $qty > 0) { $newLines[] = ['pr_id' => $prId, 'qty' => $qty]; }
        }
    }
}

$cpName = $_SESSION['LOGIN_USER_NAME'] ?? '';
$result = msOrderApplyEdit($db_conn, $order_id, 'cp', $cpName, $qtyChanges, null, $reason, $newLines);

echo json_encode($result);

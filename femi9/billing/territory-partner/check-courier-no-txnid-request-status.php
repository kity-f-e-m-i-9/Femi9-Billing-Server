<?php
// Polled from pay-courier-payment.php while a "No Transaction ID" exception
// request is pending, so the TP sees Company's decision land live instead of
// having to notice and manually reload the page. 2026-11-28.
include("checksession.php");
include("config.php");
require_once __DIR__ . '/../shared/TpProductType.php';
require_once __DIR__ . '/../shared/TpCourierNoTxnIdRequest.php';
error_reporting(0);
header('Content-Type: application/json');

$tp_id = (int)$Login_user_IDvl;
$productType = tpResolveProductType($_GET['product_type'] ?? null);
$po_id = (int)($_GET['po_id'] ?? 0);
$poIdOrNull = $po_id > 0 ? $po_id : null;

tpEnsureCourierNoTxnIdRequestTable($db_conn);
$request = tpCourierNoTxnIdRequestGetLatest($db_conn, $tp_id, $productType, $poIdOrNull);

if (!$request) {
    echo json_encode(['status' => 'none']);
    exit;
}

echo json_encode([
    'status' => $request['status'],
    'applied' => $request['applied_at'] !== null,
    'rejection_reason' => $request['rejection_reason'],
]);

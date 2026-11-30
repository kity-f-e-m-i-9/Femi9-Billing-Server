<?php
include("checksession.php");
include("config.php");
require_once __DIR__ . '/../shared/TpProductType.php';
require_once __DIR__ . '/../shared/TpCourierNoTxnIdRequest.php';
header('Content-Type: application/json');
error_reporting(0);

function respond(bool $ok, string $message = '', array $extra = []): void
{
    echo json_encode(array_merge(['success' => $ok, 'message' => $message], $extra));
    exit;
}

$tp_id = (int)$Login_user_IDvl;
$productType = tpResolveProductType($_POST['product_type'] ?? null);
$po_id = (int)($_POST['po_id'] ?? 0);
$poIdOrNull = $po_id > 0 ? $po_id : null;
$note = trim((string)($_POST['note'] ?? ''));

if ($poIdOrNull !== null) {
    $chk = $db_conn->prepare("SELECT id FROM tp_purchase_orders WHERE id = ? AND territory_partner_id = ?");
    $chk->bind_param('ii', $poIdOrNull, $tp_id);
    $chk->execute();
    if (!$chk->get_result()->fetch_assoc()) { $chk->close(); respond(false, 'Order not found.'); }
    $chk->close();
}

tpEnsureCourierNoTxnIdRequestTable($db_conn);

// Refuse a second request while an earlier one for this exact scope is still
// pending or already-approved-but-unused — one live request at a time avoids
// a pile of duplicate asks for the same payment.
$existing = tpCourierNoTxnIdRequestGetLatest($db_conn, $tp_id, $productType, $poIdOrNull);
if ($existing && in_array($existing['status'], ['pending'], true)) {
    respond(false, 'You already have a pending request for this payment.');
}
if ($existing && $existing['status'] === 'approved' && $existing['applied_at'] === null) {
    respond(false, 'You already have an approved exception for this payment — go ahead and upload your screenshot.');
}

$id = tpCourierNoTxnIdRequestCreate($db_conn, $tp_id, $productType, $poIdOrNull, $note);
respond(true, '', ['id' => $id]);

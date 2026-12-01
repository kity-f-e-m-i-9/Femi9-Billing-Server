<?php
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('territory_partner');
include("config.php");
require_once __DIR__ . '/../shared/TpCourierNoTxnIdRequest.php';
header('Content-Type: application/json');
error_reporting(0);

function respond(bool $ok, string $message = ''): void
{
    echo json_encode(['success' => $ok, 'message' => $message]);
    exit;
}

$id = (int)($_POST['id'] ?? 0);
$decision = $_POST['decision'] ?? '';
if ($id <= 0 || !in_array($decision, ['approved', 'rejected'], true)) {
    respond(false, 'Invalid request.');
}

tpEnsureCourierNoTxnIdRequestTable($db_conn);

$row = $db_conn->query("SELECT status FROM tp_courier_no_txnid_requests WHERE id = $id")->fetch_assoc();
if (!$row) { respond(false, 'Request not found.'); }
if ($row['status'] !== 'pending') { respond(false, 'This request has already been reviewed.'); }

$reason = $decision === 'rejected' ? trim((string)($_POST['reason'] ?? '')) : null;
$reviewerName = trim((string)($_SESSION['LOGIN_USER_NAME'] ?? 'Company')) . ' (Company)';
$ok = tpCourierNoTxnIdRequestReview($db_conn, $id, $decision, $reviewerName, $reason);

respond($ok, $ok ? '' : 'Could not save — please refresh and try again.');

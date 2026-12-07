<?php
include("checksession.php");
require_once("include/PermissionCheck.php");
header('Content-Type: application/json');
error_reporting(0);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false]); exit;
}

if (!isset($_POST['csrf_token'], $_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'error' => 'csrf']); exit;
}

if (!hasPermission('ms_edit')) {
    echo json_encode(['success' => false]); exit;
}

$enc_id     = $_POST['id'] ?? '';
$new_status = array_key_exists('status', $_POST) ? (int)$_POST['status'] : -1;

if (empty($enc_id) || !in_array($new_status, [0, 1], true)) {
    echo json_encode(['success' => false]); exit;
}

$id = (int)base64_decode($enc_id);
if (!$id) { echo json_encode(['success' => false]); exit; }

$statusValue = $new_status === 1 ? 'active' : 'inactive';

$stmt = $db_conn->prepare("UPDATE marketing_staff SET account_status = ? WHERE id = ? AND deleted_at IS NULL");
$stmt->bind_param("si", $statusValue, $id);
$ok = $stmt->execute();
$stmt->close();

echo json_encode(['success' => $ok, 'new_status' => $new_status]);

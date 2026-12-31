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

if (!hasPermission('channel_partner_toggle_status')) {
    echo json_encode(['success' => false]); exit;
}

$enc_id      = $_POST['id'] ?? '';
$new_enabled = array_key_exists('enabled', $_POST) ? (int)$_POST['enabled'] : -1;

if (empty($enc_id) || !in_array($new_enabled, [0, 1], true)) {
    echo json_encode(['success' => false]); exit;
}

$id = (int)base64_decode($enc_id);
if (!$id) { echo json_encode(['success' => false]); exit; }

$_diaperPoCol = $db_conn->query("SHOW COLUMNS FROM channel_partners LIKE 'diaper_po_enabled'");
if ($_diaperPoCol && $_diaperPoCol->num_rows === 0) {
    $db_conn->query("ALTER TABLE channel_partners ADD COLUMN diaper_po_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active");
}

$stmt = $db_conn->prepare("UPDATE channel_partners SET diaper_po_enabled = ? WHERE id = ?");
$stmt->bind_param("ii", $new_enabled, $id);
$ok = $stmt->execute();
$stmt->close();

echo json_encode(['success' => $ok, 'new_enabled' => $new_enabled]);

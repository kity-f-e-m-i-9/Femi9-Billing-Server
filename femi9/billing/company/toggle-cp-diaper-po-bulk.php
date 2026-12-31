<?php
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('channel_partner');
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

$enabled = array_key_exists('enabled', $_POST) ? (int)$_POST['enabled'] : -1;
if (!in_array($enabled, [0, 1], true)) {
    echo json_encode(['success' => false]); exit;
}

$_diaperPoCol = $db_conn->query("SHOW COLUMNS FROM channel_partners LIKE 'diaper_po_enabled'");
if ($_diaperPoCol && $_diaperPoCol->num_rows === 0) {
    $db_conn->query("ALTER TABLE channel_partners ADD COLUMN diaper_po_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active");
}

// A Sales BDM session may only bulk-toggle CPs inside their own assigned
// districts — same scoping as manage-channel-partner.php's own row listing.
if (($Login_user_TYPEvl ?? '') === 'salesbdm') {
    require_once __DIR__ . '/../salesbdm/include/BdmCpScope.php';
    $myCpIds = getBdmAssignedCpIds($db_conn, (int)$salesBdmID, true);
    if (empty($myCpIds)) { echo json_encode(['success' => true, 'affected' => 0]); exit; }
    $idList = implode(',', array_map('intval', $myCpIds));
    $stmt = $db_conn->prepare("UPDATE channel_partners SET diaper_po_enabled = ? WHERE id IN ($idList)");
} else {
    $stmt = $db_conn->prepare("UPDATE channel_partners SET diaper_po_enabled = ?");
}
$stmt->bind_param("i", $enabled);
$stmt->execute();
$affected = $db_conn->affected_rows;
$stmt->close();

echo json_encode(['success' => true, 'enabled' => $enabled, 'affected' => $affected]);

<?php require_once __DIR__ . '/../shared/db-helpers.php'; include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('salesbdm_manage_delete');

$prid=$_REQUEST['prid'];
$prid=base64_decode($prid);

// Self-migrating soft-delete column — a hard DELETE here used to orphan
// every history row that references this bdm_id (courier-amount requests,
// shop-invoice-request review, location-change requests, district notes,
// manager_id chains). Same pattern as territory_partners.deleted_at /
// marketing_staff.deleted_at.
$_col = $db_conn->query("SHOW COLUMNS FROM sales_bdm_staff LIKE 'deleted_at'");
if ($_col && $_col->num_rows === 0) {
    $db_conn->query("ALTER TABLE sales_bdm_staff ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL");
}

$stmt = $db_conn->prepare("UPDATE sales_bdm_staff SET deleted_at = NOW(), account_status = 'inactive' WHERE id = ?");
$stmt->bind_param("i", $prid);
$stmt->execute();
$stmt->close();

echo "<script>window.location='salesbdm_manage?deletedDone';</script>";
?>

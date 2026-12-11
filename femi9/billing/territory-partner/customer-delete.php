<?php require_once __DIR__ . '/../shared/db-helpers.php';
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "tp", (int)$Login_user_IDvl, "customer_manage", "delete");
include("config.php");
$prid = (int)base64_decode($_REQUEST['prid'] ?? '');
if ($prid > 0) {
    mysqli_query($db_conn, "DELETE FROM customers WHERE id='".db_esc($prid)."'");
}
echo "<script>window.location='customer-manage.php?deletedDone';</script>";
?>

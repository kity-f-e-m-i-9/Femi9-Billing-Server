<?php require_once __DIR__ . '/../shared/db-helpers.php';
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "tp", (int)$Login_user_IDvl, "customer_invoice_add", "edit");
include("config.php");
error_reporting(0);

$inv_id_encode = $_REQUEST['inv_id'] ?? '';
$rowid         = (int)base64_decode($_REQUEST['rowid'] ?? '');

if ($rowid > 0) {
    $item = mysqli_fetch_array(mysqli_query($db_conn, "SELECT pr_id, qty FROM invoice_items WHERE id='".db_esc($rowid)."' LIMIT 1"));
    if ($item) {
        mysqli_query($db_conn, "DELETE FROM invoice_items WHERE id='".db_esc($rowid)."'");
    }
}

echo "<script>window.location='customer-invoice-add.php?InvoiceID=".urlencode($inv_id_encode)."&&ActionRemove';</script>";

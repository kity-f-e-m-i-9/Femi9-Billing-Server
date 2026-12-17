<?php require_once __DIR__ . '/../shared/db-helpers.php';
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "tp", (int)$Login_user_IDvl, "shop_invoice_manage", "view");
include("config.php");
require_once __DIR__ . '/../shared/TpShopInvoiceActionRequest.php';
require_once("include/ShopInvoiceHistory.php");
error_reporting(0);

$_tpShowInvMobile = hasPortalFieldVisible($db_conn, 'tp', (int)$Login_user_IDvl, 'shop_invoice_manage', 'mobile');

$getinvuser       = "shop";
$displaytitle     = "Manage Invoice - Shop";
$lablenamedisplay = "Shop Name";
$tablename        = "shop";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo $displaytitle; ?> : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/plugins/highlight/styles/github-gist.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="../../assets/images/neptune.png">
</head>
<body>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
<?php if (isset($_SESSION['successMessage'])) {
    $successMessage = $_SESSION['successMessage']; ?>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>Swal.fire({ icon:'success', title:'Success', text:'<?php echo $successMessage; ?>', confirmButtonText:'OK' });</script>
<?php unset($_SESSION['successMessage']); } ?>

<?php if (isset($_SESSION['errorMessage'])) {
    $errorMessage = $_SESSION['errorMessage']; ?>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>Swal.fire({ icon:'error', title:'Warning', text:'<?php echo $errorMessage; ?>', confirmButtonText:'OK' });</script>
<?php unset($_SESSION['errorMessage']); } ?>
<?php
// Release the session lock before building this large page, so the user's
// other clicks don't queue behind it. Writes below this line are NOT saved.
session_write_close();
?>

<div class="app align-content-stretch d-flex flex-wrap">
    <div class="app-sidebar">
        <?php include("logo.php"); ?>
        <?php include("femi_menu.php"); ?>
    </div>
    <div class="app-container">
        <?php include("app-header.php"); ?>
        <div class="app-content">
            <div class="content-wrapper">
                <div class="container-fluid">
                    <div class="row">
                        <div class="col">
                            <div class="page-description">
                                <?php if (isset($_REQUEST['updatedSuccess'])): ?><div class="alert alert-info">Changes saved success.</div><?php endif; ?>
                                <?php if (isset($_REQUEST['deletedDone'])): ?><div class="alert alert-warning">Deleted ! one Invoice details deleted success.</div><?php endif; ?>
                                <?php if (isset($_REQUEST['no_input_stock'])): ?><div class="alert alert-danger">Adding invoices is not available yet. Please contact the company to assign input stock to your account first.</div><?php endif; ?>
                                <h1><table class="headertble"><tr>
                                    <td><?php echo $displaytitle; ?></td>
                                    <td><a href="shop-invoice-add.php" title="Add Invoice">&#10011;</a></td>
                                </tr></table></h1>
                            </div>
                        </div>
                    </div>

<?php
$num_rec_per_page = 30;
$search = trim((string)($_GET['q'] ?? ''));

$invWhere = "from_user_id='".db_esc($Login_user_IDvl)."' AND from_user_type='".db_esc($Login_user_TYPEvl)."' AND to_user_type='".db_esc($getinvuser)."'";

// Search covers every invoice, not only the page on screen: invoice number,
// shop name or shop mobile. Shops are looked up only among this user's buyers.
if ($search !== '') {
    $like = db_esc(addcslashes($search, '%_\\'));
    $shopIds = [];
    $buyerRes = mysqli_query($db_conn, "SELECT DISTINCT to_user_id FROM user_invoice WHERE $invWhere");
    $buyerIds = $buyerRes ? array_column(mysqli_fetch_all($buyerRes, MYSQLI_ASSOC), 'to_user_id') : [];
    if ($buyerIds) {
        $buyerList = "'" . implode("','", array_map('db_esc', $buyerIds)) . "'";
        $shopRes = mysqli_query($db_conn, "SELECT temp_id FROM $tablename WHERE temp_id IN ($buyerList) AND (name LIKE '%$like%' OR mobile_number LIKE '%$like%')");
        if ($shopRes) { $shopIds = array_column(mysqli_fetch_all($shopRes, MYSQLI_ASSOC), 'temp_id'); }
    }
    $shopMatch = $shopIds ? " OR to_user_id IN ('" . implode("','", array_map('db_esc', $shopIds)) . "')" : '';
    $invWhere .= " AND (inv_number LIKE '%$like%'$shopMatch)";
}

$countRes   = mysqli_query($db_conn, "SELECT COUNT(*) FROM user_invoice WHERE $invWhere");
$totalRows  = $countRes ? (int)mysqli_fetch_row($countRes)[0] : 0;
$totalPages = max(1, (int)ceil($totalRows / $num_rec_per_page));
$page       = min($totalPages, max(1, (int)($_GET['page'] ?? 1)));
$start_from = ($page - 1) * $num_rec_per_page;
$i          = $start_from;
$pageUrl    = fn(int $p) => '?' . http_build_query(array_filter(['q' => $search, 'page' => $p], fn($v) => $v !== ''));
?>
                    <div class="row">
                        <div class="col">
                            <div class="card">
                                <div class="card-body">
                                <style>#overflowon{width:100%;overflow-x:scroll !important;height:100%;overflow-y:hidden;}</style>
                                <form method="get" class="d-flex justify-content-end mb-3" style="gap:8px;">
                                    <input type="search" name="q" class="form-control" style="max-width:320px;" placeholder="Invoice no., shop name or mobile" value="<?php echo htmlspecialchars($search); ?>">
                                    <button type="submit" class="btn btn-primary">Search</button>
                                    <?php if ($search !== '') { ?><a href="shop-manage-invoice.php" class="btn btn-light">Clear</a><?php } ?>
                                </form>
                                <div id="overflowon">
                                    <table class="table table-striped align-middle" style="width:100%;">
                                        <thead>
                                            <tr>
                                                <th>S.No</th>
                                                <th>Invoice Number</th>
                                                <th><?php echo $lablenamedisplay; ?></th>
                                                <th>Invoice Date</th>
                                                <th>Invoice Amount</th>
                                                <th>Return Amount</th>
                                                <th>Removed Amount</th>
                                                <th>Print</th>
                                                <th>Status</th>
                                                <th>Edit</th>
                                                <th>Return (Credit&nbsp;Note)</th>
                                                <th>Remove</th>
                                                <th>History</th>
                                                <th>Void</th>
                                                <th>Delete</th>
                                            </tr>
                                        </thead>
                                        <tbody>
<?php
$fetch_invoices = mysqli_query($db_conn,
    "SELECT * FROM user_invoice WHERE $invWhere ORDER BY id DESC LIMIT $start_from, $num_rec_per_page");
$invoiceRowsAll = mysqli_fetch_all($fetch_invoices, MYSQLI_ASSOC);

// Return Amount / Removed Amount — batched (not per-row) across every
// invoice on this page, same N+1-avoidance pattern used elsewhere in this
// codebase. Return Amount = accepted-or-not return value raised against
// this invoice (user_return_stock_items.invnumber actually holds inv_id,
// same convention as marketing/dashboard.php's own $returnByInv); Removed
// Amount = ₹ value taken off via Remove / qty-reduction / Void (only
// populated for changes made after 2026-11-21 — see ShopInvoiceHistory.php).
// 2026-11-21, user-requested.
$_allInvIds = array_column($invoiceRowsAll, 'inv_id');
$returnAmountByInv = [];
if (!empty($_allInvIds)) {
    $_idListRa = "'" . implode("','", array_map(fn($v) => $db_conn->real_escape_string($v), $_allInvIds)) . "'";
    $resRa = $db_conn->query("SELECT invnumber, COALESCE(SUM(subtotal),0) AS amt FROM user_return_stock_items WHERE invnumber IN ($_idListRa) GROUP BY invnumber");
    if ($resRa) { while ($r = $resRa->fetch_assoc()) { $returnAmountByInv[$r['invnumber']] = (float)$r['amt']; } }
}
$removedAmountByInv = getShopInvoiceRemovedAmountByInvId($db_conn, $_allInvIds);

// Delivery-note modals are buffered here and printed once, after </table>,
// instead of inline inside each <tr> — a <div> nested directly between two
// <td>s is invalid HTML that browsers silently "fix" by relocating it out
// of the table, which was corrupting the row/column structure DataTables
// parses on init and made it fail silently (no pagination, no search box).
$dlModalsHtml = '';
foreach ($invoiceRowsAll as $result_product_list) {
    $CuSTID       = $result_product_list['to_user_id'];
    $result_cust  = mysqli_fetch_array(mysqli_query($db_conn, "SELECT * FROM $tablename WHERE temp_id='".db_esc($CuSTID)."'"));
    $Cust_Name    = $result_cust['name']          ?? '---';
    $Cust_Mbile   = $result_cust['mobile_number'] ?? '';
    $RowID_encode = base64_encode($result_product_list["id"]);
    $INVID_encode = base64_encode($result_product_list["inv_id"]);

    // Payment status
    $totalamount         = $result_product_list["total"];
    $Total_Receipt_amount = mysqli_fetch_array(mysqli_query($db_conn,
        "SELECT SUM(received) FROM receipt WHERE inv_id='" . $result_product_list["inv_id"] . "'"))[0];
    if ($Total_Receipt_amount == 0) {
        $msgpayment = "<span class='badge badge-style-bordered badge-danger'>Not Paid</span>";
    } elseif ($Total_Receipt_amount > 0 && $totalamount == $Total_Receipt_amount) {
        $msgpayment = "<span class='badge badge-style-bordered badge-success'>Fully Paid</span>";
    } else {
        $msgpayment = "<span class='badge badge-style-bordered badge-warning'>partially Paid</span>";
    }

    // Delivery note data
    $Result_DLDetails = mysqli_fetch_array(mysqli_query($db_conn,
        "SELECT * FROM delivery_note WHERE inv_id='" . $result_product_list["inv_id"] . "'"));

    // order-to-invoice.php stamps inv_number = inv_id as a placeholder until
    // the TP types a real number on shop-invoice-add.php's Submit Invoice
    // form. Never show that internal placeholder here as if it were the
    // invoice number — it would look auto-generated to the TP.
    $isPendingInvNumber = ($result_product_list["inv_number"] === $result_product_list["inv_id"]);
    $invNumberDisplay   = $isPendingInvNumber ? "Pending" : htmlspecialchars($result_product_list["inv_number"]);
    $isVoided           = ($result_product_list["status"] ?? '') === 'cancelled';

    // Void only makes sense once the invoice is actually finished — i.e. a
    // receipt has been recorded (same "Continue Invoice" vs "Completed
    // Invoice" distinction manage-orders.php already uses). Never offer Void
    // on a still-in-progress draft; it isn't a real invoice yet.
    $isCompleted = mysqli_num_rows(mysqli_query($db_conn,
        "SELECT 1 FROM receipt WHERE inv_id='" . $result_product_list["inv_id"] . "' LIMIT 1")) > 0;
?>
                                            <tr>
                                                <td><?php echo ++$i; ?></td>

                                                <!-- Invoice number → opens delivery note modal -->
                                                <td>
                                                <?php if ($isPendingInvNumber) { ?>
                                                <span class="badge badge-style-bordered badge-warning">Pending</span>
                                                <?php } else { ?>
                                                <a href="#" id="linkcaption" data-bs-toggle="modal" data-bs-target="#dlModal<?php echo htmlspecialchars((string)($result_product_list["id"]), ENT_QUOTES, 'ISO-8859-1', false); ?>">
                                                <?php echo $invNumberDisplay; ?></a>
                                                <?php } ?>
                                                </td>

                                                <?php ob_start(); ?>
                                                <!-- Delivery note modal -->
                                                <div class="modal fade" id="dlModal<?php echo htmlspecialchars((string)($result_product_list["id"]), ENT_QUOTES, 'ISO-8859-1', false); ?>" tabindex="-1" aria-hidden="true">
                                                <div class="modal-dialog"><div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">Update Delivery Note<br/><?php echo $invNumberDisplay; ?></h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                    </div>
                                                    <form method="post" onsubmit="return confirm('Please make a confirm!');" enctype="multipart/form-data" action="dlnote_action.php">
                                                    <input type="hidden" name="inv_id"     value="<?php echo htmlspecialchars((string)($result_product_list["inv_id"]), ENT_QUOTES, 'ISO-8859-1', false); ?>">
                                                    <input type="hidden" name="inv_number" value="<?php echo $invNumberDisplay; ?>">
                                                    <input type="hidden" name="inv_table"  value="shop">
                                                    <div class="example-content" style="padding:20px;">
                                                        <div class="form-floating mb-3"><input type="text"  name="dl_note"          class="form-control" value="<?php echo htmlspecialchars($Result_DLDetails['dl_note'] ?? ''); ?>"><label>Delivery Note</label></div>
                                                        <div class="form-floating mb-3"><input type="text"  name="mode_pmnt"        class="form-control" value="<?php echo htmlspecialchars($Result_DLDetails['mode_pmnt'] ?? ''); ?>"><label>Mode/Terms of Payment</label></div>
                                                        <div class="form-floating mb-3"><input type="text"  name="ref_no"           class="form-control" value="<?php echo htmlspecialchars($Result_DLDetails['ref_no'] ?? ''); ?>"><label>Reference No.</label></div>
                                                        <div class="form-floating mb-3"><input type="date"  name="ref_date"         class="form-control" value="<?php echo $Result_DLDetails['ref_date'] ?? ''; ?>"><label>Reference Date</label></div>
                                                        <div class="form-floating mb-3"><input type="text"  name="ot_ref"           class="form-control" value="<?php echo htmlspecialchars($Result_DLDetails['ot_ref'] ?? ''); ?>"><label>Other References</label></div>
                                                        <div class="form-floating mb-3"><input type="text"  name="order_no"         class="form-control" value="<?php echo htmlspecialchars($Result_DLDetails['order_no'] ?? ''); ?>"><label>Buyer's Order No.</label></div>
                                                        <div class="form-floating mb-3"><input type="date"  name="dated"            class="form-control" value="<?php echo $Result_DLDetails['dated'] ?? ''; ?>"><label>Dated</label></div>
                                                        <div class="form-floating mb-3"><input type="text"  name="dispatch_doc_no"  class="form-control" value="<?php echo htmlspecialchars($Result_DLDetails['dispatch_doc_no'] ?? ''); ?>"><label>Dispatch Doc No.</label></div>
                                                        <div class="form-floating mb-3"><input type="date"  name="dlnote_date"      class="form-control" value="<?php echo $Result_DLDetails['dlnote_date'] ?? ''; ?>"><label>Delivery Note Date</label></div>
                                                        <div class="form-floating mb-3"><input type="text"  name="dispatch_through" class="form-control" value="<?php echo htmlspecialchars($Result_DLDetails['dispatch_through'] ?? ''); ?>"><label>Dispatched through</label></div>
                                                        <div class="form-floating mb-3"><input type="text"  name="destination"      class="form-control" value="<?php echo htmlspecialchars($Result_DLDetails['destination'] ?? ''); ?>"><label>Destination</label></div>
                                                        <div class="form-floating mb-3"><input type="text"  name="terms"            class="form-control" value="<?php echo htmlspecialchars($Result_DLDetails['terms'] ?? ''); ?>"><label>Terms of Delivery</label></div>
                                                        <button type="submit" name="UpdateDlNote" class="btn btn-primary"><i class="material-icons">update</i>Update</button>
                                                    </div>
                                                    </form>
                                                </div></div>
                                                </div>
                                                <?php $dlModalsHtml .= ob_get_clean(); ?>

                                                <!-- Customer name + Update badge -->
                                                <td><?php echo htmlspecialchars($Cust_Name); ?><?php if ($_tpShowInvMobile): ?><br/>M:&nbsp;<?php echo htmlspecialchars($Cust_Mbile); ?><?php endif; ?>
                                                <?php
                                                $cnt_ret = mysqli_num_rows(mysqli_query($db_conn,
                                                    "SELECT * FROM user_return_stock_items WHERE invnumber='" . $result_product_list["inv_id"] . "'"));
                                                if ($cnt_ret == 0) {
                                                    echo "<a href='update_customer2.php?invuser=$getinvuser&&InvoiceID=" . htmlspecialchars((string)($result_product_list["inv_id"]), ENT_QUOTES, 'ISO-8859-1', false) . "' style='text-decoration:none;'><span class='badge badge-style-bordered badge-primary'>Update</span></a>";
                                                } else {
                                                    echo "<span id='cnlable'>-&nbsp;CN&nbsp;-</span>";
                                                }
                                                ?>
                                                </td>

                                                <td><?php echo date("d/M/Y", strtotime($result_product_list["date"])); ?></td>

                                                <td><?php echo inr_format($result_product_list["total"], 2); ?>
                                                <br/><a href="add-receipt.php?invid=<?php echo htmlspecialchars((string)($result_product_list["inv_id"]), ENT_QUOTES, 'ISO-8859-1', false); ?>&&invuser=<?php echo $getinvuser; ?>"><?php echo $msgpayment; ?></a>
                                                </td>

                                                <td>
                                                <?php $_retAmt = $returnAmountByInv[$result_product_list["inv_id"]] ?? 0.0; ?>
                                                <?php echo $_retAmt > 0 ? inr_format($_retAmt, 2) : '---'; ?>
                                                </td>

                                                <td>
                                                <?php $_remAmt = $removedAmountByInv[$result_product_list["inv_id"]] ?? 0.0; ?>
                                                <?php echo $_remAmt > 0 ? inr_format($_remAmt, 2) : '---'; ?>
                                                </td>

                                                <td style="white-space:nowrap;">
                                                <?php if ($result_product_list["sub_total"] > 0) { ?>
                                                <div style="display:flex;align-items:center;gap:8px;">
                                                <a href="shop-invoice-print.php?invoiceid=<?php echo $INVID_encode; ?>" title="Print"><img src="../../assets/images/print32.png"/></a>
                                                </div>
                                                <?php } else { ?>
                                                <span class='badge badge-style-bordered badge-danger'>Incomplete</span>
                                                <?php } ?>
                                                </td>

                                                <td>
                                                <?php if ($isVoided) { ?>
                                                <span class="badge badge-style-bordered badge-danger">Voided</span>
                                                <?php } else { ?>
                                                <span class="badge badge-style-bordered badge-success">Active</span>
                                                <?php } ?>
                                                </td>

                                                <td>
                                                <?php if ($isVoided) { echo "---"; } else { ?>
                                                <a href="shop-invoice-add.php?invuser=<?php echo $getinvuser; ?>&&action=edit&&InvoiceID=<?php echo $INVID_encode; ?>" title="Edit"><img src="../../assets/images/edit-32.png"/></a>
                                                <?php } ?>
                                                </td>

                                                <td>
                                                <?php
                                                // Still a draft (never submitted) — Return is the TP's own call, no BDM approval needed.
                                                if (!$isCompleted && $result_product_list["sub_total"] > 0 && !$isVoided) { ?>
                                                <a href="cnote_new.php?invuser=<?php echo $getinvuser; ?>&&InvoiceID=<?php echo $INVID_encode; ?>"><span class="badge badge-warning">Return</span></a>
                                                <?php } else {
                                                $returnReqStatus = tpShopInvoiceActionStatus($db_conn, (int)$Login_user_IDvl, $result_product_list["inv_id"], 'return');
                                                if ($returnReqStatus === 'approved' && $result_product_list["sub_total"] > 0 && !$isVoided) { ?>
                                                <a href="cnote_new.php?invuser=<?php echo $getinvuser; ?>&&InvoiceID=<?php echo $INVID_encode; ?>"><span class="badge badge-warning">Return</span></a>
                                                <?php } elseif ($returnReqStatus === 'pending') { ?>
                                                <span class="badge badge-style-bordered badge-warning" title="Waiting for your Sales BDM to review">Pending Return</span>
                                                <?php } elseif ($result_product_list["sub_total"] > 0 && !$isVoided) { ?>
                                                <button type="button" class="badge badge-style-bordered badge-primary request-shop-action-btn" style="border:none;cursor:pointer;" data-inv-id="<?php echo htmlspecialchars($result_product_list["inv_id"]); ?>" data-action-type="return">Request to Return</button>
                                                <?php } else { echo "---"; } } ?>
                                                </td>

                                                <td>
                                                <?php
                                                // Still a draft (never submitted) — Remove is the TP's own call, no BDM approval needed.
                                                if (!$isCompleted && $result_product_list["sub_total"] > 0 && !$isVoided) { ?>
                                                <a href="shop-invoice-add.php?invuser=<?php echo $getinvuser; ?>&&action=edit&&InvoiceID=<?php echo $INVID_encode; ?>" title="Open this invoice to pick which product line(s) to remove"><span class="badge badge-danger">Remove</span></a>
                                                <?php } else {
                                                $removeReqStatus = tpShopInvoiceActionStatus($db_conn, (int)$Login_user_IDvl, $result_product_list["inv_id"], 'remove');
                                                if ($removeReqStatus === 'approved' && $result_product_list["sub_total"] > 0 && !$isVoided) { ?>
                                                <a href="shop-invoice-add.php?invuser=<?php echo $getinvuser; ?>&&action=edit&&InvoiceID=<?php echo $INVID_encode; ?>" title="Open this invoice to pick which product line(s) to remove"><span class="badge badge-danger">Approved to Remove</span></a>
                                                <?php } elseif ($removeReqStatus === 'pending') { ?>
                                                <span class="badge badge-style-bordered badge-warning" title="Waiting for your Sales BDM to review">Pending Remove</span>
                                                <?php } elseif ($result_product_list["sub_total"] > 0 && !$isVoided) { ?>
                                                <button type="button" class="badge badge-style-bordered badge-primary request-shop-action-btn" style="border:none;cursor:pointer;" data-inv-id="<?php echo htmlspecialchars($result_product_list["inv_id"]); ?>" data-action-type="remove">Request to Remove</button>
                                                <?php } else { echo "---"; } } ?>
                                                </td>

                                                <td>
                                                <a href="shop-invoice-history.php?invid=<?php echo $INVID_encode; ?>" target="_blank" title="History"><span class="badge badge-style-bordered badge-primary">History</span></a>
                                                </td>

                                                <td>
                                                <?php if ($isCompleted && !$isVoided) { ?>
                                                <a href="void-shop-invoice.php?invuser=<?php echo $getinvuser; ?>&&invid=<?php echo $INVID_encode; ?>" onclick="return confirm('Void this invoice? Any deducted stock will be restored.');" title="Void"><span class="badge badge-style-bordered badge-dark">Void</span></a>
                                                <?php } else { echo "---"; } ?>
                                                </td>

                                                <td>
                                                <?php if ($result_product_list["sub_total"] == 0) { ?>
                                                <a href="delinvoice.php?invtype=shop&&invuser=<?php echo $getinvuser; ?>&&invid=<?php echo $INVID_encode; ?>" onclick="return confirm('You want to delete confirm?');" title="Delete"><img src="../../assets/images/delete-32.png"/></a>
                                                <?php } else { echo "---"; } ?>
                                                </td>

                                            </tr>
<?php } ?>
<?php if (!$invoiceRowsAll) { ?>
                                            <tr><td colspan="15" class="text-center">No invoices found.</td></tr>
<?php } ?>
                                        </tbody>
                                    </table>
                                </div>
                                <div class="d-flex flex-wrap justify-content-between align-items-center mt-3" style="gap:8px;">
                                    <span>Showing <?php echo $totalRows ? $start_from + 1 : 0; ?>&ndash;<?php echo $i; ?> of <?php echo $totalRows; ?> invoices</span>
                                    <?php if ($totalPages > 1) { ?>
                                    <ul class="pagination flex-wrap mb-0">
                                        <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($pageUrl(max(1, $page - 1))); ?>">Previous</a></li>
                                        <?php
                                        $shown = array_unique(array_filter(array_merge([1, $totalPages], range($page - 2, $page + 2)), fn($p) => $p >= 1 && $p <= $totalPages));
                                        sort($shown);
                                        $prev = 0;
                                        foreach ($shown as $p) {
                                            if ($p - $prev > 1) { echo '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>'; }
                                            $prev = $p; ?>
                                        <li class="page-item <?php echo $p === $page ? 'active' : ''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($pageUrl($p)); ?>"><?php echo $p; ?></a></li>
                                        <?php } ?>
                                        <li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($pageUrl(min($totalPages, $page + 1))); ?>">Next</a></li>
                                    </ul>
                                    <?php } ?>
                                </div>
                                <?php echo $dlModalsHtml; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
<script src="../../assets/plugins/bootstrap/js/popper.min.js"></script>
<script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
<script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
<script src="../../assets/plugins/pace/pace.min.js"></script>
<script src="../../assets/plugins/highlight/highlight.pack.js"></script>
<script src="../../assets/js/main.min.js"></script>
<script src="../../assets/js/custom.js"></script>
<script src="https://cdn.jsdelivr.net/npm/html2pdf.js@0.10.1/dist/html2pdf.bundle.min.js"></script>
<script src="../../assets/js/whatsapp-invoice-share.js?v=11"></script>
<script>
// Shares a shop invoice straight to WhatsApp from this list — no detour
// through the print page. This click is a real user gesture, so the whole
// async chain below (fetch -> PDF -> alert -> WhatsApp) keeps that gesture's
// permission to open a window, same as the print page's own button.
function shareShopInvoiceDirect(btn) {
    var id             = btn.getAttribute('data-id');
    var mobile         = btn.getAttribute('data-mobile');
    var invoiceNumber  = btn.getAttribute('data-invoice');
    var originalHtml   = btn.innerHTML;

    btn.disabled  = true;
    btn.innerHTML = '&hellip;';

    var iframe = document.createElement('iframe');
    iframe.style.cssText = 'position:fixed;left:-9999px;top:0;width:900px;height:600px;border:0;';
    iframe.onload = function () {
        var idoc     = iframe.contentDocument;
        var printDiv = idoc && idoc.getElementById('divToPrint');

        if (!printDiv) {
            btn.disabled  = false;
            btn.innerHTML = originalHtml;
            iframe.remove();
            alert('Could not prepare the invoice. Please try again.');
            return;
        }

        btn.disabled  = false;
        btn.innerHTML = originalHtml;

        shareInvoiceToWhatsApp({
            elementId:     'divToPrint',
            doc:           idoc,
            mobile:        mobile,
            invoiceNumber: invoiceNumber,
            fileName:      'Invoice_' + invoiceNumber,
            businessName:  <?php echo json_encode($business_name ?? ''); ?>,
            button:        btn
        });

        setTimeout(function () { iframe.remove(); }, 15000);
    };
    iframe.src = 'shop-invoice-print.php?invoiceid=' + encodeURIComponent(id);
    document.body.appendChild(iframe);
}

$(document).on('click', '.request-shop-action-btn', function () {
    var $btn = $(this);
    var invId = $btn.data('inv-id');
    var actionType = $btn.data('action-type');
    if (!confirm('Send a request to your Sales BDM for this?')) return;
    $btn.prop('disabled', true).text('Sending…');
    $.post('request-shop-invoice-action.php', { inv_id: invId, action_type: actionType }, function (res) {
        if (res.success) {
            alert(res.message || 'Request sent.');
            window.location.reload();
        } else {
            alert(res.message || 'Could not send the request.');
            $btn.prop('disabled', false).text(actionType === 'return' ? 'Request to Return' : 'Request to Remove');
        }
    }, 'json').fail(function () {
        alert('Request failed. Please try again.');
        $btn.prop('disabled', false).text(actionType === 'return' ? 'Request to Return' : 'Request to Remove');
    });
});
</script>
</body>
</html>

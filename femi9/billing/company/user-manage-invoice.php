<?php require_once __DIR__ . '/../shared/db-helpers.php'; include("checksession.php");
require_once("include/PermissionCheck.php");
$__perm_map = array (
  'super_stockiest' => 'ss',
  'stockiest' => 'st',
  'super_distributor' => 'sdt',
  'distributor' => 'dt',
);
$__invuser = $_REQUEST['invuser'] ?? '';
if (!isset($__perm_map[$__invuser])) { http_response_code(400); die('Invalid request.'); }
requirePermission($__perm_map[$__invuser]);
include("config.php");
error_reporting(0);

$getinvuser=$_REQUEST['invuser'];
//invuser = super_stockiest
//invuser = stockiest
//invuser = distributor
//invuser = shop

if($getinvuser=="candf")
{
	$displaytitle="Manage Invoice - C&F";
	$lablenamedisplay="C&F Name";
	$tablename="c_and_f";
	}
	else if($getinvuser=="super_stockiest")
{
	$displaytitle="Manage Invoice - Super Stockist";
	$lablenamedisplay="Super Stockist Name";
	$tablename="super_stockiest";
	}
else if($getinvuser=="stockiest")
{
	$displaytitle="Manage Invoice - Stockist";
	$lablenamedisplay="Stockist Name";
	$tablename="stockiest";
	}
else if($getinvuser=="super_distributor")
{
	$displaytitle="Manage Invoice - Super Distributor";
	$lablenamedisplay="Super Distributor Name";
	$tablename="super_distributor";
	}
	
	else if($getinvuser=="distributor")
{
	$displaytitle="Manage Invoice - Distributor";
	$lablenamedisplay="Distributor Name";
	$tablename="distributor";
	}
	
	else if($getinvuser=="outlet")
{
	$displaytitle="Manage Invoice - Outlet";
	$lablenamedisplay="Outlet Name";
	$tablename="outlet";
	}
else
{
	//$displaytitle="Manage Invoice - Shop";
	//$lablenamedisplay="Shop Name";
	//$tablename="shop";
	}
	
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <!-- The above 6 meta tags *must* come first in the head; any other head content must come *after* these tags -->

    <!-- Title -->
    <title><?=$displaytitle;?>  : <?php echo $business_name;?></title>

    <!-- Styles -->
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/plugins/highlight/styles/github-gist.css" rel="stylesheet">
    <link href="../../assets/plugins/datatables/datatables.min.css" rel="stylesheet">


    <!-- Theme Styles -->
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">

    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <link rel="icon" type="image/png" sizes="16x16" href="../../assets/images/neptune.png" />
	<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">

    <!-- HTML5 shim and Respond.js for IE8 support of HTML5 elements and media queries -->
    <!-- WARNING: Respond.js doesn't work if you view the page via file:// -->
    <!--[if lt IE 9]>
        <script src="https://oss.maxcdn.com/html5shiv/3.7.3/html5shiv.min.js"></script>
        <script src="https://oss.maxcdn.com/respond/1.4.2/respond.min.js"></script>
        <![endif]-->
    <style>
        .action-link { display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:6px;border:1px solid #e5e7eb;background:#fff;cursor:pointer;transition:all .15s;text-decoration:none;padding:0; }
        .action-link:hover { background:#f3f4f6;border-color:#d1d5db; }
        .action-link.delete:hover { background:#fef2f2;border-color:#fecaca; }
        .actions-group { display:inline-flex;align-items:center;gap:5px;white-space:nowrap; }
    </style>
</head>

<body>

<?php
// Check for error message in session
if (isset($_SESSION['successMessage'])) {
$successMessage = $_SESSION['successMessage'];
?>
                      <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
                      <script>
                        Swal.fire({
                          icon: 'success',
                          title: 'Success',
                          text: '<?php echo $successMessage; ?>',
                          confirmButtonText: 'OK'
                        });
					</script>
<?php  unset($_SESSION['successMessage']); } ?>


<?php
// Check for error message in session
if (isset($_SESSION['errorMessage'])) {
$errorMessage = $_SESSION['errorMessage'];
?>
                      <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
                      <script>
                        Swal.fire({
                          icon: 'error',
                          title: 'Warning',
                          text: '<?php echo $errorMessage; ?>',
                          confirmButtonText: 'OK'
                        });
					</script>
<?php  unset($_SESSION['errorMessage']); } ?>



    <div class="app align-content-stretch d-flex flex-wrap">
	
        <div class="app-sidebar">
            <?php include("logo.php");?>
            <?php include("femi_menu.php");?>
        </div>
		
        <div class="app-container">
            
          <?php include("app-header.php");?>
			
            <div class="app-content">
                <div class="content-wrapper">
                    <div class="container-fluid">
                        <div class="row">
                            <div class="col">
                                <div class="page-description">
								
								<?php if(isset($_REQUEST['updatedSuccess'])){?><div class="alert alert-info">Changes saved success.</div><?php }?>

								<?php if(isset($_REQUEST['deletedDone'])){?><div class="alert alert-warning">Deleted ! one Invoice details deleted success.</div><?php }?>

								<?php if(isset($_REQUEST['DraftSaved'])){?><div class="alert alert-success">Draft saved. Nothing has been deducted yet — click Confirm below when ready to finalize (deducts stock &amp; advance balance).</div><?php }?>
								
								
								<?php 
						if($_REQUEST['frdate']!=NULL)
						{
$from_date=$_REQUEST['frdate'];
$to_date=$_REQUEST['todate'];
						}
						else{
$to_date=date("Y-m-d");
$from_date = date ("Y-m-d", strtotime("-2 days", strtotime($to_date)));
						}
?>
<form method="post" enctype="multipart/form-data" action="<?=htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES);?>">
<input type="hidden" name="invuser" value="<?=htmlspecialchars((string)($_REQUEST['invuser']), ENT_QUOTES, 'UTF-8', false);?>">

<div class="overviewcontainar">
<div id="searchleftcont">
<label class="form-label">From Date</label>
<input type="date" required="" name="frdate" value="<?=$from_date;?>" class="form-control" onkeypress="restrictSpecialChars(event)">
</div>
<div id="searchleftcont">
<label class="form-label">To Date</label>
<input type="date" required="" name="todate" value="<?=$to_date;?>" class="form-control" onkeypress="restrictSpecialChars(event)">
</div>
<div id="searchbuttoncont">
<button type="submit" name="sedatas" class="btn btn-primary"><i class="material-icons">search</i>Search</button>
</div>

							</div>
							<div style="clear:both;"></div>
							<br/>
							</form>	
							
							
                                    <h1>
									<table class="headertble">
									<tr>
									<td><?=$displaytitle;?></td>
									<td><a href="user-invoice-add?invuser=<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false);?>" title="Add Invoice">&#10011;</a></td>
									</tr>
									</table>
									</h1>
                                </div>
                            </div>
                        </div>
						
<?php
//----Continuos Serial Number In Next Page.......................
$num_rec_per_page=30;
if (isset($_GET["page"])) { $page  = $_GET["page"]; } else { $page=1; }; 
 $start_from = ($page-1) * $num_rec_per_page; 
$i= $start_from;
//---------------------------------------------------------------
//echo ++$i; 
?>
                        <div class="row">
                            <div class="col">
                                <div class="card">
                                    <div class="card-body">
									
									<style type="text/css">
									#overflowon{width:100%;overflow-x:scroll !important;height:100%;overflow-y:hidden;}
									</style>
									
	
									<?php if ($getinvuser === 'super_stockiest'): ?>
									<div id="ssBulkConfirmBar" style="display:none;margin-bottom:12px;">
										<button type="button" id="ssConfirmSelectedBtn" class="btn btn-sm btn-warning">
											<i class="material-icons-outlined" style="font-size:16px;vertical-align:middle;">check_circle</i>
											Confirm Selected (<span id="ssSelectedCount">0</span>)
										</button>
									</div>
									<?php endif; ?>
									<div id="overflowon">
                                        <table id="datatable1" class="display" style="width:100%;">
                                            <thead>
                                                <tr>
                                                    <?php if ($getinvuser === 'super_stockiest'): ?>
                                                    <th><input type="checkbox" id="ssSelectAll" title="Select all drafts"></th>
                                                    <?php endif; ?>
                                                    <th>S.No</th>
                                                    <th>Invoice Number</th>
													<th><?=$lablenamedisplay;?></th>
													<th>Invoice Date</th>
													<th>Invoice Amount</th>
													<th>Entered By</th>
													<th>Reward Points</th>
													<th>Print</th>
													<th>Actions</th>
													<th>Return (Credit&nbsp;Note)</th>
                                                    <th>Actions</th>
												</tr>
                                            </thead>
											
											<tbody>
										<?php $select_product_list="select * from user_invoice where from_user_type=? and to_user_type=? and date between ? and ? order by id desc";
										$fetch_product_list=db_q($db_conn,$select_product_list,[$Login_user_TYPEvl,$getinvuser,$from_date,$to_date]);

										// Pre-compute item-level subtotals for every draft SS invoice in ONE query
										// instead of one query per row inside the loop below (avoids an N+1 scan).
										$__ss_draft_subtotals = [];
										if ($getinvuser === 'super_stockiest') {
											$__ss_sub_all = $db_conn->prepare(
												"SELECT uii.inv_id, COALESCE(SUM(uii.subtotal),0) AS st
												 FROM user_invoice_items uii
												 INNER JOIN user_invoice ui ON ui.inv_id = uii.inv_id
												 WHERE ui.from_user_type = ? AND ui.to_user_type = ? AND ui.status = 'draft'
												 GROUP BY uii.inv_id"
											);
											$__ss_sub_all->bind_param("ss", $Login_user_TYPEvl, $getinvuser);
											$__ss_sub_all->execute();
											$__ss_sub_res = $__ss_sub_all->get_result();
											while ($__row = $__ss_sub_res->fetch_assoc()) {
												$__ss_draft_subtotals[$__row['inv_id']] = (float)$__row['st'];
											}
											$__ss_sub_all->close();
										}

										// Buffer the page's rows (bounded to $num_rec_per_page) so the 3 lookups
										// below can run once each, in bulk, instead of once per row (the previous
										// per-row $select_Customers / $select_count_return / $selectcountreceipt
										// queries were an N+1 pattern — up to 30 rows x 3 queries per page load).
										$__all_rows = mysqli_fetch_all($fetch_product_list, MYSQLI_ASSOC);
										$__cust_ids = array_values(array_unique(array_column($__all_rows, 'to_user_id')));
										$__inv_ids  = array_values(array_unique(array_column($__all_rows, 'inv_id')));

										$__customers_map = [];
										if ($__cust_ids) {
											$__ph = implode(',', array_fill(0, count($__cust_ids), '?'));
											$__stmt = $db_conn->prepare("SELECT * FROM $tablename WHERE temp_id IN ($__ph)");
											$__stmt->bind_param(str_repeat('s', count($__cust_ids)), ...$__cust_ids);
											$__stmt->execute();
											$__res = $__stmt->get_result();
											while ($__row = $__res->fetch_assoc()) { $__customers_map[$__row['temp_id']] = $__row; }
											$__stmt->close();
										}

										$__return_counts_map = [];
										$__receipt_sums_map = [];
										if ($__inv_ids) {
											$__ph = implode(',', array_fill(0, count($__inv_ids), '?'));
											$__types = str_repeat('s', count($__inv_ids));

											$__stmt = $db_conn->prepare("SELECT invnumber, COUNT(*) AS c FROM user_return_stock_items WHERE invnumber IN ($__ph) GROUP BY invnumber");
											$__stmt->bind_param($__types, ...$__inv_ids);
											$__stmt->execute();
											$__res = $__stmt->get_result();
											while ($__row = $__res->fetch_assoc()) { $__return_counts_map[$__row['invnumber']] = (int)$__row['c']; }
											$__stmt->close();

											$__stmt = $db_conn->prepare("SELECT inv_id, SUM(received) AS s FROM receipt WHERE inv_id IN ($__ph) GROUP BY inv_id");
											$__stmt->bind_param($__types, ...$__inv_ids);
											$__stmt->execute();
											$__res = $__stmt->get_result();
											while ($__row = $__res->fetch_assoc()) { $__receipt_sums_map[$__row['inv_id']] = (float)$__row['s']; }
											$__stmt->close();
										}

										foreach ($__all_rows as $result_product_list)
										{
											//customer details
											$CuSTID=$result_product_list['to_user_id'];

											$result_Customers=$__customers_map[$CuSTID] ?? [];
											//
											$Cust_Name=$result_Customers['name'] ?? '';
											$Cust_Mbile=$result_Customers['mobile_number'] ?? '';

											$RowID_encode=base64_encode($result_product_list["id"]);
											$INVID_encode=base64_encode($result_product_list["inv_id"]);

?>
                                            
                                                <tr>
                                                    <?php if ($getinvuser === 'super_stockiest'): ?>
                                                    <td>
                                                    <?php if ($result_product_list['status'] === 'draft'): ?>
                                                    <input type="checkbox" class="ss-confirm-select" data-invid="<?=htmlspecialchars((string)($result_product_list["inv_id"]), ENT_QUOTES, 'UTF-8', false);?>" data-subtotal="<?=number_format($__ss_draft_subtotals[$result_product_list["inv_id"]] ?? 0.0, 2, '.', '');?>" data-courier="<?=number_format((float)$result_product_list["courier_charges"], 2, '.', '');?>">
                                                    <?php endif; ?>
                                                    </td>
                                                    <?php endif; ?>
                                                    <td><?php echo ++$i; ?></td>
                                                    <td><?php echo htmlspecialchars((string)($result_product_list["inv_number"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
													
													<td><?php echo $Cust_Name;?><br/>M:&nbsp;<?php echo $Cust_Mbile;?>
			
			<!------------UPDATE CUSTOMER------------->
			<?php
			//COUNT return
			$result_count_return=$__return_counts_map[$result_product_list["inv_id"]] ?? 0;
			if($result_count_return==0){
			?>
													
													<a href="update_customer.php?invuser=<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false);?>&&InvoiceID=<?=htmlspecialchars((string)($result_product_list["inv_id"]), ENT_QUOTES, 'ISO-8859-1', false);?>" style="text-decoration:none;"><span class='badge badge-style-bordered badge-primary'>Update</span>
													</a>
			<?php } else{ echo "<span id='cnlable'>-&nbsp;CN&nbsp;-</span>";}?>
			<!----------END CUSTOMER UPDATE***--------->
													
													</td>
													
													
													<td><?php echo date("d/M/Y",strtotime($result_product_list["date"]));?></td>
													
				<?php /* ?><td><?php echo inr_format($result_product_list["sub_total"], 2);?></td>
				<td><?php
$discount=$result_product_list["discount"]+$result_product_list["credit"];
				echo inr_format($discount, 2);?>
				</td><?php */ ?>
	
	
	<?php
	//receipt details
$totalamount=$result_product_list["total"];
$Total_Receipt_amount=$__receipt_sums_map[$result_product_list["inv_id"]] ?? 0;
if($Total_Receipt_amount==0)
{
	$msgpayment="<span class='badge badge-style-bordered badge-danger'>Not Paid</span>";
}
else if($Total_Receipt_amount>0 && $totalamount==$Total_Receipt_amount)
{
	$msgpayment="<span class='badge badge-style-bordered badge-success'>Fully Paid</span>";
}else{
	$msgpayment="<span class='badge badge-style-bordered badge-warning'>partially Paid</span>";
}
?>
				<td><?php echo inr_format($result_product_list["total"], 2);?>
				<br/><a href="add-receipt?invid=<?=htmlspecialchars((string)($result_product_list["inv_id"]), ENT_QUOTES, 'ISO-8859-1', false);?>&&invuser=<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false);?>"><?=$msgpayment;?></a>
				</td>
				
				<td><?=htmlspecialchars((string)($result_product_list["username"]), ENT_QUOTES, 'ISO-8859-1', false);?><br/><?=htmlspecialchars((string)(ucwords($result_product_list["usertype"])), ENT_QUOTES, 'ISO-8859-1', false);?></td>
				
				<td>
				<?php if($result_product_list['rwpoints_enable']==1){?>
				<a href="update_rwpermission?invoiceid=<?php echo base64_encode($result_product_list["inv_id"]);?>&&rwst=<?=htmlspecialchars((string)($result_product_list['rwpoints_enable']), ENT_QUOTES, 'ISO-8859-1', false);?>&&invuser=<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false)?>&&invnumber=<?=base64_encode($result_product_list["inv_number"]);?>" onclick="return confirm('You want to confirm update to Disabled Reward Points?');"><span class='badge badge-style-bordered badge-success'>Enable</span></a>
				<?php }else{?>
				<a href="update_rwpermission?invoiceid=<?php echo base64_encode($result_product_list["inv_id"]);?>&&rwst=<?=htmlspecialchars((string)($result_product_list['rwpoints_enable']), ENT_QUOTES, 'ISO-8859-1', false);?>&&invuser=<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false)?>&&invnumber=<?=base64_encode($result_product_list["inv_number"]);?>" onclick="return confirm('You want to confirm update to Enable Reward Points?');"><span class='badge badge-style-bordered badge-danger'>Disabled</span></a>
				<?php }?>
				</td>
													
													<td style="white-space:nowrap;">
													<?php if($result_product_list["sub_total"]>0){?>
<div style="display:flex;align-items:center;gap:8px;">
<a href="user-invoice-print?invoiceid=<?php echo base64_encode($result_product_list["inv_id"]);?>" title="Print">
<img src="../../assets/images/print32.png"/></a>
<?php if ($getinvuser === 'super_stockiest'): ?>
<a href="invoice-shipping-label-print.php?invuser=super_stockiest&invoiceid=<?php echo base64_encode($result_product_list["inv_id"]);?>" title="Shipping Labels" style="display:inline-flex;">
<i class="material-icons-outlined" style="font-size:20px;color:#92400e;">label</i>
</a>
<?php endif; ?>
</div>
<?php }else if ($getinvuser === 'super_stockiest' && $result_product_list['status'] === 'draft'){
	$__ss_subtotal = $__ss_draft_subtotals[$result_product_list["inv_id"]] ?? 0.0;
?>
<button type="button" class="btn btn-sm btn-warning ss-confirm-btn" data-invid="<?=htmlspecialchars((string)($result_product_list["inv_id"]), ENT_QUOTES, 'UTF-8', false);?>" data-subtotal="<?=number_format($__ss_subtotal, 2, '.', '');?>" data-courier="<?=number_format((float)$result_product_list["courier_charges"], 2, '.', '');?>" title="Confirm — deducts stock &amp; balance">
<i class="material-icons-outlined" style="font-size:16px;vertical-align:middle;">check_circle</i> Confirm
</button>
<?php }else{?>
<span class='badge badge-style-bordered badge-danger'>Incomplete</span>
<?php }?>
													</td>


																										<td>
													    <div class="actions-group">
													        <a href="user-invoice-add?invuser=<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false);?>&&InvoiceID=<?=$INVID_encode;?>&&action=edit&&gid=<?=htmlspecialchars((string)($result_product_list['from_user_id']), ENT_QUOTES, 'ISO-8859-1', false);?>" class="action-link" title="Edit"><i class="material-icons-outlined" style="font-size:17px;color:#667eea;">edit</i></a>
													    </div>
													</td>
	
<td>
<?php if($result_product_list["sub_total"]>0){?>
<a href="cnote_new.php?invuser=<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false);?>&&InvoiceID=<?=$INVID_encode;?>">
<span class="badge badge-warning">Return</span></a>
<?php } else{ echo "---";}?>
</td>
													
																										<td>
													    <div class="actions-group">
													        <a href="delinvoice?invtype=noncustomer&&invuser=<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false);?>&&invid=<?=$INVID_encode;?>" class="action-link delete" title="Delete" onclick="return confirm('You want to delete confirm?');"><i class="material-icons-outlined" style="font-size:17px;color:#ef4444;">delete_outline</i></a>
													    </div>
													</td>
													
													
													
                                                </tr>
                                           
										<?php }?>
										
										 </tbody>
                                        </table>
										</div><!--overflow on end***-->
										
                                    </div>
                                </div>
                                
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Javascripts -->
    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/popper.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/plugins/highlight/highlight.pack.js"></script>
    <script src="../../assets/plugins/datatables/datatables.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script src="../../assets/js/pages/datatables.js"></script>

<?php if ($getinvuser === 'super_stockiest'): ?>
<script>
// Confirms one draft SS invoice via the existing, unmodified user-invoice-submit.php.
// Used by both the per-row "Confirm" button (navigates to the print page on success)
// and the bulk "Confirm Selected" button (which handles navigation itself, since it
// confirms several invoices one after another — mirrors ot-sale-confirm-action.php's
// own "each order confirmed independently, one failure doesn't block the rest" model,
// done here in the browser since user-invoice-submit.php only takes one invoice_id at
// a time and is left untouched).
function confirmSsInvoice(invId, subtotal, courier) {
    var body = new URLSearchParams();
    body.append('invoice-submit', '1');
    body.append('invoice_id', invId);
    body.append('SubTotal', subtotal.toFixed(2));
    body.append('discount', '0');
    body.append('credit', '0');
    body.append('roundoff', (Math.round(subtotal) - subtotal).toFixed(2));
    body.append('courier_charges', courier.toFixed(2));

    return fetch('user-invoice-submit.php', { method: 'POST', body: body })
        .then(function (r) { return r.text(); })
        .then(function (text) {
            var m = text.match(/window\.location='([^']+)'/);
            if (m && m[1].indexOf('user-invoice-print') !== -1) {
                return { ok: true, redirect: m[1] };
            }
            return { ok: false, reason: 'insufficient advance balance or stock' };
        })
        .catch(function () {
            return { ok: false, reason: 'network error' };
        });
}

document.querySelectorAll('.ss-confirm-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var invId = btn.getAttribute('data-invid');
        var subtotal = parseFloat(btn.getAttribute('data-subtotal')) || 0;
        var courier = parseFloat(btn.getAttribute('data-courier')) || 0;
        if (!confirm('Confirm this invoice? This will deduct company stock and the Super Stockist\'s advance balance for Rs.' + subtotal.toFixed(2) + '.')) {
            return;
        }
        btn.disabled = true;
        btn.innerHTML = 'Confirming…';

        confirmSsInvoice(invId, subtotal, courier).then(function (result) {
            if (result.ok) {
                window.location.href = result.redirect;
            } else {
                alert('Confirm failed — ' + result.reason + ', please try again.');
                btn.disabled = false;
                btn.innerHTML = '<i class="material-icons-outlined" style="font-size:16px;vertical-align:middle;">check_circle</i> Confirm';
            }
        });
    });
});

// Bulk "Confirm Selected" — checkboxes next to each draft row's own Confirm button.
function ssUpdateBulkBar() {
    var checked = document.querySelectorAll('.ss-confirm-select:checked');
    document.getElementById('ssSelectedCount').textContent = checked.length;
    document.getElementById('ssBulkConfirmBar').style.display = checked.length ? '' : 'none';
}
document.querySelectorAll('.ss-confirm-select').forEach(function (cb) {
    cb.addEventListener('change', ssUpdateBulkBar);
});
var ssSelectAll = document.getElementById('ssSelectAll');
if (ssSelectAll) {
    ssSelectAll.addEventListener('change', function () {
        document.querySelectorAll('.ss-confirm-select').forEach(function (cb) { cb.checked = ssSelectAll.checked; });
        ssUpdateBulkBar();
    });
}

document.getElementById('ssConfirmSelectedBtn').addEventListener('click', function () {
    var selected = Array.prototype.slice.call(document.querySelectorAll('.ss-confirm-select:checked'));
    if (!selected.length) { return; }
    if (!confirm('Confirm ' + selected.length + ' selected invoice(s)? This deducts company stock and each Super Stockist\'s advance balance. One invoice failing (e.g. insufficient balance) will not block the others.')) {
        return;
    }
    var btn = this;
    btn.disabled = true;

    (async function () {
        var confirmed = 0;
        var failed = [];
        for (var i = 0; i < selected.length; i++) {
            var cb = selected[i];
            var invId = cb.getAttribute('data-invid');
            btn.innerHTML = 'Confirming ' + (i + 1) + ' of ' + selected.length + '…';
            var result = await confirmSsInvoice(
                invId,
                parseFloat(cb.getAttribute('data-subtotal')) || 0,
                parseFloat(cb.getAttribute('data-courier')) || 0
            );
            if (result.ok) {
                confirmed++;
            } else {
                failed.push(invId + ' (' + result.reason + ')');
            }
        }
        var summary = confirmed + ' invoice(s) confirmed.';
        if (failed.length) { summary += '\n\nFailed:\n' + failed.join('\n'); }
        alert(summary);
        window.location.href = 'user-manage-invoice.php?invuser=super_stockiest';
    })();
});
</script>
<?php endif; ?>

</body>

</html>
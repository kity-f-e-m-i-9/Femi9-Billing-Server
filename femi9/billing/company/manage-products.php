<?php include("checksession.php");
require_once __DIR__ . '/../shared/DispatchSlipSettings.php';
// Self-migrating: see db_migrations/2026_08_21_products_packs_per_cover.sql
$_ppcCol = $db_conn->query("SHOW COLUMNS FROM products LIKE 'packs_per_cover'");
if ($_ppcCol && $_ppcCol->num_rows === 0) {
    $db_conn->query("ALTER TABLE products ADD COLUMN packs_per_cover INT UNSIGNED NULL AFTER packs_per_carton");
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
require_once("include/PermissionCheck.php"); requirePermission('products');
$canEditProducts   = hasPermission('products_edit');
$canDeleteProducts = hasPermission('products_delete');
$_overallPacksSettings = dispatchSlipGetOverallSettings($db_conn);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <!-- The above 6 meta tags *must* come first in the head; any other head content must come *after* these tags -->

    <!-- Title -->
    <title>Manage Products : <?php echo $business_name;?></title>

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
								
								<?php if(isset($_REQUEST['addesuccess'])){?><div class="alert alert-success">Product added success.</div><?php }?>
								
								<?php if(isset($_REQUEST['updatedSuccess'])){?><div class="alert alert-info">Changes saved success.</div><?php }?>
								
								<?php if(isset($_REQUEST['deletedDone'])){?><div class="alert alert-warning">Deleted ! one product deleted success.</div><?php }?>
									<?php if(isset($_REQUEST['packs_per_box_saved'])){?><div class="alert alert-success">Dispatch slip box-grouping setting saved.</div><?php }?>
								
                                    <h1>
									<table class="headertble">
									<tr>
									<td>Manage products</td>
									<?php if ($canEditProducts): ?><td><a href="Products" title="Add Product">&#10011;</a></td><?php endif; ?>
									<td><a href="export_products" title="Export"><img src="../../assets/images/excel-3-32.png"></a></td>
									</tr>
									</table>
									</h1>

									<form method="post" action="dispatch-slip-settings-action.php" style="display:flex;align-items:center;gap:8px;margin-top:6px;font-size:13px;flex-wrap:wrap;">
										<input type="hidden" name="csrf_token" value="<?=htmlspecialchars($_SESSION['csrf_token'])?>">
										<label for="overall_packs_per_box" style="margin:0;color:#6b7280;">Dispatch slip — Overall Packs per Box (groups non-boxed lines into full boxes):</label>
										<input type="number" min="1" name="overall_packs_per_box" id="overall_packs_per_box" value="<?=(int)$_overallPacksSettings['box']?>" class="form-control" style="width:90px;display:inline-block;">
										<label for="overall_packs_per_cover" style="margin:0 0 0 10px;color:#6b7280;">Overall Packs per Cover (leftover above this also becomes a box):</label>
										<input type="number" min="1" name="overall_packs_per_cover" id="overall_packs_per_cover" value="<?=(int)$_overallPacksSettings['cover']?>" class="form-control" style="width:90px;display:inline-block;">
										<button type="submit" class="btn btn-sm btn-primary">Save</button>
									</form>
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
                                        <div style="overflow-x:scroll;">
                                         <table id="datatable1" style="width:100%;">
                                            <thead>
                                                <tr>
                                                    <th>S.No</th>
                                                    <th>Product Name</th>
													<th>Pieces/Pack</th>
													<th>Packs/Carton</th>
													<th>Packs/Cover</th>
													<th>MRP &#8377;</th>
													
													<th>SS Price &#8377;</th>
													<th>Stockist Price &#8377;</th>
													<th>Distributor Price &#8377;</th>
													<th>Shop Price &#8377;</th>
													
													<th>GST(%)</th>
													<th>GST Type</th>
													<th>HSN</th>
													<th>Points</th>
													
													<th>Actions</th>
                                                </tr>
                                            </thead>
											
											<tbody>
										<?php $select_product_list="select * from products where (temp_id not like 'NKS-%' or temp_id is null) order by id asc";
										$fetch_product_list=mysqli_query($db_conn,$select_product_list);
										while($result_product_list=mysqli_fetch_array($fetch_product_list))
										{
											
											$product_id=base64_encode($result_product_list["id"]);
											?>
                                            
                                                <tr>
                                                    <td><?php echo ++$i; ?></td>
                                                    <td><?php echo htmlspecialchars((string)($result_product_list["productName"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
													<td><?php echo $result_product_list["pieces_per_pack"] !== null ? $result_product_list["pieces_per_pack"] : '—';?></td>
													<td><?php echo $result_product_list["packs_per_carton"] !== null ? $result_product_list["packs_per_carton"] : '—';?></td>
													<td><?php echo ($result_product_list["packs_per_cover"] ?? null) !== null ? $result_product_list["packs_per_cover"] : '—';?></td>
													<td>&#8377;<?php echo htmlspecialchars((string)($result_product_list["mrp"]), ENT_QUOTES, 'ISO-8859-1', false);?>.00</td>
													
							<td>&#8377;<?php echo htmlspecialchars((string)($result_product_list["supersstock_price"]), ENT_QUOTES, 'ISO-8859-1', false);?>.00</td>
							<td>&#8377;<?php echo htmlspecialchars((string)($result_product_list["stockist_price"]), ENT_QUOTES, 'ISO-8859-1', false);?>.00</td>
							<td>&#8377;<?php echo htmlspecialchars((string)($result_product_list["distributor_price"]), ENT_QUOTES, 'ISO-8859-1', false);?>.00</td>
							<td>&#8377;<?php echo htmlspecialchars((string)($result_product_list["outlet_price"]), ENT_QUOTES, 'ISO-8859-1', false);?>.00</td>
							
							<td><?php echo htmlspecialchars((string)($result_product_list["gst"]), ENT_QUOTES, 'ISO-8859-1', false);?>%</td>
							<td><?php echo ucfirst($result_product_list["gst_type"] ?? 'exclusive');?></td>
							<td><?php echo htmlspecialchars((string)($result_product_list["hsn"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
							<td><?php echo htmlspecialchars((string)($result_product_list["rwpoints"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
													
																										<td>
													    <div class="actions-group">
													        <?php if ($canEditProducts): ?><a href="edit-product?prid=<?php echo $product_id;?>" class="action-link" title="Edit"><i class="material-icons-outlined" style="font-size:17px;color:#667eea;">edit</i></a><?php endif; ?>
													        <?php if ($canDeleteProducts): ?><a href="delete-product?prid=<?php echo $product_id;?>" class="action-link delete" title="Delete" onclick="return confirm('You want to delete confirm?');"><i class="material-icons-outlined" style="font-size:17px;color:#ef4444;">delete_outline</i></a><?php endif; ?>
													    </div>
													</td>
                                                </tr>
                                           
										<?php }?>
										
										 </tbody>
                                        </table>
                                    </div>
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
</body>

</html>
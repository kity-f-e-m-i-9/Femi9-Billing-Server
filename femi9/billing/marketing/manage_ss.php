<?php require_once __DIR__ . '/../shared/db-helpers.php'; include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "marketing", (int)$Login_user_IDvl, "shop_manage", "view");
include("config.php");
 error_reporting(0);?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <!-- The above 6 meta tags *must* come first in the head; any other head content must come *after* these tags -->

    <!-- Title -->
    <title>Manage Shop (Retailers) : <?php echo $business_name;?></title>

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
								
								<?php if(isset($_REQUEST['addedsuccess'])){?><div class="alert alert-success">Shop (Retailers) added success.</div><?php }?>
								
								<?php if(isset($_REQUEST['updatedSuccess'])){?><div class="alert alert-info">Changes saved success.</div><?php }?>
								
								<?php if(isset($_REQUEST['deletedDone'])){?><div class="alert alert-warning">Deleted ! One Shop (Retailers) Details Deleted Success.</div><?php }?>
								
                                    <h1>
									<table class="headertble">
									<tr>
									<td>Manage Shop (Retailers)</td>
									<td><a href="add_ss.php" title="Add Shop (Retailers)">&#10011;</a></td>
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
									<div style="background:#fff;overflow:scroll;width:100%;">
                              <table id="datatable1" width="100%">
                                            <thead>
                                                <tr>
                                                    <th>#</th>
                                                    <th>Shop Photo (Live)</th>
													<th>Category</th>
													<th>Name</th>
													<th>State</th>
													<th>District</th>
													<th>Taluk</th>
													<th>Pincode</th>
													<th>Mobile Number</th>
													<th>Landline Number</th>
													<th>Email ID</th>
													<th>Address</th>
													<th>Google Location</th>
													<th>GSTIN</th>
													<th>Edit</th>
                                                </tr>
                                            </thead>
											
											<tbody>
<?php $select_product_list="select * from ms_shop where ms_id=? order by id desc";
$fetch_product_list=db_q($db_conn,$select_product_list,[$markeingSTFID]);
while($result_product_list=mysqli_fetch_array($fetch_product_list))
{																

					$rowid=base64_encode($result_product_list["id"]);
					
					if($result_product_list["user_icon"]!="Nil"){$imgsrcname=$result_product_list["user_icon"];}else{$imgsrcname="../../assets/images/no image.jpg";}
					
//shop category
$shop_cat=$result_product_list['shop_cat'];
$select_shopcatt="select * from shop_category where id=?";
$fetch_shopcatt=db_q($db_conn,$select_shopcatt,[$shop_cat]);
$result_shopcatt=mysqli_fetch_array($fetch_shopcatt);
$shopcat_name=$result_shopcatt['catlable'];
?>
                                            
                                               <tr>
                    <td><?php echo ++$i; ?></td>
                    <td>
					<a data-fslightbox="gallery" href="<?php echo $imgsrcname;?>">View&nbsp;Photo</a>
					</td>
					<td><?=$shopcat_name;?></td>
					<td>
					<b><?php echo htmlspecialchars((string)(strtoupper($result_product_list["name"])), ENT_QUOTES, 'ISO-8859-1', false);?></td>
					<td><?=htmlspecialchars((string)(ucwords($result_product_list["state_name"])), ENT_QUOTES, 'ISO-8859-1', false);?></td>
					<td><?=htmlspecialchars((string)(ucwords($result_product_list["district_name"])), ENT_QUOTES, 'ISO-8859-1', false);?></td>
					<td><?=htmlspecialchars((string)($result_product_list["taluk_name"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
					<td><?=htmlspecialchars((string)($result_product_list["pincode"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
					
					<td><?php echo htmlspecialchars((string)($result_product_list["country_code"]), ENT_QUOTES, 'ISO-8859-1', false);?>&nbsp;<?php echo htmlspecialchars((string)($result_product_list["mobile_number"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
					<td><?php if($result_product_list["landline"]!=NULL){ echo htmlspecialchars((string)($result_product_list["landline"]), ENT_QUOTES, 'ISO-8859-1', false); }else{ echo "---";}?></td>
					<td><?php if($result_product_list["email"]!=NULL){ echo htmlspecialchars((string)($result_product_list["email"]), ENT_QUOTES, 'ISO-8859-1', false); }else{ echo "---";}?></td>
					<td><?php echo htmlspecialchars((string)($result_product_list["address"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
					<td>
					<?php if($result_product_list["latitude"]!=NULL && $result_product_list["longitude"]!=NULL){?>
					<a href="https://www.google.com/maps?q=<?php echo htmlspecialchars((string)($result_product_list["latitude"]), ENT_QUOTES, 'ISO-8859-1', false);?>,<?php echo htmlspecialchars((string)($result_product_list["longitude"]), ENT_QUOTES, 'ISO-8859-1', false);?>" target="_blank" title="<?php echo htmlspecialchars($result_product_list["google_location"]);?>">View</a>
					<?php }elseif($result_product_list["google_location"]!=NULL){?>
					<a href="https://www.google.com/maps/search/?api=1&query=<?php echo urlencode($result_product_list["google_location"]);?>" target="_blank" title="<?php echo htmlspecialchars($result_product_list["google_location"]);?>">View</a>
					<?php }else { echo "---";}?>
					</td>
					<td><?php if($result_product_list["gstin"]!=NULL){ echo htmlspecialchars((string)($result_product_list["gstin"]), ENT_QUOTES, 'ISO-8859-1', false); }else{ echo "---";}?></td>
					
			
													
			<td>
			<a href="edit-ss.php?prid=<?php echo $rowid;?>&&actionupdate" data-bs-toggle="tooltip" data-bs-placement="top" title="Edit Details">
			<img src="../../assets/images/edit-32.png"/></a>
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
	<script src="../../assets/plugins/lightbox/fslightbox.js"></script>
	<script src="../../assets/js/pages/lightbox.js"></script>
</body>

</html>
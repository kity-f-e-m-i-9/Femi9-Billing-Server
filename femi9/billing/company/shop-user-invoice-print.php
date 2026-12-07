<?php require_once __DIR__ . '/../shared/db-helpers.php'; include("checksession.php"); require_once("include/GodownAccess.php"); date_default_timezone_set("Asia/Kolkata"); error_reporting(0);
include("config.php");
$Invoice_ID=$_REQUEST['invoiceid'];
$Invoice_ID=base64_decode($Invoice_ID);
//
$select_Invoice_Details="select * from user_invoice where inv_id=?";
$fetch_Invoice_Details=db_q($db_conn,$select_Invoice_Details,[$Invoice_ID]);
$result_Invoice_Details=mysqli_fetch_array($fetch_Invoice_Details);

//customer details
$getinvuser=$result_Invoice_Details['to_user_type'];
$tablename="shop";
	
	
$customer_id=$result_Invoice_Details['to_user_id'];
$select_Cusotmer_Details="select * from ".$tablename." where temp_id='$customer_id'";
$fetch_Customer_Details=mysqli_query($db_conn,$select_Cusotmer_Details);
$result_Customer_Details=mysqli_fetch_array($fetch_Customer_Details);

//state details
$state_id=$result_Customer_Details['state_id'];
$select_state_dtails="select * from state where id=?";
$fetch_state_dtails=db_q($db_conn,$select_state_dtails,[$state_id]);
$result_state_dtails=mysqli_fetch_array($fetch_state_dtails);
$state_name=$result_state_dtails['st_name'];

//district details
$district_id=$result_Customer_Details['district_id'];
$select_distict="select * from district where id=?";
$fetch_district=db_q($db_conn,$select_distict,[$district_id]);
$result_district=mysqli_fetch_array($fetch_district);
$district_name=	$result_district['dist_name'];

// Trims a rate like 1.50 down to "1.5" or 9.00 down to "9" — same convention
// as tp-invoice-print.php, since CGST/SGST is always exactly half the item's
// GST% which is often a non-whole number (e.g. 3% GST -> 1.5% + 1.5%).
function fmt_gst_pct($v) {
    return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
}

// GST computed fresh from the product master at print time (inclusive vs
// exclusive tax treatment), the same convention as tp-invoice-print.php —
// not trusted from the gstamount_total value frozen on the invoice item at
// add-time (which was always calculated as if every product were exclusive).
$select_INVProductDetails = "select uii.*, p.productName, p.hsn as p_hsn, p.mrp as p_mrp, p.gst as p_gst, p.gst_type as p_gst_type
    from user_invoice_items uii
    join products p on p.id = uii.pr_id
    where uii.inv_id=? order by uii.id desc";
$fetch_INVProductDetails = db_q($db_conn,$select_INVProductDetails,[$Invoice_ID]);
$invoice_items = [];
$TotalAMount123 = 0; $Totalquantity123 = 0; $totalgstamount = 0;
$hsn_totals = []; $hsn_gst_totals = []; $hsn_gst_pct = []; $__inv_gst_pct = 0;
while ($row = mysqli_fetch_array($fetch_INVProductDetails)) {
    $qty           = (int)$row['qty'];
    $gross_amount  = $qty * (float)$row['amount'];
    $item_disc_amt = (float)$row['discount_amount'];
    $net_amount    = $gross_amount - $item_disc_amt;
    $gst_pct       = (int)$row['p_gst'];
    $gst_type_item = $row['p_gst_type'] ?: 'exclusive';

    if ($gst_type_item === 'inclusive' && $gst_pct > 0) {
        $gross_taxable_value = $gross_amount * 100 / (100 + $gst_pct);
        $taxable_value       = $net_amount * 100 / (100 + $gst_pct);
        $gst_amount          = $net_amount - $taxable_value;
    } else {
        $gross_taxable_value = $gross_amount;
        $taxable_value       = $net_amount;
        $gst_amount          = $net_amount * $gst_pct / 100;
    }
    $row['taxable_value'] = $taxable_value;
    $row['gst_amount']    = $gst_amount;
    $row['taxable_rate']  = $qty > 0 ? $gross_taxable_value / $qty : 0;
    $row['taxable_rate_incl'] = $row['taxable_rate'] + ($gst_pct > 0 ? $row['taxable_rate'] * $gst_pct / 100 : 0);
    $row['gst_pct']       = $gst_pct;
    $row['gst_type_item'] = $gst_type_item;
    $invoice_items[] = $row;

    $TotalAMount123   += $taxable_value;
    $Totalquantity123 += $qty;
    $totalgstamount   += $gst_amount;
    $hsn = $row['p_hsn'] ?: '-';
    $hsn_totals[$hsn]     = ($hsn_totals[$hsn] ?? 0) + $taxable_value;
    $hsn_gst_totals[$hsn] = ($hsn_gst_totals[$hsn] ?? 0) + $gst_amount;
    $hsn_gst_pct[$hsn]    = $gst_pct;
    $__inv_gst_pct        = max($__inv_gst_pct, $gst_pct);
}
$has_gst_product = $totalgstamount > 0;
$invoice_heading = $has_gst_product ? 'Tax Invoice' : 'Bill of Supply';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <!-- The above 6 meta tags *must* come first in the head; any other head content must come *after* these tags 
    <!-- Title -->
    <title>Invoice : <?php echo $business_name;?></title>

    <!-- Styles -->
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@100;300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/plugins/highlight/styles/github-gist.css" rel="stylesheet">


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
			
			<script type="text/javascript">     
           function PrintDiv() {    
           var divToPrint = document.getElementById('divToPrint');
           var popupWin = window.open('', '_blank', 'width=990,height=540,left=200,top=80');
           popupWin.document.open();
           popupWin.document.write('<html><body onload="window.print()">' + divToPrint.innerHTML + '</html>');
           popupWin.document.close();}
</script>

<?php if($LoginusertypeGET=="admin"){?>

			<table align="right">
			<tr>
			<td><button type="button" onClick="PrintDiv();" class="btn btn-dark m-b-xs m-r-xs">Print</button></td>
			<td><button type="button" onClick="javascript:window.location='shop-user-invoice-add?invuser=<?=$getinvuser;?>';" class="btn btn-success m-b-xs m-r-xs">+ New Invoice</button></td>
			<td><button type="button" onClick="javascript:window.location='shop-user-manage-invoice?invuser=<?=$getinvuser;?>';" class="btn btn-primary m-b-xs m-r-xs">Manage Invoice</button></td>
			</tr>
			</table>

<?php }else{?>

<table align="right">
			<tr>
			<td><button type="button" onClick="PrintDiv();" class="btn btn-dark m-b-xs m-r-xs">Print</button></td>
			<td><button type="button" onClick="javascript:window.location='ShopDLN';" class="btn btn-primary m-b-xs m-r-xs">Go Back</button></td>
			</tr>
			</table>

<?php }?>


<!-------------------------------------->
<!-------------Currency----------------->
<?php
if($_REQUEST['crcode']=="Default" || $_REQUEST['crcode']==NULL)
{
$Currency_symbol="&#8377;";
$Currency_Name="INR";
}
else{
$get_ccode=base64_decode($_REQUEST['crcode']);
//
$select_currency223="select * from country where id=?";
$fetch_currency223=db_q($db_conn,$select_currency223,[$get_ccode]);
$result_currency223=mysqli_fetch_array($fetch_currency223);
//
$Currency_symbol="&#".$result_currency223['currency_ascii_code'].";";
$Currency_Name=$result_currency223['currency_name'];
}
?>

<div style="clear:both;"></div>
<div align="right" style="width:100%;margin-bottom:10px;">
<select name="currency_code" class="form-control" style="width:150px;" id="currencySelect">
			<?php if($get_ccode==NULL){?>
			<option value="" hidden>Currency</option>
<?php }else{?>
<option hidden><?=htmlspecialchars((string)(ucwords($result_currency223['c_name'])), ENT_QUOTES, 'ISO-8859-1', false);?> - <?=htmlspecialchars((string)(ucwords($result_currency223['currency_name'])), ENT_QUOTES, 'ISO-8859-1', false);?></option>
<?php }?>
			<option value="Default">Default</option>
			<?php $select_currency="select * from country where currency_name!='' order by c_name asc";
$fetch_currency=mysqli_query($db_conn,$select_currency);
while($result_currency=mysqli_fetch_array($fetch_currency))
{
			?>
			<option value="<?=base64_encode($result_currency['id']);?>"><?=htmlspecialchars((string)(ucwords($result_currency['c_name'])), ENT_QUOTES, 'ISO-8859-1', false);?> - <?=htmlspecialchars((string)(ucwords($result_currency['currency_name'])), ENT_QUOTES, 'ISO-8859-1', false);?></option>
<?php }?>
			</select>
			</div>
			
			<script>
    document.getElementById("currencySelect").addEventListener("change", function() {
        let selectedValue = this.value;
        if (selectedValue) {
            window.location.href = "shop-user-invoice-print?invoiceid=<?=htmlspecialchars((string)($_REQUEST['invoiceid']), ENT_QUOTES, 'UTF-8', false) ?>&crcode=" + selectedValue;
        }
    });
</script>
<!------------Currency end ***---------->
<!-------------------------------------->

			<div style="clear:both;"></div>
			
			<div id="divToPrint"><!--Print content start-->
			
			
			
<style type="text/css">
.maincontainar{width:100%;height:auto;border:1px solid #000;}
.maincontainar hr{border-bottom:1px solid #000;}

#toptl{width:100%;padding:5px;font-family:arial;font-weight:bold;border-bottom:1px solid #000;text-align:center;font-size:22px;}

.second_containar{width:100%;}

#second_topvl{width:100%;padding:5px;font-family:arial;border-bottom:1px solid #000;border-collapse:collapse;}
#second_topvl td{padding:5px;}
#border_nbottom td{border-bottom:1px solid #000;}

.second_containar{width:100%;border-collapse:collapse;}
.second_containar td:nth-child(1){border-right:1px solid #000;padding:0px;}

#noneborder td{border:0px !important;font-family:arial;font-size:14px;line-height:20px;}

.item_list{width:100%;border-top:1px solid #000;border-collapse:collapse;font-family:arial;}
.item_list td{border-right:1px solid #000;padding:5px;font-size:14px;vertical-align:top;}
/* Last column's own border-right sits flush against .maincontainar's outer
   border (both are 1px solid #000 with no gap between them), so right-
   aligned numeric content (Amount, GST%, etc.) reads as crowding/overflowing
   the page edge, especially once the table is captured at full desktop
   width for the WhatsApp PDF share. Drop the redundant inner border and give
   the last column a bit of breathing room instead of a border-on-border. */
.item_list td:last-child{border-right:0;padding-right:8px;}
#bordervl td{border-bottom:1px solid #000;padding:5px;}
#rightlaign{text-align:right;}
#bottombordervl{border-top:1px solid #000;border-bottom:1px solid #000;}
.amount_word{font-family:arial;padding:4px;border-bottom:1px solid #000;}
.amount_payable{font-family:arial;padding:4px;border-bottom:1px solid #000;text-align:right;}

#bottom_bank{font-family:arial;width:100%;border-bottom:1px solid #000;}
#bottom_bank tr td:nth-child(1){border-right:1px solid #000;}
#bottom_bank table td{border:0px !important;}

#vlnotes{font-family:arial;width:100%;}
#vlnotes tr td:nth-child(1){border-right:1px solid #000;width:35%;}
#cmpname{font-size:17px;font-weight:bold;}
.cusdetaiis{margin-left:10px;font-family:arial;font-size:14px;line-height:20px;}
#shiippingaddress{margin-left:10px;font-family:arial;}
#pageno{font-family:arial;padding:20px 0px 20px 0px;}

#hsnsac{border-collapse:collapse;}
#hsnsac tr td{border:1px solid #000;}
#hsnsac tr td:nth-child(1){border-left:0px;}
#hsnsac tr td:nth-child(2){border-right:0px;}

#sealsign{border-collapse:collapse;}
#sealsign td{padding:3px;}
#sealsign tr:nth-child(1){border-top:1px solid #000;}
#sealsign tr td:nth-child(1){border-right:1px solid #000;}
</style>

<div class="maincontainar">

<table id="toptl">
<tr>
<td><?= $invoice_heading; ?></td>
</tr>
</table>

<!------INVOICE DETAILS----->
<table class="second_containar">
<tr valign="top">
<td width="50%">
<table id="noneborder">
<?php
//get godown details — no finance_only permission filter here: this invoice
// was already created against whichever godown it was created against, so
// printing it must always show that real seller, regardless of the viewer's
// own permission level (the filter only belongs on screens that let someone
// CHOOSE a godown, not on a read-only print of a fact that already happened).
$from_user_id=$result_Invoice_Details['from_user_id'];
$from_user_type=$result_Invoice_Details['from_user_type'] ?? '';
if ($from_user_type === 'territory_partner') {
    // This shop invoice was raised by a Territory Partner, not Company/CP —
    // from_user_id is a territory_partners.id, never a company_godown.id, so
    // querying company_godown here always came back empty (blank
    // GSTIN/State/Contact/Email on the printed invoice). Resolve the TP's own
    // seller details instead, same field convention as
    // shared/ShopInvoiceHtml.php (the TP's own logged-in print page).
    $tpSellerRow = mysqli_fetch_array(mysqli_query($db_conn, "SELECT * FROM territory_partners WHERE id='" . (int)$from_user_id . "' LIMIT 1"));
    $tpProfile   = mysqli_fetch_array(mysqli_query($db_conn, "SELECT * FROM users_profile WHERE user_tempid='" . (int)$from_user_id . "' AND usertype='territory_partner' LIMIT 1"));
    $result_Godown = [
        'logo'         => !empty($tpProfile['logo']) ? ('bussiness_logo/' . $tpProfile['logo']) : null,
        'gname'        => $tpProfile['companyname'] ?? $tpSellerRow['company_name'] ?? $tpSellerRow['name'] ?? '',
        'address_line1'=> $tpSellerRow['branch_line1'] ?? '',
        'address_line2'=> trim(($tpSellerRow['branch_line2'] ?? '') . (!empty($tpSellerRow['branch_city']) ? ', ' . $tpSellerRow['branch_city'] : '') . (!empty($tpSellerRow['branch_pincode']) ? ' - ' . $tpSellerRow['branch_pincode'] : ''), ', '),
        'gstin'        => $tpSellerRow['gstin'] ?? '',
        'state'        => $tpSellerRow['branch_state'] ?? '',
        'state_code'   => '',
        'contact'      => $tpSellerRow['mobile'] ?? '',
        'email'        => $tpSellerRow['email'] ?? '',
        'acname'       => '', 'acnumber' => '', 'bankname' => '', 'branchname' => '', 'ifsc' => '', 'upinumber' => '',
    ];
} else {
    $select_Godown="select * from company_godown where id='$from_user_id'";
    $fetch_Godown=mysqli_query($db_conn,$select_Godown);
    $result_Godown=mysqli_fetch_array($fetch_Godown);
}
?>
<tr valign="top">
<td>
<?php if($result_Godown['logo']!=NULL){?>
<img src="<?=htmlspecialchars((string)($result_Godown['logo']), ENT_QUOTES, 'ISO-8859-1', false);?>" style="width:150px;margin-right:5px;"/>
<?php }?>
</td>
<td valign="top">
<span id="cmpname"><?=htmlspecialchars((string)($result_Godown['gname']), ENT_QUOTES, 'ISO-8859-1', false);?></span><br/>
<?=htmlspecialchars((string)($result_Godown['address_line1']), ENT_QUOTES, 'ISO-8859-1', false);?><br/>
<?=htmlspecialchars((string)($result_Godown['address_line2']), ENT_QUOTES, 'ISO-8859-1', false);?><br/>
<b>GSTIN/UIN :</b> <?=htmlspecialchars((string)($result_Godown['gstin']), ENT_QUOTES, 'ISO-8859-1', false);?><br/>
<b>State Name</b> : <?=htmlspecialchars((string)($result_Godown['state']), ENT_QUOTES, 'ISO-8859-1', false);?> <b>Code</b> : <?=htmlspecialchars((string)($result_Godown['state_code']), ENT_QUOTES, 'ISO-8859-1', false);?><br/>
<b>Contact</b> : <?=htmlspecialchars((string)($result_Godown['contact']), ENT_QUOTES, 'ISO-8859-1', false);?><br/>
<b>Email</b> : <?=htmlspecialchars((string)($result_Godown['email']), ENT_QUOTES, 'ISO-8859-1', false);?>
</td>
</tr>
</table>
<hr/>
<p class="cusdetaiis">
Consignee (Ship to):<br/>
<b><?php echo htmlspecialchars((string)(ucwords($result_Customer_Details['name'])), ENT_QUOTES, 'ISO-8859-1', false);?></b><br/>
<?php echo htmlspecialchars((string)(ucwords($result_Customer_Details['address'])), ENT_QUOTES, 'ISO-8859-1', false);?><br/>
<?php if($result_Customer_Details['gstin']!=NULL){?>
GSTIN: <?=htmlspecialchars((string)($result_Customer_Details['gstin']), ENT_QUOTES, 'ISO-8859-1', false);?><br/>
<?php }?>
Mobile:&nbsp;<?=htmlspecialchars((string)($result_Customer_Details['mobile_number']), ENT_QUOTES, 'ISO-8859-1', false);?><br/>
State : <?=$state_name;?>, District: <?=$district_name?>
</p>
<hr/>
<p class="cusdetaiis">
Buyer (Bill to):<br/>
<b><?php echo htmlspecialchars((string)(ucwords($result_Customer_Details['name'])), ENT_QUOTES, 'ISO-8859-1', false);?></b><br/>
<?php echo htmlspecialchars((string)(ucwords($result_Customer_Details['address'])), ENT_QUOTES, 'ISO-8859-1', false);?><br/>
<?php if($result_Customer_Details['gstin']!=NULL){?>
GSTIN: <?=htmlspecialchars((string)($result_Customer_Details['gstin']), ENT_QUOTES, 'ISO-8859-1', false);?><br/>
<?php }?>
Mobile:&nbsp;<?=htmlspecialchars((string)($result_Customer_Details['mobile_number']), ENT_QUOTES, 'ISO-8859-1', false);?><br/>
State : <?=$state_name;?>, District: <?=$district_name?>
</p>
</td>
<td valign="top">
<table id="second_topvl">
<tr id="border_nbottom">
<td>Invoice #<br/><b><?php echo htmlspecialchars((string)($result_Invoice_Details['inv_number']), ENT_QUOTES, 'ISO-8859-1', false);?></b></td>
<td>Invoice Date:<br/><b><?php echo date("d M Y",strtotime($result_Invoice_Details['date']));?></b></td>
</tr>

<?php
$Select_DLDetails="select * from delivery_note where inv_id=?";
$Fetch_DLDetails=db_q($db_conn,$Select_DLDetails,[$Invoice_ID]);
$Result_DLDetails=mysqli_fetch_array($Fetch_DLDetails);
?>
<tr id="border_nbottom" valign="top">
<td height="50">Delivery Note<br/><?=htmlspecialchars((string)($Result_DLDetails['dl_note']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
<td>Mode/Terms of Payment<br/><?=htmlspecialchars((string)($Result_DLDetails['mode_pmnt']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
</tr>
<tr id="border_nbottom" valign="top">
<td height="50">Reference No. & Date<br/><?php if($Result_DLDetails['ref_no']!=NULL){ echo htmlspecialchars((string)($Result_DLDetails['ref_no']), ENT_QUOTES, 'ISO-8859-1', false);?>, <?php } if($Result_DLDetails['ref_date']!=NULL){ echo date("d/m/Y",strtotime($Result_DLDetails['ref_date'])); }?></td>
<td>Other References<br/><?=htmlspecialchars((string)($Result_DLDetails['ot_ref']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
</tr>
<tr id="border_nbottom" valign="top">
<td height="50">Buyer's Order No.<br/><?=htmlspecialchars((string)($Result_DLDetails['order_no']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
<td>Dated<br/>
<?php if($Result_DLDetails['dated']!=NULL){ echo date("d/m/Y",strtotime($Result_DLDetails['dated'])); }?>
</td>
</tr>
<tr id="border_nbottom" valign="top">
<td height="50">Dispatch Doc No.<br/><?=htmlspecialchars((string)($Result_DLDetails['dispatch_doc_no']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
<td>Delivery Note Date<br/>
<?php if($Result_DLDetails['dlnote_date']!=NULL){ echo date("d/m/Y",strtotime($Result_DLDetails['dlnote_date'])); }?>
</td>
</tr>
<tr id="border_nbottom" valign="top">
<td height="50">Dispatched through<br/><?=htmlspecialchars((string)($Result_DLDetails['dispatch_through']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
<td>Destination<br/><?=htmlspecialchars((string)($Result_DLDetails['destination']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
</tr>
</table>
<p id="shiippingaddress">
Terms of Delivery<br/>
<?=htmlspecialchars((string)($Result_DLDetails['terms']), ENT_QUOTES, 'ISO-8859-1', false);?>
</p>
</td>
</tr>
</table>

<!------ITEM DETAILS----->
<table class="item_list">
<tr id="bordervl">
<td>Sl No.</td>
<td>Description of Goods</td>
<td id="rightlaign">HSN/SAC</td>
<td id="rightlaign">Quantity</td>
<td id="rightlaign">MRP</td>
<td id="rightlaign">Rate (Excl. Tax)</td>
<td id="rightlaign">Rate (Incl. Tax)</td>
<td id="rightlaign">per</td>
<td id="rightlaign">GST(%)</td>
<td id="rightlaign">Disc</td>
<td id="rightlaign">Amount</td>
</tr>

<?php foreach ($invoice_items as $result_INVProductDetails):
	$qty = (int)$result_INVProductDetails['qty'];
?>
<tr>
<td><?=$invno=$invno+1;?></td>
<td><b><?=htmlspecialchars((string)($result_INVProductDetails['productName']), ENT_QUOTES, 'ISO-8859-1', false);?></b><?= $result_INVProductDetails['gst_type_item'] === 'inclusive' ? ' <small style="color:#666">(GST incl.)</small>' : ''; ?></td>
<td id="rightlaign"><?=htmlspecialchars((string)($result_INVProductDetails['p_hsn']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
<td id="rightlaign"><?=$qty?> Packs</td>
<td id="rightlaign"><?php echo inr_format($result_INVProductDetails['p_mrp'], 2);?></td>
<td id="rightlaign"><?php echo inr_format($result_INVProductDetails['taxable_rate'], 2);?></td>
<td id="rightlaign"><?php echo inr_format($result_INVProductDetails['taxable_rate_incl'], 2);?></td>
<td id="rightlaign">Packs</td>
<td id="rightlaign"><?=htmlspecialchars((string)($result_INVProductDetails['gst_pct']), ENT_QUOTES, 'ISO-8859-1', false);?>%</td>
<td id="rightlaign"><?=inr_format($result_INVProductDetails['discount_amount'], 2);?> (<?=fmt_gst_pct($result_INVProductDetails['discount_percentage']);?>%)</td>
<td id="rightlaign"><?php echo inr_format($result_INVProductDetails['taxable_value'], 2);?></td>
</tr>

	<?php endforeach; ?>
	<tr>
	<td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td>
	</tr>

<tr id="bottombordervl">
<td></td>
<td id="rightlaign"><b><i></i></b></td>
<td></td>
<td id="rightlaign"><b><?=$Totalquantity123;?> Packs</b></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td id="rightlaign"><b><?=$Currency_symbol;?>&nbsp;<?php echo inr_format($TotalAMount123, 2);?></b></td>
</tr>

<!------------------------------------------------------------------>
<!------------------------------GST--------------------------------->
<?php 
$gsttype=$result_Invoice_Details['gst_type'];
$__half_pct = fmt_gst_pct($__inv_gst_pct / 2);

if($totalgstamount>0)
{
if($gsttype=="inner"){

$SGST=$totalgstamount/2;
$SGST=inr_format($SGST, 2);

$CGST=$totalgstamount/2;
$CGST=inr_format($CGST, 2);
?>
<tr id="bottombordervl">
<td></td>
<td id="rightlaign"><b><i>SGST (<?= $__half_pct; ?>%)</i></b></td>
<td></td>
<td id="rightlaign"></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td id="rightlaign"><b><?=$Currency_symbol;?>&nbsp;<?=$SGST;?></b></td>
</tr>
<tr id="bottombordervl">
<td></td>
<td id="rightlaign"><b><i>CGST (<?= $__half_pct; ?>%)</i></b></td>
<td></td>
<td id="rightlaign"></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td id="rightlaign"><b><?=$Currency_symbol;?>&nbsp;<?=$CGST;?></b></td>
</tr>
<?php }else{?>
<tr id="bottombordervl">
<td></td>
<td id="rightlaign"><b><i>IGST (<?= fmt_gst_pct($__inv_gst_pct); ?>%)</i></b></td>
<td></td>
<td id="rightlaign"></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td id="rightlaign"><b><?=$Currency_symbol;?>&nbsp;<?=inr_format($totalgstamount, 2);?></b></td>
</tr>
<?php }} ?>
<!------------------------------------------------------------------>
<!------------------------------GST-end**--------------------------->

<?php if($result_Invoice_Details['discount']>0){?>
<tr id="bottombordervl">
<td></td>
<td id="rightlaign"><b><i>Discount</i></b></td>
<td></td>
<td id="rightlaign"></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td id="rightlaign"><b><?=$Currency_symbol;?>&nbsp;<?php echo inr_format($result_Invoice_Details['discount'], 2);?></b></td>
</tr>
<?php }?>

<?php if($result_Invoice_Details['roundoff']!=0){?>
<tr id="bottombordervl">
<td></td>
<td id="rightlaign"><b><i>Round off</i></b></td>
<td></td>
<td id="rightlaign"></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td id="rightlaign"><b><?=$Currency_symbol;?>&nbsp;<?=inr_format($result_Invoice_Details['roundoff'], 2);?></b></td>
</tr>
<?php }?>

<tr id="bottombordervl">
<td></td>
<td id="rightlaign"><b><i>Total</i></b></td>
<td></td>
<td id="rightlaign"></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td id="rightlaign"><b><?=$Currency_symbol;?>&nbsp;<?php echo inr_format($result_Invoice_Details['total'], 2);?></b></td>
</tr>
</table>
<div style="clear:both;"></div>


<?php
$number = $result_Invoice_Details['total'];
   $no = floor($number);
   $point = round($number - $no, 2) * 100;
   $hundred = null;
   $digits_1 = strlen($no);
   $i = 0;
   $str = array();
   $words = array('0' => '', '1' => 'one', '2' => 'two',
    '3' => 'three', '4' => 'four', '5' => 'five', '6' => 'six',
    '7' => 'seven', '8' => 'eight', '9' => 'nine',
    '10' => 'ten', '11' => 'eleven', '12' => 'twelve',
    '13' => 'thirteen', '14' => 'fourteen',
    '15' => 'fifteen', '16' => 'sixteen', '17' => 'seventeen',
    '18' => 'eighteen', '19' =>'nineteen', '20' => 'twenty',
    '30' => 'thirty', '40' => 'forty', '50' => 'fifty',
    '60' => 'sixty', '70' => 'seventy',
    '80' => 'eighty', '90' => 'ninety');
   $digits = array('', 'hundred', 'thousand', 'lakh', 'crore');
   while ($i < $digits_1) {
     $divider = ($i == 2) ? 10 : 100;
     $number = floor($no % $divider);
     $no = floor($no / $divider);
     $i += ($divider == 10) ? 1 : 2;
     if ($number) {
        $plural = (($counter = count($str)) && $number > 9) ? 's' : null;
        $hundred = ($counter == 1 && $str[0]) ? ' and ' : null;
        $str [] = ($number < 21) ? $words[$number] .
            " " . $digits[$counter] . $plural . " " . $hundred
            :
            $words[floor($number / 10) * 10]
            . " " . $words[$number % 10] . " "
            . $digits[$counter] . $plural . " " . $hundred;
     } else $str[] = null;
  }
  
  $str = array_reverse($str);
  $result = implode('', $str);
  /*$points = ($point) ?
    "." . $words[$point / 10] . " " . 
          $words[$point = $point % 10] : '';*/
		  //$result . "Rupees  " . $points . " Paise";
  //echo $result;
 ?> 


<table width="100%">
<tr>
<td width="70%">Amount Chargeable (in words)</td>
<td align="right">E. & O.E</td>
</tr>
<tr>
<td><b><?=$Currency_Name;?> <?=ucwords($result);?> Only</b></td>
<td></td>
</tr>
</table>

<?php
// Taxable amount in words — same three-way (chargeable/taxable/tax) word
// breakdown as tp-invoice-print.php.
$TXBnumber = $TotalAMount123;
$TXBno = floor($TXBnumber); $TXBdigits_1 = strlen($TXBno); $TXBi = 0; $TXBstr = [];
while ($TXBi < $TXBdigits_1) {
    $TXBdivider = ($TXBi == 2) ? 10 : 100; $TXBnum = floor($TXBno % $TXBdivider); $TXBno = floor($TXBno / $TXBdivider);
    $TXBi += ($TXBdivider == 10) ? 1 : 2;
    if ($TXBnum) {
        $TXBplural = (($TXBcounter = count($TXBstr)) && $TXBnum > 9) ? 's' : null;
        $TXBhundred = ($TXBcounter == 1 && $TXBstr[0]) ? ' and ' : null;
        $TXBstr[] = ($TXBnum < 21) ? $words[$TXBnum]." ".$digits[$TXBcounter].$TXBplural." ".$TXBhundred
                    : $words[floor($TXBnum/10)*10]." ".$words[$TXBnum%10]." ".$digits[$TXBcounter].$TXBplural." ".$TXBhundred;
    } else $TXBstr[] = null;
}
$TXBstr = array_reverse($TXBstr); $TXBresult = implode('', $TXBstr);
?>

<table width="100%">
<tr>
<td style="padding-top:6px;font-size:13px;">Amount Taxable (in words)</td>
<td align="right" style="font-size:13px;"><?=$Currency_symbol;?>&nbsp;<?php echo inr_format($TotalAMount123, 2);?></td>
</tr>
<tr>
<td><b><?=$Currency_Name;?> <?=ucwords($TXBresult);?> Only</b></td>
<td></td>
</tr>
</table>


<!---------------------HSN WISE TOTAL------------------------------>
<?php if ($gsttype=="inner"): ?>
<table width="100%" id="hsnsac">
<tr>
<td align="center">HSN/SAC</td>
<td align="right">Taxable<br/>Value</td>
<td align="right" colspan="2">CGST</td>
<td align="right" colspan="2">SGST/UTGST</td>
<td align="right">Total<br/>Tax Amount</td>
</tr>
<tr>
<td></td><td></td>
<td align="right">Rate</td><td align="right">Amount</td>
<td align="right">Rate</td><td align="right">Amount</td>
<td></td>
</tr>
<?php foreach ($hsn_totals as $hsncode => $hsnamt):
    $hsn_gst  = $hsn_gst_totals[$hsncode] ?? 0;
    $hsn_half = $hsn_gst / 2;
    $hsn_rate = ($hsn_gst_pct[$hsncode] ?? 0) / 2;
?>
<tr>
<td><?= htmlspecialchars($hsncode); ?></td>
<td align="right"><?= inr_format($hsnamt, 2); ?></td>
<td align="right"><?= fmt_gst_pct($hsn_rate); ?>%</td>
<td align="right"><?= inr_format($hsn_half, 2); ?></td>
<td align="right"><?= fmt_gst_pct($hsn_rate); ?>%</td>
<td align="right"><?= inr_format($hsn_half, 2); ?></td>
<td align="right"><?= inr_format($hsn_gst, 2); ?></td>
</tr>
<?php endforeach; ?>
<tr>
<td align="right"><b>Total&nbsp;</b></td>
<td align="right"><b><?= inr_format($TotalAMount123, 2); ?></b></td>
<td></td>
<td align="right"><b><?= inr_format($totalgstamount / 2, 2); ?></b></td>
<td></td>
<td align="right"><b><?= inr_format($totalgstamount / 2, 2); ?></b></td>
<td align="right"><b><?= inr_format($totalgstamount, 2); ?></b></td>
</tr>
</table>
<?php else: ?>
<table width="100%" id="hsnsac">
<tr>
<td align="center">HSN/SAC</td>
<td align="right">Taxable<br/>Value</td>
<td align="right">IGST Rate</td>
<td align="right">IGST Amount</td>
</tr>
<?php foreach ($hsn_totals as $hsncode => $hsnamt):
    $hsn_gst  = $hsn_gst_totals[$hsncode] ?? 0;
    $hsn_rate = $hsn_gst_pct[$hsncode] ?? 0;
?>
<tr>
<td><?= htmlspecialchars($hsncode); ?></td>
<td align="right"><?= inr_format($hsnamt, 2); ?></td>
<td align="right"><?= fmt_gst_pct($hsn_rate); ?>%</td>
<td align="right"><?= inr_format($hsn_gst, 2); ?></td>
</tr>
<?php endforeach; ?>
<tr>
<td align="right"><b>Total&nbsp;</b></td>
<td align="right"><b><?= inr_format($TotalAMount123, 2); ?></b></td>
<td></td>
<td align="right"><b><?= inr_format($totalgstamount, 2); ?></b></td>
</tr>
</table>
<?php endif; ?>
<!---------------------HSN WISE TOTAL----END***------------------------->


<?php
$TAXnumber = $totalgstamount;
   $TAXno = floor($TAXnumber);
   $TAXpoint = round($TAXnumber - $TAXno, 2) * 100;
   $TAXhundred = null;
   $TAXdigits_1 = strlen($TAXno);
   $TAXi = 0;
   $TAXstr = array();
   $TAXwords = array('0' => '', '1' => 'one', '2' => 'two',
    '3' => 'three', '4' => 'four', '5' => 'five', '6' => 'six',
    '7' => 'seven', '8' => 'eight', '9' => 'nine',
    '10' => 'ten', '11' => 'eleven', '12' => 'twelve',
    '13' => 'thirteen', '14' => 'fourteen',
    '15' => 'fifteen', '16' => 'sixteen', '17' => 'seventeen',
    '18' => 'eighteen', '19' =>'nineteen', '20' => 'twenty',
    '30' => 'thirty', '40' => 'forty', '50' => 'fifty',
    '60' => 'sixty', '70' => 'seventy',
    '80' => 'eighty', '90' => 'ninety');
   $TAXdigits = array('', 'hundred', 'thousand', 'lakh', 'crore');
   while ($TAXi < $TAXdigits_1) {
     $TAXdivider = ($TAXi == 2) ? 10 : 100;
     $TAXnumber = floor($TAXno % $TAXdivider);
     $TAXno = floor($TAXno / $TAXdivider);
     $TAXi += ($TAXdivider == 10) ? 1 : 2;
     if ($TAXnumber) {
        $TAXplural = (($TAXcounter = count($TAXstr)) && $TAXnumber > 9) ? 's' : null;
        $TAXhundred = ($TAXcounter == 1 && $TAXstr[0]) ? ' and ' : null;
        $TAXstr [] = ($TAXnumber < 21) ? $TAXwords[$TAXnumber] .
            " " . $TAXdigits[$TAXcounter] . $TAXplural . " " . $TAXhundred
            :
            $TAXwords[floor($TAXnumber / 10) * 10]
            . " " . $TAXwords[$TAXnumber % 10] . " "
            . $TAXdigits[$TAXcounter] . $TAXplural . " " . $TAXhundred;
     } else $TAXstr[] = null;
  }
  
  $TAXstr = array_reverse($TAXstr);
  $TAXresult = implode('', $TAXstr);
  /*$TAXpoints = ($TAXpoint) ?
    "." . $TAXwords[$TAXpoint / 10] . " " . 
          $TAXwords[$TAXpoint = $TAXpoint % 10] : '';*/
		  //$TAXresult . "Rupees  " . $TAXpoints . " Paise";
  //echo $TAXresult;
 ?>  
 
 
 
 <table width="100%">
 <tr>
 <td width="50%">
 <?php if($totalgstamount>0){?>
<div>&nbsp;Tax Amount (in words): <b><?=$Currency_Name;?> <?=ucwords($TAXresult); ?> Only</b></div>
<?php }else{?>
<div>&nbsp;Tax Amount (in words): <b>Nil</b></div>
<?php }?>

<br/>
<div style="width:99%;margin:0 auto;"><u>Declaration:</u><br/>We declare that this invoice shows the actual price of the goods described and that all particulars are true and correct.</div>
</td>
 <td>
 <table align="right">
 <tr>
 <td>A/c Name</td>
 <td>&nbsp;:&nbsp;<?=htmlspecialchars((string)($result_Godown['acname']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
 </tr>
 <tr>
 <td>A/c Number</td>
 <td>&nbsp;:&nbsp;<?=htmlspecialchars((string)($result_Godown['acnumber']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
 </tr>
 <tr>
 <td>Bank Name</td>
 <td>&nbsp;:&nbsp;<?=htmlspecialchars((string)($result_Godown['bankname']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
 </tr>
 <tr>
 <td>Branch Name</td>
 <td>&nbsp;:&nbsp;<?=htmlspecialchars((string)($result_Godown['branchname']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
 </tr>
 <tr>
 <td>IFS Code</td>
 <td>&nbsp;:&nbsp;<?=htmlspecialchars((string)($result_Godown['ifsc']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
 </tr>
 <tr>
 <td>UPI Number</td>
 <td>&nbsp;:&nbsp;<?=htmlspecialchars((string)($result_Godown['upinumber']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
 </tr>
 </table>
 </td>
 </tr>
 </table>


<table width="100%" id="sealsign">
<tr>
<td width="50%" align="left">Customer's Seal and Signature</td>
<td align="right">for <b><?=htmlspecialchars((string)($result_Godown['gname']), ENT_QUOTES, 'ISO-8859-1', false);?></b></td>
</tr>
<tr>
<td>&nbsp;</td>
<td>&nbsp;</td>
</tr>
<tr>
<td></td>
<td align="right">Authorised Signatory</td>
</tr>
</table>
<div style="clear:both;"></div>
</div>
<div align="center">This is a Computer Generated Invoice</div>
			
			
		</div><!----------------PRINT DIV END-------------->
				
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
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
</body>

</html>
<?php require_once __DIR__ . '/../shared/db-helpers.php'; include("checksession.php"); require_once("include/GodownAccess.php"); 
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
date_default_timezone_set("Asia/Kolkata"); 
error_reporting(0);
include("config.php");

$get_action=$_REQUEST['action'];
$_SESSION['ACTIONEDIT']=$get_action;

$getinvuser=$_REQUEST['invuser'];
//invuser = super_stockiest
//invuser = stockiest
//invuser = distributor
//invuser = shop
//invuser = outlet

if($getinvuser=="candf")
{
	$displaytitle="Invoice - C&F";
	$lablenamedisplay="C&F Name";
	$tablename="c_and_f";
	$invidprefix="CMPCF";
	}
	
else if($getinvuser=="super_stockiest")
{
	$displaytitle="Invoice - Super Stockist";
	$lablenamedisplay="Super Stockist Name";
	$tablename="super_stockiest";
	$invidprefix="CMPSS";
	}
else if($getinvuser=="stockiest")
{
	$displaytitle="Invoice - Stockist";
	$lablenamedisplay="Stockist Name";
	$tablename="stockiest";
	$invidprefix="CMPST";
	}
else if($getinvuser=="super_distributor")
{
	$displaytitle="Invoice - Super Distributor";
	$lablenamedisplay="Super Distributor Name";
	$tablename="super_distributor";
	$invidprefix="CMPSD";
	}
	else if($getinvuser=="distributor")
{
	$displaytitle="Invoice - Distributor";
	$lablenamedisplay="Distributor Name";
	$tablename="distributor";
	$invidprefix="CMPDST";
	}
	
	else if($getinvuser=="outlet")
{
	$displaytitle="Invoice - Outlet";
	$lablenamedisplay="Outlet Name";
	$tablename="outlet";
	$invidprefix="CMPOT";
	}
else
{
	//$displaytitle="Invoice - Shop";
	//$lablenamedisplay="Shop Name";
	//$tablename="shop";
	//$invidprefix="CMPSHP";
	}

//1.user-invoice-action.php
//2.user-invoice-action2.php
//3.user-del-inv-product.php
//4.invoice-submit.php


$godown_id = $_REQUEST['gid'] ?? '';

// If editing invoice and gid is empty, fetch from invoice
if (isset($_REQUEST['InvoiceID']) && empty($godown_id)) {
    $Invoice_ID_temp = base64_decode($_REQUEST['InvoiceID']);
    $stmt_godown = $db_conn->prepare("SELECT from_user_id FROM user_invoice WHERE inv_id = ?");
    $stmt_godown->bind_param("s", $Invoice_ID_temp);
    $stmt_godown->execute();
    $invoice_godown = $stmt_godown->get_result()->fetch_assoc();
    $stmt_godown->close();
    
    if ($invoice_godown) {
        $godown_id = $invoice_godown['from_user_id'];
        error_log("AUTO-DETECTED godown_id from invoice: $godown_id");
    }
}

// Now fetch godown details
if (!empty($godown_id)) {
    $select_Godowndetails = "SELECT * FROM company_godown WHERE id = ?";
    $stmt_godown_details = $db_conn->prepare($select_Godowndetails);
    $stmt_godown_details->bind_param("s", $godown_id);
    $stmt_godown_details->execute();
    $result_Godown = $stmt_godown_details->get_result()->fetch_assoc();
    $stmt_godown_details->close();
} else {
    $result_Godown = null;
}

// Load advance payment helper early — needed in both edit and new mode
require_once("advance-payment-functions.php");
$is_advance_mandatory = isAdvancePaymentMandatory($getinvuser);

// ============================================================================
// 2026-12-28: modern single-page cart UI for Superstockist ONLY.
// User-requested: keep this file's existing UI/backend for the other 5
// user types (candf, stockiest, super_distributor, distributor, outlet)
// completely untouched — this branch exits before any of that code runs.
// Backend mechanism (draft header on first item via user-invoice-action.php,
// stock-deduct + status->submitted via user-invoice-submit.php) is reused
// exactly as-is; only the page the Super Stockist admin sees is new.
// ============================================================================
if ($getinvuser === 'super_stockiest') {
    $ss_edit_mode = false;
    $ss_header = null;
    $ss_items = [];
    $ss_invoice_id = null;

    if (!empty($_REQUEST['InvoiceID'])) {
        $ss_invoice_id = base64_decode($_REQUEST['InvoiceID']);
        $stmt_ss_hdr = $db_conn->prepare("SELECT * FROM user_invoice WHERE inv_id = ?");
        $stmt_ss_hdr->bind_param("s", $ss_invoice_id);
        $stmt_ss_hdr->execute();
        $ss_header = $stmt_ss_hdr->get_result()->fetch_assoc();
        $stmt_ss_hdr->close();

        if ($ss_header) {
            $ss_edit_mode = true;
            $stmt_ss_items = $db_conn->prepare("
                SELECT ui.*, p.productName
                FROM user_invoice_items ui
                JOIN products p ON p.id = ui.pr_id
                WHERE ui.inv_id = ?
                ORDER BY ui.id ASC
            ");
            $stmt_ss_items->bind_param("s", $ss_invoice_id);
            $stmt_ss_items->execute();
            $ss_items = $stmt_ss_items->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt_ss_items->close();
        }
    }

    $ss_godown_result = $db_conn->query("SELECT * FROM company_godown WHERE " . godown_finance_filter_sql($db_conn) . " ORDER BY id ASC");
    $ss_godowns = $ss_godown_result ? $ss_godown_result->fetch_all(MYSQLI_ASSOC) : [];

    $ss_warehouse_result = $db_conn->query("SELECT id, code, name FROM warehouses WHERE is_active = 1 ORDER BY code ASC");
    $ss_warehouses = $ss_warehouse_result ? $ss_warehouse_result->fetch_all(MYSQLI_ASSOC) : [];

    $ss_list_stmt = $db_conn->prepare("SELECT temp_id, name, mobile_number FROM super_stockiest WHERE onboard_userTYPE = ? AND account_status = 'active' ORDER BY name ASC");
    $ss_list_stmt->bind_param("s", $onboard_userTYPE);
    $ss_list_stmt->execute();
    $ss_superstockists = $ss_list_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $ss_list_stmt->close();

    $ss_product_result = $db_conn->query("SELECT id, productName FROM products WHERE (temp_id NOT LIKE 'NKS-%' OR temp_id IS NULL) ORDER BY id ASC");
    $ss_products = $ss_product_result ? $ss_product_result->fetch_all(MYSQLI_ASSOC) : [];

    // Same inv_id scheme as this file's own legacy GeraHash()/CMPSS prefix.
    function ssGeraHash(int $qtd): string {
        $chars = '123456789';
        $max = strlen($chars) - 1;
        $hash = '';
        for ($x = 1; $x <= $qtd; $x++) {
            $hash .= substr($chars, random_int(0, $max), 1);
        }
        return $hash;
    }

    if ($ss_edit_mode) {
        $ss_inv_id = $ss_header['inv_id'];
        $ss_inv_number_val = $ss_header['inv_number'];
        $ss_inv_date_val = $ss_header['date'];
        $ss_godown_val = $ss_header['from_user_id'];
        $ss_warehouse_val = $ss_header['warehouse_id'];
        $ss_customer_val = $ss_header['to_user_id'];
        $ss_courier_val = $ss_header['courier_charges'];
    } else {
        $ss_inv_id = ssGeraHash(10) . "CMPSS" . date("dmy") . date("gis");
        $ss_inv_number_val = '';
        $ss_inv_date_val = date('Y-m-d');
        $ss_godown_val = $godown_id ?: '';
        $ss_warehouse_val = '';
        $ss_customer_val = '';
        $ss_courier_val = 0;
    }
    $ss_randum_number = ssGeraHash(3);
    $ss_username = (string)($_SESSION['LOGIN_USER'] ?? '');
    $ss_usertype = (string)($Result_Log_users_Dtails134['usertype'] ?? '');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Add Superstockist Invoice : <?php echo htmlspecialchars($business_name); ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link href="../../assets/plugins/select2/css/select2.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .page-title-modern { background: white; border: 2px solid #e5e7eb; border-radius: 12px; padding: 20px 25px; margin-bottom: 25px; display: flex; align-items: center; justify-content: space-between; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }
        .page-title-modern h1 { color: #1e293b; font-size: 22px; font-weight: 700; margin: 0; display: flex; align-items: center; gap: 12px; }
        .page-title-modern h1 i { color: #2563eb; font-size: 26px; }
        .page-title-modern .menu-link { background: #2563eb; color: white; width: 40px; height: 40px; border-radius: 8px; display: flex; align-items: center; justify-content: center; text-decoration: none; font-size: 20px; }
        .form-section { background: white; border: 2px solid #e5e7eb; border-radius: 14px; padding: 28px 32px; margin-bottom: 20px; box-shadow: 0 1px 4px rgba(0,0,0,0.06); }
        .section-header { color: #475569; font-size: 13px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.6px; margin-bottom: 22px; display: flex; align-items: center; gap: 10px; padding-bottom: 14px; border-bottom: 2px solid #f1f5f9; }
        .section-header i { color: #2563eb; font-size: 19px; }
        .form-label { font-weight: 600; color: #374151; margin-bottom: 8px; font-size: 13.5px; display: block; }
        .form-label .required { color: #ef4444; margin-left: 3px; }
        .form-control, .form-select { border: 2px solid #e5e7eb; border-radius: 9px; padding: 10px 14px; font-size: 14px; font-family: 'Poppins', sans-serif; }
        .form-control:focus, .form-select:focus { border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37,99,235,0.1); outline: none; }
        .form-control[disabled] { background: #f8fafc; color: #94a3b8; }
        .balance-panel { display: flex; align-items: center; gap: 12px; background: #f0fdf4; border: 2px solid #bbf7d0; border-radius: 10px; padding: 12px 16px; margin-top: 16px; }
        .balance-panel.danger { background: #fef2f2; border-color: #fecaca; }
        .balance-panel.loading { background: #f8fafc; border-color: #e2e8f0; }
        .balance-panel-amount { font-size: 19px; font-weight: 700; color: #059669; }
        .balance-panel.danger .balance-panel-amount { color: #dc2626; }
        .balance-panel-note { font-size: 12.5px; color: #64748b; }
        .product-add-grid { display: grid; grid-template-columns: 2fr .8fr .9fr .8fr auto; gap: 14px; align-items: end; }
        .ss-product-add-grid { grid-template-columns: 1.8fr .7fr .7fr .9fr .7fr .8fr auto; }
        @media (max-width: 900px) { .product-add-grid { grid-template-columns: 1fr 1fr; } }
        .avail-chip { display: inline-block; padding: 2px 10px; border-radius: 20px; font-size: 12px; font-weight: 600; background: #d1fae5; color: #065f46; }
        .avail-chip.none { background: #f1f5f9; color: #94a3b8; }
        .qty-over-avail { color: #b45309; font-weight: 600; }
        .btn-add-cart { background: #2563eb; color: #fff; border: none; border-radius: 9px; padding: 10px 18px; font-weight: 600; font-size: 14px; cursor: pointer; white-space: nowrap; }
        .btn-add-cart:hover { background: #1d4ed8; }
        .cart-table { width: 100%; border-collapse: collapse; margin-top: 18px; }
        .cart-table th { text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .4px; color: #64748b; border-bottom: 2px solid #e5e7eb; padding: 8px 10px; }
        .cart-table td { padding: 10px; border-bottom: 1px solid #f1f5f9; font-size: 14px; }
        .cart-table .num { text-align: right; }
        .cart-empty { text-align: center; color: #94a3b8; padding: 22px 0; }
        .row-remove { color: #ef4444; cursor: pointer; background: none; border: none; font-size: 13px; font-weight: 600; }
        .summary-card { background: #f8fafc; border: 2px solid #e2e8f0; border-radius: 12px; padding: 22px; margin-top: 10px; }
        .summary-row { display: flex; justify-content: space-between; padding: 7px 0; font-size: 14px; }
        .summary-row.total { border-top: 2px solid #e2e8f0; margin-top: 6px; padding-top: 12px; font-size: 19px; font-weight: 700; color: #059669; }
        .btn-create { background: #10b981; color: #fff; border: none; border-radius: 10px; padding: 14px 30px; font-weight: 700; font-size: 15px; cursor: pointer; margin-top: 16px; }
        .btn-create:hover { background: #059669; }
        .btn-create:disabled { background: #cbd5e1; cursor: not-allowed; }
        .draft-banner { background: #fffbeb; border: 2px solid #fde68a; border-radius: 10px; padding: 12px 16px; margin-bottom: 18px; font-size: 13.5px; color: #92400e; }
        #createStatus { margin-top: 14px; font-size: 13.5px; }
        #createStatus .err { color: #dc2626; font-weight: 600; }
        #createStatus .ok { color: #059669; font-weight: 600; }
        .select2-container { width: 100% !important; }
    </style>
</head>
<body>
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

                    <div class="page-title-modern">
                        <h1><i class="material-icons">receipt_long</i> <?php echo $ss_edit_mode ? 'Continue Draft Invoice' : 'Add Superstockist Invoice'; ?></h1>
                        <a href="user-manage-invoice?invuser=super_stockiest" class="menu-link" title="Manage Invoices"><i class="material-icons">list_alt</i></a>
                    </div>

                    <?php if (!empty($_GET['drafted'])): ?>
                    <div class="draft-banner" style="background:#e8f5e9;border-color:#66bb6a;">
                        <i class="material-icons" style="vertical-align:middle;font-size:18px;color:#2e7d32;">check_circle</i>
                        Draft saved. Nothing has been deducted yet — go to <a href="user-manage-invoice.php?invuser=super_stockiest">Manage Invoice</a> and click Confirm when ready to finalize.
                    </div>
                    <?php endif; ?>
                    <?php if ($ss_edit_mode): ?>
                    <div class="draft-banner">
                        <i class="material-icons" style="vertical-align:middle;font-size:18px;">info</i>
                        This draft already has <?php echo count($ss_items); ?> item(s) saved. Company Profile, Warehouse and Super Stockist are locked to match the saved items — add more products below, then Save as Draft. Confirm the invoice (deduct stock &amp; balance) from the Manage Invoice list when ready.
                    </div>
                    <?php endif; ?>

                    <input type="hidden" id="f_inv_id" value="<?php echo htmlspecialchars($ss_inv_id); ?>">
                    <input type="hidden" id="f_randum_number" value="<?php echo htmlspecialchars($ss_randum_number); ?>">
                    <input type="hidden" id="f_username" value="<?php echo htmlspecialchars($ss_username); ?>">
                    <input type="hidden" id="f_usertype" value="<?php echo htmlspecialchars($ss_usertype); ?>">
                    <input type="hidden" id="f_edit_mode" value="<?php echo $ss_edit_mode ? '1' : '0'; ?>">

                    <div class="form-section">
                        <div class="section-header"><i class="material-icons">edit_document</i> Invoice Details</div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Invoice Number <span class="required">*</span></label>
                                <input type="text" id="inv_number" class="form-control" placeholder="Enter invoice number" value="<?php echo htmlspecialchars($ss_inv_number_val); ?>">
                                <div id="invNumberHint" class="field-hint"></div>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Invoice Date <span class="required">*</span></label>
                                <input type="date" id="inv_date" class="form-control" value="<?php echo htmlspecialchars($ss_inv_date_val); ?>" max="<?php echo date('Y-m-d'); ?>">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Company Profile <span class="required">*</span></label>
                                <select id="godownid" class="form-control" <?php echo $ss_edit_mode ? 'disabled' : ''; ?>>
                                    <option value="" hidden>Select Company Profile</option>
                                    <?php foreach ($ss_godowns as $g): ?>
                                        <option value="<?php echo (int)$g['id']; ?>" <?php echo ((string)$g['id'] === (string)$ss_godown_val) ? 'selected' : ''; ?>><?php echo htmlspecialchars($g['gname']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Warehouse (physical) <span class="required">*</span></label>
                                <select id="warehouse_id" class="form-control" <?php echo $ss_edit_mode ? 'disabled' : ''; ?>>
                                    <option value="" hidden>Select</option>
                                    <?php foreach ($ss_warehouses as $w): ?>
                                        <option value="<?php echo (int)$w['id']; ?>" <?php echo ((string)$w['id'] === (string)$ss_warehouse_val) ? 'selected' : ''; ?>><?php echo htmlspecialchars($w['code'] . ($w['name'] ? ' - ' . $w['name'] : '')); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Super Stockist <span class="required">*</span></label>
                                <select id="customer_id" class="form-control ss-select" <?php echo $ss_edit_mode ? 'disabled' : ''; ?>>
                                    <option value="" hidden>Select Super Stockist</option>
                                    <?php foreach ($ss_superstockists as $s): ?>
                                        <option value="<?php echo htmlspecialchars($s['temp_id']); ?>" <?php echo ($s['temp_id'] === $ss_customer_val) ? 'selected' : ''; ?>><?php echo htmlspecialchars(strtoupper($s['name']) . ' — ' . $s['mobile_number']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div id="balanceContainer" style="display:none;"></div>
                            </div>
                        </div>
                    </div>

                    <div class="form-section">
                        <div class="section-header"><i class="material-icons">add_shopping_cart</i> Add Products</div>
                        <div class="product-add-grid ss-product-add-grid">
                            <div>
                                <label class="form-label">Product <span class="required">*</span></label>
                                <select id="pr_id" class="form-control product-select">
                                    <option value="" hidden>— Select Product —</option>
                                    <?php foreach ($ss_products as $p): ?>
                                        <option value="<?php echo (int)$p['id']; ?>"><?php echo htmlspecialchars($p['productName']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label class="form-label">Available</label>
                                <input type="text" id="availQty" class="form-control" readonly placeholder="—">
                            </div>
                            <div>
                                <label class="form-label">Qty <span class="required">*</span></label>
                                <input type="number" min="0" step="any" id="qty" class="form-control" placeholder="0">
                            </div>
                            <div>
                                <label class="form-label">Rate (₹) <span class="required">*</span></label>
                                <input type="number" min="0" step="any" id="amount" class="form-control" placeholder="0.00">
                            </div>
                            <div>
                                <label class="form-label">Disc (%)</label>
                                <input type="number" min="0" step="any" id="discount_percentage" class="form-control" placeholder="0" value="0">
                            </div>
                            <div>
                                <label class="form-label">Disc (₹)</label>
                                <input type="number" min="0" step="any" id="discount_amount" class="form-control" placeholder="0.00" value="0">
                            </div>
                            <div>
                                <button type="button" class="btn-add-cart" id="addToCartBtn"><i class="material-icons" style="font-size:16px;vertical-align:middle;">add</i> Add</button>
                            </div>
                        </div>
                        <div id="addError" style="margin-top:10px;display:none;color:#dc2626;font-size:13px;"></div>

                        <table class="cart-table">
                            <thead>
                                <tr><th>#</th><th>Product</th><th class="num">Available</th><th class="num">Qty</th><th class="num">Rate (₹)</th><th class="num">Disc (%)</th><th class="num">Disc (₹)</th><th class="num">Amount (₹)</th><th></th></tr>
                            </thead>
                            <tbody id="cartBody"></tbody>
                        </table>
                        <div id="cartEmpty" class="cart-empty">No items added yet.</div>

                        <div class="summary-card">
                            <div class="summary-row"><span>Total Items</span><span id="sumItems">0</span></div>
                            <div class="summary-row"><span>Total Quantity</span><span id="sumQty">0</span></div>
                            <div class="summary-row"><span>Subtotal</span><span id="sumSubtotal">₹0.00</span></div>
                            <div class="summary-row"><span>Item Discount</span><span id="sumDiscount">₹0.00</span></div>
                            <div class="summary-row">
                                <span style="display:flex;flex-direction:column;gap:3px;">
                                    <span style="display:flex;align-items:center;gap:6px;"><i class="material-icons" style="font-size:17px;color:#64748b;">local_shipping</i> Courier Charges (₹)</span>
                                    <span style="font-size:11px;color:#94a3b8;font-weight:400;">Collected separately via receipt</span>
                                </span>
                                <span><input type="number" min="0" step="any" id="courier_charges" class="form-control" style="width:140px;display:inline-block;" value="<?php echo htmlspecialchars((string)$ss_courier_val); ?>"></span>
                            </div>
                            <div class="summary-row total"><span>Grand Total</span><span id="sumTotal">₹0.00</span></div>
                            <div class="summary-row" id="balanceRow" style="display:none;">
                                <span style="color:#0369a1;"><i class="material-icons" style="font-size:15px;vertical-align:middle;margin-right:3px;">account_balance_wallet</i> Advance Balance</span>
                                <span id="sumBalance" style="color:#0369a1;">—</span>
                            </div>
                            <div class="summary-row" id="balanceAfterRow" style="display:none;border-top:2px dashed #e2e8f0;margin-top:6px;padding-top:10px;">
                                <span>Balance After Invoice</span>
                                <span id="sumBalanceAfter">—</span>
                            </div>
                        </div>

                        <button type="button" class="btn-create" id="createInvoiceBtn" disabled>
                            <i class="material-icons" style="vertical-align:middle;">save</i> Save as Draft
                        </button>
                        <div id="createStatus"></div>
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
<script src="../../assets/js/main.min.js"></script>
<script src="../../assets/js/custom.js"></script>
<script src="../../assets/plugins/select2/js/select2.full.min.js"></script>
<script>
$('.ss-select, .product-select').select2({ placeholder: 'Search...', allowClear: true, width: '100%' });

// Items already saved in a previous session for this draft (edit mode) —
// shown in the cart as read-only rows (already committed server-side,
// can't be removed from here — use Manage Invoice to delete a saved item).
var savedItems = <?php echo json_encode(array_map(function ($it) {
    return [
        'productName' => $it['productName'],
        'qty' => (float)$it['qty'],
        'amount' => (float)$it['amount'],
        'discount_percentage' => (float)$it['discount_percentage'],
        'discount_amount' => (float)($it['discount_amount'] ?? 0),
        'subtotal' => (float)$it['subtotal'],
    ];
}, $ss_items)); ?>;
var savedSubtotal = savedItems.reduce(function (s, r) { return s + r.subtotal; }, 0);

var cart = [];
var INV_ID = document.getElementById('f_inv_id').value;
var RANDUM_NUMBER = document.getElementById('f_randum_number').value;
var USERNAME = document.getElementById('f_username').value;
var USERTYPE = document.getElementById('f_usertype').value;
var EDIT_MODE = document.getElementById('f_edit_mode').value === '1';

// ── Auto-suggest next invoice number (same endpoint/logic the legacy page
// uses — napkin/diaper prefix decided by whichever product is picked first;
// re-suggested whenever the product changes, but only while the field still
// holds an auto-suggested value or is empty — stops the moment the user
// types their own number). Skipped entirely in edit mode: a saved draft
// already has its real invoice number. ──
var invNumberAutoFilled = !EDIT_MODE;
document.getElementById('inv_number').addEventListener('input', function () {
    invNumberAutoFilled = false;
    var v = this.value.trim();
    var hint = document.getElementById('invNumberHint');
    if (!v) { hint.innerHTML = ''; return; }
    fetch('loadInvoiceNumberUSER.php?q=' + encodeURIComponent(v))
        .then(function (r) { return r.text(); })
        .then(function (html) { hint.innerHTML = html; })
        .catch(function () {});
});

function invNumberSuggest(productId) {
    var invField = document.getElementById('inv_number');
    if (EDIT_MODE || (invField.value.trim() !== '' && !invNumberAutoFilled)) { return; }
    var url = 'load_next_invoice_number.php?invuser=super_stockiest' + (productId ? '&pid=' + encodeURIComponent(productId) : '');
    fetch(url)
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data && data.number && (invField.value.trim() === '' || invNumberAutoFilled)) {
                invField.value = data.number;
                invNumberAutoFilled = true;
                var v = data.number;
                fetch('loadInvoiceNumberUSER.php?q=' + encodeURIComponent(v))
                    .then(function (r) { return r.text(); })
                    .then(function (html) { document.getElementById('invNumberHint').innerHTML = html; })
                    .catch(function () {});
            }
        })
        .catch(function () {});
}
invNumberSuggest();

// ── Product list: Available qty + Superstockist rate, for the Company
// Profile + Warehouse currently picked (get-ss-invoice-products.php).
// Re-fetched whenever either changes; zero-stock products stay in the list
// (a draft is demand-first — see that endpoint's own comment) with
// Available: 0, never filtered out or capped against. ──
var ssProductList = [];
function reloadSsProductList() {
    var godownId = document.getElementById('godownid').value;
    var warehouseId = document.getElementById('warehouse_id').value;
    var $sel = $('#pr_id');
    var keepValue = $sel.val();
    if (!godownId) { return; }
    var url = 'get-ss-invoice-products.php?godown_id=' + encodeURIComponent(godownId) +
        (warehouseId ? '&warehouse_id=' + encodeURIComponent(warehouseId) : '');
    fetch(url)
        .then(function (r) { return r.json(); })
        .then(function (data) {
            ssProductList = data || [];
            var opts = '<option value="" hidden>— Select Product —</option>';
            ssProductList.forEach(function (p) {
                opts += '<option value="' + p.product_id + '" data-avail="' + p.available_qty + '" data-rate="' + (p.rate || 0) + '">' + escSsHtml(p.productName) + '</option>';
            });
            $sel.html(opts);
            if (keepValue && ssProductList.some(function (p) { return String(p.product_id) === String(keepValue); })) {
                $sel.val(keepValue);
            }
            $sel.trigger('change');
        })
        .catch(function () {});
}
function escSsHtml(str) { return $('<div>').text(str == null ? '' : str).html(); }
$('#godownid, #warehouse_id').on('change', reloadSsProductList);
if (document.getElementById('godownid').value) { reloadSsProductList(); }

// ── Auto-fill Available + Rate when a product is picked, from the already-loaded list above. ──
$('#pr_id').on('change', function () {
    var pid = this.value;
    document.getElementById('availQty').value = '';
    document.getElementById('amount').value = '';
    if (!pid) { return; }
    invNumberSuggest(pid);
    var match = ssProductList.find(function (p) { return String(p.product_id) === String(pid); });
    if (match) {
        document.getElementById('availQty').value = match.available_qty;
        document.getElementById('amount').value = Number(match.rate || 0).toFixed(2);
    }
});

// ── Disc(%) <-> Disc(₹) two-way sync, same convention as add-tp-invoice.php ──
function ssGross() {
    return (parseFloat(document.getElementById('qty').value) || 0) * (parseFloat(document.getElementById('amount').value) || 0);
}
$('#discount_percentage').on('input', function () {
    document.getElementById('discount_amount').value = (ssGross() * (parseFloat(this.value) || 0) / 100).toFixed(2);
});
$('#discount_amount').on('input', function () {
    var gross = ssGross();
    document.getElementById('discount_percentage').value = gross > 0 ? ((parseFloat(this.value) || 0) / gross * 100).toFixed(2) : '';
});
$('#qty, #amount').on('input', function () {
    // Keep Disc(₹) in step with the line's own gross as Qty/Rate change,
    // driven off whichever discount field the user actually typed last —
    // Disc(%) is the more stable anchor (a rupee amount means nothing once
    // qty/rate change under it).
    document.getElementById('discount_percentage').dispatchEvent(new Event('input'));
});

// ── Advance balance panel (SS requires advance payment — reuses get-advance-balance.php) ──
var currentBalance = null; // null = not loaded yet; also feeds the summary card's Advance Balance/Balance After Invoice rows
function refreshBalance() {
    var ssId = document.getElementById('customer_id').value;
    var godownId = document.getElementById('godownid').value;
    var $box = $('#balanceContainer');
    currentBalance = null;
    if (!ssId) { $box.hide(); recalcSummary(); return; }
    $box.show().html('<div class="balance-panel loading"><div>Checking advance balance…</div></div>');
    if (!godownId) {
        $box.html('<div class="balance-panel"><div class="balance-panel-note">Pick a Company Profile to check advance balance.</div></div>');
        recalcSummary();
        return;
    }
    var body = new URLSearchParams();
    body.append('customer_id', ssId);
    body.append('customer_type', 'super_stockiest');
    body.append('to_user_id', godownId);
    fetch('get-advance-balance.php', { method: 'POST', body: body })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data.can_proceed) {
                currentBalance = Number(data.balance) || 0;
                $box.html('<div class="balance-panel"><div><div class="balance-panel-amount">₹' +
                    currentBalance.toLocaleString('en-IN', { minimumFractionDigits: 2 }) +
                    '</div><div class="balance-panel-note">Available advance balance</div></div></div>');
            } else {
                currentBalance = 0;
                $box.html('<div class="balance-panel danger"><div><div class="balance-panel-amount">₹0.00</div>' +
                    '<div class="balance-panel-note">' + (data.message || 'No advance balance available.') + '</div></div></div>');
            }
            recalcSummary();
        })
        .catch(function () { $box.hide(); recalcSummary(); });
}
$('#customer_id').on('change', refreshBalance);
$('#godownid').on('change', refreshBalance);
if (EDIT_MODE) { refreshBalance(); }

// ── Cart ──
function fmt(n) { return '₹' + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

function availChip(avail) {
    if (avail === null || avail === undefined || avail === '') { return '—'; }
    return '<span class="avail-chip' + (Number(avail) > 0 ? '' : ' none') + '">' + avail + '</span>';
}
function renderCart() {
    var $body = $('#cartBody').empty();
    var rowNum = 0;
    if (cart.length === 0 && savedItems.length === 0) {
        $('#cartEmpty').show();
    } else {
        $('#cartEmpty').hide();
        savedItems.forEach(function (row) {
            rowNum++;
            $body.append(
                '<tr style="opacity:.65;"><td>' + rowNum + '</td>' +
                '<td>' + row.productName + ' <span style="font-size:11px;color:#64748b;">(saved)</span></td>' +
                '<td class="num">—</td>' +
                '<td class="num">' + row.qty + '</td>' +
                '<td class="num">' + fmt(row.amount) + '</td>' +
                '<td class="num">' + row.discount_percentage + '%</td>' +
                '<td class="num">' + fmt(row.discount_amount) + '</td>' +
                '<td class="num">' + fmt(row.subtotal) + '</td>' +
                '<td></td></tr>'
            );
        });
        cart.forEach(function (row, idx) {
            rowNum++;
            var qtyCell = row.qty + (Number(row.qty) > Number(row.avail) ? ' <span class="qty-over-avail" title="Exceeds current stock — Auto Transfer can bring more in before you Confirm">⚠</span>' : '');
            $body.append(
                '<tr><td>' + rowNum + '</td>' +
                '<td>' + row.productName + '</td>' +
                '<td class="num">' + availChip(row.avail) + '</td>' +
                '<td class="num">' + qtyCell + '</td>' +
                '<td class="num">' + fmt(row.amount) + '</td>' +
                '<td class="num">' + row.discount_percentage + '%</td>' +
                '<td class="num">' + fmt(row.discount_amount) + '</td>' +
                '<td class="num">' + fmt(row.subtotal) + '</td>' +
                '<td><button type="button" class="row-remove" data-idx="' + idx + '">Remove</button></td></tr>'
            );
        });
    }
    recalcSummary();
}
$('#cartBody').on('click', '.row-remove', function () {
    cart.splice($(this).data('idx'), 1);
    renderCart();
});

function recalcSummary() {
    var allRows = savedItems.concat(cart);
    var itemCount = allRows.length;
    var totalQty = allRows.reduce(function (s, r) { return s + (Number(r.qty) || 0); }, 0);
    var subtotal = savedSubtotal + cart.reduce(function (s, r) { return s + r.subtotal; }, 0);
    var discount = allRows.reduce(function (s, r) { return s + (Number(r.discount_amount) || 0); }, 0);
    var courier = parseFloat(document.getElementById('courier_charges').value) || 0;
    var grandTotal = subtotal + courier;

    document.getElementById('sumItems').textContent = itemCount;
    document.getElementById('sumQty').textContent = totalQty;
    document.getElementById('sumSubtotal').textContent = fmt(subtotal);
    document.getElementById('sumDiscount').textContent = fmt(discount);
    document.getElementById('sumTotal').textContent = fmt(grandTotal);

    if (currentBalance === null) {
        $('#balanceRow, #balanceAfterRow').hide();
    } else {
        $('#balanceRow, #balanceAfterRow').show();
        document.getElementById('sumBalance').textContent = fmt(currentBalance);
        var after = currentBalance - grandTotal;
        var $after = $('#sumBalanceAfter').text(fmt(after));
        $after.css('color', after < 0 ? '#dc2626' : '#059669');
    }

    document.getElementById('createInvoiceBtn').disabled = (cart.length === 0 && savedItems.length === 0);
}
document.getElementById('courier_charges').addEventListener('input', recalcSummary);
renderCart();

function showSsAddError(msg) { $('#addError').show().text(msg); }
function hideSsAddError() { $('#addError').hide(); }

document.getElementById('addToCartBtn').addEventListener('click', function () {
    hideSsAddError();
    var prSelect = document.getElementById('pr_id');
    var prId = prSelect.value;
    var productName = prSelect.options[prSelect.selectedIndex] ? prSelect.options[prSelect.selectedIndex].text : '';
    var avail = document.getElementById('availQty').value === '' ? null : (parseFloat(document.getElementById('availQty').value) || 0);
    var qty = parseFloat(document.getElementById('qty').value) || 0;
    var amount = parseFloat(document.getElementById('amount').value) || 0;
    var discPct = parseFloat(document.getElementById('discount_percentage').value) || 0;
    var discAmt = parseFloat(document.getElementById('discount_amount').value) || 0;

    if (!prId) { showSsAddError('Please select a product.'); return; }
    if (qty <= 0) { showSsAddError('Quantity must be at least 1.'); return; }
    if (amount < 0) { showSsAddError('Please enter a valid rate.'); return; }
    // Qty is intentionally NOT capped against Available here — a draft
    // Superstockist invoice is demand-first (2026-12-29); exceeding current
    // stock is normal and expected (Auto Transfer brings more in before
    // Confirm). A soft ⚠ marker shows on the row instead of blocking it.
    if (discAmt > qty * amount) { showSsAddError('Discount cannot exceed the line amount.'); return; }
    if (cart.some(function (r) { return r.pr_id === prId; })) {
        showSsAddError('This product is already in the cart — remove it first to change the quantity.');
        return;
    }

    var totalAmount = parseFloat((amount * qty).toFixed(2));
    discAmt = parseFloat(discAmt.toFixed(2));
    var subtotal = parseFloat(Math.max(0, totalAmount - discAmt).toFixed(2));

    cart.push({
        pr_id: prId, productName: productName, avail: avail, qty: qty, amount: amount,
        discount_percentage: discPct, discount_amount: discAmt, subtotal: subtotal
    });
    renderCart();

    // Reset the add-product row for the next item.
    prSelect.value = '';
    $(prSelect).val('').trigger('change.select2');
    document.getElementById('availQty').value = '';
    document.getElementById('qty').value = '';
    document.getElementById('amount').value = '';
    document.getElementById('discount_percentage').value = '0';
    document.getElementById('discount_amount').value = '0';
});

// ── Create Invoice: sequential fetch() to the existing, unmodified backend ──
function setFormDisabled(disabled) {
    ['inv_number', 'inv_date', 'courier_charges'].forEach(function (id) {
        document.getElementById(id).disabled = disabled;
    });
    document.getElementById('addToCartBtn').disabled = disabled;
    document.getElementById('createInvoiceBtn').disabled = disabled;
}

document.getElementById('createInvoiceBtn').addEventListener('click', function () {
    var invNumber = document.getElementById('inv_number').value.trim();
    var godownId = document.getElementById('godownid').value;
    var warehouseId = document.getElementById('warehouse_id').value;
    var customerId = document.getElementById('customer_id').value;
    var invDate = document.getElementById('inv_date').value;

    if (!invNumber || !godownId || !warehouseId || !customerId || !invDate) {
        alert('Please fill Invoice Number, Company Profile, Warehouse, Super Stockist and Date before creating the invoice.');
        return;
    }
    if (cart.length === 0 && savedItems.length === 0) {
        alert('Add at least one product first.');
        return;
    }
    if (!confirm('Save this draft with ' + (cart.length + savedItems.length) + ' product(s)? Stock and balance are only deducted later, when you Confirm the invoice from Manage Invoice.')) {
        return;
    }

    setFormDisabled(true);
    var $status = $('#createStatus').html('Saving draft…');

    function addItem(row) {
        var body = new URLSearchParams();
        body.append('randum_number', RANDUM_NUMBER);
        body.append('inv_id', INV_ID);
        body.append('invuser', 'super_stockiest');
        body.append('username', USERNAME);
        body.append('usertype', USERTYPE);
        body.append('inv_number', invNumber);
        body.append('warehouse_id', warehouseId);
        body.append('godownid', godownId);
        body.append('customer_id', customerId);
        body.append('date', invDate);
        body.append('pr_id', row.pr_id);
        body.append('amount', row.amount);
        body.append('qty', row.qty);
        body.append('discount_percentage', row.discount_percentage);
        return fetch('user-invoice-action.php', { method: 'POST', body: body })
            .then(function (r) { return r.text(); })
            .then(function (text) {
                if (text.indexOf('AddedSuccess=1') !== -1) { return { ok: true }; }
                if (text.indexOf('InvalidStock=1') !== -1) { return { ok: false, reason: 'Insufficient stock for ' + row.productName }; }
                if (text.indexOf('ItemAlreadyExists=1') !== -1) { return { ok: false, reason: row.productName + ' was already added' }; }
                if (text.indexOf('not authorized to use this company profile') !== -1) { return { ok: false, reason: 'Not authorized to use this Company Profile' }; }
                return { ok: false, reason: 'Could not add ' + row.productName + ' (unexpected response)' };
            });
    }

    (async function () {
        for (var i = 0; i < cart.length; i++) {
            $status.html('Adding item ' + (i + 1) + ' of ' + cart.length + ': ' + cart[i].productName + '…');
            var result = await addItem(cart[i]);
            if (!result.ok) {
                // A header row only exists server-side once at least one item
                // has actually been committed this session (or already
                // existed from a prior one, via EDIT_MODE) — if THIS is the
                // very first item attempted and it fails, user-invoice-action.php
                // rolls back its own header insert too, so there is nothing
                // to "reload to continue" into; just let the user fix this
                // item (change qty/warehouse) and retry in place.
                var hasServerDraft = EDIT_MODE || i > 0;
                $status.html('<span class="err">Stopped: ' + result.reason + '.</span> ' +
                    (hasServerDraft
                        ? ((i > 0 ? (i + ' item(s) were already saved as a draft — ') : '') +
                           '<a href="user-invoice-add.php?InvoiceID=' + btoa(INV_ID) + '&invuser=super_stockiest&action=edit">reload to continue</a>.')
                        : ' Nothing has been saved yet — adjust the quantity or pick a different Warehouse/Company Profile for this product, then try again.'));
                setFormDisabled(false);
                return;
            }
        }

        $status.html('<span class="ok">Draft saved — opening Manage Invoice…</span>');
        window.location.href = 'user-manage-invoice.php?invuser=super_stockiest&DraftSaved=1';
    })();
});
</script>
</body>
</html>
<?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    
    <title><?php echo $displaytitle;?> : <?php echo $business_name;?></title>

    <!-- Styles -->
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@100;300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/plugins/highlight/styles/github-gist.css" rel="stylesheet">
	<link href="../../assets/plugins/select2/css/select2.min.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <link rel="icon" type="image/png" sizes="16x16" href="../../assets/images/neptune.png" />
	
	<?php include("validate-scripts.php"); ?>

<style type="text/css">
/* ============================================
   MODERN MINIMALISTIC BLUE THEME
   ============================================ */

/* Alert Messages */
.alert {
    border-radius: 10px;
    border: none;
    padding: 15px 20px;
    margin-bottom: 20px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.08);
}

.alert-success {
    background: #d1fae5;
    color: #065f46;
    border-left: 4px solid #10b981;
}

.alert-danger {
    background: #fee2e2;
    color: #991b1b;
    border-left: 4px solid #ef4444;
}

.alert-info {
    background: #dbeafe;
    color: #1e40af;
    border-left: 4px solid #3b82f6;
}

.alert-warning {
    background: #fef3c7;
    color: #92400e;
    border-left: 4px solid #f59e0b;
}

/* Page Title */
.page-title-modern {
    background: white;
    border: 2px solid #e5e7eb;
    border-radius: 12px;
    padding: 20px 25px;
    margin-bottom: 25px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    box-shadow: 0 1px 3px rgba(0,0,0,0.05);
}

.page-title-modern h1 {
    color: #1e293b;
    font-size: 24px;
    font-weight: 700;
    margin: 0;
    display: flex;
    align-items: center;
    gap: 12px;
}

.page-title-modern h1 i {
    color: #2563eb;
    font-size: 28px;
}

.page-title-modern .action-edit {
    color: #f59e0b;
    font-weight: 600;
    background: #fef3c7;
    padding: 4px 12px;
    border-radius: 6px;
    font-size: 14px;
}

.page-title-modern .menu-link {
    background: #2563eb;
    color: white;
    width: 40px;
    height: 40px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    font-size: 20px;
    transition: all 0.3s ease;
}

.page-title-modern .menu-link:hover {
    background: #1d4ed8;
    transform: translateY(-2px);
    box-shadow: 0 4px 12px rgba(37, 99, 235, 0.3);
}

/* Form Sections */
.form-section {
    background: white;
    border: 2px solid #e5e7eb;
    border-radius: 12px;
    padding: 25px;
    margin-bottom: 20px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.05);
}

.form-section:hover {
    border-color: #bfdbfe;
}

.section-header {
    color: #475569;
    font-size: 13px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    margin-bottom: 18px;
    display: flex;
    align-items: center;
    gap: 8px;
    padding-bottom: 12px;
    border-bottom: 2px solid #f1f5f9;
}

.section-header i {
    color: #2563eb;
    font-size: 18px;
}

/* Form Controls */
.form-label {
    font-weight: 500;
    color: #374151;
    margin-bottom: 8px;
    font-size: 14px;
    display: block;
}

.form-label .required {
    color: #ef4444;
    margin-left: 3px;
}

.form-control, .form-select {
    border: 2px solid #e5e7eb;
    border-radius: 8px;
    padding: 10px 14px;
    font-size: 14px;
    transition: all 0.3s ease;
}

.form-control:focus, .form-select:focus {
    border-color: #2563eb;
    box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
    background: white;
}

.form-control:hover, .form-select:hover {
    border-color: #bfdbfe;
}

/* Product Add Section */
.product-add-section {
    background: #f8fafc;
    border: 2px dashed #cbd5e1;
    border-radius: 12px;
    padding: 20px;
    margin-top: 20px;
}

.product-add-grid {
    display: grid;
    grid-template-columns: 2fr 1fr 1fr 1fr 1fr 1fr auto;
    gap: 12px;
    align-items: end;
}

.input-group-modern {
    display: flex;
    flex-direction: column;
}

.input-group-modern label {
    font-size: 12px;
    color: #64748b;
    font-weight: 500;
    margin-bottom: 6px;
}

.input-group-modern input,
.input-group-modern select {
    border: 2px solid #e5e7eb;
    border-radius: 8px;
    padding: 10px 12px;
    font-size: 14px;
}

.input-group-modern input:focus,
.input-group-modern select:focus {
    border-color: #2563eb;
    outline: none;
    box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
}

/* Buttons */
.btn-primary {
    background: #2563eb;
    border: none;
    padding: 10px 20px;
    border-radius: 8px;
    font-weight: 500;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    transition: all 0.3s ease;
    font-size: 14px;
}

.btn-primary:hover {
    background: #1d4ed8;
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(37, 99, 235, 0.3);
}

.btn-primary i {
    font-size: 18px;
}

.btn-add {
    background: #10b981;
    color: white;
    border: none;
    padding: 11px 20px;
    border-radius: 8px;
    font-weight: 500;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    transition: all 0.3s ease;
    cursor: pointer;
}

.btn-add:hover {
    background: #059669;
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3);
}

/* Table Styling */
.table-modern {
    background: white;
    border-radius: 12px;
    overflow: hidden;
    box-shadow: 0 1px 3px rgba(0,0,0,0.05);
}

.table-modern table {
    margin: 0;
}

.table-modern thead {
    background: #f8fafc;
}

.table-modern thead th {
    color: #475569;
    font-weight: 600;
    font-size: 13px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    padding: 15px;
    border-bottom: 2px solid #e5e7eb;
}

.table-modern tbody td {
    padding: 15px;
    vertical-align: middle;
    border-bottom: 1px solid #f1f5f9;
    color: #1e293b;
}

.table-modern tbody tr:hover {
    background: #f8fafc;
}

.badge-remove {
    background: #fee2e2;
    color: #991b1b;
    padding: 6px 12px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
    text-decoration: none;
    display: inline-block;
    transition: all 0.2s ease;
}

.badge-remove:hover {
    background: #fecaca;
    transform: scale(1.05);
}

#cnlable {
    background: #fef3c7;
    color: #92400e;
    padding: 6px 12px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
}

/* Invoice Summary */
.invoice-summary-card {
    background: white;
    border: 2px solid #e5e7eb;
    border-radius: 12px;
    padding: 25px;
    margin-top: 20px;
}

.invoice-info p {
    color: #64748b;
    font-size: 14px;
    margin-bottom: 12px;
    display: flex;
    justify-content: space-between;
}

.invoice-info p span {
    color: #1e293b;
    font-weight: 600;
}

.invoice-info .bold {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 15px;
    color: #1e293b;
    font-weight: 500;
    font-size: 14px;
}

.invoice-info .bold span {
    flex: 1;
    max-width: 200px;
}

.invoice-info-actions {
    margin-top: 25px;
    padding-top: 20px;
    border-top: 2px solid #f1f5f9;
}

#linkcaption {
    color: #2563eb;
    text-decoration: none;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    gap: 4px;
}

#linkcaption:hover {
    color: #1d4ed8;
    text-decoration: underline;
}

/* Badges */
.badge-success {
    background: #d1fae5;
    color: #065f46;
    padding: 8px 16px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
}

/* Modal Styling */
.modal-content {
    border-radius: 12px;
    border: none;
    box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1);
}

.modal-header {
    background: #f8fafc;
    border-bottom: 2px solid #e5e7eb;
    border-radius: 12px 12px 0 0;
    padding: 20px 25px;
}

.modal-title {
    color: #1e293b;
    font-weight: 700;
    font-size: 18px;
}

.modal-body {
    padding: 25px;
}

/* Validation Messages */
#txtHintInvoice, #opstock, #txtHintstock {
    margin-top: 10px;
}

#error {
    display: block;
    margin-top: 6px;
    font-size: 12px;
}

/* Responsive Design */
@media (max-width: 1200px) {
    .product-add-grid {
        grid-template-columns: 1fr 1fr;
    }
    
    .product-add-grid .input-group-modern:first-child {
        grid-column: 1 / -1;
    }
}

@media (max-width: 768px) {
    .page-title-modern {
        flex-direction: column;
        align-items: flex-start;
        gap: 15px;
    }
    
    .product-add-grid {
        grid-template-columns: 1fr;
    }
    
    .invoice-summary-card {
        padding: 15px;
    }
    
    .invoice-info .bold {
        flex-direction: column;
        align-items: flex-start;
        gap: 8px;
    }
    
    .invoice-info .bold span {
        max-width: 100%;
        width: 100%;
    }
}

/* Select2 Customization */
.select2-container--default .select2-selection--single {
    border: 2px solid #e5e7eb;
    border-radius: 8px;
    height: 44px;
    padding: 6px 12px;
}

.select2-container--default .select2-selection--single:focus {
    border-color: #2563eb;
}

.select2-container--default .select2-selection--single .select2-selection__rendered {
    line-height: 30px;
    color: #1e293b;
}

/* Loading Spinner */
.spinner-border-sm {
    width: 16px;
    height: 16px;
    border-width: 2px;
}

/* Additional Utility Classes */
.text-muted-modern {
    color: #64748b;
}

.text-primary-modern {
    color: #2563eb;
}

.bg-light-modern {
    background: #f8fafc;
}

/* Card Improvements */
.card {
    border: none;
    box-shadow: 0 1px 3px rgba(0,0,0,0.05);
}

.card-body {
    padding: 30px;
}

/* Empty State */
.empty-state {
    text-align: center;
    padding: 40px 20px;
    color: #64748b;
}

.empty-state i {
    font-size: 48px;
    color: #cbd5e1;
    margin-bottom: 15px;
}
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
                            <div class="col-md-12">
                                <div class="card">
                                    <div class="card-body">
									
									<?php if(isset($_REQUEST['AddedSuccess'])){?>
									<div class="alert alert-success">
									    <i class="material-icons" style="vertical-align: middle; margin-right: 8px;">check_circle</i>
									    Product added successfully!
									</div>
									<?php }?>
								
								<?php if(isset($_REQUEST['ItemAlreadyExists'])){?>
								<div class="alert alert-danger">
								    <i class="material-icons" style="vertical-align: middle; margin-right: 8px;">error</i>
								    Invalid product - already exists in invoice
								</div>
								<?php }?>
								
								<?php if(isset($_REQUEST['InvalidStock'])){?>
								<div class="alert alert-danger">
								    <i class="material-icons" style="vertical-align: middle; margin-right: 8px;">inventory_2</i>
								    Invalid quantity - out of stock
								</div>
								<?php }?>
								
								<?php if(isset($_REQUEST['DeleteSuccess'])){?>
								<div class="alert alert-danger">
								    <i class="material-icons" style="vertical-align: middle; margin-right: 8px;">delete</i>
								    Product removed successfully
								</div>
								<?php }?>
								
								<?php if(isset($_REQUEST['stocknotupdated'])){?>
								<div class="alert alert-danger">
								    <i class="material-icons" style="vertical-align: middle; margin-right: 8px;">warning</i>
								    Please update opening stock (<?=htmlspecialchars((string)($result_Godown['gname']), ENT_QUOTES, 'ISO-8859-1', false);?>)!
								</div>
								<?php }?>
								
								<?php if(isset($_REQUEST['invoicealready'])){?>
								<div class="alert alert-danger">
								    <i class="material-icons" style="vertical-align: middle; margin-right: 8px;">content_copy</i>
								    Invoice number already exists!
								</div>
								<?php }?>

								<?php if(isset($_REQUEST['missing_warehouse'])){?>
								<div class="alert alert-danger">
								    <i class="material-icons" style="vertical-align: middle; margin-right: 8px;">error</i>
								    Please select a warehouse (physical).
								</div>
								<?php }?>
									
								<?php if(isset($_REQUEST['InvoiceUpdatedSuccess'])){?>
								<div class="alert alert-success">
								    <i class="material-icons" style="vertical-align: middle; margin-right: 8px;">check_circle</i>
								    Invoice number updated successfully!
								</div>
								<?php }?>
								
								<!-- Page Title -->
								<div class="page-title-modern">
								    <h1>
								        <i class="material-icons">receipt_long</i>
								        <?php if($_REQUEST['action']=="edit"){ ?>
								        <span class="action-edit">UPDATE</span>
								        <?php } ?>
								        <?=$displaytitle;?>
								    </h1>
								    <a href="user-manage-invoice?invuser=<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false);?>" class="menu-link" title="Manage Invoices">
								        <i class="material-icons">list</i>
								    </a>
								</div>
									
<!--------------------------------------------------------------------------------------------->
<!-- JAVASCRIPT FUNCTIONS -->
<!--------------------------------------------------------------------------------------------->
						
<script type="text/javascript">
function showPrice(str){
if (str==""){document.getElementById("txtHint").innerHTML="";return;}
if (window.XMLHttpRequest){xmlhttp=new XMLHttpRequest();}else{
xmlhttp=new ActiveXObject("Microsoft.XMLHTTP");}xmlhttp.onreadystatechange=function(){
if (xmlhttp.readyState==4 && xmlhttp.status==200){
document.getElementById("txtHintPrice").innerHTML=xmlhttp.responseText;}}
var invuser="<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false);?>";
xmlhttp.open("GET","loadPrice.php?q="+str + '&invuser='+ invuser,true);
xmlhttp.send();}
</script>

<script>
function totalkm(){
   var textValue1 = document.getElementById('amount').value;
   var textValue2 = document.getElementById('qty').value;
   document.getElementById('output').value = (textValue1*textValue2); 
}
</script>

<!--------------------------------------------------------------------------------------------->
<!-- EDIT MODE: EXISTING INVOICE -->
<!--------------------------------------------------------------------------------------------->
						
<?php if(isset($_REQUEST['InvoiceID'])) {
					
		$Invoice_ID_encode=$_REQUEST['InvoiceID'];
		$Invoice_ID=base64_decode($_REQUEST['InvoiceID']);
					
		//get invoice details
		$select_InvoieDetails="select * from user_invoice where inv_id=?";
		$fetch_InvoieDetails=db_q($db_conn,$select_InvoieDetails,[$Invoice_ID]);
		$result_InvoieDetails=mysqli_fetch_array($fetch_InvoieDetails);
		
//RECEIPT AMOUNT		
$totalamount=$result_InvoieDetails["total"];
$selectcountreceipt="select sum(received) from receipt where inv_id='".db_esc($Invoice_ID)."'";
$fetchcountreceipt=mysqli_query($db_conn,$selectcountreceipt);
$resulcountreceipt=mysqli_fetch_array($fetchcountreceipt);
$Total_Receipt_amount=$resulcountreceipt[0];
if($Total_Receipt_amount>0 && $totalamount==$Total_Receipt_amount){ $amount_received_fully="1";}
else{ $amount_received_fully="0";}
		
		//customer details
		$CustomerID=$result_InvoieDetails['to_user_id'];
		$select_CUSTDetails="select * from ".$tablename." where temp_id='$CustomerID'";
		$fetch_CUSTDetails=mysqli_query($db_conn,$select_CUSTDetails);
		$result_CUSTDetails=mysqli_fetch_array($fetch_CUSTDetails);
		?>
													
<form action="user-invoice-action2" method="post" enctype="multipart/form-data">

<input type="hidden" name="inv_id" value="<?=htmlspecialchars((string)($Invoice_ID), ENT_QUOTES, 'UTF-8', false);?>">
<input type="hidden" name="invuser" value="<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false)?>">
<input type="hidden" name="godownid" value="<?=htmlspecialchars((string)($result_InvoieDetails['from_user_id']), ENT_QUOTES, 'ISO-8859-1', false);?>">

<!-- Invoice Details Section -->
<div class="form-section">
    <div class="section-header">
        <i class="material-icons">info</i>
        Invoice Details
    </div>
    
    <div class="row">
        <div class="col-md-6 mb-3">
            <label class="form-label">Company Profile</label>
            <select name="godownid" class="form-control" disabled>
                <option value="<?=htmlspecialchars((string)($result_Godown['id']), ENT_QUOTES, 'ISO-8859-1', false);?>"><?=htmlspecialchars((string)($result_Godown['gname']), ENT_QUOTES, 'ISO-8859-1', false);?></option>
            </select>
        </div>

        <?php $inv_warehouse_id = $result_InvoieDetails['warehouse_id'] ?? null; ?>
        <?php if ($inv_warehouse_id !== null): ?>
        <div class="col-md-6 mb-3">
            <div class="info-block">
                <div class="label">Godown (physical)</div>
                <div class="value">
                    <?php
                    $whRow = mysqli_fetch_array(mysqli_query($db_conn, "SELECT code, name FROM warehouses WHERE id=" . (int)$inv_warehouse_id));
                    if ($whRow) {
                        echo htmlspecialchars($whRow['code'], ENT_QUOTES, 'UTF-8') . ($whRow['name'] ? ' - ' . htmlspecialchars($whRow['name'], ENT_QUOTES, 'UTF-8') : '');
                    }
                    ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="col-md-6 mb-3">
            <label class="form-label"><?=$lablenamedisplay;?> <span class="required">*</span></label>
            
            <?php
            $select_countitems="select count(*) as numitemscount from user_invoice_items where inv_id=?";
            $fetch_countitems=db_q($db_conn,$select_countitems,[$Invoice_ID]);
            $result_countitems=mysqli_fetch_array($fetch_countitems);
            $totalcountitems=$result_countitems['numitemscount'];
            ?>
            
            <select name="customer_id" class="form-control" <?php if($totalcountitems>0){echo 'disabled';}?> id="customer-select-edit">
                <option value="<?php echo $CustomerID;?>"><?php echo htmlspecialchars((string)($result_CUSTDetails['name']), ENT_QUOTES, 'ISO-8859-1', false);?>, <?php echo htmlspecialchars((string)($result_CUSTDetails['mobile_number']), ENT_QUOTES, 'ISO-8859-1', false);?></option>
                <?php 
                if($totalcountitems==0) {
                    if($getinvuser=="candf"){
                        $selectCusList="select * from ".$tablename." where account_status='active' order by name asc";
                    }else{
                        $selectCusList="select * from ".$tablename." where onboard_userTYPE='$onboard_userTYPE' and account_status='active' order by name asc";		
                    }
                    $fetch_Customers_list=mysqli_query($db_conn,$selectCusList);
                    while($result_Customers_list=mysqli_fetch_array($fetch_Customers_list)) {
                        $user_districtID=$result_Customers_list['district_id'];
                        $select_User_districtName="select * from district where id=?";
                        $fetch_user_districtName=db_q($db_conn,$select_User_districtName,[$user_districtID]);
                        $result_user_districtName=mysqli_fetch_array($fetch_user_districtName);
                        $user_districtName=$result_user_districtName['dist_name'];
                        
                        if($getinvuser=="super_stockiest" || $getinvuser=="stockiest"){
                            $UserName_SHOW="".strtoupper($result_Customers_list['name'])." (".strtoupper($user_districtName)."), ".$result_Customers_list['mobile_number']."";
                        }else{
                            $UserName_SHOW="".strtoupper($result_Customers_list['name']).", ".$result_Customers_list['mobile_number']."";	
                        }
                ?>
                <option value="<?php echo htmlspecialchars((string)($result_Customers_list['temp_id']), ENT_QUOTES, 'ISO-8859-1', false);?>"><?php echo $UserName_SHOW;?></option>
                <?php
                    }
                }
                ?>
            </select>
            
            <?php 
            if($totalcountitems > 0) { 
            ?>
            <input type="hidden" name="customer_id" value="<?php echo $CustomerID; ?>">
            <?php } ?>
            
            <!-- ADVANCE BALANCE DISPLAY -->
            <div id="balance-display-container" style="margin-top: 15px; display: none;">
                <div id="balance-display"></div>
            </div>
        </div>
        
        <div class="col-md-6 mb-3">
            <label class="form-label">Invoice Date <span class="required">*</span></label>
            <input type="date" readonly name="date" value="<?=htmlspecialchars((string)($result_InvoieDetails['date']), ENT_QUOTES, 'ISO-8859-1', false);?>" required="" class="form-control">
        </div>
    </div>
</div>

<?php if($amount_received_fully==0){?>
<!-- Product Section -->
<div id="product-add-section" style="display: block;">
    <div class="product-add-section">
        <div class="section-header" style="border: none; padding-bottom: 15px;">
            <i class="material-icons">add_shopping_cart</i>
            Add Product to Invoice
        </div>
        
        <div class="product-add-grid">
            <div class="input-group-modern">
                <label>Product <span class="required">*</span></label>
                <select required name="pr_id" class="form-control" onChange="showPrice(this.value)">
                    <option value="" hidden="">Select Product</option>
                    <?php 
                    $select_Products_list="select * from products where (temp_id not like 'NKS-%' or temp_id is null) order by id asc";
                    $fetch_Products_list=mysqli_query($db_conn,$select_Products_list);
                    while($result_Products_list=mysqli_fetch_array($fetch_Products_list)) {
                    ?>
                    <option value="<?php echo htmlspecialchars((string)($result_Products_list['id']), ENT_QUOTES, 'ISO-8859-1', false);?>"><?php echo htmlspecialchars((string)($result_Products_list['productName']), ENT_QUOTES, 'ISO-8859-1', false);?></option>
                    <?php }?>
                </select>
            </div>
            
            <div class="input-group-modern">
                <label>Qty <span class="required">*</span></label>
                <input type="number" min="0" name="qty" id="qty" onKeyup="totalkm()" required placeholder="0" class="form-control">
            </div>
            
            <div class="input-group-modern">
                <label>Price <span class="required">*</span></label>
                <span id="txtHintPrice">
                    <input type="number" min="0" step="any" name="amount" id="amount" onKeyup="totalkm()" placeholder="0.00" class="form-control">
                </span>
            </div>
            
            <div class="input-group-modern">
                <label>Total</label>
                <input type="number" min="0" name="total" id="output" readonly step="any" required placeholder="0.00" class="form-control">
            </div>
            
            <script>
            function discamount(){
                var output = document.getElementById('output').value;
                var discountpercentae = document.getElementById('discountpercentae').value;
                var outputdisaamount=(output*discountpercentae/100);
                document.getElementById('discountamount').value = outputdisaamount.toFixed(2); 
            }
            </script>
            
            <div class="input-group-modern">
                <label>Disc(%)</label>
                <input type="number" min="0" step="any" id="discountpercentae" name="discount_percentage" onKeyup="discamount()" required placeholder="0" class="form-control">
            </div>
            
            <div class="input-group-modern">
                <label>Disc(₹)</label>
                <input type="number" min="0" id="discountamount" name="discount_amount" step="any" required placeholder="0.00" class="form-control">
            </div>
            
            <div class="input-group-modern" style="display: flex; align-items: flex-end;">
                <button type="submit" name="addInvoice2" class="btn-add">
                    <i class="material-icons">add</i> Add
                </button>
            </div>
        </div>
    </div>
</div>
<?php }?>

</form>

<!--------------------------------------------------------------------------------------------->
<!-- INVOICE ITEMS TABLE -->
<!--------------------------------------------------------------------------------------------->

<div class="table-modern" style="margin-top: 25px;">
    <table class="table">
        <thead>
            <tr>
                <th>#</th>
                <th>Product</th>
                <th>HSN</th>
                <th>Qty</th>
                <th>MRP</th>
                <th>Discount</th>
                <th>Amount</th>
                <th>GST</th>
                <th>Total</th>
                <?php if($amount_received_fully==0){?>
                <th></th>
                <?php }?>
            </tr>
        </thead>
        <tbody>
        <?php
        $select_INVProductDetails="select * from user_invoice_items where inv_id=? order by id desc";
        $fetch_INVProductDetails=db_q($db_conn,$select_INVProductDetails,[$Invoice_ID]);
        $CountProducts=mysqli_num_rows($fetch_INVProductDetails);
        
        if($CountProducts==0) {
        ?>
            <tr>
                <td colspan="<?php echo $amount_received_fully==0 ? '10' : '9'; ?>" class="empty-state">
                    <i class="material-icons">inventory_2</i>
                    <p>No products added yet</p>
                </td>
            </tr>
        <?php
        }
        
        while($result_INVProductDetails=mysqli_fetch_array($fetch_INVProductDetails)) {
            $InV_Product_ID=$result_INVProductDetails['pr_id'];
            $select_ProductDetails123="select * from products where id=?";
            $fetch_ProductDetails123=db_q($db_conn,$select_ProductDetails123,[$InV_Product_ID]);
            $result_ProductDetails123=mysqli_fetch_array($fetch_ProductDetails123);
            
            $TotalAMount=$result_INVProductDetails['total'];
            $TotalAMount123+=$TotalAMount;
            
            $ItemRowid=base64_encode($result_INVProductDetails['id']);
        ?>
            <tr>
                <td><?php echo $rd=$rd+1;?></td>
                <td><strong><?=htmlspecialchars((string)($result_ProductDetails123['productName']), ENT_QUOTES, 'ISO-8859-1', false);?></strong></td>
                <td><?=htmlspecialchars((string)($result_ProductDetails123['hsn']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
                <td><?=htmlspecialchars((string)($result_INVProductDetails['qty']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
                <td>₹<?=htmlspecialchars((string)($result_INVProductDetails['amount']), ENT_QUOTES, 'ISO-8859-1', false);?></td>
                <td>₹<?=htmlspecialchars((string)($result_INVProductDetails['discount_amount']), ENT_QUOTES, 'ISO-8859-1', false);?> <small>(<?=htmlspecialchars((string)($result_INVProductDetails['discount_percentage']), ENT_QUOTES, 'ISO-8859-1', false);?>%)</small></td>
                <td><strong>₹<?php echo inr_format($result_INVProductDetails['subtotal'], 2);?></strong></td>
                <td>₹<?=htmlspecialchars((string)($result_INVProductDetails['gstamount_total']), ENT_QUOTES, 'ISO-8859-1', false);?> <small>(<?=htmlspecialchars((string)($result_INVProductDetails['gst_percentage']), ENT_QUOTES, 'ISO-8859-1', false);?>%)</small></td>
                <td><strong>₹<?php echo inr_format($TotalAMount, 2);?></strong></td>
                <?php if($amount_received_fully==0){?>
                <td>
                <?php 
                $select_count_return="select * from user_return_stock_items where invnumber=? and prid=?";
                $fetch_count_return=db_q($db_conn,$select_count_return,[$Invoice_ID,$InV_Product_ID]);
                $result_count_return=mysqli_num_rows($fetch_count_return);
                if($result_count_return==0){
                ?>
                <a href="user-del-inv-product?inv_id=<?php echo htmlspecialchars((string)($Invoice_ID_encode), ENT_QUOTES, 'UTF-8', false);?>&&rowid=<?php echo $ItemRowid;?>&&&&invuser=<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false);?>&&userid=<?=$CustomerID;?>&&actionremove" 
                   onclick="return confirm('Delete this product from invoice?');" 
                   class="badge-remove">
                   <i class="material-icons" style="font-size: 14px; vertical-align: middle;">delete</i> Remove
                </a>
                <?php } else{ echo "<span id='cnlable'>CN</span>";}?>
                </td>
                <?php }?>
            </tr>
        <?php }?>
        </tbody>
    </table>
</div>

<!--------------------------------------------------------------------------------------------->
<!-- INVOICE SUMMARY -->
<!--------------------------------------------------------------------------------------------->

<div class="invoice-summary-card">
    <div class="row">
        <div class="col-lg-6">
            <div class="invoice-info">
                <p><strong>Invoice Number:</strong> 
                    <?php if($get_action=="edit") {?>
                    <a href="#" id="linkcaption" data-bs-toggle="modal" data-bs-target="#exampleModalLive">
                        <?php echo htmlspecialchars((string)($result_InvoieDetails['inv_number']), ENT_QUOTES, 'ISO-8859-1', false);?> <i class="material-icons" style="font-size: 16px;">edit</i>
                    </a>
                    <?php }else{?>
                    <span><?php echo htmlspecialchars((string)($result_InvoieDetails['inv_number']), ENT_QUOTES, 'ISO-8859-1', false);?></span>
                    <?php }?>
                </p>
                
                <!-- Modal for Invoice Number Update -->
                <div class="modal fade" id="exampleModalLive" tabindex="-1" aria-labelledby="exampleModalLiveLabel" aria-hidden="true">
                    <div class="modal-dialog">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title" id="exampleModalLiveLabel">
                                    Update Invoice Number<br/>
                                    <small class="text-muted"><?php echo htmlspecialchars((string)($result_InvoieDetails['inv_number']), ENT_QUOTES, 'ISO-8859-1', false);?></small>
                                </h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <form method="post" onsubmit="return confirm('Confirm update?');" action="update_invoice_action">	
                                <input type="hidden" name="invuser" value="<?php echo htmlspecialchars((string)($_REQUEST['invuser']), ENT_QUOTES, 'UTF-8', false);?>">
                                <input type="hidden" name="InvoiceID" value="<?php echo htmlspecialchars((string)($_REQUEST['InvoiceID']), ENT_QUOTES, 'UTF-8', false);?>">
                                <input type="hidden" name="action" value="<?php echo htmlspecialchars((string)($_REQUEST['action']), ENT_QUOTES, 'UTF-8', false);?>">
                                <input type="hidden" name="gid" value="<?php echo htmlspecialchars((string)($_REQUEST['gid']), ENT_QUOTES, 'UTF-8', false);?>">
                                <input type="hidden" name="redirurl" value="user-invoice-add">
                                <input type="hidden" name="tblenme" value="1">
                                
                                <div class="modal-body">
                                    <label class="form-label">New Invoice Number</label>
                                    <input type="text" name="invnumber" placeholder="Enter invoice number" class="form-control" required onkeypress="restrictSpecialChars(event)">
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" name="updateInvoiceNum" class="btn btn-primary">
                                        <i class="material-icons">update</i> Update
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
                
                <p><strong>Invoice Date:</strong> <span><?php echo date("d/M/Y",strtotime($result_InvoieDetails['date']));?></span></p>
            </div>
        </div>
        
        <div class="col-lg-6">
            <?php
            if($get_action=="edit") {
                $creditless="0";
                $totalshowed=$TotalAMount123-$creditless+$result_InvoieDetails['courier_charges'];
            }else{
                $usertype=$result_InvoieDetails['to_user_type'];
                $userid=$result_InvoieDetails['to_user_id'];
                
                $selectcredit_amount="select * from return_credit where usertype=? and userid=?";
                $fetchcredit_amount=db_q($db_conn,$selectcredit_amount,[$usertype,$userid]);
                $resultcredit_amount=mysqli_fetch_array($fetchcredit_amount);
                $creditamount="0";
                if($creditamount!=NULL) {
                    if($TotalAMount123>$creditamount){$creditless=$creditamount;}
                    else{$creditless=$TotalAMount123;}
                }else{
                    $creditless="0";
                }
                $totalshowed=$TotalAMount123-$creditless;
            }
            
            $unround_value=$totalshowed;
            $roundvalue=round($unround_value);
            $roundoff=$roundvalue-$unround_value;
            
            $script_unround=$TotalAMount123-$creditless;
            $script_round=round($script_unround);
            ?>
            
            <script>
            function totalamount(){
                var roundtotal = "<?php echo $script_round;?>";
                var cucharge = document.getElementById('cucharge').value;
                document.getElementById('outputTotalamount').value = (roundtotal*1)+(cucharge*1); 
            }
            
            function validateForm() {
                const customerType = '<?php echo htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false); ?>';
                const advanceTypes = ['super_stockiest', 'stockiest'];
                const requiresAdvance = advanceTypes.includes(customerType);
                
                if (requiresAdvance) {
                    return true; // No receipt fields to validate
                }
                
                const amountInput = document.getElementById('receivableamount');
                if (!amountInput) return true;
                
                const amount = parseFloat(amountInput.value);
                const errorSpan = document.getElementById('error');
            
                if (isNaN(amount) || amount < 0) {
                    if (errorSpan) errorSpan.style.display = 'inline';
                    return false;
                } else {
                    if (errorSpan) errorSpan.style.display = 'none';
                    return true;
                }
            }
            
            function receiptamount(){
                var totalbillamount = document.getElementById('outputTotalamount').value;
                var receivedamount = document.getElementById('receivedamount').value;
                document.getElementById('receivableamount').value = (totalbillamount*1)-(receivedamount*1); 
            }
            </script>
            
            <form action="user-invoice-submit" id="myForm" method="post" enctype="multipart/form-data" onsubmit="return validateForm()">
                <input type="hidden" name="invoice_id" value="<?=htmlspecialchars((string)($Invoice_ID), ENT_QUOTES, 'UTF-8', false);?>"/>
                <input type="hidden" name="SubTotal" value="<?=$TotalAMount123;?>"/>
                <?php $_SESSION['INVOICEFINISH']="1";?>
                
                <input type="hidden" name="discount" value="0"/>
                <input type="hidden" name="credit" value="0"/>
                <input type="hidden" name="roundoff" value="<?=number_format($roundoff,2,'.','');?>"/>
                
                <?php 
                if($CountProducts==0 && $result_InvoieDetails['sub_total']>0) {
                    $update_zero_invoice="update user_invoice set sub_total='0',discount='0',total='0' where inv_id=?";
                    db_q($db_conn,$update_zero_invoice,[$Invoice_ID]);		
                }
                ?>
                
                <div class="invoice-info">
                    <div class="bold">
                        Subtotal
                        <span><input type="number" min="0" step="any" value="<?=number_format($TotalAMount123,2,'.','');?>" disabled class="form-control"></span>
                    </div>
                    
                    <div class="bold">
                        Round off
                        <span><input type="number" min="0" step="any" value="<?=number_format($roundoff,2,'.','');?>" disabled class="form-control"></span>
                    </div>
                    
                    <div class="bold">
                        Courier Charges
                        <span><input type="number" value="<?=htmlspecialchars((string)($result_InvoieDetails['courier_charges']), ENT_QUOTES, 'ISO-8859-1', false);?>" name="courier_charges" min="0" required onKeyup="totalamount()" id="cucharge" class="form-control"></span>
                    </div>
                    
                    <div class="bold">
                        <strong>Total</strong>
                        <span><input type="number" min="0" step="any" value="<?=number_format($roundvalue,2,'.','');?>" id="outputTotalamount" disabled class="form-control"></span>
                    </div>

                    <?php
                    // ================================================================
                    // RECEIPT FIELDS — controlled by action AND user type
                    //
                    //   SS / Stockist (advance mandatory):
                    //     - Both new AND edit mode → hidden fields only
                    //       (amount auto-deducted from advance balance on submit)
                    //
                    //   Distributor / Super Distributor (not advance mandatory):
                    //     - New mode  → show received amount + method + remarks
                    //     - Edit mode → ALSO show received amount + method + remarks
                    //       (receipts were deleted before resubmit, so a new receipt
                    //        must be collected again)
                    //
                    //   Date update field shown in edit mode for ALL user types.
                    // ================================================================
                    if ($is_advance_mandatory):
                    ?>
                        <!-- SS / Stockist: amount auto-handled, no manual receipt fields -->
                        <input type="hidden" name="receivedamount"   value="0">
                        <input type="hidden" name="receipt_method"   value="Advance Payment">
                        <input type="hidden" name="receipt_remarks"  value="Paid via advance payment adjustment">
                        
                        <div class="alert alert-info" style="margin-top: 20px;">
                            <i class="material-icons" style="vertical-align: middle; font-size: 20px;">info</i>
                            <strong>Payment via Advance Balance</strong>
                            <br/><small>Invoice amount will be automatically deducted from advance payment balance upon submission.</small>
                        </div>

                    <?php else: ?>
                        <!-- Distributor / Super Distributor: always show receipt fields -->
                        <!-- Edit mode: old receipts deleted, fresh entry required        -->
                    
                        <?php
                        // In edit mode, fetch already received amount and compute balance due
                        $already_received = 0;
                        $balance_due      = (float)$roundvalue;
                    
                        if ($get_action === 'edit') {
                            $sel_rcpt = mysqli_query($db_conn,
                                "SELECT COALESCE(SUM(received), 0) AS total_received FROM receipt WHERE inv_id = '".db_esc($Invoice_ID)."'"
                            );
                            $res_rcpt        = mysqli_fetch_assoc($sel_rcpt);
                            $already_received = (float)$res_rcpt['total_received'];
                            $balance_due      = max(0, (float)$roundvalue - $already_received);
                        }
                        ?>
                    
                        <script>
                        function receiptamount() {
                            var total        = parseFloat(document.getElementById('outputTotalamount').value) || 0;
                            var alreadyRcvd  = <?= number_format($already_received, 2, '.', '') ?>;
                            var balanceDue   = total - alreadyRcvd;
                            if (balanceDue < 0) balanceDue = 0;
                    
                            var entered      = parseFloat(document.getElementById('receivedamount').value) || 0;
                            var receivable   = balanceDue - entered;
                            document.getElementById('receivableamount').value = receivable.toFixed(2);
                    
                            document.getElementById('receivedamount').setAttribute('max', balanceDue.toFixed(2));
                            document.getElementById('receivedamount').setAttribute('placeholder', 'Max: ' + balanceDue.toFixed(2));
                        }
                        </script>
                    
                        <?php if ($get_action === 'edit' && $already_received > 0): ?>
                        <div class="bold">
                            Invoice Total
                            <span><input type="number" step="any" class="form-control" value="<?= number_format($roundvalue, 2, '.', '') ?>" disabled></span>
                        </div>
                        <div class="bold">
                            Already Received
                            <span><input type="number" step="any" class="form-control" style="background:#d1fae5;" value="<?= number_format($already_received, 2, '.', '') ?>" disabled></span>
                        </div>
                        <div class="bold">
                            Balance Due
                            <span><input type="number" step="any" class="form-control" style="background:#fee2e2; font-weight:bold;" value="<?= number_format($balance_due, 2, '.', '') ?>" disabled></span>
                        </div>
                        <?php endif; ?>
                    
                        <div class="bold">
                            Received Amount
                            <span>
                                <input type="number" min="0" required step="any"
                                       max="<?= inr_format($balance_due, 2) ?>"
                                       id="receivedamount"
                                       onkeyup="receiptamount()"
                                       name="receivedamount"
                                       class="form-control"
                                       placeholder="<?= $get_action === 'edit' ? 'Max: ' . inr_format($balance_due, 2) : '0.00' ?>">
                            </span>
                        </div>
                    
                        <div class="bold">
                            Receivable Amount
                            <span>
                                <input type="number" min="0" required id="receivableamount" readonly class="form-control">
                                <span id="error" style="color: #ef4444; display: none; font-size: 12px; margin-top: 4px;">Value must be non-negative</span>
                            </span>
                        </div>
                    
                        <div class="bold">
                            Received Method
                            <span>
                                <select name="receipt_method" required class="form-control">
                                    <option value="" hidden>Select Method</option>
                                    <option>--None--</option>
                                    <option>Cash</option>
                                    <option>UPI</option>
                                    <option>Bank Transfer</option>
                                    <option>Deposit</option>
                                </select>
                            </span>
                        </div>
                    
                        <div class="bold">
                            Remarks
                            <span><textarea name="receipt_remarks" required class="form-control" rows="2" placeholder="Payment remarks"></textarea></span>
                        </div>
                    
                    <?php endif; ?>

                    <?php if ($get_action == "edit"): ?>
                        <!-- Invoice date update — edit mode only, all user types -->
                        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
                        <div class="bold">
                            Invoice Date
                            <span><input type="date" name="update_invoice_date" class="form-control" id="bookingDateu" value="<?=htmlspecialchars((string)($result_InvoieDetails['date']), ENT_QUOTES, 'ISO-8859-1', false);?>"></span>
                        </div>
                        <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
                        <script>
                        flatpickr("#bookingDateu", {
                            dateFormat: "Y-m-d",
                            maxDate: "today"
                        });
                        </script>
                    <?php endif; ?>
                    
                    <?php 
                    $sumbitlable = ($get_action == "edit") ? "Update Invoice" : "Submit Invoice";
                    ?>
                    
                    <?php if($amount_received_fully==0){?>
                    <div class="invoice-info-actions">
                        <?php if($CountProducts>0){?>
                        <button class="btn btn-primary" type="submit" name="invoice-submit" onClick="return confirm('Confirm submission?');">
                            <i class="material-icons">check_circle</i>
                            <?=$sumbitlable;?>
                        </button>
                        <?php }?>
                    </div>
                    <?php }else{?>
                    <div style="margin-top: 20px;">
                        <span class='badge-success'>
                            <i class="material-icons" style="font-size: 16px; vertical-align: middle;">lock</i>
                            Not editable - Fully Paid Invoice
                        </span>
                    </div>
                    <?php }?>
                </div>
            </form>
        </div>
    </div>
</div>

<?php }else{ 
// NEW INVOICE MODE
?>

<form action="user-invoice-action" method="post" enctype="multipart/form-data">

<?php 
function GeraHash($qtd){ 
    $Caracteres = '123456789'; 
    $QuantidadeCaracteres = strlen($Caracteres); 
    $QuantidadeCaracteres--; 
    $Hash=NULL; 
    for($x=1;$x<=$qtd;$x++){ 
        $Posicao = rand(0,$QuantidadeCaracteres); 
        $Hash .= substr($Caracteres,$Posicao,1); 
    } 
    return $Hash; 
}

$inv_randum_number=GeraHash(10);
$randum_number=GeraHash(3);
date_default_timezone_set("Asia/Kolkata");
$temp_date=date("dmy");
$temp_time=date("gis"); 
$inv_id="".$inv_randum_number."".$invidprefix."".$temp_date."".$temp_time."";
?>

<input type="hidden" name="randum_number" value="<?=$randum_number?>">
<input type="hidden" name="inv_id" value="<?=$inv_id?>">
<input type="hidden" name="invuser" value="<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false)?>">
<input type="hidden" name="username" value="<?=htmlspecialchars((string)($_SESSION['LOGIN_USER']), ENT_QUOTES, 'ISO-8859-1', false);?>">
<input type="hidden" name="usertype" value="<?=htmlspecialchars((string)($Result_Log_users_Dtails134['usertype']), ENT_QUOTES, 'ISO-8859-1', false);?>">

<!-- New Invoice Form Section -->
<div class="form-section">
    <div class="section-header">
        <i class="material-icons">edit_document</i>
        Create New Invoice
    </div>
    
    <div class="row">
        <!-- Invoice Number -->
        <div class="col-md-6 mb-3">
            <label class="form-label">Invoice Number <span class="required">*</span></label>
            <input type="text" id="inv_number" onKeyup="invNumberEdited(); showInvoiceDuplicate(this.value)" name="inv_number" autofocus required onkeypress="restrictSpecialChars(event)" class="form-control" placeholder="Enter invoice number">
            <span id="txtHintInvoice"></span>
        </div>

        <script>
        // Auto-suggest next invoice number (per downstream channel prefix,
        // e.g. SS/FY/LLP{n} napkin / SSD/FY/LLP{n} diaper for super stockist).
        // Suggested on page load (napkin default, since no product is picked
        // yet) and re-suggested once a product is selected via showPrice()
        // below — see invNumberSuggest(). Only ever fills/overwrites while the
        // field still holds an auto-suggested value; stops touching it the
        // moment the user types anything themselves.
        var invNumberAutoFilled = false;
        function invNumberEdited() {
            invNumberAutoFilled = false;
        }
        function invNumberSuggest(productId) {
            var invField = document.getElementById('inv_number');
            if (!invField) { return; }
            if (invField.value.trim() !== '' && !invNumberAutoFilled) { return; }
            var invuser = '<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false);?>';
            var url = 'load_next_invoice_number.php?invuser=' + encodeURIComponent(invuser) + (productId ? '&pid=' + encodeURIComponent(productId) : '');
            fetch(url)
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (data && data.number && (invField.value.trim() === '' || invNumberAutoFilled)) {
                        invField.value = data.number;
                        invNumberAutoFilled = true;
                        if (typeof showInvoiceDuplicate === 'function') {
                            showInvoiceDuplicate(data.number);
                        }
                    }
                })
                .catch(function() {});
        }
        invNumberSuggest();
        </script>

        <script type="text/javascript">
        function showInvoiceDuplicate(str){
            if (str==""){document.getElementById("txtHint").innerHTML="";return;}
            if (window.XMLHttpRequest){xmlhttp=new XMLHttpRequest();}else{
            xmlhttp=new ActiveXObject("Microsoft.XMLHTTP");}xmlhttp.onreadystatechange=function(){
            if (xmlhttp.readyState==4 && xmlhttp.status==200){
            document.getElementById("txtHintInvoice").innerHTML=xmlhttp.responseText;}}
            xmlhttp.open("GET","loadInvoiceNumberUSER.php?q="+str,true);
            xmlhttp.send();
        }
        </script>
        
        <!-- Company Profile -->
        <div class="col-md-6 mb-3">
            <label class="form-label">Company Profile <span class="required">*</span></label>
            <select required name="godownid" class="form-control" onchange="checkopeningstock(this.value)" id="godown-select">
                <option value="" hidden>Select Company Profile</option>
                <?php 
                $select_Godown="select * from company_godown where " . godown_finance_filter_sql($db_conn) . " order by id asc";
                $fetch_Godown=mysqli_query($db_conn,$select_Godown);
                while($result_Godown=mysqli_fetch_array($fetch_Godown)) {
                ?>
                <option value="<?=htmlspecialchars((string)($result_Godown['id']), ENT_QUOTES, 'ISO-8859-1', false);?>"><?=htmlspecialchars((string)($result_Godown['gname']), ENT_QUOTES, 'ISO-8859-1', false);?></option>
                <?php }?>
            </select>
            <div id="opstock"></div>
        </div>

        <!-- Warehouse (physical) -->
        <div class="col-md-6 mb-3">
            <label class="form-label">Warehouse (physical) <span class="required">*</span></label>
            <select required name="warehouse_id" class="form-control">
                <option value="" hidden>Select</option>
                <?php
                $select_Warehouse="select id, code, name from warehouses where is_active = 1 order by code asc";
                $fetch_Warehouse=mysqli_query($db_conn,$select_Warehouse);
                while($result_Warehouse=mysqli_fetch_array($fetch_Warehouse)) {
                ?>
                <option value="<?=(int)$result_Warehouse['id'];?>"><?=htmlspecialchars($result_Warehouse['code'], ENT_QUOTES, 'UTF-8');?><?=$result_Warehouse['name'] ? ' - ' . htmlspecialchars($result_Warehouse['name'], ENT_QUOTES, 'UTF-8') : '';?></option>
                <?php }?>
            </select>
        </div>

        <script type="text/javascript">
        function checkopeningstock(str){
            if (str==""){document.getElementById("txtHint").innerHTML="";return;}
            if (window.XMLHttpRequest){xmlhttp=new XMLHttpRequest();}else{
            xmlhttp=new ActiveXObject("Microsoft.XMLHTTP");}xmlhttp.onreadystatechange=function(){
            if (xmlhttp.readyState==4 && xmlhttp.status==200){
            document.getElementById("opstock").innerHTML=xmlhttp.responseText;}}
            xmlhttp.open("GET","loadopeningstock.php?q="+str,true);
            xmlhttp.send();
        }
        </script>
        
        <!-- Customer Selection -->
        <div class="col-md-6 mb-3">
            <label class="form-label"><?=$lablenamedisplay;?> <span class="required">*</span></label>
            <select required name="customer_id" class="js-states form-control" tabindex="-1" style="display: none; width: 100%" onchange="showstockavailable(this.value)" id="customer-select">
                <option value="" hidden>Select Customer</option>
                <?php 
                if($getinvuser=="candf"){
                    $selectCusList="select * from ".$tablename." where account_status='active' order by name asc";
                }else{
                    $selectCusList="select * from ".$tablename." where onboard_userTYPE='$onboard_userTYPE' and account_status='active' order by name asc";		
                }
                
                $fetch_Customers_list=mysqli_query($db_conn,$selectCusList);
                while($result_Customers_list=mysqli_fetch_array($fetch_Customers_list)) {
                    $user_districtID=$result_Customers_list['district_id'];
                    $select_User_districtName="select * from district where id=?";
                    $fetch_user_districtName=db_q($db_conn,$select_User_districtName,[$user_districtID]);
                    $result_user_districtName=mysqli_fetch_array($fetch_user_districtName);
                    $user_districtName=$result_user_districtName['dist_name'];
                    
                    if($getinvuser=="super_stockiest" || $getinvuser=="stockiest"){
                        $UserName_SHOW="".strtoupper($result_Customers_list['name'])." (".strtoupper($user_districtName)."), ".$result_Customers_list['mobile_number']."";
                    }else{
                        $UserName_SHOW="".strtoupper($result_Customers_list['name']).", ".$result_Customers_list['mobile_number']."";	
                    }
                ?>
                <option value="<?=htmlspecialchars((string)($result_Customers_list['temp_id']), ENT_QUOTES, 'ISO-8859-1', false);?>"><?=$UserName_SHOW;?></option>
                <?php }?>
            </select>
            
            <!-- ADVANCE BALANCE DISPLAY -->
            <div id="balance-display-container" style="margin-top: 15px; display: none;">
                <div id="balance-display"></div>
            </div>
        </div>
        
        <script type="text/javascript">
        function showstockavailable(str){
            if (str==""){document.getElementById("txtHint").innerHTML="";return;}
            if (window.XMLHttpRequest){xmlhttp=new XMLHttpRequest();}else{
            xmlhttp=new ActiveXObject("Microsoft.XMLHTTP");}xmlhttp.onreadystatechange=function(){
            if (xmlhttp.readyState==4 && xmlhttp.status==200){
            document.getElementById("txtHintstock").innerHTML=xmlhttp.responseText;}}
            var invuser="<?=htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false);?>";
            xmlhttp.open("GET","loadstockcheck.php?q="+str + '&invuser='+ invuser,true);
            xmlhttp.send();
        }
        </script>
        
        <!-- Invoice Date -->
        <div class="col-md-6 mb-3">
            <label class="form-label">Invoice Date <span class="required">*</span></label>
            <input type="date" id="bookingDate" name="date" value="<?php echo date("Y-m-d");?>" required class="form-control">
        </div>
        
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
        <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
        <script>
        flatpickr("#bookingDate", {
            dateFormat: "Y-m-d",
            maxDate: "today"
        });
        </script>
    </div>
</div>

<!-- Product Section -->
<div id="product-add-section" style="display: block;">
    <div class="product-add-section">
        <div class="section-header" style="border: none; padding-bottom: 15px;">
            <i class="material-icons">add_shopping_cart</i>
            Add Product to Invoice
        </div>
        
        <div class="product-add-grid">
            <div class="input-group-modern">
                <label>Product <span class="required">*</span></label>
                <select required name="pr_id" class="form-control" onchange="showPrice(this.value); invNumberSuggest(this.value);">
                    <option value="" hidden>Select Product</option>
                    <?php
                    $select_Products_list="select * from products where (temp_id not like 'NKS-%' or temp_id is null) order by id asc";
                    $fetch_Products_list=mysqli_query($db_conn,$select_Products_list);
                    while($result_Products_list=mysqli_fetch_array($fetch_Products_list)) {
                    ?>
                    <option value="<?=htmlspecialchars((string)($result_Products_list['id']), ENT_QUOTES, 'ISO-8859-1', false);?>"><?=htmlspecialchars((string)($result_Products_list['productName']), ENT_QUOTES, 'ISO-8859-1', false);?></option>
                    <?php }?>
                </select>
            </div>
            
            <div class="input-group-modern">
                <label>Qty <span class="required">*</span></label>
                <input type="number" min="0" name="qty" id="qty" onKeyup="totalkm()" required placeholder="0" class="form-control">
            </div>
            
            <div class="input-group-modern">
                <label>Price <span class="required">*</span></label>
                <span id="txtHintPrice">
                    <input type="number" min="0" name="amount" id="amount" onKeyup="totalkm()" step="any" placeholder="0.00" class="form-control">
                </span>
            </div>
            
            <div class="input-group-modern">
                <label>Total</label>
                <input type="number" min="0" name="total" id="output" readonly step="any" required placeholder="0.00" class="form-control">
            </div>
            
            <script>
            function discamount(){
                var output = document.getElementById('output').value;
                var discountpercentae = document.getElementById('discountpercentae').value;
                var outputdisaamount=(output*discountpercentae/100);
                document.getElementById('discountamount').value = outputdisaamount.toFixed(2); 
            }
            </script>
            
            <div class="input-group-modern">
                <label>Disc(%)</label>
                <input type="number" min="0" step="any" id="discountpercentae" name="discount_percentage" onKeyup="discamount()" required placeholder="0" class="form-control">
            </div>
            
            <div class="input-group-modern">
                <label>Disc(₹)</label>
                <input type="number" min="0" id="discountamount" name="discount_amount" step="any" required placeholder="0.00" class="form-control">
            </div>
            
            <div class="input-group-modern" style="display: flex; align-items: flex-end;">
                <span id="txtHintstock">
                    <button type="submit" name="addInvoice" class="btn-add">
                        <i class="material-icons">add</i> Add
                    </button>
                </span>
            </div>
        </div>
    </div>
</div>

</form>

<?php }?>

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
    <script src="../../assets/plugins/select2/js/select2.full.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script src="../../assets/js/pages/select2.js"></script>
    
    <!-- ADVANCE BALANCE CHECK JAVASCRIPT -->
    <script>
    let currentBalance = 0;
    let isMandatory = false;
    let canProceed = false;
    
    function checkAdvanceBalance() {
        const customerSelect = document.querySelector('select[name="customer_id"]');
        const godownSelect = document.querySelector('select[name="godownid"]');
        const productSection = document.getElementById('product-add-section');
        const balanceContainer = document.getElementById('balance-display-container');
        const balanceDisplay = document.getElementById('balance-display');
        
        if (!customerSelect || !godownSelect) return;
        
        const customerId = customerSelect.value;
        const customerType = '<?php echo htmlspecialchars((string)($getinvuser), ENT_QUOTES, 'UTF-8', false); ?>';
        const godownId = godownSelect.value;
        
        if (!customerId || !godownId) {
            if (balanceContainer) balanceContainer.style.display = 'none';
            if (productSection) productSection.style.display = 'block';
            return;
        }
        
        if (balanceDisplay && balanceContainer) {
            balanceContainer.style.display = 'block';
            balanceDisplay.innerHTML = `
                <div class="alert alert-info">
                    <i class="material-icons" style="vertical-align: middle; font-size: 20px;">hourglass_empty</i>
                    Checking advance balance...
                </div>
            `;
        }
        
        fetch('get-advance-balance.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: `customer_id=${encodeURIComponent(customerId)}&customer_type=${encodeURIComponent(customerType)}&to_user_id=${encodeURIComponent(godownId)}`
        })
        .then(response => {
            if (!response.ok) throw new Error('Network response was not ok');
            return response.json();
        })
        .then(data => {
            currentBalance = parseFloat(data.balance) || 0;
            isMandatory = data.is_mandatory || false;
            canProceed = data.can_proceed || false;
            
            if (balanceDisplay && balanceContainer) {
                if (!isMandatory) {
                    balanceContainer.style.display = 'none';
                    if (productSection) productSection.style.display = 'block';
                } else if (canProceed) {
                    balanceDisplay.innerHTML = `
                        <div class="alert alert-success" style="border-left: 4px solid #10b981;">
                            <i class="material-icons" style="vertical-align: middle; font-size: 24px; color: #10b981;">account_balance_wallet</i>
                            <strong>Available Advance Balance:</strong> ₹${currentBalance.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2})}
                            <br/><small style="color: #065f46;">Products can be added. Balance will be adjusted on invoice submission.</small>
                        </div>
                    `;
                    balanceContainer.style.display = 'block';
                    if (productSection) productSection.style.display = 'block';
                } else {
                    const userTypeLabel = customerType.replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
                    balanceDisplay.innerHTML = `
                        <div class="alert alert-danger" style="border-left: 4px solid #ef4444;">
                            <i class="material-icons" style="vertical-align: middle; font-size: 24px; color: #ef4444;">warning</i>
                            <strong>No Advance Balance Available!</strong>
                            <br/>${data.message || 'Please add advance payment before creating invoice.'}
                            <br/><small style="color: #991b1b;">
                                <strong>Note:</strong> ${userTypeLabel} invoices require advance payment. Current balance: ₹0.00
                            </small>
                            <br/><br/>
                            <a href="add-advance-payment.php" class="btn btn-primary btn-sm">
                                <i class="material-icons" style="font-size: 16px; vertical-align: middle;">add</i>
                                Add Advance Payment
                            </a>
                        </div>
                    `;
                    balanceContainer.style.display = 'block';
                    if (productSection) productSection.style.display = 'none';
                }
            }
        })
        .catch(error => {
            console.error('Balance check error:', error);
            if (balanceDisplay && balanceContainer) {
                balanceDisplay.innerHTML = `
                    <div class="alert alert-warning">
                        <i class="material-icons">error</i> Could not check balance. Please refresh and try again.
                    </div>
                `;
                balanceContainer.style.display = 'block';
                if (productSection) productSection.style.display = 'block';
            }
        });
    }
    
    document.addEventListener('DOMContentLoaded', function() {
        const customerSelect = document.querySelector('select[name="customer_id"]');
        const godownSelect = document.querySelector('select[name="godownid"]');
        
        if (customerSelect) {
            customerSelect.addEventListener('change', checkAdvanceBalance);
            $(customerSelect).on('select2:select', checkAdvanceBalance);
        }
        
        if (godownSelect) {
            godownSelect.addEventListener('change', function() {
                if (customerSelect && customerSelect.value) checkAdvanceBalance();
            });
        }
        
        <?php if(isset($_REQUEST['InvoiceID'])): ?>
        setTimeout(checkAdvanceBalance, 500);
        <?php endif; ?>
        
        if (customerSelect && customerSelect.value && godownSelect && godownSelect.value) {
            setTimeout(checkAdvanceBalance, 500);
        }
    });
    </script>
    
</body>
</html>
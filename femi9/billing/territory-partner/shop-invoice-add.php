<?php require_once __DIR__ . '/../shared/db-helpers.php';
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "tp", (int)$Login_user_IDvl, "shop_invoice_add", "add");
$_tpShowInvMobile = hasPortalFieldVisible($db_conn, 'tp', (int)$Login_user_IDvl, 'shop_invoice_add', 'mobile');
$_tpShowInvBank   = hasPortalFieldVisible($db_conn, 'tp', (int)$Login_user_IDvl, 'shop_invoice_add', 'bank');
date_default_timezone_set("Asia/Kolkata");
error_reporting(0);
include("config.php");
require_once __DIR__ . '/../shared/TpShopInvoiceActionRequest.php';
require_once("include/TpDistrictScope.php");
require_once("include/ShopInvoiceCategoryLock.php");
$tpAssignedDistricts = getTpAssignedDistricts($db_conn, (int)$Login_user_IDvl);

$getinvuser    = "shop";
$get_action    = $_REQUEST['action'] ?? '';
$_SESSION['ACTIONEDIT'] = $get_action;
$displaytitle      = "Invoice - Shop";
$lablenamedisplay  = "Shop Name";
$tablename         = "shop";
$invidprefix       = "CMPSHP";

// Brand-new invoice (no InvoiceID to resume/continue) always starts with a
// Napkin/Lumi Diaper chooser screen, same pattern as add-purchase-order.php's
// own type-chooser — picked once, upfront, before any form is shown at all,
// instead of the inline card inside the form. Resuming an existing invoice
// (InvoiceID set — e.g. "Continue Invoice" from a field order) is untouched:
// that flow still uses its own inline card/locked-badge further down.
// 2026-11-23, user-requested (mirror Purchase Order's exact UX).
$newOrderType = null;
if (!isset($_REQUEST['InvoiceID'])) {
    $requestedNewType = $_GET['type'] ?? null;
    if ($requestedNewType === 'napkin' || $requestedNewType === 'diaper') {
        $newOrderType = $requestedNewType;
    } else {
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo $displaytitle; ?> : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .apo-type-choice { display: flex; gap: 20px; flex-wrap: wrap; max-width: 640px; margin: 30px auto; }
        .apo-type-card {
            flex: 1; min-width: 240px; background: #fff; border: 2px solid #e5e7eb; border-radius: 14px;
            padding: 28px 22px; text-align: center; text-decoration: none; color: #1f2937; transition: all .2s;
        }
        .apo-type-card:hover { border-color: #667eea; box-shadow: 0 4px 16px rgba(102,126,234,.18); transform: translateY(-2px); color: #1f2937; }
        .apo-type-card .material-icons-outlined { font-size: 40px; color: #667eea; margin-bottom: 10px; }
        .apo-type-card .name { font-size: 18px; font-weight: 700; }
        .apo-type-card .desc { font-size: 12.5px; color: #6b7280; margin-top: 4px; }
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
                        <div class="page-description"><h1 style="margin:0;"><?php echo $displaytitle;?></h1></div>
                        <p style="color:#6b7280;margin-top:6px;">What kind of invoice is this?</p>
                        <div class="apo-type-choice">
                            <a href="?invuser=shop&type=napkin" class="apo-type-card">
                                <i class="material-icons-outlined">inventory_2</i>
                                <div class="name">Napkin</div>
                                <div class="desc">Femi9 Sanitary Napkin products</div>
                            </a>
                            <a href="?invuser=shop&type=diaper" class="apo-type-card">
                                <i class="material-icons-outlined">inventory_2</i>
                                <div class="name">Lumi Diaper</div>
                                <div class="desc">Lumi Baby Diaper products</div>
                            </a>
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
</body>
</html>
<?php
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo $displaytitle; ?> : <?php echo $business_name; ?></title>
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
    <link rel="icon" type="image/png" href="../../assets/images/neptune.png">
    <?php include("validate-scripts.php"); ?>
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
                    <div class="row">
                        <div class="col-md-12">
                            <div class="card">
                                <div class="card-body">

<?php if (isset($_REQUEST['AddedSuccess'])): ?><div class="alert alert-success">one product added success.</div><?php endif; ?>
<?php if (isset($_REQUEST['ItemAlreadyExists'])): ?><div class="alert alert-danger">invalid product, already exists.</div><?php endif; ?>
<?php if (isset($_REQUEST['InvalidStock'])): ?><div class="alert alert-danger">invalid qty, out of stock.</div><?php endif; ?>
<?php if (isset($_REQUEST['CategoryMismatch'])): ?><div class="alert alert-danger">This invoice already has a different Product Type. An invoice can only have Napkin OR Diaper products, not both.</div><?php endif; ?>
<?php if (isset($_REQUEST['DeleteSuccess'])): ?><div class="alert alert-danger">Deleted ! one product deleted success.</div><?php endif; ?>
<?php if (isset($_REQUEST['invoicealready'])): ?><div class="alert alert-danger">Invoice Number already exists!</div><?php endif; ?>
<?php if (isset($_REQUEST['InvoiceUpdatedSuccess'])): ?><div class="alert alert-success">Invoice Number Updated Success!.</div><?php endif; ?>
<?php if (isset($_REQUEST['DateUpdated'])): ?><div class="alert alert-success">Invoice date and shop saved.</div><?php endif; ?>
<?php if (isset($_SESSION['errorMessage'])): ?><div class="alert alert-danger"><?php echo htmlspecialchars($_SESSION['errorMessage']); unset($_SESSION['errorMessage']); ?></div><?php endif; ?>

<div class="page-title-modern">
    <div>
        <h1><i class="material-icons">receipt_long</i><?php if ($get_action == "edit") { echo "Update "; } ?><?php echo $displaytitle; ?></h1>
        <?php if ($newOrderType !== null): ?>
        <a href="shop-invoice-add.php?invuser=shop" style="font-size:12.5px;color:#6b7280;">Change order type</a>
        <?php endif; ?>
    </div>
    <a href="shop-manage-invoice.php" class="menu-link" title="Manage Invoices"><i class="material-icons">list</i></a>
</div>

<?php { ?>

<script type="text/javascript">
function showPrice(str) {
    if (str == "") { return; }
    if (window.XMLHttpRequest) { xmlhttp = new XMLHttpRequest(); }
    else { xmlhttp = new ActiveXObject("Microsoft.XMLHTTP"); }
    xmlhttp.onreadystatechange = function() {
        if (xmlhttp.readyState == 4 && xmlhttp.status == 200) {
            document.getElementById("txtHintPrice").innerHTML = xmlhttp.responseText;
            var mrpVal = document.getElementById("amount").getAttribute("data-mrp");
            var mrpField = document.getElementById("mrpDisplayField");
            if (mrpField) { mrpField.value = mrpVal ? ('MRP: ₹' + mrpVal) : ''; }
        }
    };
    var invuser = "<?php echo $getinvuser; ?>";
    xmlhttp.open("GET", "loadPrice.php?q=" + str + '&invuser=' + invuser, true);
    xmlhttp.send();
}
function totalkm() {
    var textValue1 = document.getElementById('amount').value;
    var textValue2 = document.getElementById('qty').value;
    document.getElementById('output').value = (textValue1 * textValue2);
}
// Product Type (Napkin/Diaper) narrows the Product dropdown to products of
// that category only — window.__tpProducts is set by whichever
// product-add-section block actually renders (edit-draft or new-invoice;
// only one of the two is ever on the page at once). 2026-11-20, user-requested.
function filterTpProductsByType(category) {
    var sel = document.getElementById('prIdSelect');
    if (!sel) { return; }
    sel.innerHTML = '';
    var ph = document.createElement('option');
    ph.value = '';
    ph.hidden = true;
    if (!category) {
        ph.textContent = 'Select Product Type first';
        sel.appendChild(ph);
        sel.disabled = true;
        return;
    }
    ph.textContent = 'Select Product';
    sel.appendChild(ph);
    (window.__tpProducts || []).forEach(function(p) {
        if (p.category === category) {
            var opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = p.name;
            sel.appendChild(opt);
        }
    });
    sel.disabled = false;
}

// Product Type card picker — a TP clicks Napkin or Diaper once (mirrors the
// Purchase Order page's own type-chooser cards); it stays highlighted,
// fills the hidden #prIdTypeSelect input the rest of this form already reads,
// filters the Product dropdown, and hides the "pick a type" prompt. A
// "change" link resets it, since nothing is actually saved until Add is
// clicked. Once an invoice already has its first item, the server locks the
// category for real (shop-invoice-action.php/shop-invoice-action2.php) and
// this chooser isn't rendered at all — a fixed badge shows instead.
// 2026-11-23, user-requested.
function pickTpProductType(wrapperId, category) {
    var wrapper = document.getElementById(wrapperId);
    if (!wrapper) { return; }
    wrapper.querySelectorAll('.tp-type-card').forEach(function(c) {
        c.classList.toggle('selected', c.getAttribute('data-type') === category);
    });
    var hidden = wrapper.querySelector('input[type="hidden"]');
    if (hidden) { hidden.value = category; }
    var changeLink = wrapper.querySelector('.tp-type-change');
    if (changeLink) { changeLink.style.display = ''; }
    filterTpProductsByType(category);
}
function resetTpProductType(wrapperId) {
    var wrapper = document.getElementById(wrapperId);
    if (!wrapper) { return; }
    wrapper.querySelectorAll('.tp-type-card').forEach(function(c) { c.classList.remove('selected'); });
    var hidden = wrapper.querySelector('input[type="hidden"]');
    if (hidden) { hidden.value = ''; }
    var changeLink = wrapper.querySelector('.tp-type-change');
    if (changeLink) { changeLink.style.display = 'none'; }
    filterTpProductsByType('');
}
</script>

<style type="text/css">
.tp-type-cards { display: flex; gap: 10px; flex-wrap: wrap; }
.tp-type-card {
    flex: 1; min-width: 110px; background: #fff; border: 2px solid #e5e7eb; border-radius: 9px;
    padding: 10px 12px; text-align: center; cursor: pointer; transition: all .15s ease; user-select: none;
}
.tp-type-card:hover { border-color: #93c5fd; }
.tp-type-card.selected { border-color: #2563eb; background: #eff6ff; box-shadow: 0 0 0 3px rgba(37,99,235,0.1); }
.tp-type-card .material-icons-outlined { font-size: 22px; color: #2563eb; }
.tp-type-card .tp-type-name { font-size: 13px; font-weight: 700; color: #1e293b; }
.tp-type-change { font-size: 11.5px; margin-top: 4px; display: none; }
.tp-type-locked-badge {
    display: inline-flex; flex-direction: row; flex-wrap: nowrap; align-items: center; justify-content: center;
    gap: 6px; background: #eff6ff; color: #1d4ed8; width: 100%; box-sizing: border-box;
    border: 2px solid #bfdbfe !important; border-radius: 9px !important; padding: 10px 14px !important;
    font-weight: 600; font-size: 14px !important; white-space: nowrap;
}
.tp-type-locked-badge .material-icons { font-size: 16px !important; line-height: 1; }
</style>

<style type="text/css">
body { font-family: 'Poppins', sans-serif; }

/* ── Alerts ── */
.alert { border-radius: 10px; border: none; padding: 15px 20px; margin-bottom: 20px; }
.alert-success { background: #d1fae5; color: #065f46; border-left: 4px solid #10b981; }
.alert-danger  { background: #fee2e2; color: #991b1b; border-left: 4px solid #ef4444; }

/* ── Page Title ── */
.page-title-modern {
    background: white; border: 2px solid #e5e7eb; border-radius: 12px;
    padding: 18px 24px; margin-bottom: 22px;
    display: flex; align-items: center; justify-content: space-between;
    box-shadow: 0 1px 3px rgba(0,0,0,0.05);
}
.page-title-modern h1 { color: #1e293b; font-size: 21px; font-weight: 700; margin: 0; display: flex; align-items: center; gap: 10px; }
.page-title-modern h1 i { color: #2563eb; font-size: 24px; }
.page-title-modern .menu-link {
    background: #2563eb; color: white; width: 38px; height: 38px;
    border-radius: 8px; display: flex; align-items: center; justify-content: center;
    text-decoration: none; font-size: 18px; transition: all 0.2s ease;
}
.page-title-modern .menu-link:hover { background: #1d4ed8; color: white; }

/* ── Form Sections ── */
.form-section {
    background: white; border: 2px solid #e5e7eb; border-radius: 14px;
    padding: 24px 28px; margin-bottom: 20px; box-shadow: 0 1px 4px rgba(0,0,0,0.06);
}
.section-header {
    color: #475569; font-size: 12.5px; font-weight: 600; text-transform: uppercase;
    letter-spacing: 0.5px; margin-bottom: 18px; display: flex; align-items: center;
    gap: 8px; padding-bottom: 12px; border-bottom: 2px solid #f1f5f9;
}
.section-header i { color: #2563eb; font-size: 18px; }
.form-label { font-weight: 600; color: #374151; margin-bottom: 8px; font-size: 13.5px; display: block; }
.form-control, .form-select, select.prinput, input.numberinput,
.product-add-grid input, .product-add-grid select {
    border: 2px solid #e5e7eb !important; border-radius: 9px !important; padding: 10px 14px !important;
    font-size: 14px !important; font-family: 'Poppins', sans-serif; transition: all 0.2s ease;
    box-sizing: border-box !important;
}
.form-control:focus, select.prinput:focus, input.numberinput:focus,
.product-add-grid input:focus, .product-add-grid select:focus {
    border-color: #2563eb !important; box-shadow: 0 0 0 3px rgba(37,99,235,0.1) !important; background: #fff !important;
    outline: none !important;
}

/* ── Product Add Section ── */
.product-add-section {
    background: #f8fafc; border: 2px dashed #cbd5e1; border-radius: 12px;
    padding: 18px; margin-top: 16px;
}
.product-add-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
    gap: 12px; align-items: end;
}
.product-add-grid .wide { grid-column: span 2; }
@media (max-width: 992px) { .product-add-grid .wide { grid-column: 1 / -1; } }
/* Mobile — phone widths. Bootstrap's col-md-* on the Invoice Details row
   already stacks to full width below 768px with no extra CSS, but the
   custom-grid "Add Product" section (not a Bootstrap grid) needed its own
   rule, and select2's own JS-computed width can overflow a narrow screen
   unless pinned to 100% explicitly. 2026-11-21, user-requested. */
@media (max-width: 576px) {
    .form-section, .product-add-section { padding: 14px; }
    .product-add-grid { grid-template-columns: 1fr; }
    .product-add-grid .wide { grid-column: 1 / -1; }
    .select2-container { max-width: 100% !important; }
}
.input-group-modern { display: flex; flex-direction: column; }
.input-group-modern label {
    font-size: 11.5px; color: #64748b; font-weight: 600; margin-bottom: 5px;
    text-transform: uppercase; letter-spacing: 0.4px;
}
/* #prIdTypeSelect (Product Type) is a plain <select class="form-control">,
   not Bootstrap's .form-select or select2's .prinput — neither of which
   paint a dropdown chevron, so it rendered as a bare text box with no
   visual cue it's a dropdown. Painted one explicitly rather than switching
   to .form-select, since this page's own padding override above
   (padding:10px 14px !important) would otherwise clip Bootstrap's chevron
   against the right edge.
   Same fix applied to the District/Shop Name selects on the Invoice Details
   row (#shopDistrictSelect[Edit], #customerSelect[Edit]) — their plain
   .form-control's native browser arrow was floating right next to the short
   placeholder text instead of pinned to the box's actual right edge on a
   narrow column. 2026-11-21, user-reported. */
#prIdTypeSelect, #shopDistrictSelect, #shopDistrictSelectEdit, #customerSelect, #customerSelectEdit {
    appearance: none; -webkit-appearance: none; -moz-appearance: none;
    background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%2364748b' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M2 5l6 6 6-6'/%3e%3c/svg%3e");
    background-repeat: no-repeat;
    background-position: right 12px center;
    background-size: 13px;
    padding-right: 34px !important;
}
/* Element-type selectors (not just .form-control) — loadPrice.php's AJAX
   response swaps #amount's markup for a bare, class-less <input>, so the
   styling hook has to key off being inside .product-add-grid, not a class
   that only exists on the initial page load. */
.product-add-grid .input-group-modern, .product-add-grid span {
    margin: 0 !important; float: none !important; width: 100% !important; display: flex; flex-direction: column;
}
.product-add-grid input, .product-add-grid select {
    margin: 0 !important; float: none !important; width: 100% !important;
}

.btn-add, #add {
    background: #10b981 !important; color: white !important; border: none !important; padding: 10px 18px;
    border-radius: 8px; font-weight: 500; display: inline-flex; align-items: center;
    gap: 6px; white-space: nowrap; font-family: 'Poppins', sans-serif; font-size: 14px;
}
.btn-add:hover, #add:hover, #add:focus { background: #059669 !important; color: white !important; }

/* ── Products Table ── */
.table-modern {
    background: white; border-radius: 12px; overflow: hidden;
    box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-top: 18px; border: 1px solid #f1f5f9;
}
.table-modern table { margin: 0; width: 100%; }
.table-modern thead { background: #f8fafc; }
.table-modern thead th {
    color: #475569; font-weight: 600; font-size: 11.5px; text-transform: uppercase;
    letter-spacing: 0.4px; padding: 12px 14px; border-bottom: 2px solid #e5e7eb; white-space: nowrap;
}
.table-modern tbody td, .table-modern tbody th {
    padding: 11px 14px; vertical-align: middle; border-bottom: 1px solid #f1f5f9;
    color: #1e293b; font-size: 13.5px;
}
.table-modern tbody tr:last-child td { border-bottom: none; }
.table-modern tbody tr:hover { background: #f8fafc; }

/* ── Summary Card ── */
.invoice-summary-card {
    background: white; border: 2px solid #e5e7eb; border-radius: 12px;
    padding: 22px; margin-top: 18px;
}
.invoice-summary-card p { margin-bottom: 12px; }
.invoice-summary-card p b { display: block; font-size: 12.5px; color: #64748b; font-weight: 600; margin-bottom: 5px; text-transform: uppercase; letter-spacing: 0.3px; }
.invoice-info-actions .btn-primary {
    background: #2563eb; border: none; padding: 11px 20px; border-radius: 8px; font-weight: 500;
}
.invoice-info-actions .btn-primary:hover { background: #1d4ed8; }

.curstockvl { width:100%; border-collapse:collapse; }
.curstockvl th { font-weight:bold; padding:5px; font-size:16px; color:blue; }
.curstockvl td { font-weight:bold; padding:5px; }
select:focus, input[type=number]:focus { background:#fff; }
</style>

<script>
// Declared unconditionally (not just inside the Edit-invoice branch below,
// where it used to live) — the Add-invoice flow's own loadShopsByDistrict()
// (further down this file) reads this same global, and on a brand new
// invoice (no ?InvoiceID=, so the Edit branch's <script> never renders) it
// was simply undefined. Referencing an undefined global throws inside that
// function's addGroup() forEach, which its own outer .catch() swallows with
// no console output at all — so Add's Shop Name dropdown silently stayed
// empty on every district change, with a fully successful fetch/JSON parse
// underneath it. Found 2026-12-22 via a TP-reported "no shop ever shows"
// report, confirmed by replaying the fetch + DOM-population logic by hand
// in the console (it worked once TP_SHOW_INV_MOBILE was simply omitted).
var TP_SHOW_INV_MOBILE = <?php echo $_tpShowInvMobile ? 'true' : 'false'; ?>;
</script>

<?php if (isset($_REQUEST['InvoiceID'])) {

    $Invoice_ID_encode = $_REQUEST['InvoiceID'];
    $Invoice_ID = base64_decode($_REQUEST['InvoiceID']);

    $result_InvoieDetails = mysqli_fetch_array(mysqli_query($db_conn, "SELECT * FROM user_invoice WHERE inv_id='".db_esc($Invoice_ID)."'"));

    // Receipt check
    $totalamount = $result_InvoieDetails["total"];
    $Total_Receipt_amount = mysqli_fetch_array(mysqli_query($db_conn, "SELECT SUM(received) FROM receipt WHERE inv_id='".db_esc($Invoice_ID)."'"))[0];
    $amount_received_fully = ($Total_Receipt_amount > 0 && $totalamount == $Total_Receipt_amount) ? "1" : "0";

    // order-to-invoice.php (the "Invoice" button on manage-orders.php) creates
    // invoices straight from a field visit with no manually-typed invoice
    // number yet. Until such an invoice is actually submitted (has a receipt —
    // same check manage-orders.php uses for "Continue" vs "Completed"), force
    // a blank, retype-and-duplicate-check Invoice Number field every time the
    // TP reopens it via "Continue Invoice", instead of remembering whatever
    // was typed on a previous visit.
    $stmtOrig = $db_conn->prepare("SELECT 1 FROM tp_orders WHERE invoiced_inv_id=? LIMIT 1");
    $stmtOrig->bind_param('s', $Invoice_ID);
    $stmtOrig->execute();
    $isFromFieldOrder = (bool)$stmtOrig->get_result()->fetch_assoc();
    $stmtOrig->close();

    // A DM-assigned order (not the TP's own field visit) gets a direct
    // qty/price/discount Edit on each line, instead of only Remove+re-Add —
    // the DM's suggested order is a starting point the TP should be able to
    // adjust in place.
    $stmtDm = $db_conn->prepare("SELECT 1 FROM tp_orders WHERE invoiced_inv_id=? AND assigned_by_ms_id IS NOT NULL LIMIT 1");
    $stmtDm->bind_param('s', $Invoice_ID);
    $stmtDm->execute();
    $isFromDmOrder = (bool)$stmtDm->get_result()->fetch_assoc();
    $stmtDm->close();

    $stmtRct = $db_conn->prepare("SELECT 1 FROM receipt WHERE inv_id=? LIMIT 1");
    $stmtRct->bind_param('s', $Invoice_ID);
    $stmtRct->execute();
    $hasReceipt = (bool)$stmtRct->get_result()->fetch_assoc();
    $stmtRct->close();

    $needs_inv_number = $isFromFieldOrder && !$hasReceipt;

    $CustomerID = $result_InvoieDetails['to_user_id'];
    $result_CUSTDetails = mysqli_fetch_array(mysqli_query($db_conn, "SELECT * FROM $tablename WHERE temp_id='".db_esc($CustomerID)."'"));

    // 'napkin'/'diaper' once this invoice already has an item of that type
    // (locked, no further choice); null while it still has zero items (free
    // choice via the card picker below); 'mixed' for a legacy invoice that
    // already has both (unrestricted, same as before this lock existed).
    $lockedCategory = getShopInvoiceLockedCategory($db_conn, $Invoice_ID);
?>

<form action="shop-invoice-action2.php" method="post" enctype="multipart/form-data">
<input type="hidden" name="inv_id" value="<?php echo htmlspecialchars((string)($Invoice_ID), ENT_QUOTES, 'UTF-8', false); ?>">
<input type="hidden" name="invuser" value="<?php echo $getinvuser; ?>">

<div class="form-section">
<div class="section-header"><i class="material-icons">edit_document</i>Invoice Details</div>
<div class="row g-3">
<?php
$totalcountitems = mysqli_fetch_array(mysqli_query($db_conn, "SELECT COUNT(*) AS n FROM user_invoice_items WHERE inv_id='".db_esc($Invoice_ID)."'"))['n'];
?>
<?php if ($totalcountitems == 0): ?>
<div class="col-md-3">
<label class="form-label">District *</label>
<select required name="shop_district_id" id="shopDistrictSelectEdit" class="form-control" onchange="loadShopsByDistrictEdit(this.value)">
<option value="" hidden>Select</option>
<?php foreach ($tpAssignedDistricts as $d) { ?>
<option value="<?php echo (int)$d['id']; ?>" <?php echo ((int)$result_CUSTDetails['district_id'] === (int)$d['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
<?php } ?>
</select>
</div>
<div class="col-md-3">
<label class="form-label"><?php echo $lablenamedisplay; ?>*</label>
<select name="customer_id" id="customerSelectEdit" class="form-control">
<option value="<?php echo htmlspecialchars((string)$CustomerID, ENT_QUOTES, 'UTF-8'); ?>" selected><?php echo htmlspecialchars((string)($result_CUSTDetails['name']), ENT_QUOTES, 'ISO-8859-1', false); ?><?php if ($_tpShowInvMobile): ?>, <?php echo htmlspecialchars((string)($result_CUSTDetails['mobile_number']), ENT_QUOTES, 'ISO-8859-1', false); ?><?php endif; ?></option>
</select>
<script>
var TP_SHOW_INV_MOBILE = <?php echo $_tpShowInvMobile ? 'true' : 'false'; ?>;
function loadShopsByDistrictEdit(districtId) {
    var sel = document.getElementById('customerSelectEdit');
    var current = sel.value;
    if (!districtId) { return; }
    sel.disabled = true;
    fetch('get-shop-list-by-district.php?district_id=' + encodeURIComponent(districtId))
        .then(function(r) { return r.json(); })
        .then(function(data) {
            sel.innerHTML = '';
            function addGroup(label, shops) {
                if (!shops.length) return;
                var grp = document.createElement('optgroup');
                grp.label = label;
                shops.forEach(function(s) {
                    var opt = document.createElement('option');
                    opt.value = s.temp_id;
                    opt.textContent = TP_SHOW_INV_MOBILE ? (s.name + ', ' + s.mobile) : s.name;
                    if (s.temp_id === current) { opt.selected = true; }
                    grp.appendChild(opt);
                });
                sel.appendChild(grp);
            }
            addGroup('Shops in this district', data.matched || []);
            addGroup('All my other shops', data.other || []);
            sel.disabled = false;
            // Select2 was initialized back on page load, when this select
            // only had the one placeholder option — its search index doesn't
            // reliably pick up optgroups appended straight to the DOM
            // afterwards, so a typed search (e.g. "Apple") could silently
            // miss real shops that were just added here. Destroy + rebuild
            // select2 on this element so its search always matches what's
            // actually in the DOM right now. 2026-12-05.
            var $sel = $(sel);
            if ($sel.hasClass('select2-hidden-accessible')) { $sel.select2('destroy'); }
            $sel.select2({ width: '100%' });
        })
        .catch(function() { sel.disabled = false; });
}
</script>
</div>
<?php else: ?>
<div class="col-md-6">
<label class="form-label"><?php echo $lablenamedisplay; ?>*</label>
<input type="hidden" name="customer_id" value="<?php echo htmlspecialchars((string)$CustomerID, ENT_QUOTES, 'UTF-8'); ?>">
<input type="text" class="form-control" readonly value="<?php echo htmlspecialchars((string)($result_CUSTDetails['name']), ENT_QUOTES, 'ISO-8859-1', false); ?>, <?php echo htmlspecialchars((string)($result_CUSTDetails['mobile_number']), ENT_QUOTES, 'ISO-8859-1', false); ?>">
</div>
<?php endif; ?>
<div class="col-md-6">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<label class="form-label">Invoice Date*</label>
<?php
// A draft continued here can have an empty date column (never set on
// first creation) — falling back to today keeps this consistent with the
// brand-new-invoice flow below, which always defaults to today too.
$editInvoiceDateVal = $result_InvoieDetails['date'] ?: date("Y-m-d");
// A submitted invoice dated outside the allowed window keeps its date;
// only drafts are moved into the window.
require_once __DIR__ . '/include/InvoiceDateWindow.php';
$keepSavedDate = !tpInvoiceDateAllowed($editInvoiceDateVal)
    && tpInvoiceIsSubmitted($db_conn, $Invoice_ID, (int)$Login_user_IDvl);
?>
<?php if ($keepSavedDate): ?>
<input id="editInvoiceDate" type="hidden" name="date" value="<?php echo htmlspecialchars($editInvoiceDateVal); ?>">
<input type="text" class="form-control" readonly value="<?php echo date("d-m-Y", strtotime($editInvoiceDateVal)); ?>">
<?php else: ?>
<input id="editInvoiceDate" type="date" name="date" value="<?php echo $editInvoiceDateVal; ?>" required class="form-control">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script>
// Same today-plus-4-days-back restriction as the brand-new-invoice
// date field further down this page — this used to be a plain readonly
// input instead, which left the date permanently stuck blank whenever a
// continued draft's date column was empty, since readonly blocks the
// native picker from ever committing a value into it.
// Never into the previous month: Math.max(1, ...) stops at the 1st.
var editToday = new Date();
var editInvoiceMinDate = new Date(editToday.getFullYear(), editToday.getMonth(), Math.max(1, editToday.getDate() - 2));
var editPicker = flatpickr("#editInvoiceDate", {
    dateFormat: "Y-m-d", altFormat: "d-m-Y", altInput: true,
    maxDate: "today", minDate: editInvoiceMinDate,
    disableMobile: true // the phone's native picker can ignore minDate
});
// A draft dated outside this window opens blank (and would save as
// 01-01-1970), so start it at today instead.
if (!editPicker.selectedDates.length) { editPicker.setDate("today"); }
</script>
<?php endif; ?>
<style>.flatpickr-alt-input { margin-bottom: 10px; }</style>
</div>
</div>

<div class="row g-3" style="margin-top:0;">
<div class="col-md-6">
<!-- Standalone header-only save: the Add-Product button further down only
     exists when amount_received_fully==0, and even then it forces picking a
     product/qty/price just to change the date. formnovalidate skips those
     required fields so this button always works on its own. -->
<button type="submit" name="updateHeaderOnly" value="1" formnovalidate class="btn btn-outline-primary" style="width:100%;"><i class="material-icons" style="font-size:18px;vertical-align:middle;">save</i> Save Date/Customer</button>
</div>
</div>

<?php if ($amount_received_fully == 0) { ?>
<div class="product-add-section">
<div class="section-header" style="border:none;padding-bottom:10px;margin-bottom:12px;"><i class="material-icons">add_shopping_cart</i>Add Product</div>
<div class="product-add-grid">
<div class="input-group-modern" id="prIdTypeWrapperEdit">
<label>Product Type *</label>
<?php if ($lockedCategory === 'napkin' || $lockedCategory === 'diaper'): ?>
<input type="hidden" name="prIdTypeSelect" id="prIdTypeSelect" value="<?php echo $lockedCategory; ?>">
<span class="tp-type-locked-badge"><i class="material-icons" style="font-size:18px;">lock</i><?php echo ucfirst($lockedCategory); ?></span>
<?php elseif ($lockedCategory === 'mixed'): ?>
<select required id="prIdTypeSelect" class="form-control" autofocus onchange="filterTpProductsByType(this.value)">
<option value="" hidden>Select</option>
<option value="napkin">Napkin</option>
<option value="diaper">Diaper</option>
</select>
<?php else: ?>
<input type="hidden" name="prIdTypeSelect" id="prIdTypeSelect" value="">
<div class="tp-type-cards">
<div class="tp-type-card" data-type="napkin" onclick="pickTpProductType('prIdTypeWrapperEdit','napkin')">
<i class="material-icons-outlined">inventory_2</i>
<div class="tp-type-name">Napkin</div>
</div>
<div class="tp-type-card" data-type="diaper" onclick="pickTpProductType('prIdTypeWrapperEdit','diaper')">
<i class="material-icons-outlined">inventory_2</i>
<div class="tp-type-name">Diaper</div>
</div>
</div>
<a href="#" class="tp-type-change" onclick="resetTpProductType('prIdTypeWrapperEdit');return false;">Change</a>
<?php endif; ?>
</div>
<div class="input-group-modern wide">
<label>Product</label>
<select required name="pr_id" id="prIdSelect" class="prinput" style="width:100%;" onchange="showPrice(this.value)" disabled>
<option value="" hidden>Select Product Type first</option>
</select>
<?php
// Not filtered by p.deleted_at (company's "inactive" flag) — that only
// blocks ordering FRESH stock of an inactive product; a TP with existing
// closing_qty > 0 must still be able to invoice it out. Confirmed 2026-09-05.
// Pre-filtered to the locked category when one applies — the card/badge
// above never offers the other type anyway, so there's nothing to filter
// client-side for the locked case; filterTpProductsByType() still runs for
// 'mixed' (free dropdown) and for the still-unlocked card-picker.
$__catFilterSql = ($lockedCategory === 'napkin' || $lockedCategory === 'diaper') ? " AND p.category = '" . db_esc($lockedCategory) . "'" : '';
$res_prods = mysqli_query($db_conn, "SELECT p.id, p.productName, p.category FROM products p INNER JOIN territory_partner_stock tps ON tps.product_id = p.id AND tps.territory_partner_id = '$Login_user_IDvl' AND tps.closing_qty > 0 WHERE (p.temp_id NOT LIKE 'NKS-%' OR p.temp_id IS NULL)$__catFilterSql ORDER BY p.id ASC");
$__tpProductsList = [];
while ($rp = mysqli_fetch_array($res_prods)) {
    $__tpProductsList[] = ['id' => $rp['id'], 'name' => $rp['productName'], 'category' => $rp['category']];
}
?>
<script>
window.__tpProducts = <?php echo json_encode($__tpProductsList); ?>;
<?php if ($lockedCategory === 'napkin' || $lockedCategory === 'diaper'): ?>
filterTpProductsByType(<?php echo json_encode($lockedCategory); ?>);
<?php endif; ?>
</script>
</div>
<div class="input-group-modern">
<label>Qty</label>
<input type="number" min="0" name="qty" id="qty" onkeyup="totalkm()" required placeholder="Qty" class="numberinput">
</div>
<div class="input-group-modern">
<label>Price</label>
<span id="txtHintPrice"><input type="number" min="0" name="amount" step="any" id="amount" onkeyup="totalkm()" required placeholder="Price"></span>
</div>
<div class="input-group-modern">
<label>MRP</label>
<input type="text" id="mrpDisplayField" placeholder="MRP" class="numberinput" onkeydown="return false;" onpaste="return false;">
</div>
<div class="input-group-modern">
<label>Total</label>
<input type="number" min="0" step="any" name="total" id="output" class="numberinput" required placeholder="Total">
</div>
<script>
function discamount() {
    var output = document.getElementById('output').value;
    var discountpercentae = document.getElementById('discountpercentae').value;
    document.getElementById('discountamount').value = (output * discountpercentae / 100).toFixed(2);
}
</script>
<div class="input-group-modern">
<label>Disc (%)</label>
<input type="number" min="0" step="any" id="discountpercentae" name="discount_percentage" onkeyup="discamount()" required placeholder="Disc(%)" class="numberinput">
</div>
<div class="input-group-modern">
<label>Disc (₹)</label>
<input type="number" min="0" id="discountamount" name="discount_amount" step="any" required placeholder="Disc(Rs.)" class="numberinput">
</div>
<div class="input-group-modern">
<button type="submit" name="addInvoice2" class="btn-add" id="add"><i class="material-icons" style="font-size:18px;">add</i>Add</button>
</div>
</div>
</div>
<?php } ?>

</div>
</form>

<!-- Items table -->
<div class="table-modern">
<div class="table-responsive">
<table class="table">
    <thead><tr>
        <th>#</th><th>Product Description</th><th>Qty</th><th>MRP</th><th>Shop Price</th>
        <th>Discount</th><th>Amount</th><th>GST</th><th>Total</th>
        <?php if ($amount_received_fully == 0) { ?><th></th><?php } ?>
    </tr></thead>
    <tbody>
<?php
$TotalAMount123 = 0; $CountProducts = 0; $rd = 0;
$res_items = mysqli_query($db_conn, "SELECT * FROM user_invoice_items WHERE inv_id='".db_esc($Invoice_ID)."' ORDER BY id DESC");
$CountProducts = mysqli_num_rows($res_items);
while ($ri = mysqli_fetch_array($res_items)) {
    $InV_Product_ID = $ri['pr_id'];
    $pr = mysqli_fetch_array(mysqli_query($db_conn, "SELECT * FROM products WHERE id='".db_esc($InV_Product_ID)."'"));
    $TotalAMount = $ri['total'];
    $TotalAMount123 += $TotalAMount;
    $ItemRowid = base64_encode($ri['id']);
?>
    <tr id="itemrow_<?php echo htmlspecialchars((string)($ri['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>">
        <th><?php echo ++$rd; ?></th>
        <td><?php echo htmlspecialchars((string)($pr['productName']), ENT_QUOTES, 'ISO-8859-1', false); ?></td>
        <?php
        $canEditLine  = $isFromDmOrder && $amount_received_fully == 0;
        // Shop Price stays editable on every invoice (not just DM-assigned
        // orders) as long as payment hasn't been fully received yet — TPs
        // need to be able to correct the price charged to a shop regardless
        // of how the invoice line originated.
        $canEditPrice = $amount_received_fully == 0;
        ?>
        <td>
            <?php if ($canEditLine) { ?>
            <input type="number" min="0" step="any" id="qty_<?php echo htmlspecialchars((string)($ri['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>"
                   value="<?php echo htmlspecialchars((string)($ri['qty']), ENT_QUOTES, 'ISO-8859-1', false); ?>"
                   onchange="saveLineEdit(<?php echo htmlspecialchars((string)($ri['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>, '<?php echo htmlspecialchars((string)($Invoice_ID_encode), ENT_QUOTES, 'UTF-8', false); ?>', '<?php echo $ItemRowid; ?>', '<?php echo $getinvuser; ?>')"
                   class="form-control form-control-sm" style="width:70px;">
            <?php } else { ?>
            <?php echo htmlspecialchars((string)($ri['qty']), ENT_QUOTES, 'ISO-8859-1', false); ?>
            <?php } ?>
        </td>
        <td class="text-muted">&#8377;<?php echo inr_format($pr['mrp'] ?? 0, 2); ?></td>
        <td>
            <?php if ($canEditPrice) { ?>
            <input type="number" min="0" step="any" id="price_<?php echo htmlspecialchars((string)($ri['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>"
                   value="<?php echo htmlspecialchars((string)($ri['amount']), ENT_QUOTES, 'ISO-8859-1', false); ?>"
                   onchange="saveLineEdit(<?php echo htmlspecialchars((string)($ri['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>, '<?php echo htmlspecialchars((string)($Invoice_ID_encode), ENT_QUOTES, 'UTF-8', false); ?>', '<?php echo $ItemRowid; ?>', '<?php echo $getinvuser; ?>', <?php echo (float)$ri['qty']; ?>, <?php echo (float)$ri['discount_amount']; ?>, <?php echo (float)$ri['gst_percentage']; ?>)"
                   class="form-control form-control-sm" style="width:80px;">
            <?php } else { ?>
            &#8377;<?php echo inr_format($ri['amount'], 2); ?>
            <?php } ?>
        </td>
        <td>
            <?php if ($canEditLine) { ?>
            <input type="number" min="0" step="any" id="discamt_<?php echo htmlspecialchars((string)($ri['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>"
                   value="<?php echo htmlspecialchars((string)($ri['discount_amount']), ENT_QUOTES, 'ISO-8859-1', false); ?>" placeholder="Rs."
                   onchange="saveLineEdit(<?php echo htmlspecialchars((string)($ri['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>, '<?php echo htmlspecialchars((string)($Invoice_ID_encode), ENT_QUOTES, 'UTF-8', false); ?>', '<?php echo $ItemRowid; ?>', '<?php echo $getinvuser; ?>')"
                   class="form-control form-control-sm" style="width:80px;">
            <div style="font-size:11px;color:#6b7280;">(<?php echo htmlspecialchars((string)($ri['discount_percentage']), ENT_QUOTES, 'ISO-8859-1', false); ?>%)</div>
            <?php } else { ?>
            <?php echo htmlspecialchars((string)($ri['discount_amount']), ENT_QUOTES, 'ISO-8859-1', false); ?>(<?php echo htmlspecialchars((string)($ri['discount_percentage']), ENT_QUOTES, 'ISO-8859-1', false); ?>%)
            <?php } ?>
        </td>
        <td>&#8377;<?php echo inr_format($ri['subtotal'], 2); ?></td>
        <td>
            <?php // GST % is derived from the product master (gst_type/gst%), not a
                  // TP-entered value, so it's shown read-only here regardless of
                  // whether the rest of the line is editable. ?>
            <input type="number" id="gstpct_<?php echo htmlspecialchars((string)($ri['id']), ENT_QUOTES, 'ISO-8859-1', false); ?>"
                   value="<?php echo htmlspecialchars((string)($ri['gst_percentage']), ENT_QUOTES, 'ISO-8859-1', false); ?>" readonly disabled
                   class="form-control form-control-sm" style="width:70px;background:#f3f4f6;">
            <div style="font-size:11px;color:#6b7280;">
                &#8377;<?php echo inr_format((float)$ri['gstamount_total'], 2); ?>
            </div>
        </td>
        <td align="right"><?php echo inr_format($TotalAMount, 2); ?></td>
        <?php if ($amount_received_fully == 0) { ?>
        <td>
        <?php
        $cnt_ret = mysqli_num_rows(mysqli_query($db_conn, "SELECT * FROM user_return_stock_items WHERE invnumber='".db_esc($Invoice_ID)."' AND prid='".db_esc($InV_Product_ID)."'"));
        // Still a draft (never submitted) — Remove is the TP's own call, no BDM approval needed.
        if ($cnt_ret > 0) { echo "<span id='cnlable'>-&nbsp;CN&nbsp;-</span>"; }
        elseif (!$hasReceipt) { ?>
        <a href="shop-del-inv-product.php?invid=<?php echo htmlspecialchars((string)($Invoice_ID_encode), ENT_QUOTES, 'UTF-8', false); ?>&&rowid=<?php echo $ItemRowid; ?>&&invuser=<?php echo $getinvuser; ?>&&actionremove" onclick="return confirm('You want to delete confirm?');"><span class="badge bg-danger">Remove</span></a>
        <?php } else {
        $removeReqStatus = tpShopInvoiceActionStatus($db_conn, (int)$Login_user_IDvl, $Invoice_ID, 'remove');
        if ($removeReqStatus === 'approved') { ?>
        <a href="shop-del-inv-product.php?invid=<?php echo htmlspecialchars((string)($Invoice_ID_encode), ENT_QUOTES, 'UTF-8', false); ?>&&rowid=<?php echo $ItemRowid; ?>&&invuser=<?php echo $getinvuser; ?>&&actionremove" onclick="return confirm('You want to delete confirm?');"><span class="badge bg-danger">Remove</span></a>
        <?php } elseif ($removeReqStatus === 'pending') { ?>
        <span class="badge badge-style-bordered badge-warning" title="Waiting for your Sales BDM to review">Pending Remove</span>
        <?php } else { ?>
        <button type="button" class="badge badge-style-bordered badge-primary request-shop-action-btn" style="border:none;cursor:pointer;" data-inv-id="<?php echo htmlspecialchars($Invoice_ID); ?>" data-action-type="remove">Request to Remove</button>
        <?php } } ?>
        </td>
        <?php } ?>
    </tr>
<?php } ?>
    </tbody>
</table>
</div></div>

<?php if ($isFromDmOrder || $amount_received_fully == 0) { ?>
<form id="rowEditForm" method="post" action="shop-invoice-item-edit.php" style="display:none;">
    <input type="hidden" name="invid" id="rf_invid">
    <input type="hidden" name="rowid" id="rf_rowid">
    <input type="hidden" name="invuser" id="rf_invuser">
    <input type="hidden" name="qty" id="rf_qty">
    <input type="hidden" name="amount" id="rf_amount">
    <input type="hidden" name="discount_amount" id="rf_discamt">
    <input type="hidden" name="gst_percentage" id="rf_gstpct">
</form>
<script>
// Click straight into Qty / Shop Price / Discount(Rs.) on a DM-assigned
// order's invoice and change it — saves itself the moment you leave the
// field, no separate Edit/Save step. Discount is rupees-only; the percentage
// shown underneath is derived and read-only. GST% is always read-only (it's
// derived from the product master's gst_type/gst%, not TP-entered) — its
// input is disabled but a disabled input's .value still reads out fine, so
// the existing rate round-trips on every save without needing a JS branch.
//
// On a non-DM invoice only the Shop Price field is an actual editable
// <input> (Qty/Discount stay plain text) — origQty/origDiscamt/origGstpct
// are the line's existing values, passed in so the save still round-trips
// the unedited fields correctly instead of finding no element and erroring.
function saveLineEdit(id, invid, rowid, invuser, origQty, origDiscamt, origGstpct) {
    var qtyEl     = document.getElementById('qty_' + id);
    var discamtEl = document.getElementById('discamt_' + id);
    var gstpctEl  = document.getElementById('gstpct_' + id);
    var qty     = qtyEl     ? qtyEl.value     : origQty;
    var price   = document.getElementById('price_' + id).value;
    var discamt = discamtEl ? discamtEl.value : origDiscamt;
    var gstpct  = gstpctEl  ? gstpctEl.value  : origGstpct;
    if (qty === '' || isNaN(qty)) { return; }
    if (price === '' || isNaN(price)) { return; }
    document.getElementById('rf_invid').value = invid;
    document.getElementById('rf_rowid').value = rowid;
    document.getElementById('rf_invuser').value = invuser;
    document.getElementById('rf_qty').value = qty;
    document.getElementById('rf_amount').value = price;
    document.getElementById('rf_discamt').value = discamt === '' ? 0 : discamt;
    document.getElementById('rf_gstpct').value = gstpct === '' ? 0 : gstpct;
    document.getElementById('rowEditForm').submit();
}
</script>
<?php } ?>

<?php if ($needs_inv_number): ?>
<script>
// Live duplicate check only — no separate save step and no page reload while
// typing. The number is just a normal field on the Submit Invoice form below;
// it gets validated and saved together with everything else on final submit.
function showInvoiceDuplicateReal(str) {
    var hint = document.getElementById('txtHintInvoiceReal');
    if (str == "") { hint.innerHTML = ""; return; }
    if (window.XMLHttpRequest) { xmlhttp = new XMLHttpRequest(); }
    else { xmlhttp = new ActiveXObject("Microsoft.XMLHTTP"); }
    xmlhttp.onreadystatechange = function() {
        if (xmlhttp.readyState == 4 && xmlhttp.status == 200) {
            hint.innerHTML = xmlhttp.responseText;
        }
    };
    xmlhttp.open("GET", "loadInvoiceNumberUSER.php?q=" + str + "&exclude=<?php echo urlencode($Invoice_ID); ?>", true);
    xmlhttp.send();
}
</script>
<?php endif; ?>

<!-- Submit form -->
<script>
function validateForm() {
    // Carries whatever date is currently showing in the "Invoice Date"
    // field further up this page (edited there, in the separate
    // shop-invoice-action2.php form) into THIS form's own submit — without
    // this, changing the date up top only ever took effect if "Save
    // Date/Customer" was clicked first; hitting this form's own Submit
    // button straight after editing the date silently kept the old date.
    // 2026-12-28, user-reported.
    var dateHidden = document.getElementById('finalUpdateDateHidden');
    var dateInput  = document.getElementById('editInvoiceDate');
    if (dateHidden && dateInput && dateInput.value) {
        dateHidden.value = dateInput.value;
    }
    const amountInput = document.getElementById('receivableamount');
    const amount = parseFloat(amountInput.value);
    const errorSpan = document.getElementById('error');
    if (isNaN(amount) || amount < 0) {
        errorSpan.style.display = 'inline';
        return false;
    } else {
        errorSpan.style.display = 'none';
        return true;
    }
}
</script>

<form action="shop-invoice-submit.php" method="post" enctype="multipart/form-data" onsubmit="return validateForm()">
<input type="hidden" name="update_invoice_date" id="finalUpdateDateHidden" value="">

<div class="invoice-summary-card">
<div class="row g-4">
<div class="col-lg-5">
<div class="invoice-info">
<p style="margin:0 0 4px;color:#64748b;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.3px;">Invoice Number</p>
<?php if ($needs_inv_number): ?>
<?php
require_once __DIR__ . '/include/InvoiceNumberSuggest.php';
// Continues THIS shop's own last invoice number (not the TP's numbering
// across all shops) — same per-shop convention as the brand-new-invoice
// form's suggestion further down this page. The shop is already fixed
// here (editing an existing invoice), so no AJAX round-trip is needed.
$suggested_inv_number_real = tp_suggest_next_invoice_number($db_conn, $Login_user_TYPEvl, $Login_user_IDvl, 'user_invoice', 'from_user_type', 'from_user_id', $invidprefix, $CustomerID);
// This shop may never have been invoiced by this TP before (no number to
// continue from) — fall back to the TP's own general numbering series
// (same one the brand-new-invoice form suggests) instead of leaving the
// field blank. 2026-12-28, user-reported.
if ($suggested_inv_number_real === '') {
    $suggested_inv_number_real = tp_suggest_next_invoice_number($db_conn, $Login_user_TYPEvl, $Login_user_IDvl, 'user_invoice', 'from_user_type', 'from_user_id', $invidprefix);
}
?>
<input type="text" name="invnumber" id="realInvNumber" data-auto-suggested="<?php echo htmlspecialchars($suggested_inv_number_real, ENT_QUOTES, 'UTF-8'); ?>" onkeyup="showInvoiceDuplicateReal(this.value)"
       onkeypress="restrictSpecialChars(event);"
       autofocus required class="form-control" style="background:#fffbea;"
       value="<?php echo htmlspecialchars($suggested_inv_number_real, ENT_QUOTES, 'UTF-8'); ?>"
       placeholder="Enter a unique invoice number">
<span id="txtHintInvoiceReal"></span>
<?php if ($suggested_inv_number_real !== ''): ?>
<script>showInvoiceDuplicateReal(<?php echo json_encode($suggested_inv_number_real); ?>);</script>
<?php endif; ?>
<?php else: ?>
<p style="font-weight:700;color:#1e293b;font-size:16px;margin-bottom:14px;">
<?php if ($get_action == "edit") { ?>
<a href="#" id="linkcaption" data-bs-toggle="modal" data-bs-target="#exampleModalLive"><?php echo htmlspecialchars((string)($result_InvoieDetails['inv_number']), ENT_QUOTES, 'ISO-8859-1', false); ?></a>
<?php } else { ?>
<?php echo htmlspecialchars((string)($result_InvoieDetails['inv_number']), ENT_QUOTES, 'ISO-8859-1', false); ?>
<?php } ?>
</p>
<?php endif; ?>
<p style="margin:0 0 4px;color:#64748b;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.3px;">Invoice Date</p>
<p style="font-weight:700;color:#1e293b;font-size:15px;" id="finalInvoiceDateDisplay"><?php echo date("d/M/Y", strtotime($result_InvoieDetails['date'])); ?></p>
</div>
</div>

<script>
// Keeps the date shown here in sync with the editable "Invoice Date" field
// further up the page — that field is server-rendered once at page load, so
// without this it kept showing the OLD date even after picking a new one,
// until the page was reloaded. 2026-12-28, user-reported.
(function () {
    var dateInput = document.getElementById('editInvoiceDate');
    var display = document.getElementById('finalInvoiceDateDisplay');
    if (!dateInput || !display) { return; }
    function syncDisplay() {
        if (!dateInput.value) { return; }
        var parts = dateInput.value.split('-');
        if (parts.length !== 3) { return; }
        var months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
        display.textContent = parts[2] + '/' + months[parseInt(parts[1], 10) - 1] + '/' + parts[0];
    }
    dateInput.addEventListener('change', syncDisplay);
    dateInput.addEventListener('input', syncDisplay);
})();
</script>

<?php
$unround_value = $TotalAMount123 + $result_InvoieDetails['courier_charges'];
$roundvalue    = round($unround_value);
$roundoff      = $roundvalue - $unround_value;

// Zero out invoice if items removed
if ($CountProducts == 0 && $result_InvoieDetails['sub_total'] > 0) {
    mysqli_query($db_conn, "UPDATE user_invoice SET sub_total='0',discount='0',total='0' WHERE inv_id='".db_esc($Invoice_ID)."'");
}
?>

<script>
function totalamount() {
    var roundtotal = <?php echo round($TotalAMount123); ?>;
    var cucharge   = parseFloat(document.getElementById('cucharge').value) || 0;
    var newtotal   = roundtotal + cucharge;
    document.getElementById('outputTotalamount').value = newtotal.toFixed(2);
    receiptamount();
}
</script>

<div class="col-lg-7"><div class="invoice-info">

<input type="hidden" name="invoice_id" value="<?php echo htmlspecialchars((string)($Invoice_ID), ENT_QUOTES, 'UTF-8', false); ?>">
<input type="hidden" name="SubTotal" value="<?php echo $TotalAMount123; ?>">

<p><b>Subtotal</b>
<input type="number" step="any" class="form-control" min="0" value="<?php echo $TotalAMount123; ?>" style="width:100%;" id="subtotal" disabled>
</p>

<input type="hidden" name="discount" value="0">

<input type="hidden" name="roundoff" value="<?php echo number_format($roundoff, 2, '.', ''); ?>">
<p><b>Round off</b>
<input type="number" min="0" class="form-control" step="any" value="<?php echo number_format($roundoff, 2, '.', ''); ?>" disabled>
</p>

<p><b>Courier Charges</b>
<input type="number" value="<?php echo htmlspecialchars((string)($result_InvoieDetails['courier_charges']), ENT_QUOTES, 'ISO-8859-1', false); ?>" name="courier_charges" min="0" required onkeyup="totalamount()" id="cucharge" class="form-control">
</p>

<p><b>Total</b>
<input type="number" min="0" class="form-control" step="any" value="<?php echo number_format($roundvalue, 2, '.', ''); ?>" id="outputTotalamount" disabled>
</p>

<?php
$result_ReceiptDetails = mysqli_fetch_array(mysqli_query($db_conn, "SELECT * FROM receipt WHERE inv_id='".db_esc($Invoice_ID)."' ORDER BY id ASC"));
$already_received = (float)(mysqli_fetch_array(mysqli_query($db_conn, "SELECT COALESCE(SUM(received),0) AS total_received FROM receipt WHERE inv_id='".db_esc($Invoice_ID)."'"))['total_received']);
$balance_due = max(0, (float)$roundvalue - $already_received);
?>

<script>
function receiptamount() {
    var totalbillamount = parseFloat(document.getElementById('outputTotalamount').value) || 0;
    var alreadyreceived = <?php echo number_format($already_received, 2, '.', ''); ?>;
    var balancedue      = totalbillamount - alreadyreceived;
    if (balancedue < 0) balancedue = 0;
    var receivedamount  = parseFloat(document.getElementById('receivedamount').value) || 0;
    var receivable      = balancedue - receivedamount;
    document.getElementById('receivableamount').value = receivable.toFixed(2);
    document.getElementById('receivedamount').setAttribute('max', balancedue.toFixed(2));
    document.getElementById('receivedamount').placeholder = 'Max: ' + balancedue.toFixed(2);
}
</script>

<?php if ($already_received > 0) { ?>
<p><b>Invoice Total</b>
<input type="number" step="any" class="form-control" style="width:100%;" value="<?php echo number_format($roundvalue, 2, '.', ''); ?>" disabled>
</p>
<p><b>Already Received</b>
<input type="number" step="any" class="form-control" style="width:100%;background:#d1fae5;" value="<?php echo number_format($already_received, 2, '.', ''); ?>" disabled>
</p>
<p><b>Balance Due</b>
<input type="number" step="any" class="form-control" style="width:100%;background:#fee2e2;font-weight:bold;" value="<?php echo number_format($balance_due, 2, '.', ''); ?>" disabled>
</p>
<?php } ?>

<p><b>Received Amount</b>
<input type="number" min="0" required step="any" max="<?php echo inr_format($balance_due, 2); ?>" id="receivedamount" class="form-control" style="width:100%;" onkeyup="receiptamount()" name="receivedamount" placeholder="Max: <?php echo inr_format($balance_due, 2); ?>">
</p>
<p><b>Receivable Amount</b>
<input type="number" min="0" id="receivableamount" class="form-control" readonly required style="width:100%;">
<span id="error" style="color:red;display:none;font-size:12px;">Value must be non-negative.</span>
</p>

<div class="bold">Received Method<span>
<select name="receipt_method" required class="form-control">
<?php if ($result_ReceiptDetails['receipt_method'] == NULL) { ?>
<option value="" hidden>Select</option>
<?php } else { ?>
<option value="<?php echo htmlspecialchars((string)($result_ReceiptDetails['receipt_method']), ENT_QUOTES, 'ISO-8859-1', false); ?>" hidden><?php echo htmlspecialchars((string)($result_ReceiptDetails['receipt_method']), ENT_QUOTES, 'ISO-8859-1', false); ?></option>
<?php } ?>
<option>--None--</option>
<option>Cash</option>
<option>UPI</option>
<?php if ($_tpShowInvBank): ?><option>Bank Transfer</option><?php endif; ?>
<option>Deposit</option>
</select>
</span></div>

<?php $show_remarks = $result_ReceiptDetails['receipt_remarks'] ?? ''; ?>
<div class="bold">Remarks<span>
<textarea name="receipt_remarks" class="form-control"><?php echo $show_remarks; ?></textarea>
</span></div>

<div style="clear:both;"></div>
<?php if ($amount_received_fully == 0) { ?>
<div class="invoice-info-actions">
<?php if ($CountProducts > 0) { ?>
<button class="btn btn-primary" type="submit" name="invoice-submit" style="width:100%;">Submit Invoice</button>
<?php } ?>
</div>
<?php } else { ?>
<span class='badge badge-style-bordered badge-success'>Not editable ! Fully Paid Invoices</span>
<?php } ?>

</form>
</div></div>
</div></div>

<?php } else { // New invoice form ?>

<form action="shop-invoice-action.php" method="post" enctype="multipart/form-data">
<?php
function GeraHashInv($qtd) {
    $chars = '123456789';
    $len = strlen($chars) - 1;
    $hash = '';
    for ($x = 1; $x <= $qtd; $x++) { $hash .= substr($chars, rand(0, $len), 1); }
    return $hash;
}
$inv_randum_number = GeraHashInv(10);
$randum_number     = GeraHashInv(3);
$inv_id = $inv_randum_number . $invidprefix . date("dmygis");

require_once __DIR__ . '/include/InvoiceNumberSuggest.php';
$suggested_inv_number = tp_suggest_next_invoice_number($db_conn, $Login_user_TYPEvl, $Login_user_IDvl, 'user_invoice', 'from_user_type', 'from_user_id', $invidprefix);
?>
<input type="hidden" name="randum_number" value="<?php echo $randum_number; ?>">
<input type="hidden" name="inv_id" value="<?php echo $inv_id; ?>">
<input type="hidden" name="invuser" value="<?php echo $getinvuser; ?>">

<div class="form-section">
<div class="section-header"><i class="material-icons">edit_document</i>Invoice Details</div>

<script type="text/javascript">
function showInvoiceDuplicate(str) {
    if (str == "") { return; }
    if (window.XMLHttpRequest) { xmlhttp = new XMLHttpRequest(); }
    else { xmlhttp = new ActiveXObject("Microsoft.XMLHTTP"); }
    xmlhttp.onreadystatechange = function() {
        if (xmlhttp.readyState == 4 && xmlhttp.status == 200) {
            document.getElementById("txtHintInvoice").innerHTML = xmlhttp.responseText;
        }
    };
    xmlhttp.open("GET", "loadInvoiceNumberUSER.php?q=" + str, true);
    xmlhttp.send();
}
</script>

<div class="row g-3">
<div class="col-md-4">
<label class="form-label">Invoice Number *</label>
<input type="text" id="inv_number" data-auto-suggested="<?php echo htmlspecialchars($suggested_inv_number, ENT_QUOTES, 'UTF-8'); ?>" onkeyup="showInvoiceDuplicate(this.value)" name="inv_number" value="<?php echo htmlspecialchars($suggested_inv_number, ENT_QUOTES, 'UTF-8'); ?>" autofocus required onkeypress="restrictSpecialChars(event)" class="form-control">
<span id="txtHintInvoice"></span>
<?php if ($suggested_inv_number !== ''): ?>
<script>showInvoiceDuplicate(<?php echo json_encode($suggested_inv_number); ?>);</script>
<?php endif; ?>
</div>
<div class="col-md-2">
<label class="form-label">District *</label>
<select required name="shop_district_id" id="shopDistrictSelect" class="form-control" onchange="loadShopsByDistrict(this.value)">
<option value="" hidden>Select</option>
<?php foreach ($tpAssignedDistricts as $d) { ?>
<option value="<?php echo (int)$d['id']; ?>"><?php echo htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
<?php } ?>
</select>
</div>
<div class="col-md-2">
<label class="form-label"><?php echo $lablenamedisplay; ?>*</label>
<select required name="customer_id" id="customerSelect" class="form-control" disabled>
<option value="" hidden>Select District first</option>
</select>
<small id="pendingOrderHint" class="text-muted" style="display:none;">Shops with a pending field order aren't listed — invoice them from <a href="manage-orders.php">Manage Orders</a> instead.</small>
<script>
// District picks which of this TP's shops sort to the top (a 2026-11-20
// cascade, added for a TP whose Firka assignments span more than one
// district) — NOT which ones are shown at all. get-shop-list-by-district.php
// always returns every one of this TP's own shops, split into 'matched'
// (district_id = the clicked district) and 'other' (everything else),
// because shop.district_id is confirmed stale for a large share of the TP
// base (a TP reassigned to a different Firka keeps her old shops' old
// district_id) — filtering those out entirely was hiding real,
// invoiceable shops. 2026-11-21.
function loadShopsByDistrict(districtId) {
    var sel = document.getElementById('customerSelect');
    var hint = document.getElementById('pendingOrderHint');
    sel.innerHTML = '<option value="" hidden>Select</option>';
    if (!districtId) { sel.disabled = true; hint.style.display = 'none'; return; }
    sel.disabled = true;
    fetch('get-shop-list-by-district.php?district_id=' + encodeURIComponent(districtId))
        .then(function(r) { return r.json(); })
        .then(function(data) {
            function addGroup(label, shops) {
                if (!shops.length) return;
                var grp = document.createElement('optgroup');
                grp.label = label;
                shops.forEach(function(s) {
                    var opt = document.createElement('option');
                    opt.value = s.temp_id;
                    opt.textContent = TP_SHOW_INV_MOBILE ? (s.name + ', ' + s.mobile + ', ' + s.address) : (s.name + ', ' + s.address);
                    grp.appendChild(opt);
                });
                sel.appendChild(grp);
            }
            addGroup('Shops in this district', data.matched || []);
            addGroup('All my other shops', data.other || []);
            sel.disabled = false;
            hint.style.display = '';
            // Same Select2 stale-search-index issue as the Edit-form version
            // of this cascade — destroy + rebuild so searching (e.g. "Apple")
            // always matches every option actually in the DOM right now.
            // 2026-12-05.
            var $sel = $(sel);
            if ($sel.hasClass('select2-hidden-accessible')) { $sel.select2('destroy'); }
            $sel.select2({ width: '100%' });
        })
        .catch(function() { sel.disabled = false; });
}
// Once a shop is actually picked, refine the invoice number suggestion to
// continue THAT shop's own last invoice number (the server-side render only
// knows the TP-wide suggestion at that point, since no shop is chosen yet).
// Only overwrites the field if the TP hasn't already typed something else in
// themselves. 2026-12-23, user-requested.
$('#customerSelect').on('change', function() {
    var shopId = this.value;
    var invField = document.getElementById('inv_number');
    var prevSuggested = invField.getAttribute('data-auto-suggested') || '';
    if (!shopId || (invField.value !== '' && invField.value !== prevSuggested)) { return; }
    fetch('get-next-invoice-number.php?shop_id=' + encodeURIComponent(shopId))
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (!data.suggested) { return; }
            invField.value = data.suggested;
            invField.setAttribute('data-auto-suggested', data.suggested);
            showInvoiceDuplicate(data.suggested);
        })
        .catch(function() {});
});
</script>
</div>
<div class="col-md-4">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<label class="form-label">Invoice Date*</label>
<input id="bookingDate" type="date" name="date" value="<?php echo date("Y-m-d"); ?>" required class="form-control">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script>
// Invoice date can only be today or up to 4 days back, and never in the
// previous month — no older backdating allowed. altInput swaps in a
// flatpickr-controlled text field in place of the native type="date"
// widget — without it, the browser's own calendar icon still opens its
// native picker (which ignores minDate/maxDate entirely) alongside
// flatpickr's, letting any date through. disableMobile stops the same
// native picker being used on phones.
var today = new Date();
var invoiceMinDate = new Date(today.getFullYear(), today.getMonth(), Math.max(1, today.getDate() - 2));
var invoiceDateOpts = {
    dateFormat: "Y-m-d", altFormat: "d-m-Y", altInput: true,
    maxDate: "today", minDate: invoiceMinDate, disableMobile: true
};
flatpickr("#bookingDate", invoiceDateOpts);
</script>
<style>.flatpickr-alt-input { margin-bottom: 10px; }</style>
</div>
</div>

<div class="product-add-section">
<div class="section-header" style="border:none;padding-bottom:10px;margin-bottom:12px;"><i class="material-icons">add_shopping_cart</i>Add Product</div>
<div class="product-add-grid">
<div class="input-group-modern" id="prIdTypeWrapperNew">
<label>Product Type *</label>
<input type="hidden" name="prIdTypeSelect" id="prIdTypeSelect" value="<?php echo htmlspecialchars($newOrderType); ?>">
<span class="tp-type-locked-badge"><i class="material-icons" style="font-size:18px;">lock</i><?php echo ucfirst($newOrderType); ?></span>
</div>
<div class="input-group-modern wide">
<label>Product</label>
<select required name="pr_id" id="prIdSelect" style="width:100%;" onchange="showPrice(this.value);" class="prinput">
<option value="" hidden>Select Product</option>
</select>
<?php
// Not filtered by p.deleted_at (company's "inactive" flag) — that only
// blocks ordering FRESH stock of an inactive product; a TP with existing
// closing_qty > 0 must still be able to invoice it out. Confirmed 2026-09-05.
// Already pre-filtered to $newOrderType — chosen upfront on the standalone
// chooser screen above (shop-invoice-add.php's own gate), not a free choice
// here any more. 2026-11-23.
$res_prods = mysqli_query($db_conn, "SELECT p.id, p.productName, p.category FROM products p INNER JOIN territory_partner_stock tps ON tps.product_id = p.id AND tps.territory_partner_id = '$Login_user_IDvl' AND tps.closing_qty > 0 WHERE (p.temp_id NOT LIKE 'NKS-%' OR p.temp_id IS NULL) AND p.category = '" . db_esc($newOrderType) . "' ORDER BY p.id ASC");
$__tpProductsList = [];
while ($rp = mysqli_fetch_array($res_prods)) {
    $__tpProductsList[] = ['id' => $rp['id'], 'name' => $rp['productName'], 'category' => $rp['category']];
}
?>
<script>
window.__tpProducts = <?php echo json_encode($__tpProductsList); ?>;
filterTpProductsByType(<?php echo json_encode($newOrderType); ?>);
</script>
</div>
<div class="input-group-modern">
<label>Qty</label>
<input type="number" min="0" name="qty" id="qty" onkeyup="totalkm()" required placeholder="Qty" class="numberinput">
</div>
<div class="input-group-modern">
<label>Price</label>
<span id="txtHintPrice"><input type="number" min="0" name="amount" step="any" id="amount" onkeyup="totalkm()" required placeholder="Price"></span>
</div>
<div class="input-group-modern">
<label>MRP</label>
<input type="text" id="mrpDisplayField" placeholder="MRP" class="numberinput" onkeydown="return false;" onpaste="return false;">
</div>
<div class="input-group-modern">
<label>Total</label>
<input type="number" min="0" step="any" name="total" id="output" required placeholder="Total" class="numberinput">
</div>
<script>
function discamount() {
    var output = document.getElementById('output').value;
    var discountpercentae = document.getElementById('discountpercentae').value;
    document.getElementById('discountamount').value = (output * discountpercentae / 100).toFixed(2);
}
</script>
<div class="input-group-modern">
<label>Disc (%)</label>
<input type="number" min="0" step="any" id="discountpercentae" name="discount_percentage" onkeyup="discamount()" required placeholder="Disc(%)" class="numberinput">
</div>
<div class="input-group-modern">
<label>Disc (₹)</label>
<input type="number" min="0" id="discountamount" name="discount_amount" step="any" required placeholder="Disc(Rs.)" class="numberinput">
</div>
<div class="input-group-modern">
<span id="txtHintstock">
<button type="submit" name="addInvoice" class="btn-add" id="add"><i class="material-icons" style="font-size:18px;">add</i>Add</button>
</span>
</div>
</div>
</div>

</div>
</form>

<?php } // end new/existing ?>

<?php } // end stock check ?>

                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Invoice number edit modal (shown in edit mode) -->
<div class="modal fade" id="exampleModalLive" tabindex="-1" aria-labelledby="exampleModalLiveLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Update Invoice Number<br/><?php echo $result_InvoieDetails['inv_number'] ?? ''; ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="post" onsubmit="return confirm('Please make a confirm!');" enctype="multipart/form-data" action="update_invoice_action.php">
                <input type="hidden" name="invuser"   value="<?php echo htmlspecialchars((string)($_REQUEST['invuser']   ?? ''), ENT_QUOTES, 'UTF-8', false); ?>">
                <input type="hidden" name="InvoiceID" value="<?php echo htmlspecialchars((string)($_REQUEST['InvoiceID'] ?? ''), ENT_QUOTES, 'UTF-8', false); ?>">
                <input type="hidden" name="action"    value="<?php echo htmlspecialchars((string)($_REQUEST['action']    ?? ''), ENT_QUOTES, 'UTF-8', false); ?>">
                <input type="hidden" name="gid"       value="<?php echo htmlspecialchars((string)($_REQUEST['gid']       ?? ''), ENT_QUOTES, 'UTF-8', false); ?>">
                <input type="hidden" name="redirurl"  value="shop-invoice-add">
                <input type="hidden" name="tblenme"   value="1">
                <div class="example-content" style="padding:20px;">
                    <div class="form-floating mb-3">
                        <input type="text" name="invnumber" placeholder="Invoice Number" class="form-control" required onkeypress="restrictSpecialChars(event)">
                        <label>Invoice Number</label>
                    </div>
                    <button type="submit" name="updateInvoiceNum" class="btn btn-primary"><i class="material-icons">update</i>Update</button>
                </div>
            </form>
        </div>
    </div>
</div>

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
<script>
// select2.js's blanket $('select').select2() (loaded just above) wasn't
// rendering a visible select2 widget for #prIdTypeSelect — found no
// override anywhere else in this page, so most likely its 2-option list +
// the .input-group-modern flex-column wrapper left it with no resolvable
// width at the moment the blanket call ran. Forced an explicit
// re-init here, after that script has already run, with width:'100%' and
// the search box turned off (a 2-option list doesn't need search, same
// idea as a plain native select) — this guarantees the same dropdown
// chevron the other select2 fields on this page already show, instead of
// depending on the blanket call picking it up correctly. 2026-11-21,
// user-reported the icon was missing.
// #prIdTypeSelect is a hidden <input> (not a <select>) whenever the Product
// Type is already locked or driven by the card picker instead of a plain
// dropdown (see the Product Type card/badge above, 2026-11-23) — select2
// only applies to the remaining 'mixed'-invoice case, which still uses a
// real <select>.
$('#prIdTypeSelect').filter('select').each(function () {
    var $s = $(this);
    if ($s.hasClass('select2-hidden-accessible')) { $s.select2('destroy'); }
    $s.select2({ width: '100%', minimumResultsForSearch: Infinity });
});
</script>
<script>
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

<script src="../../assets/js/tp-ai-order-agent.js"></script>
<script>
if (document.querySelector('select[name="pr_id"]')) {
    // Only fills Product + Qty and triggers the page's own showPrice()/
    // totalkm() — price, MRP, total and discount still need the TP's own
    // review before clicking "Add", same as if they'd picked manually.
    TpAiOrderAgent.init({
        flow: 'invoice',
        productSelectSelector: 'select[name="pr_id"]',
        qtyInputSelector: '#qty',
        endpoint: 'ai-order-agent.php',
    });
}
</script>
</body>
</html>

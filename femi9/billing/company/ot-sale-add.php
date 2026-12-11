<?php
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ot_channels');
require_once("include/GodownAccess.php");
include("config.php");
date_default_timezone_set("Asia/Kolkata");

// ---------------------------------------------------------------
// Cleanup: Delete orphan invoices with total=0 (no line items)
// Using prepared statements to prevent SQL injection
// ---------------------------------------------------------------
$stmt_orphan = $db_conn->prepare(
    "SELECT tempid FROM ot_sales_invoice WHERE total = '0'"
);
$stmt_orphan->execute();
$result_orphan = $stmt_orphan->get_result();

$orphan_tempids = [];
while ($row = $result_orphan->fetch_assoc()) {
    $orphan_tempids[] = $row['tempid'];
}
$stmt_orphan->close();

if (!empty($orphan_tempids)) {
    $placeholders = implode(',', array_fill(0, count($orphan_tempids), '?'));
    $types = str_repeat('s', count($orphan_tempids));

    // Find which orphan tempids have no sales rows
    $stmt_check = $db_conn->prepare(
        "SELECT tempid FROM ot_sales WHERE tempid IN ($placeholders)"
    );
    $stmt_check->bind_param($types, ...$orphan_tempids);
    $stmt_check->execute();
    $result_check = $stmt_check->get_result();

    $has_sales = [];
    while ($row = $result_check->fetch_assoc()) {
        $has_sales[$row['tempid']] = true;
    }
    $stmt_check->close();

    $to_delete = array_filter($orphan_tempids, fn($tid) => !isset($has_sales[$tid]));

    if (!empty($to_delete)) {
        $del_placeholders = implode(',', array_fill(0, count($to_delete), '?'));
        $del_types = str_repeat('s', count($to_delete));
        $stmt_del = $db_conn->prepare(
            "DELETE FROM ot_sales_invoice WHERE tempid IN ($del_placeholders)"
        );
        $stmt_del->bind_param($del_types, ...$to_delete);
        $stmt_del->execute();
        $stmt_del->close();
    }
}

// ---------------------------------------------------------------
// Generate secure temp ID
// ---------------------------------------------------------------
function generateTempId(): string {
    $chars = '123456789';
    $rand3 = '';
    for ($i = 0; $i < 3; $i++) {
        $rand3 .= $chars[random_int(0, strlen($chars) - 1)];
    }
    $date = date('dmy');
    $time = date('gis');
    return $rand3 . 'RTST/' . $date . '/' . $time;
}

$tempid       = generateTempId();
$inv_randum_no = substr($tempid, 0, 3);

// ---------------------------------------------------------------
// Fetch category list for wallet-eligible categories check
// Used in JS to show/hide wallet field
// ---------------------------------------------------------------
$wallet_categories = ['website', 'id concept']; // Add exact category names here
$wallet_cats_json  = json_encode(array_map('strtolower', $wallet_categories));

// ---------------------------------------------------------------
// Fetch product list (once, reuse in table row)
// ---------------------------------------------------------------
$stmt_products = $db_conn->prepare("SELECT id, productName, category FROM products WHERE (temp_id NOT LIKE 'NKS-%' OR temp_id IS NULL) ORDER BY productName ASC");
$stmt_products->execute();
$all_products = $stmt_products->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt_products->close();

// ---------------------------------------------------------------
// Fetch category list based on user type
// ---------------------------------------------------------------
$usertype   = $Result_Log_users_Dtails134['usertype'] ?? '';
$login_user = $_SESSION['LOGIN_USER'] ?? '';
// Admin, finance and normal users (sub-users created under admin) only see
// coupon/mobile/GST/order+ship date for website / id concept
$hideExtraFields = in_array($usertype, ['admin', 'finance', 'users'], true);
$categories = [];

if ($usertype === 'admin') {
    $stmt_cat = $db_conn->prepare("SELECT cat FROM ot_cat ORDER BY cat ASC");
    $stmt_cat->execute();
    $res_cat = $stmt_cat->get_result();
    while ($row = $res_cat->fetch_assoc()) {
        $categories[] = $row['cat'];
    }
    $stmt_cat->close();
} else {
    $stmt_cat = $db_conn->prepare(
        "SELECT oc.cat FROM admin_log_ot alo
         JOIN ot_cat oc ON oc.id = alo.ot_cat
         WHERE alo.username = ?"
    );
    $stmt_cat->bind_param('s', $login_user);
    $stmt_cat->execute();
    $res_cat = $stmt_cat->get_result();
    while ($row = $res_cat->fetch_assoc()) {
        $categories[] = $row['cat'];
    }
    $stmt_cat->close();
}

// ---------------------------------------------------------------
// Fetch godown list
// ---------------------------------------------------------------
$stmt_godown = $db_conn->prepare("SELECT id, gname FROM company_godown WHERE " . godown_finance_filter_sql($db_conn) . " ORDER BY id ASC");
$stmt_godown->execute();
$all_godowns = $stmt_godown->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt_godown->close();

// ---------------------------------------------------------------
// Fetch active physical warehouses (godowns) list
// ---------------------------------------------------------------
$stmt_warehouse = $db_conn->prepare("SELECT id, code, name FROM warehouses WHERE is_active = 1 ORDER BY code ASC");
$stmt_warehouse->execute();
$all_warehouses = $stmt_warehouse->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt_warehouse->close();

// ---------------------------------------------------------------
// Fetch state list
// ---------------------------------------------------------------
$stmt_states = $db_conn->prepare("SELECT id, st_name FROM state ORDER BY st_name ASC");
$stmt_states->execute();
$all_states = $stmt_states->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt_states->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Add OT Sales : <?php echo htmlspecialchars($business_name, ENT_QUOTES, 'UTF-8'); ?></title>

    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@100;300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/plugins/highlight/styles/github-gist.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png">
    <style>
        /* Wallet field hidden by default */
        #walletAmountGroup { display: none; }
        #grandTotalDisplay {
            font-size: 1.2rem;
            font-weight: 600;
            color: #0d6efd;
            padding: 8px 0;
        }
        #grandTotalDisplay span { color: #198754; }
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

                    <div class="row">
                        <div class="col">
                            <div class="page-description">
                                <h1>
                                    <table class="headertble">
                                        <tr>
                                            <td>Add OT Sales</td>
                                            <td><a href="ot-sale-view" title="Manage OT Sales">&#9776;</a></td>
                                        </tr>
                                    </table>
                                </h1>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-12">
                            <div class="card">
                                <div class="card-body">

                                    <?php
                                    // ------- Flash messages (XSS-safe) -------
                                    foreach (['errorMessageOT', 'errorMessage'] as $sessKey):
                                        if (isset($_SESSION[$sessKey])):
                                            $flashMsg = htmlspecialchars($_SESSION[$sessKey], ENT_QUOTES, 'UTF-8');
                                            $isOT     = ($sessKey === 'errorMessageOT');
                                    ?>
                                    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
                                    <script>
                                        Swal.fire({
                                            icon: 'error',
                                            title: '<?= $isOT ? 'Stock Error' : 'Warning' ?>',
                                            text: '<?= $flashMsg ?>',
                                            confirmButtonText: 'OK'
                                        });
                                    </script>
                                    <?php
                                            unset($_SESSION[$sessKey]);
                                            if ($isOT) unset($_SESSION['sucMessage']);
                                        endif;
                                    endforeach;
                                    ?>

                                    <?php include("validate-scripts.php"); ?>

                                    <form action="ot-sale-action" method="post"
                                          enctype="multipart/form-data" id="otSaleForm"
                                          onsubmit="return confirmOtSaleSubmit();"
                                          onkeydown="if (event.key === 'Enter' && event.target.tagName === 'INPUT' && event.target.type !== 'submit') { event.preventDefault(); }">

                                        <!-- Hidden fields -->
                                        <input type="hidden" name="tempid"      value="<?= htmlspecialchars($tempid, ENT_QUOTES) ?>">
                                        <input type="hidden" name="randumnumber" value="<?= htmlspecialchars($inv_randum_no, ENT_QUOTES) ?>">
                                        <input type="hidden" name="username"    value="<?= htmlspecialchars($login_user, ENT_QUOTES) ?>">
                                        <input type="hidden" name="usertype"    value="<?= htmlspecialchars($usertype, ENT_QUOTES) ?>">
                                        <input type="hidden" name="admin_state_id" value="<?= htmlspecialchars($Config_Admin_State ?? '', ENT_QUOTES) ?>">

                                        <div class="example-container">
                                            <div class="example-content">

                                                <!-- Company / Godown -->
                                                <label class="form-label">Company Profile *</label>
                                                <select required name="godownid" id="godownid" autofocus class="form-control"
                                                        onchange="checkOpeningStock(this.value); handleCompanyChange();">
                                                    <option value="" hidden>Select</option>
                                                    <?php foreach ($all_godowns as $gd): ?>
                                                        <option value="<?= (int)$gd['id'] ?>">
                                                            <?= htmlspecialchars($gd['gname'], ENT_QUOTES) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <br>

                                                <!-- Godown (physical warehouse) -->
                                                <label class="form-label">Godown (physical)</label>
                                                <select name="warehouse_id" class="form-control">
                                                    <option value="">— Not tracked —</option>
                                                    <?php foreach ($all_warehouses as $wh): ?>
                                                        <option value="<?= (int)$wh['id'] ?>">
                                                            <?= htmlspecialchars($wh['code'], ENT_QUOTES, 'UTF-8') ?><?= $wh['name'] ? ' - ' . htmlspecialchars($wh['name'], ENT_QUOTES, 'UTF-8') : '' ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <br>

                                                <!-- State -->
                                                <label class="form-label">State Name *</label>
                                                <select required name="state_id" class="form-control">
                                                    <option value="" hidden>Select</option>
                                                    <?php foreach ($all_states as $st): ?>
                                                        <option value="<?= (int)$st['id'] ?>">
                                                            <?= htmlspecialchars($st['st_name'], ENT_QUOTES) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <br>

                                                <!-- Date -->
                                                <label class="form-label">Date *</label>
                                                <input type="date" required id="bookingDate" name="date"
                                                       value="<?= date('Y-m-d') ?>" class="form-control">
                                                <br>

                                                <!-- Category — triggers wallet field visibility -->
                                                <label class="form-label">Category *</label>
                                                <select required name="catname" id="catname" class="form-control"
                                                        onchange="handleCategoryChange(this.value);">
                                                    <option value="" hidden>Select</option>
                                                    <?php foreach ($categories as $cat): ?>
                                                        <option value="<?= htmlspecialchars($cat, ENT_QUOTES) ?>">
                                                            <?= htmlspecialchars($cat, ENT_QUOTES) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <br>

                                                <div class="ot-extra-field"<?= $hideExtraFields ? ' style="display:none"' : '' ?>>
                                                <!-- Coupon Code -->
                                                <label class="form-label">Coupon Code (User ID)</label>
                                                <input type="text" name="coupon_code" id="coupon_code"
                                                       onchange="showValidCouponCode(this.value)"
                                                       placeholder="Optional"
                                                       style="text-transform:uppercase;"
                                                       onkeypress="restrictSpecialChars(event)"
                                                       class="form-control"
                                                       maxlength="50">
                                                <div id="PrintCouponcode"></div>
                                                <br>
                                                </div>

                                                <!-- Invoice Number -->
                                                <label class="form-label">Invoice Number *</label>
                                                <input type="text" name="inv_number" id="inv_number" required
                                                       onkeypress="restrictSpecialChars(event)"
                                                       onblur="checkInvoiceDuplicate()"
                                                       class="form-control" maxlength="50">
                                                <div id="invoiceNumberWarning" style="color:#c0392b; font-size:13px; margin-top:4px;"></div>
                                                <br>

                                                <!-- Customer Name -->
                                                <label class="form-label">Customer Name *</label>
                                                <input type="text" required name="customer_name"
                                                       onkeypress="restrictSpecialChars(event)"
                                                       class="form-control" maxlength="100">
                                                <br>

                                                <div class="ot-extra-field ot-mobile-field"<?= $hideExtraFields ? ' style="display:none"' : '' ?>>
                                                <!-- Customer Mobile -->
                                                <label class="form-label">Customer Mobile</label>
                                                <input type="text" name="customer_mobile"
                                                       onchange="showMobileNumber(this.value)"
                                                       onkeypress="restrictnumber(event)"
                                                       pattern="[1-9]{1}[0-9]{9}"
                                                       class="form-control" maxlength="10">
                                                <br>
                                                </div>

                                                <!-- Export flag (feeds GSTR-1 JSON "exp") -->
                                                <label class="form-label"><input type="checkbox" name="is_export" value="1"> Export supply (GSTR-1 "exp", without payment of tax)</label>
                                                <br><br>

                                                <!-- District -->
                                                <label class="form-label">District *</label>
                                                <input type="text" required name="district"
                                                       onkeypress="restrictSpecialChars(event)"
                                                       class="form-control" maxlength="100">
                                                <br>

                                                <!-- Billing Address -->
                                                <label class="form-label">Billing Address *</label>
                                                <textarea name="customer_address" class="form-control"
                                                          onkeypress="restrictSpecialChars(event)"
                                                          required maxlength="500"></textarea>
                                                <br>

                                                <!-- Shipping Address -->
                                                <label class="form-label">Shipping Address *</label>
                                                <textarea name="shipping_address" class="form-control"
                                                          onkeypress="restrictSpecialChars(event)"
                                                          required maxlength="500"></textarea>
                                                <br>

                                                <div class="ot-extra-field"<?= $hideExtraFields ? ' style="display:none"' : '' ?>>
                                                <!-- GST Number -->
                                                <label class="form-label">GST Number</label>
                                                <input type="text" maxlength="15"
                                                       onkeypress="restrictGSTIN(event)"
                                                       name="gst_number" class="form-control">
                                                <br>
                                                </div>

                                                <!-- Order Number -->
                                                <label class="form-label">Order Number</label>
                                                <input type="text" name="order_number"
                                                       onkeypress="restrictSpecialChars(event)"
                                                       class="form-control" maxlength="50">
                                                <br>

                                                <div class="ot-extra-field"<?= $hideExtraFields ? ' style="display:none"' : '' ?>>
                                                <!-- Order Date -->
                                                <label class="form-label">Order Date</label>
                                                <input type="date" name="order_date" class="form-control">
                                                <br>
                                                </div>

                                                <div class="ot-extra-field"<?= $hideExtraFields ? ' style="display:none"' : '' ?>>
                                                <!-- Ship Date -->
                                                <label class="form-label">Ship Date</label>
                                                <input type="date" name="ship_date" class="form-control">
                                                <br>
                                                </div>

                                                <!-- Courier Charges -->
                                                <label class="form-label">Courier Charges (Rs.) *</label>
                                                <input type="number" min="0" step="0.01" id="courier_charges"
                                                       name="courier_charges" required class="form-control"
                                                       oninput="recalculateGrandTotal()">
                                                <br>

                                                <!-- ============================================================
                                                     WALLET AMOUNT — shown only for "website" / "id concept"
                                                     ============================================================ -->
                                                <div id="walletAmountGroup">
                                                    <label class="form-label">
                                                        Wallet Amount
                                                        <small class="text-muted">(will be deducted from grand total)</small>
                                                    </label>
                                                    <input type="number" min="0" step="0.01" id="wallet_amount"
                                                           name="wallet_amount" value="0" class="form-control"
                                                           oninput="recalculateGrandTotal()">
                                                    <br>
                                                </div>

                                                <!-- Live Grand Total display -->
                                                <div id="grandTotalDisplay" class="mb-3" style="display:none;">
                                                    Grand Total: <span id="grandTotalValue">₹0.00</span>
                                                    &nbsp;|&nbsp; Wallet Deduction: <span id="walletDeductionValue" style="color:#dc3545;">- ₹0.00</span>
                                                    &nbsp;|&nbsp; <strong>Net Payable: <span id="netPayableValue">₹0.00</span></strong>
                                                </div>

                                                <!-- Product rows -->
                                                <p>
                                                    <button type="button" class="btn btn-primary btn-burger"
                                                            onclick="addRow('dataTable')">
                                                        <i class="material-icons">add</i>
                                                    </button>
                                                    <button type="button" class="btn btn-danger btn-burger"
                                                            onclick="deleteRow('dataTable')">
                                                        <i class="material-icons">delete_outline</i>
                                                    </button>
                                                </p>

                                                <table id="dataTable" border="0">
                                                    <tr>
                                                        <td><input type="checkbox" name="chk[]"></td>
                                                        <td>
                                                            <select required name="product_id[]" class="form-control" onchange="suggestInvoiceNumber(document.getElementById('catname').value)">
                                                                <option value="" hidden>Select Product</option>
                                                                <?php foreach ($all_products as $pr): ?>
                                                                    <option value="<?= (int)$pr['id'] ?>" data-category="<?= $pr['category'] === 'diaper' ? 'diaper' : 'napkin' ?>">
                                                                        <?= htmlspecialchars($pr['productName'], ENT_QUOTES) ?>
                                                                    </option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </td>
                                                        <td>
                                                            <input type="number" placeholder="Qty" min="0"
                                                                   name="qty[]" class="form-control item-qty"
                                                                   required oninput="recalculateGrandTotal()">
                                                        </td>
                                                        <td>
                                                            <input type="number" placeholder="Rate (Rs.)" min="0" step="0.01"
                                                                   name="rate[]" class="form-control item-rate"
                                                                   required oninput="recalculateGrandTotal()">
                                                        </td>
                                                        <td>
                                                            <input type="number" placeholder="Discount (Rs.)" min="0" step="0.01"
                                                                   name="discount[]" class="form-control item-discount"
                                                                   required oninput="recalculateGrandTotal()">
                                                        </td>
                                                    </tr>
                                                </table>
                                                <br>

                                                <span id="opstock">
                                                    <button type="submit" name="add-draft-record" class="btn" style="background:#f59e0b;border:none;color:#fff;" title="Save without affecting stock — come back and finish it later">
                                                        <i class="material-icons">save</i> Save as Draft
                                                    </button>
                                                    <button type="submit" name="add-record" class="btn btn-primary">
                                                        <i class="material-icons">add</i> Submit
                                                    </button>
                                                </span>

                                            </div>
                                        </div>
                                    </form>

                                </div><!-- card-body -->
                            </div><!-- card -->
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>
</div>

<!-- JS -->
<script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
<script src="../../assets/plugins/bootstrap/js/popper.min.js"></script>
<script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
<script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
<script src="../../assets/plugins/pace/pace.min.js"></script>
<script src="../../assets/plugins/highlight/highlight.pack.js"></script>
<script src="../../assets/js/main.min.js"></script>
<script src="../../assets/js/custom.js"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    // ----------------------------------------------------------------
    // Flatpickr date config
    // ----------------------------------------------------------------
    flatpickr("#bookingDate", {
        dateFormat: "Y-m-d",
        maxDate: "today"
    });

    // ----------------------------------------------------------------
    // Categories that should show the wallet amount field
    // Injected safely from PHP via json_encode
    // ----------------------------------------------------------------
    const WALLET_ELIGIBLE_CATS = <?= $wallet_cats_json ?>;

    /**
     * Show/hide wallet field based on selected category.
     * Recalculates grand total whenever category changes.
     */
    const HIDE_EXTRA_FIELDS = <?= $hideExtraFields ? 'true' : 'false' ?>;
    function handleCategoryChange(selectedCat) {
        const group     = document.getElementById('walletAmountGroup');
        const walletInp = document.getElementById('wallet_amount');
        const catLower  = selectedCat.trim().toLowerCase();

        if (WALLET_ELIGIBLE_CATS.includes(catLower)) {
            group.style.display = 'block';
        } else {
            group.style.display = 'none';
            walletInp.value = 0; // reset wallet when not applicable
        }
        if (HIDE_EXTRA_FIELDS) {
            const show = WALLET_ELIGIBLE_CATS.includes(catLower);
            // Customer Mobile always shows for WhatsApp Sales — a WhatsApp
            // order needs the customer's number regardless of wallet
            // eligibility or usertype, unlike Coupon Code/the other
            // admin-only "extra" fields this same class otherwise gates.
            const showMobile = show || catLower === 'whatsapp sales';
            document.querySelectorAll('.ot-extra-field').forEach(function (el) {
                const isMobileField = el.classList.contains('ot-mobile-field');
                const shouldShow = isMobileField ? showMobile : show;
                el.style.display = shouldShow ? '' : 'none';
                if (!shouldShow) el.querySelectorAll('input').forEach(function (i) { i.value = ''; });
            });
        }
        recalculateGrandTotal();
        suggestInvoiceNumber(selectedCat, true);
    }

    // Company/godown changed — the invoice series depends on which company
    // was picked (e.g. ID CONCEPT's series carries that company's entity
    // marker), so re-suggest the number using whatever category is already
    // selected, if any.
    function handleCompanyChange() {
        const catSelect = document.getElementById('catname');
        if (catSelect.value) {
            suggestInvoiceNumber(catSelect.value);
        }
    }

    // ----------------------------------------------------------------
    // Invoice number auto-suggest + duplicate warning
    // Only tracked for WEBSITE / ID CONCEPT / WHATSAPP SALES (WEB/ID/WA sequences).
    // ----------------------------------------------------------------
    const TRACKED_INVOICE_CATS = ['WEBSITE', 'ID CONCEPT', 'WHATSAPP SALES', 'DIGITAL ORDERS'];
    let invoiceNumberIsDuplicate = false;

    // True if ANY currently-selected product row is a diaper product — the
    // invoice's series is diaper if even one line item is a diaper (diaper
    // "wins" over napkin on a mixed cart). Re-checked on every row add/
    // delete/product-change since this page (unlike the single-line-item
    // customer/network invoice forms) has a real multi-row cart in the DOM
    // before submit.
    function cartHasDiaper() {
        const selects = document.querySelectorAll('select[name="product_id[]"]');
        for (const sel of selects) {
            const opt = sel.options[sel.selectedIndex];
            if (opt && opt.dataset.category === 'diaper') { return true; }
        }
        return false;
    }

    function suggestInvoiceNumber(selectedCat, isCategoryChange) {
        const invField  = document.getElementById('inv_number');
        const warnEl    = document.getElementById('invoiceNumberWarning');
        const godownid  = document.getElementById('godownid').value;
        warnEl.textContent = '';
        invoiceNumberIsDuplicate = false;

        if (!TRACKED_INVOICE_CATS.includes(selectedCat)) {
            // Free/manual entry for all other categories. Only clear the field
            // when the category itself just changed (old number belonged to a
            // different series) — NOT on every product-row select, which used
            // to wipe out whatever the user had already typed.
            if (isCategoryChange) { invField.value = ''; }
            return;
        }

        const category = cartHasDiaper() ? 'diaper' : 'napkin';
        fetch('ot-invoice-helper.php?action=next&cat=' + encodeURIComponent(selectedCat) + '&godownid=' + encodeURIComponent(godownid) + '&category=' + category)
            .then(r => r.json())
            .then(data => {
                if (data && data.number) {
                    invField.value = data.number;
                }
            })
            .catch(() => {});
    }

    function checkInvoiceDuplicate() {
        const catSelect = document.getElementById('catname');
        const invField   = document.getElementById('inv_number');
        const warnEl     = document.getElementById('invoiceNumberWarning');
        const selectedCat = catSelect.value;

        warnEl.textContent = '';
        invoiceNumberIsDuplicate = false;

        if (!TRACKED_INVOICE_CATS.includes(selectedCat) || !invField.value.trim()) { return; }

        fetch('ot-invoice-helper.php?action=check&cat=' + encodeURIComponent(selectedCat) + '&inv_number=' + encodeURIComponent(invField.value.trim()))
            .then(r => r.json())
            .then(data => {
                if (data && data.exists) {
                    invoiceNumberIsDuplicate = true;
                    warnEl.textContent = '⚠️ This invoice number already exists for ' + selectedCat + '.';
                }
            })
            .catch(() => {});
    }

    function confirmOtSaleSubmit() {
        if (invoiceNumberIsDuplicate) {
            if (!confirm('This invoice number already exists for this category. Continue anyway?')) {
                return false;
            }
        }
        return confirm('Please confirm submission!');
    }

    // ----------------------------------------------------------------
    // Grand Total Calculation
    // Formula: SUM((qty * rate) - discount) + courier_charges - wallet_amount
    // ----------------------------------------------------------------
    function recalculateGrandTotal() {
        const table    = document.getElementById('dataTable');
        const rows     = table.rows;
        let   subtotal = 0;

        for (let i = 0; i < rows.length; i++) {
            const qtyInput      = rows[i].querySelector('.item-qty');
            const rateInput     = rows[i].querySelector('.item-rate');
            const discountInput = rows[i].querySelector('.item-discount');

            if (!qtyInput || !rateInput || !discountInput) continue;

            const qty      = parseFloat(qtyInput.value)      || 0;
            const rate     = parseFloat(rateInput.value)     || 0;
            const discount = parseFloat(discountInput.value) || 0;

            subtotal += (qty * rate) - discount;
        }

        const courier = parseFloat(document.getElementById('courier_charges')?.value) || 0;
        const grandTotal = subtotal + courier;

        // Wallet deduction — only if visible
        const walletGroup = document.getElementById('walletAmountGroup');
        let   walletAmt   = 0;
        if (walletGroup.style.display !== 'none') {
            walletAmt = parseFloat(document.getElementById('wallet_amount')?.value) || 0;
            // Wallet cannot exceed grand total
            if (walletAmt > grandTotal) {
                walletAmt = grandTotal;
                document.getElementById('wallet_amount').value = grandTotal.toFixed(2);
            }
        }

        const netPayable = grandTotal - walletAmt;

        // Update display
        const display = document.getElementById('grandTotalDisplay');
        display.style.display = 'block';
        document.getElementById('grandTotalValue').textContent     = '₹' + grandTotal.toFixed(2);
        document.getElementById('walletDeductionValue').textContent = '- ₹' + walletAmt.toFixed(2);
        document.getElementById('netPayableValue').textContent      = '₹' + netPayable.toFixed(2);
    }

    // ----------------------------------------------------------------
    // Add / Delete product rows — preserve event listeners via cloneNode
    // ----------------------------------------------------------------
    function addRow(tableID) {
        const table    = document.getElementById(tableID);
        const rowCount = table.rows.length;
        if (rowCount >= 100) {
            alert('Maximum 100 product rows allowed.');
            return;
        }
        const newRow  = table.rows[0].cloneNode(true);
        // Clear values in cloned row
        newRow.querySelectorAll('input').forEach(inp => {
            inp.value   = '';
            inp.checked = false;
        });
        newRow.querySelectorAll('select').forEach(sel => sel.selectedIndex = 0);
        // Re-bind recalculate
        newRow.querySelectorAll('.item-qty, .item-rate, .item-discount').forEach(inp => {
            inp.addEventListener('input', recalculateGrandTotal);
        });
        newRow.querySelectorAll('select[name="product_id[]"]').forEach(sel => {
            sel.addEventListener('change', () => suggestInvoiceNumber(document.getElementById('catname').value));
        });
        table.appendChild(newRow);
    }

    function deleteRow(tableID) {
        const table    = document.getElementById(tableID);
        const rowCount = table.rows.length;
        if (rowCount <= 1) {
            alert('Cannot remove all product rows.');
            return;
        }
        for (let i = rowCount - 1; i >= 0; i--) {
            const chk = table.rows[i].cells[0].querySelector('input[type="checkbox"]');
            if (chk && chk.checked) {
                table.deleteRow(i);
            }
        }
        recalculateGrandTotal();
        suggestInvoiceNumber(document.getElementById('catname').value);
    }

    // ----------------------------------------------------------------
    // AJAX helpers (using fetch API instead of legacy XMLHttpRequest)
    // ----------------------------------------------------------------
    function checkOpeningStock(godownId) {
        if (!godownId) {
            document.getElementById('opstock').innerHTML = '';
            return;
        }
        fetch('loadopeningstock2.php?q=' + encodeURIComponent(godownId))
            .then(r => r.text())
            .then(html => { document.getElementById('opstock').innerHTML = html; })
            .catch(() => {});
    }

    function showValidCouponCode(code) {
        if (!code) {
            document.getElementById('PrintCouponcode').innerHTML = '';
            return;
        }
        fetch('load_coupon_valid.php?q=' + encodeURIComponent(code))
            .then(r => r.text())
            .then(html => { document.getElementById('PrintCouponcode').innerHTML = html; })
            .catch(() => {});
    }
</script>
</body>
</html>
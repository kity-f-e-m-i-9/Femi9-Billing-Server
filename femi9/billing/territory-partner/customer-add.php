<?php
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "tp", (int)$Login_user_IDvl, "customer_add", "add");
$_tpShowCustAddGst = hasPortalFieldVisible($db_conn, 'tp', (int) $Login_user_IDvl, 'customer_add', 'gst');
include("config.php");
date_default_timezone_set("Asia/Kolkata");
error_reporting(0);

$advBalance = 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Add Customer : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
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
                        <div class="col">
                            <div class="page-description">
                                <h1><table class="headertble"><tr>
                                    <td>Add Customer</td>
                                    <td><a href="customer-manage.php" title="Manage Customers">&#9776;</a></td>
                                </tr></table></h1>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-12">
                            <div class="card">
                                <div class="card-body">
                                    <?php if (isset($_REQUEST['alreadyexists'])): ?><div class="alert alert-danger">Customer details already exists!</div><?php endif; ?>
                                    <?php if (isset($_REQUEST['addesuccess'])): ?><div class="alert alert-success">Customer added successfully.</div><?php endif; ?>

<form action="customer-action.php" method="post" enctype="multipart/form-data">

<div class="example-container">
<div class="example-content">

<label class="form-label">Customer Name*</label>
<input type="text" required name="name" class="form-control" onkeypress="restrictSpecialChars(event)">
<br/>

<style>
.form-group { display:flex; align-items:center; gap:5px; }
.form-group .country-code { flex:0 0 20%; }
.form-group .mobile-number { flex:1; }
</style>
<div class="form-group">
    <div class="country-code">
        <label class="form-label">Country Code*</label>
        <select id="country_code" name="country_code" required class="form-control" onchange="adjustMobileValidation(this.value)">
        <?php
        $fetchCountry = mysqli_query($db_conn, "SELECT * FROM country ORDER BY id ASC");
        while ($resultCountry = mysqli_fetch_array($fetchCountry)) {
        ?>
        <option value="<?php echo htmlspecialchars((string)($resultCountry['c_code']), ENT_QUOTES, 'ISO-8859-1', false); ?>"><?php echo htmlspecialchars((string)($resultCountry['c_name']), ENT_QUOTES, 'ISO-8859-1', false); ?> (<?php echo htmlspecialchars((string)($resultCountry['c_code']), ENT_QUOTES, 'ISO-8859-1', false); ?>)</option>
        <?php } ?>
        </select>
    </div>
    <div class="mobile-number">
        <label class="form-label">Mobile Number (Username)*</label>
        <input type="text" id="mobile_number_input" required name="mobile" onkeypress="restrictnumber(event)" pattern="[1-9]{1}[0-9]{9}" class="form-control" maxlength="10">
    </div>
</div>
<script>
// India (+91) keeps the strict exact-10-digit check; any other country code
// (e.g. Nepal +977) relaxes to 10-15 digits, since we can't validate every
// country's real mobile length rule here. Runs on selection change AND once
// on load, in case the browser restores a previously-picked country on
// refresh without firing onchange.
function adjustMobileValidation(countryCode) {
    var input = document.getElementById('mobile_number_input');
    if (!input) return;
    if (countryCode === '+91') {
        input.setAttribute('pattern', '[1-9]{1}[0-9]{9}');
        input.setAttribute('maxlength', '10');
    } else {
        input.setAttribute('pattern', '[1-9]{1}[0-9]{9,14}');
        input.setAttribute('maxlength', '15');
    }
}
document.addEventListener('DOMContentLoaded', function () {
    var sel = document.getElementById('country_code');
    if (sel) adjustMobileValidation(sel.value);
});
</script>
<br/>

<label class="form-label">Email ID</label>
<input type="email" name="email" class="form-control" placeholder="optional" onkeypress="restrictemail(event)">
<br/>

<?php if ($_tpShowCustAddGst): ?>
<label class="form-label">GSTIN</label>
<input type="text" name="gstin" onkeypress="restrictGSTIN(event)" class="form-control" placeholder="optional">
<br/>
<?php endif; ?>

<label class="form-label">Address</label>
<textarea name="address" onkeypress="restrictSpecialChars(event)" class="form-control" placeholder="optional"></textarea>
<br/>

<input type="hidden" name="marketing_date" value="<?php echo date("Y-m-d"); ?>">

<button type="submit" name="add-customer" class="btn btn-primary"><i class="material-icons">add</i>Add</button>

</div>
</div>
</form>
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
<script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
<script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
<script src="../../assets/plugins/pace/pace.min.js"></script>
<script src="../../assets/js/main.min.js"></script>
<script src="../../assets/js/custom.js"></script>
</body>
</html>

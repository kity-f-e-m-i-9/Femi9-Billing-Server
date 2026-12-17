<?php require_once __DIR__ . '/../shared/db-helpers.php'; 
// Load environment variables FIRST (before anything else)
require_once __DIR__ . '/../shared/env-loader.php';

// Then include session check
include("checksession.php");

// Now load encryption service
require_once __DIR__ . '/../shared/EncryptionService.php';
$encryption = new EncryptionService();
require_once __DIR__ . '/include/PermissionCheck.php';
ensureGranularPermissionColumns($db_conn);
require_once __DIR__ . '/../shared/CompanyRoleTemplates.php';
require_once __DIR__ . '/../shared/CompanyRolePageVisibility.php';
require_once __DIR__ . '/include/CompanyRolePermissionGrid.php';
ensureCompanyRoleTables($db_conn);
ensureCompanyRolePageVisibilityTables($db_conn);
// Remembers which Role was last applied via this Edit screen's "Apply Role"
// dropdown, purely so re-opening Edit later pre-selects it again — NOT a
// live link (same one-way-preset rule as the rest of Company Roles): this
// value is never read anywhere except to pre-fill this one dropdown.
if ($db_conn->query("SHOW COLUMNS FROM admin_log LIKE 'applied_company_role_id'")->num_rows === 0) {
    $db_conn->query("ALTER TABLE admin_log ADD COLUMN applied_company_role_id INT NULL DEFAULT NULL");
}
$__companyRoles = companyRoleListAll($db_conn);
$__companyRoleMaps = [];
$__companyRolePageVisMaps = [];
foreach ($__companyRoles as $__cr) {
    $__companyRoleMaps[(int) $__cr['id']] = companyRoleGetPermissionMap($db_conn, (int) $__cr['id']);
    $__companyRolePageVisMaps[(int) $__cr['id']] = companyRoleGetPageVisibilityMap($db_conn, (int) $__cr['id']);
}

error_reporting(1);

$title="Edit User Permission";
$manage_url="users_manage";
$manage_title="Manage Users";

$id=base64_decode($_REQUEST['prid']);
//
$select_count_users="select * from admin_log where id=?";
	$fetch_count_users=db_q($db_conn,$select_count_users,[$id]);
	$result_count_users=mysqli_fetch_array($fetch_count_users);

// Passwords are stored as one-way hashes and can no longer be displayed;
// the edit form leaves the field blank and keeps the current password unless a new one is typed.
$displayPassword = '';
$__crAppliedRoleId = (int) ($result_count_users['applied_company_role_id'] ?? 0);

// This existing user's own CURRENT state (permission columns + per-page
// sidebar visibility), used to pre-fill the same grid/picker users_add.php
// uses — so an admin editing an existing user sees exactly the same
// customizable page-visibility chips, not just the flat permission
// checkboxes this screen used to show.
$__permCols = companyRoleAllPermColumns();
$__currentPermMap = [];
foreach ($__permCols as $__pc) {
    $__currentPermMap[$__pc] = (int) ($result_count_users[$__pc] ?? 0);
}
$__currentPageVisMap = getCompanyUserPageVisibilityMap($db_conn, (string) $result_count_users['username']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <!-- The above 6 meta tags *must* come first in the head; any other head content must come *after* these tags -->

    <!-- Title -->
    <title><?php echo $title;?> : <?php echo $business_name;?></title>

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
    <?php renderCompanyRolePermGridStyles(); ?>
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
                                     <h1>
									<table class="headertble">
									<tr>
									<td><?php echo $title;?></td>
									<td><a href="<?php echo $manage_url;?>" title="<?php echo $manage_title;?>">&#9776;</a></td>
									</tr>
									</table>
									</h1>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-12">
                                <div class="card">
                                    <!----<div class="card-header">
                                        <h5 class="card-title">Basic Input</h5>
                                    </div>--->
                                    <div class="card-body">
    
<?php
if(isset($_REQUEST['add-users']))
{
	$username=$_REQUEST['username'];
	$password=$_REQUEST['password'];
	$update_id=$_REQUEST['update_id'];
	
	// New password -> bcrypt hash; blank -> keep the stored one
	require_once __DIR__ . '/../shared/PasswordService.php';
	if (trim((string)$password) !== '') {
		$encryptedPassword = femi_password_hash((string)$password);
	} else {
		$__cur = mysqli_fetch_assoc(db_q($db_conn,"select password from admin_log where id=?",[$update_id]));
		$encryptedPassword = $__cur['password'] ?? '';
	}
	
	//Truncate
	$select_count_users12_truncate="delete from admin_log_ot where username=?";
	db_q($db_conn,$select_count_users12_truncate,[$username]);
	
	// Every permission column is read from the grid's own perm_<col>
	// checkboxes (same grid/convention as users_add.php) — a Role only
	// fills these in client-side as a starting point (crApplyRoleToGrid()
	// below); the admin can still tick/untick anything before Save, and
	// this never writes back to the Role itself or any other user on it.
	$permCols = companyRoleAllPermColumns();
	$__setClauses = ['password=?'];
	$__bindValues = [$encryptedPassword];
	foreach ($permCols as $col) {
		$__setClauses[] = "$col=?";
		$__bindValues[] = isset($_REQUEST['perm_' . $col]) ? 1 : 0;
	}
	$__bindValues[] = $update_id;
	$insert_users = "update admin_log set " . implode(',', $__setClauses) . " where id=?";
	db_q($db_conn, $insert_users, $__bindValues);

	// Apply Role (optional, informational only — remembers which Role this
	// edit started from, same as the dropdown's own pre-select). Per-page
	// sidebar visibility is now read directly from the grid's own
	// page_<slug> checkboxes below, same "what was actually submitted"
	// rule as the permission columns above — not a blind copy of the
	// Role's saved page-visibility map.
	$__crApplyRoleId = (int) ($_REQUEST['company_role_id'] ?? 0);
	db_q($db_conn, "UPDATE admin_log SET applied_company_role_id=? WHERE id=?", [$__crApplyRoleId, $update_id]);

	db_q($db_conn, "DELETE FROM admin_log_page_visibility WHERE username=?", [$username]);
	$pageVisIns = $db_conn->prepare("INSERT INTO admin_log_page_visibility (username, page_slug, visible) VALUES (?,?,?)");
	foreach (companyRoleAllPages() as $pg) {
		$visible = isset($_REQUEST['page_' . $pg['slug']]) ? 1 : 0;
		$pageVisIns->bind_param('ssi', $username, $pg['slug'], $visible);
		$pageVisIns->execute();
	}
	$pageVisIns->close();


		//Insert Ot sales category permission
$catid = implode("#", $_REQUEST['ot_catID'] ?? []);
$ex_catid = array_filter(explode("#", $catid));
 
  foreach ($ex_catid as $key => $value)
   {   
    
    $select_count_users12="select * from admin_log_ot where username=? and ot_cat=?";
	$fetch_count_users12=db_q($db_conn,$select_count_users12,[$username,$value]);
	if(mysqli_num_rows($fetch_count_users12)==0)
	{
		$insert_ot="insert into admin_log_ot (username,ot_cat) values (?,?)";
		db_q($db_conn,$insert_ot,[$username,$value]);
	} /// End validate duplicate
	
   } /// End foreach
		
		
		echo "<script>window.location='users_manage?updatedSuccess';</script>";
	
	
	
}
?>
	
<?php include("validate-scripts.php");?>
	
<form method="post" enctype="multipart/form-data" onSubmit="return confirm('Please make a confirm!')">

<input type="hidden" name="update_id" value="<?=htmlspecialchars((string)($id), ENT_QUOTES, 'UTF-8', false);?>">
<input type="hidden" name="username" value="<?=htmlspecialchars((string)($result_count_users['username']), ENT_QUOTES, 'ISO-8859-1', false);?>">
<input type="hidden" id="crApplyRoleIdField" name="company_role_id" value="<?=$__crAppliedRoleId;?>">
			
                                        <div class="example-container">
                                            <div class="example-content">
                                   
												
<label class="form-label">Username*</label>
<input type="text" required="" disabled value="<?=htmlspecialchars((string)($result_count_users['username']), ENT_QUOTES, 'ISO-8859-1', false);?>" class="form-control" onkeypress="restrictSpecialChars(event)">
<br/>

<label class="form-label">Password*</label>
<input type="text" name="password" value="" placeholder="Leave blank to keep the current password" autocomplete="new-password" class="form-control" onkeypress="restrictSpecialChars(event)">
<br/>

<label class="form-label">Apply Role <small>(optional — fills every checkbox below from a saved Role; you can still adjust before saving)</small></label>
<select id="crApplyRoleSelect" class="form-control" onchange="crApplyRoleToGrid(this.value)">
	<option value="">-- Don't use a Role --</option>
	<?php foreach ($__companyRoles as $__cr): ?>
	<option value="<?=(int)$__cr['id'];?>" <?php if ((int)$__cr['id'] === $__crAppliedRoleId) echo 'selected'; ?>><?=htmlspecialchars((string)$__cr['role_name'], ENT_QUOTES, 'UTF-8', false);?></option>
	<?php endforeach; ?>
</select>
<div>
	<a href="manage-company-roles.php" target="_blank">Manage Company Roles &rarr;</a>
	&nbsp;|&nbsp;
	<a href="#" id="crReapplyLink" onclick="crApplyRoleToGrid(document.getElementById('crApplyRoleSelect').value); return false;" title="If you already edited this Role's permissions elsewhere and the dropdown still shows it selected, picking it again won't re-fill the checkboxes below — browsers only react to an actual change. Click this to force a re-fill from the Role's current saved state.">&#8635; Re-apply this Role's current permissions to the checkboxes below</a>
</div>
<br/>

<div style="margin:10px 0 4px;display:flex;gap:8px;align-items:center;">
	<strong style="font-size:13px;">Permissions for this user</strong>
	<span style="font-size:11.5px;color:#888;">(a Role above only fills these in as a starting point — adjust freely for just this one user; it never changes the Role itself or any other user on it)</span>
</div>
<div style="margin-bottom:10px;display:flex;gap:8px;">
	<button type="button" class="btn btn-sm btn-outline-secondary" onclick="crlSelectAllPages('view', 'permGrid')">Select All (View Only)</button>
	<button type="button" class="btn btn-sm btn-outline-primary" onclick="crlSelectAllPages('all', 'permGrid')">Select All (Full Access)</button>
	<button type="button" class="btn btn-sm btn-outline-danger" onclick="crlSelectAllPages('none', 'permGrid')">Clear All</button>
</div>
<div style="max-height:420px;overflow-y:auto;border:1px solid #eee;border-radius:4px;padding:4px 8px;">
<?php renderCompanyRolePermGrid($__currentPermMap, true, $__currentPageVisMap); ?>
</div>
<script>
var crRoleMaps = <?= json_encode($__companyRoleMaps) ?>;
var crRolePageVisMaps = <?= json_encode($__companyRolePageVisMaps) ?>;
function crApplyRoleToGrid(roleId) {
	var hidden = document.getElementById('crApplyRoleIdField');
	if (hidden) { hidden.value = roleId || ''; }
	if (!roleId) { return; }
	var permMap = crRoleMaps[roleId] || {};
	var pageVisMap = crRolePageVisMaps[roleId] || {};
	var grid = document.getElementById('permGrid');
	if (!grid) { return; }
	grid.querySelectorAll('input[type=checkbox][name]').forEach(function (cb) {
		if (cb.name.indexOf('page_') === 0) {
			var slug = cb.name.substring('page_'.length);
			var visible = !(slug in pageVisMap) || !!parseInt(pageVisMap[slug], 10);
			if (cb.checked !== visible) { cb.checked = visible; cb.dispatchEvent(new Event('change', { bubbles: true })); }
			return;
		}
		if (cb.name.indexOf('perm_') === 0) {
			var key = cb.name.substring('perm_'.length);
			if (!(key in permMap)) { return; }
			var shouldCheck = !!parseInt(permMap[key], 10);
			if (cb.checked !== shouldCheck) { cb.checked = shouldCheck; cb.dispatchEvent(new Event('change', { bubbles: true })); }
		}
	});
	crlAutoExpandGroupsWithAccess('');
}
</script>

				<br/>
				<label class="form-label"><u>OT SALES CATEGORY</u></label><br/>
				<?php $ot_sls_category="select * from ot_cat order by id asc";
				$fetch_sls_category=mysqli_query($db_conn,$ot_sls_category);
				while($result_sls_category=mysqli_fetch_array($fetch_sls_category)){
					
					$otcatid=$result_sls_category['id'];
					$otcatname=$result_sls_category['cat'];
					
					$select_count_ot="select id from admin_log_ot where username='".$result_count_users['username']."' and ot_cat='$otcatid'";
					$fetch_count_ot=mysqli_query($db_conn,$select_count_ot);
					?>
					
				<?php if(mysqli_num_rows($fetch_count_ot)==1){?>	
				<label><input type="checkbox" checked name="ot_catID[]" value="<?=$otcatid;?>">&nbsp;<?=$otcatname;?></label>
				<?php } else{?>
				<label><input type="checkbox" name="ot_catID[]" value="<?=$otcatid;?>">&nbsp;<?=$otcatname;?></label>
				<?php }?>

				<?php echo "<br/>";?>
				<?php }?>
												
				<br/>
												
			<button type="submit" name="add-users" class="btn btn-primary"><i class="material-icons">update</i>Update</button>
												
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
    <?php renderCompanyRolePermGridScript(); ?>
</body>

</html>
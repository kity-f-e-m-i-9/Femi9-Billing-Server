<?php require_once __DIR__ . '/../shared/PasswordService.php'; require_once __DIR__ . '/../shared/db-helpers.php'; 
// Load environment variables FIRST (before anything else)
require_once __DIR__ . '/../shared/env-loader.php';

// Then include session check
include("checksession.php");

// Now load encryption service
require_once __DIR__ . '/../shared/EncryptionService.php';
$encryption = new EncryptionService();
require_once __DIR__ . '/include/PermissionCheck.php';
require_once __DIR__ . '/../shared/CompanyRoleTemplates.php';
require_once __DIR__ . '/../shared/CompanyRolePageVisibility.php';
require_once __DIR__ . '/include/CompanyRolePermissionGrid.php';
ensureGranularPermissionColumns($db_conn);
ensureCompanyRoleTables($db_conn);
ensureCompanyRolePageVisibilityTables($db_conn);

error_reporting(1);
ini_set('display_errors', 1);

$title="Add User Permission";
$manage_url="users_manage";
$manage_title="Manage Users";

// Every admin_log sub-user is now created FROM a Role: the admin picks a
// Role here, which fills a "Permissions for this new user" grid below as a
// starting point — the admin can still tick/untick individual boxes for
// just this one new user (e.g. "same as HR but without X") before
// creating them, see the INSERT handler above and crlApplyRoleToNewUserGrid()
// below. Picking a Role never touches the Role itself, and adjusting this
// one new user never affects any other user already on that Role.
$companyRoles = companyRoleListAll($db_conn);
$__companyRolePermMapsForNewUser = [];
$__companyRolePageVisMapsForNewUser = [];
foreach ($companyRoles as $__cr) {
	$__companyRolePermMapsForNewUser[(int) $__cr['id']] = companyRoleGetPermissionMap($db_conn, (int) $__cr['id']);
	$__companyRolePageVisMapsForNewUser[(int) $__cr['id']] = companyRoleGetPageVisibilityMap($db_conn, (int) $__cr['id']);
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
									
									
									<?php if(isset($_REQUEST['alreadyexists'])){?><div class="alert alert-danger">
									This user already exists !</div>
									<?php }?>
									<?php if(isset($_REQUEST['norole'])){?><div class="alert alert-danger">
									Please choose a Role — every new user's permissions come from a Role. If none exist yet, use "+ Create New Role" below.</div>
									<?php }?>
    
<?php
if(isset($_REQUEST['add-users']))
{
	$username=$_REQUEST['username'];
	$password=$_REQUEST['password'];

	// Stored as a bcrypt hash (hashed where the INSERT binds it below)
	$encryptedPassword = $password;

	$usertype="users";
	$state="0";

	// No permission checkboxes on this screen any more — every new
	// sub-user's full permission set is copied straight from the chosen
	// Company Role's own saved permissions (set on the "Manage Company
	// Roles" screen). A Role is required to create a user.
	$companyRoleId = (int) ($_REQUEST['company_role_id'] ?? 0);
	$roleIsValid = false;
	if ($companyRoleId > 0) {
		$roleCheckStmt = $db_conn->prepare("SELECT id FROM company_roles WHERE id=?");
		$roleCheckStmt->bind_param('i', $companyRoleId);
		$roleCheckStmt->execute();
		$roleIsValid = $roleCheckStmt->get_result()->num_rows > 0;
		$roleCheckStmt->close();
	}
	if (!$roleIsValid) {
		echo "<script>window.location='users_add?norole';</script>";
		exit;
	}

	$select_count_users="select count(*) as numusers from admin_log where username=?";
	$fetch_count_users=db_q($db_conn,$select_count_users,[$username]);
	$result_count_users=mysqli_fetch_array($fetch_count_users);
	if($result_count_users['numusers']==1)
	{
		echo "<script>window.location='users_add?alreadyexists';</script>";
	    exit;
	}

	// The Role fills this screen's grid as a STARTING POINT (see
	// crlApplyRoleToNewUserGrid() below) — the admin can still tick/untick
	// individual boxes for just this one new user before creating them, so
	// the actual INSERT reads what was really submitted (perm_<col> /
	// page_<slug>), not the Role's own map blindly. Same one-way-preset
	// rule as everywhere else in Company Roles: this never writes back to
	// the Role itself, and no other user already on this Role is touched.
	$permCols = companyRoleAllPermColumns();

	if ($db_conn->query("SHOW COLUMNS FROM admin_log LIKE 'applied_company_role_id'")->num_rows === 0) {
		$db_conn->query("ALTER TABLE admin_log ADD COLUMN applied_company_role_id INT NULL DEFAULT NULL");
	}

	$colList = array_merge(['username', 'password', 'usertype', 'state', 'applied_company_role_id'], $permCols);
	$placeholders = implode(',', array_fill(0, count($colList), '?'));
	$insert_users = "INSERT INTO admin_log (" . implode(',', $colList) . ") VALUES ({$placeholders})";
	$bindValues = [$username, femi_password_hash((string)($encryptedPassword)), $usertype, $state, $companyRoleId];
	foreach ($permCols as $col) {
		$bindValues[] = isset($_REQUEST['perm_' . $col]) ? 1 : 0;
	}
	db_q($db_conn, $insert_users, $bindValues);

	// Page-visibility: same "what was actually submitted" rule as the
	// permission columns above, not a blind copy of the Role's own saved
	// page-visibility map.
	ensureCompanyRolePageVisibilityTables($db_conn);
	$pageVisIns = $db_conn->prepare("INSERT INTO admin_log_page_visibility (username, page_slug, visible) VALUES (?,?,?)");
	foreach (companyRoleAllPages() as $pg) {
		$visible = isset($_REQUEST['page_' . $pg['slug']]) ? 1 : 0;
		$pageVisIns->bind_param('ssi', $username, $pg['slug'], $visible);
		$pageVisIns->execute();
	}
	$pageVisIns->close();

    if(isset($_REQUEST['ot_catID']) && is_array($_REQUEST['ot_catID']) && count($_REQUEST['ot_catID']) > 0) {
        $catid = implode("#", $_REQUEST['ot_catID']);
        $ex_catid = explode("#", $catid);

        foreach ($ex_catid as $key => $value) {
            $select_count_users12 = "select * from admin_log_ot where username=? and ot_cat=?";
            $fetch_count_users12 = db_q($db_conn,$select_count_users12,[$username,$value]);
            if(mysqli_num_rows($fetch_count_users12) == 0) {
                $insert_ot = "insert into admin_log_ot (username,ot_cat) values (?,?)";
                db_q($db_conn,$insert_ot,[$username,$value]);
            }
        }
    }

		echo "<script>window.location='users_manage?addedsuccess';</script>";
		exit;

}
?>
	
<?php include("validate-scripts.php");?>
	
<form method="post" enctype="multipart/form-data" onSubmit="return confirm('Please make a confirm!')">

                                        <div class="example-container">
                                            <div class="example-content">

<label class="form-label">Role* <span style="font-weight:400;color:#888;font-size:12px;">(every permission the new user gets comes from this Role — pick one, or create a new one now)</span></label>
<div style="display:flex;gap:8px;align-items:center;max-width:460px;">
    <select id="companyRoleSelect" name="company_role_id" class="form-control" required style="flex:1;" onchange="crlApplyRoleToNewUserGrid(this.value)">
        <option value="">-- Choose a Role --</option>
        <?php foreach ($companyRoles as $cr): ?>
        <option value="<?= (int) $cr['id'] ?>"><?= htmlspecialchars($cr['role_name']) ?></option>
        <?php endforeach; ?>
    </select>
    <button type="button" class="btn btn-sm btn-outline-primary" style="white-space:nowrap;" onclick="crlOpenCreateRoleModal()">+ Create New Role</button>
</div>
<p style="font-size:12px;"><a href="manage-company-roles">Manage Company Roles &rarr;</a></p>

<div style="margin:10px 0 4px;display:flex;gap:8px;align-items:center;">
    <strong style="font-size:13px;">Permissions for this new user</strong>
    <span style="font-size:11.5px;color:#888;">(filled from the Role above — adjust freely for just this one user; this never changes the Role itself)</span>
</div>
<div style="margin-bottom:10px;display:flex;gap:8px;">
    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="crlSelectAllPages('view', 'permGrid_new')">Select All (View Only)</button>
    <button type="button" class="btn btn-sm btn-outline-primary" onclick="crlSelectAllPages('all', 'permGrid_new')">Select All (Full Access)</button>
    <button type="button" class="btn btn-sm btn-outline-danger" onclick="crlSelectAllPages('none', 'permGrid_new')">Clear All</button>
</div>
<div style="max-height:420px;overflow-y:auto;border:1px solid #eee;border-radius:4px;padding:4px 8px;">
<?php renderCompanyRolePermGrid([], true, [], '_new'); ?>
</div>
<br/>

<label class="form-label">Username*</label>
<input type="number" min="0" required="" name="username" class="form-control" onkeypress="restrictusername(event)">
<br/>

<label class="form-label">Password*</label>
<input type="text" required="" name="password" class="form-control" onkeypress="restrictSpecialChars(event)">
<br/>
				<label class="form-label"><u>OT SALES CATEGORY</u></label><br/>
				<?php $ot_sls_category="select * from ot_cat order by id asc";
				$fetch_sls_category=mysqli_query($db_conn,$ot_sls_category);
				while($result_sls_category=mysqli_fetch_array($fetch_sls_category)){?>
				<label>
				<input type="checkbox" name="ot_catID[]" value="<?=htmlspecialchars((string)($result_sls_category['id']), ENT_QUOTES, 'ISO-8859-1', false);?>">&nbsp;<?=htmlspecialchars((string)($result_sls_category['cat']), ENT_QUOTES, 'ISO-8859-1', false);?></label> <?php echo "<br/>";?>
				<?php }?>

<br/>
												
				<br/>
												
			<button type="submit" name="add-users" class="btn btn-primary"><i class="material-icons">add</i>Add</button>
												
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

    <!-- Create New Role modal — same accordion grid as Manage Company Roles, saved via AJAX so the admin never leaves this page -->
    <div class="modal fade" id="crlCreateRoleModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Create New Role</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="crlCreateRoleError" class="alert alert-danger" style="display:none;"></div>
                    <label class="form-label">Role Name*</label>
                    <input type="text" id="crlNewRoleName" class="form-control" style="max-width:360px;" placeholder="e.g. 'Accounts Only'">
                    <br/>
                    <div style="margin-bottom:10px;display:flex;gap:8px;">
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="crlSelectAllPages('view')">Select All (View Only)</button>
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="crlSelectAllPages('all')">Select All (Full Access)</button>
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="crlSelectAllPages('none')">Clear All</button>
                    </div>
                    <p style="color:#666;font-size:12.5px;margin:-4px 0 10px;">Click a sidebar section below to open it — then tick exactly which pages, and which buttons on each page, this role includes.</p>
                    <?php renderCompanyRolePermGrid([], true); ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" onclick="crlSaveNewRole()">Save Role</button>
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
    <script>
    var crNewUserRolePermMaps = <?= json_encode($__companyRolePermMapsForNewUser) ?>;
    var crNewUserRolePageVisMaps = <?= json_encode($__companyRolePageVisMapsForNewUser) ?>;
    // Fills the "Permissions for this new user" grid from the picked
    // Role's CURRENT saved state — a starting point only, the admin can
    // still tick/untick anything here afterwards before clicking Add; see
    // the INSERT handler at the top of this file, which reads whatever
    // these checkboxes actually end up as, not the Role's map directly.
    function crlApplyRoleToNewUserGrid(roleId) {
        var grid = document.getElementById('permGrid_new');
        if (!grid || !roleId) { return; }
        var permMap = crNewUserRolePermMaps[roleId] || {};
        var pageVisMap = crNewUserRolePageVisMaps[roleId] || {};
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
        crlAutoExpandGroupsWithAccess('_new');
    }
    function crlOpenCreateRoleModal() {
        document.getElementById('crlNewRoleName').value = '';
        document.getElementById('crlCreateRoleError').style.display = 'none';
        $('#crlCreateRoleModal').modal('show');
    }
    function crlSaveNewRole() {
        var name = document.getElementById('crlNewRoleName').value.trim();
        var errBox = document.getElementById('crlCreateRoleError');
        if (!name) {
            errBox.textContent = 'Role name is required.';
            errBox.style.display = 'block';
            return;
        }
        var fd = new FormData();
        fd.append('role_name', name);
        document.querySelectorAll('#crlCreateRoleModal #permGrid input[type=checkbox]').forEach(function (cb) {
            if (cb.name && cb.checked) { fd.append(cb.name, '1'); }
        });
        fetch('create-company-role-ajax.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    errBox.textContent = data.message || 'Could not create the role.';
                    errBox.style.display = 'block';
                    return;
                }
                var sel = document.getElementById('companyRoleSelect');
                var opt = document.createElement('option');
                opt.value = data.id;
                opt.textContent = data.role_name;
                sel.appendChild(opt);
                sel.value = data.id;
                $('#crlCreateRoleModal').modal('hide');
            })
            .catch(function () {
                errBox.textContent = 'Network error — the role was not created.';
                errBox.style.display = 'block';
            });
    }
    </script>
</body>

</html>
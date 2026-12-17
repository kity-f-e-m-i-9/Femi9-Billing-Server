<?php
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('company_roles');
require_once __DIR__ . '/../shared/CompanyRoleTemplates.php';
require_once __DIR__ . '/../shared/CompanyRolePageVisibility.php';
require_once __DIR__ . '/../shared/db-helpers.php';
require_once __DIR__ . '/include/PermissionCheckboxWidget.php';
require_once __DIR__ . '/include/CompanyRolePermissionGrid.php';
error_reporting(0);

ensureCompanyRoleTables($db_conn);
ensureCompanyRolePageVisibilityTables($db_conn);

// Self-migrating column, same convention as users_add.php/users_edit.php
// (the only 2 places that previously created it) — this page also reads it
// (the "N existing user(s) on this Role" count below), so it must ensure
// the column exists too instead of relying on one of those pages having
// been visited first on a given DB.
if ($db_conn->query("SHOW COLUMNS FROM admin_log LIKE 'applied_company_role_id'")->num_rows === 0) {
    $db_conn->query("ALTER TABLE admin_log ADD COLUMN applied_company_role_id INT NULL DEFAULT NULL");
}

$canEdit = hasPermission('company_roles');
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
    $formAction = $_POST['form_action'] ?? '';

    if ($formAction === 'create_role') {
        $roleName = trim($_POST['role_name'] ?? '');
        if ($roleName === '') {
            $error = 'Role name is required.';
        } else {
            $stmt = $db_conn->prepare("INSERT INTO company_roles (role_name) VALUES (?)");
            $stmt->bind_param('s', $roleName);
            $stmt->execute();
            $newId = $stmt->insert_id;
            $stmt->close();
            header("Location: manage-company-roles.php?edit_role={$newId}");
            exit;
        }
    }

    if ($formAction === 'delete_role') {
        $roleId = (int) ($_POST['role_id'] ?? 0);
        $stmt = $db_conn->prepare("DELETE FROM company_role_permissions WHERE role_id=?");
        $stmt->bind_param('i', $roleId);
        $stmt->execute();
        $stmt->close();
        $stmt = $db_conn->prepare("DELETE FROM company_roles WHERE id=?");
        $stmt->bind_param('i', $roleId);
        $stmt->execute();
        $stmt->close();
        $message = 'Role deleted.';
    }

    if ($formAction === 'save_permissions') {
        $roleId = (int) ($_POST['role_id'] ?? 0);
        $allCols = companyRoleAllPermColumns();
        $stmt = $db_conn->prepare("DELETE FROM company_role_permissions WHERE role_id=?");
        $stmt->bind_param('i', $roleId);
        $stmt->execute();
        $stmt->close();

        $ins = $db_conn->prepare("INSERT INTO company_role_permissions (role_id, perm_key, allowed) VALUES (?,?,?)");
        foreach ($allCols as $col) {
            $allowed = (isset($_POST['perm_' . $col]) && $_POST['perm_' . $col] == '1') ? 1 : 0;
            $ins->bind_param('isi', $roleId, $col, $allowed);
            $ins->execute();
        }
        $ins->close();

        $allSlugs = companyRoleAllPageSlugs();
        $stmt = $db_conn->prepare("DELETE FROM company_role_page_visibility WHERE role_id=?");
        $stmt->bind_param('i', $roleId);
        $stmt->execute();
        $stmt->close();
        $insPg = $db_conn->prepare("INSERT INTO company_role_page_visibility (role_id, page_slug, visible) VALUES (?,?,?)");
        foreach (array_unique($allSlugs) as $slug) {
            $visible = (isset($_POST['page_' . $slug]) && $_POST['page_' . $slug] == '1') ? 1 : 0;
            $insPg->bind_param('isi', $roleId, $slug, $visible);
            $insPg->execute();
        }
        $insPg->close();

        $resynced = companyRoleResyncAllUsers($db_conn, $roleId);
        $message = 'Role permissions saved.' . ($resynced > 0 ? " Re-applied to {$resynced} existing user(s) already on this Role." : '');
    }

    if ($formAction === 'resync_role_users') {
        $roleId = (int) ($_POST['role_id'] ?? 0);
        $resynced = companyRoleResyncAllUsers($db_conn, $roleId);
        $message = $resynced > 0
            ? "Re-applied this Role's current permissions to {$resynced} existing user(s)."
            : 'No existing users currently have this Role applied.';
    }
}

$roles = companyRoleListAll($db_conn);

$editRole = null;
$editPermMap = [];
$editPageVisMap = [];
if (isset($_GET['edit_role'])) {
    $editRoleId = (int) $_GET['edit_role'];
    foreach ($roles as $r) { if ((int) $r['id'] === $editRoleId) { $editRole = $r; break; } }
    $editRoleUserCount = 0;
    if ($editRole) {
        $editPermMap = companyRoleGetPermissionMap($db_conn, $editRoleId);
        $editPageVisMap = companyRoleGetPageVisibilityMap($db_conn, $editRoleId);
        $cntStmt = $db_conn->prepare("SELECT COUNT(*) c FROM admin_log WHERE applied_company_role_id=?");
        $cntStmt->bind_param('i', $editRoleId);
        $cntStmt->execute();
        $editRoleUserCount = (int) ($cntStmt->get_result()->fetch_assoc()['c'] ?? 0);
        $cntStmt->close();
    }
}

$title = "Manage Company Roles";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?=htmlspecialchars($title)?> : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        .crl-card { background:#fff; border-radius:10px; padding:18px 20px; margin-bottom:18px; box-shadow:0 1px 3px rgba(0,0,0,0.08); }
        .crl-role-row { display:flex; justify-content:space-between; align-items:center; padding:10px 0; border-bottom:1px solid #f0f0f0; }
        .crl-role-row:last-of-type { border-bottom:none; }
    </style>
    <?php renderCompanyRolePermGridStyles(); ?>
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

            <div class="page-header"><h2>Manage Company Roles</h2>
                <p style="color:#666;font-size:13px;">Create a reusable Role once — exactly which sidebar sections/pages and which real buttons on each (View/Edit/Delete, plus page-specific ones like Login As / Active-Inactive) — then pick that Role on the <a href="users_add">Add User</a> screen to auto-fill a new sub-user's permissions from it. Picking a Role copies its current permissions in as a starting point you can still adjust before saving the user; changing the Role afterwards does not retroactively change any user already created from it.</p>
            </div>

            <?php if ($message): ?><div class="alert alert-success"><?=htmlspecialchars($message)?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger"><?=htmlspecialchars($error)?></div><?php endif; ?>

            <div class="crl-card">
                <h4>Roles</h4>
                <?php foreach ($roles as $r): ?>
                <div class="crl-role-row">
                    <div><strong><?=htmlspecialchars($r['role_name'])?></strong></div>
                    <div>
                        <a href="?edit_role=<?=$r['id']?>" class="btn btn-sm btn-outline-primary">Edit Permissions</a>
                        <?php if ($canEdit): ?>
                        <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this role?');">
                            <input type="hidden" name="form_action" value="delete_role">
                            <input type="hidden" name="role_id" value="<?=$r['id']?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if (empty($roles)): ?><p style="color:#999;">No roles yet — create one below.</p><?php endif; ?>

                <?php if ($canEdit): ?>
                <form method="POST" style="margin-top:14px;display:flex;gap:8px;">
                    <input type="hidden" name="form_action" value="create_role">
                    <input type="text" name="role_name" placeholder="New role name, e.g. 'Accounts Only'" class="form-control" style="max-width:280px;" required>
                    <button type="submit" class="btn btn-primary">+ Create Role</button>
                </form>
                <?php endif; ?>
            </div>

            <?php if ($editRole): ?>
            <div class="crl-card">
                <h4>Edit: <?=htmlspecialchars($editRole['role_name'])?></h4>
                <p style="color:#6b7280;font-size:13px;margin-bottom:12px;">
                    <?php if ($editRoleUserCount > 0): ?>
                        <?=$editRoleUserCount?> existing user(s) currently have this Role applied (via "Apply Role" on their Edit User screen).
                        Saving permissions below automatically re-applies them to all <?=$editRoleUserCount?> — no need to edit each user one by one.
                        <?php if ($canEdit): ?>
                        <form method="POST" style="display:inline;" onsubmit="return confirm('Re-apply this Role\'s CURRENT permissions to all <?=$editRoleUserCount?> user(s) on it right now?');">
                            <input type="hidden" name="form_action" value="resync_role_users">
                            <input type="hidden" name="role_id" value="<?=$editRole['id']?>">
                            <button type="submit" class="btn btn-sm btn-outline-secondary" style="margin-left:6px;">&#8635; Re-sync all <?=$editRoleUserCount?> user(s) now</button>
                        </form>
                        <?php endif; ?>
                    <?php else: ?>
                        No existing users currently have this Role applied yet.
                    <?php endif; ?>
                </p>
                <form method="POST" id="crlForm">
                    <input type="hidden" name="form_action" value="save_permissions">
                    <input type="hidden" name="role_id" value="<?=$editRole['id']?>">

                    <?php if ($canEdit): ?>
                    <div style="margin-bottom:10px;display:flex;gap:8px;">
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="crlSelectAllPages('view')">Select All (View Only)</button>
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="crlSelectAllPages('all')">Select All (Full Access)</button>
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="crlSelectAllPages('none')">Clear All</button>
                    </div>
                    <?php endif; ?>

                    <p style="color:#666;font-size:12.5px;margin:-4px 0 10px;">Click a sidebar section below to open it — then tick exactly which pages, and which buttons on each page, this role includes.</p>

                    <?php renderCompanyRolePermGrid($editPermMap, $canEdit, $editPageVisMap); ?>

                    <?php if ($canEdit): ?><button type="submit" class="btn btn-primary" style="margin-top:14px;">Save Permissions</button><?php endif; ?>
                </form>
            </div>
            <?php endif; ?>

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
<?php renderPermGroupScript(); renderCompanyRolePermGridScript(); ?>
</body>
</html>

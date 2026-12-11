<?php
/**
 * AJAX endpoint behind the "+ Create New Role" modal on users_add.php — lets
 * a Company admin create a brand-new Company Role (name + its full
 * permission grid) without ever leaving the Add User screen. Same
 * company_roles / company_role_permissions tables and save logic as
 * manage-company-roles.php's own "create_role" + "save_permissions"
 * handlers, just combined into one POST and returning JSON instead of a
 * redirect.
 */
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('company_roles');
require_once __DIR__ . '/../shared/CompanyRoleTemplates.php';
require_once __DIR__ . '/../shared/CompanyRolePageVisibility.php';
header('Content-Type: application/json');
error_reporting(0);

ensureCompanyRoleTables($db_conn);
ensureCompanyRolePageVisibilityTables($db_conn);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hasPermission('company_roles')) {
    echo json_encode(['success' => false, 'message' => 'Not allowed.']);
    exit;
}

$roleName = trim($_POST['role_name'] ?? '');
if ($roleName === '') {
    echo json_encode(['success' => false, 'message' => 'Role name is required.']);
    exit;
}

$stmt = $db_conn->prepare("INSERT INTO company_roles (role_name) VALUES (?)");
$stmt->bind_param('s', $roleName);
$stmt->execute();
$newId = $stmt->insert_id;
$stmt->close();

$allCols = companyRoleAllPermColumns();
$ins = $db_conn->prepare("INSERT INTO company_role_permissions (role_id, perm_key, allowed) VALUES (?,?,?)");
foreach ($allCols as $col) {
    $allowed = (isset($_POST['perm_' . $col]) && $_POST['perm_' . $col] == '1') ? 1 : 0;
    $ins->bind_param('isi', $newId, $col, $allowed);
    $ins->execute();
}
$ins->close();

$insPg = $db_conn->prepare("INSERT INTO company_role_page_visibility (role_id, page_slug, visible) VALUES (?,?,?)");
foreach (array_unique(companyRoleAllPageSlugs()) as $slug) {
    $visible = (isset($_POST['page_' . $slug]) && $_POST['page_' . $slug] == '1') ? 1 : 0;
    $insPg->bind_param('isi', $newId, $slug, $visible);
    $insPg->execute();
}
$insPg->close();

echo json_encode(['success' => true, 'id' => $newId, 'role_name' => $roleName]);

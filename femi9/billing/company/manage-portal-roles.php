<?php
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('portal_roles');
require_once __DIR__ . '/../shared/PortalRolePermissions.php';
require_once __DIR__ . '/../shared/db-helpers.php';
error_reporting(0);

ensurePortalRoleTables($db_conn);

/**
 * Per-portal page_key inventory, grouped the same way as each portal's own
 * sidebar (femi_menu.php), so this screen reads like that sidebar — click a
 * group, see its pages, tick View/Add/Edit/Delete or hit "All". A page can
 * optionally carry 'fields' — the real sensitive fields this session's TP
 * audit found on it (mobile/GST/bank) — which render as its own small
 * expandable "Customize Fields" row instead of a 5th permission column,
 * since field visibility is a different, finer axis than page access.
 *
 * 'tp' is fully wired today for page-level gating (every sidebar link + its
 * satellite Add/Edit/Delete files calls requirePortalPageAccess() for these
 * exact keys). Field-level wiring (portalRoleFieldVisible() actually used
 * inside the page template) is done so far only for: my_profile (mobile/
 * gst/bank), shop_manage (mobile/gst), customer_manage (mobile/gst) — the
 * rest of the pages listed with 'fields' below have the config UI ready but
 * are NOT yet consumed by their page template (tracked as a known gap).
 *
 * 'marketing' is fully wired for its own pages. 'salesbdm' is wired for its
 * own pages plus one shared company/*.php page (Manage Territory Partner);
 * the rest of the shared company/*.php pages a BDM bridge session reaches
 * still remain governed entirely by PermissionCheck.php's existing
 * salesbdm special-case, not by a Role here.
 */
function portalRolePageGroups(string $portal): array
{
    if ($portal === 'tp') {
        return [
            'Dashboard & Reports' => [
                'gbc' => ['label' => 'GBC Chapter 5 (Dashboard hero card)'],
                'mis_report' => ['label' => 'MIS Report'],
                'invoice_report' => ['label' => 'Invoice Report'],
            ],
            'DM Orders' => [
                'manage_orders' => ['label' => 'Manage Orders'],
            ],
            'Product Order' => [
                'purchase_order_add' => ['label' => 'Purchase Order (Add)'],
                'purchase_order_manage' => ['label' => 'My Purchase Orders'],
                'emergency_requests' => ['label' => 'My Emergency Requests'],
                'advance_payment_add' => ['label' => 'Advance Payment (Add)'],
                'advance_payment_manage' => ['label' => 'My Advance Payments'],
            ],
            'Reward Points & Zone' => [
                'reward_points_pur' => ['label' => 'Reward Points: Pur'],
                'reward_points_sls' => ['label' => 'Reward Points: Sls'],
                'zone_leaderboard' => ['label' => 'Your Zone: Competitor Points'],
            ],
            'Wallet & Referrals' => [
                'wallet_history' => ['label' => 'Wallet History', 'fields' => ['mobile' => 'Mobile Number', 'bank' => 'Bank Details']],
                'referrals' => ['label' => 'My Referrals'],
            ],
            'GST Reports' => [
                'gstr1' => ['label' => 'GSTR1'],
                'gstr3b' => ['label' => 'GSTR3B'],
            ],
            'Demo/Free/Damage' => [
                'demofree_add' => ['label' => 'Add'],
                'demofree_manage' => ['label' => 'Manage'],
            ],
            'Returns & Notes' => [
                'manage_return' => ['label' => 'Manage Return'],
                'debit_note' => ['label' => 'Debit Note'],
                'district_note_add' => ['label' => 'District Notes — Add'],
                'district_note_manage' => ['label' => 'District Notes — Manage'],
            ],
            'Stock' => [
                'overall_stock' => ['label' => 'Overall Stock'],
            ],
            'Shop (Retailers)' => [
                'shop_add' => ['label' => 'Add Shop', 'fields' => ['gst' => 'GSTIN']], // Mobile is the shop's own required login/search key — not offered as hideable here
                'shop_manage' => ['label' => 'Manage Shop (incl. Edit/Delete)', 'fields' => ['mobile' => 'Mobile Number']],
                'shop_invoice_add' => ['label' => 'Add Invoice', 'fields' => ['mobile' => 'Mobile Number', 'bank' => 'Bank Details']],
                'shop_invoice_manage' => ['label' => 'Manage Invoice', 'fields' => ['mobile' => 'Mobile Number']],
                'shop_report' => ['label' => 'Shop Report'],
            ],
            'Customer' => [
                'customer_add' => ['label' => 'Add Customer', 'fields' => ['gst' => 'GSTIN']], // Mobile is the customer's own required login/search key — not offered as hideable here
                'customer_manage' => ['label' => 'Manage Customer (incl. Edit/Delete)', 'fields' => ['mobile' => 'Mobile Number', 'gst' => 'GSTIN']],
                'customer_invoice_add' => ['label' => 'Add Invoice', 'fields' => ['mobile' => 'Mobile Number', 'bank' => 'Bank Details', 'gst' => 'GSTIN']],
                'customer_invoice_manage' => ['label' => 'Manage Invoice'],
            ],
            'Other' => [
                'agreement' => ['label' => 'Agreement'],
                'account_manager' => ['label' => 'Account Manager'],
            ],
            'Security' => [
                'my_profile' => ['label' => 'My Profile', 'fields' => ['mobile' => 'Mobile Number', 'gst' => 'GSTIN', 'bank' => 'Bank Details']],
            ],
        ];
    }
    // Marketing Staff — mirrors marketing/femi_menu.php's sidebar grouping.
    // "Work Start Requests", "Daily Assign District TPs", "Daily Assign
    // Report", "My Team" and "TP Paid vs Billed (Zone)" only ever show in
    // the sidebar for a DM who has their own subordinates ($hasTeamMN); a
    // plain individual-contributor DM never sees them regardless of role,
    // same as today. "Reports" (Product/No Orders) similarly only shows for
    // user_position==1 (ASM+). Restricting one of these page_keys in a Role
    // only matters for logins that would otherwise see the link at all.
    if ($portal === 'marketing') {
        return [
            'Dashboard' => [
                'dashboard' => ['label' => 'Dashboard'],
            ],
            'Shop' => [
                'shop_add' => ['label' => 'Add Shop'],
                'shop_manage' => ['label' => 'Manage Shop'],
            ],
            'New Order' => [
                'order_get' => ['label' => 'Get Order'],
                'order_no' => ['label' => 'No Order'],
            ],
            "Manage Order's" => [
                'order_manage_product' => ['label' => 'Product Orders'],
                'order_manage_no' => ['label' => 'No Orders'],
            ],
            'Reports & Tracking' => [
                'daily_visit_report' => ['label' => 'My Daily Visit Report'],
                'assigned_tps_stock' => ['label' => "Your Assigned TPs Stock"],
                'assigned_tp_reward_points' => ['label' => "Your TPs' Reward Points"],
                'firka_assignments' => ['label' => 'Firka Assignments'],
                'kpi' => ['label' => 'KPI'],
            ],
            'Daily Work Start' => [
                'daily_work_start' => ['label' => 'Daily Work Start'],
                'work_start_requests' => ['label' => 'Work Start Requests (DM with team only)'],
            ],
            'Team (DM with team only)' => [
                'daily_assign_district_tps' => ['label' => 'Daily Assign District TPs'],
                'daily_assign_report' => ['label' => 'Daily Assign Report'],
                'my_team' => ['label' => 'My Team'],
                'team_tp_paid_vs_billed' => ['label' => 'TP Paid vs Billed (Zone)'],
            ],
            'Awareness Campaign' => [
                'awareness_campaign' => ['label' => 'Awareness Campaign'],
            ],
            'Expenses' => [
                'expenses_add' => ['label' => 'Add Expenses'],
                'expenses_manage' => ['label' => 'Manage Expenses'],
            ],
            'Reports (ASM+ only)' => [
                'reports_product_orders' => ['label' => 'Product Orders Report'],
                'reports_no_orders' => ['label' => 'No Orders Report'],
            ],
        ];
    }
    // Sales BDM — covers this portal's OWN pages (salesbdm/*.php), plus one
    // shared company/*.php page wired in 2026-12-23 (see "Shared Company
    // Pages" below). Channel Partner / District Manager sidebar sections
    // (the rest of the shared company/*.php pages a BDM bridge session also
    // reaches) still remain governed entirely by
    // company/include/PermissionCheck.php's existing salesbdm special-case
    // in requirePermission()/hasPermission() — not wired here.
    if ($portal === 'salesbdm') {
        return [
            'Dashboard & Reports' => [
                'dashboard' => ['label' => 'Dashboard'],
                'kpi' => ['label' => 'KPI'],
                'dashboard_crm' => ['label' => 'CRM Dashboard'],
                'pending_amount' => ['label' => 'Pending Amount'],
            ],
            'TP Reports' => [
                'tp_purchase_order' => ['label' => 'TP Purchase Order'],
                'tp_advance_payment_report' => ['label' => 'TP Advance Payment Report'],
                'tp_active_status_check' => ['label' => 'Active TP Status Check'],
                'reward_points_tp' => ['label' => 'Reward Points: TPs'],
            ],
            'Our Team' => [
                'my_team_tree' => ['label' => 'Tree View'],
                'my_team_report' => ['label' => 'Our Team Report'],
            ],
            'District Notes' => [
                'district_note_add' => ['label' => 'Add Note'],
                'district_note_manage' => ['label' => 'Manage Notes'],
            ],
            'Other' => [
                'location_change_requests' => ['label' => 'Location Change Requests'],
                'courier_amount_requests' => ['label' => 'Courier Amount Requests'],
                'shop_invoice_permission_requests' => ['label' => 'Shop Invoice Permission Requests'],
            ],
            // Shared company/*.php page — View/Add/Edit/Delete here actually
            // gate manage-territory-partner.php (+ add/edit/delete/action
            // scripts), on top of (not instead of) the existing BDM own-
            // district scoping in BdmTpScope.php. Only Territory Partner is
            // wired so far; Channel Partner/District Manager are not.
            'Shared Company Pages' => [
                'territory_partner_manage' => ['label' => 'Manage Territory Partner'],
            ],
        ];
    }
    return [];
}

function portalRolePageKeys(string $portal): array
{
    $flat = [];
    foreach (portalRolePageGroups($portal) as $group => $pages) {
        foreach ($pages as $pk => $meta) { $flat[$pk] = $meta['label']; }
    }
    return $flat;
}

function portalLabel(string $portal): string
{
    return match ($portal) {
        'tp' => 'Territory Partner',
        'marketing' => 'Marketing Staff',
        'salesbdm' => 'Sales BDM',
        default => $portal,
    };
}

/**
 * Which real columns on each portal's own login table hold the display
 * name/mobile/code and the "not deleted" filter — used to list/search
 * members for the "Members in this Role" section below, so a role can be
 * created AND staffed from this one screen (matching the Add User
 * Permission screen's own single-page "create login + set permissions"
 * flow, for these portal logins instead of Company sub-users).
 */
function portalMemberColumns(string $portal): array
{
    return match ($portal) {
        'tp' => ['name' => 'name', 'mobile' => 'mobile', 'code' => 'tp_id'],
        'marketing' => ['name' => 'ms_name', 'mobile' => 'ms_mobile', 'code' => null],
        'salesbdm' => ['name' => 'bdm_name', 'mobile' => 'bdm_mobile', 'code' => null],
        default => ['name' => 'id', 'mobile' => null, 'code' => null],
    };
}

$portal = $_GET['portal'] ?? 'tp';
if (!in_array($portal, ['tp', 'marketing', 'salesbdm'], true)) { $portal = 'tp'; }
// self-migrating: role_id only got added to territory_partners so far via the
// set_member_role handler below being hit at least once for 'tp' — marketing_staff
// / sales_bdm_staff never had it added at all, so just viewing those tabs 500'd
// on the login-count query further down. Guarantee it exists for whichever
// portal tab is actually being viewed.
ensurePortalRoleIdColumn($db_conn, portalLoginTable($portal));
$canEdit = hasPermission('portal_roles'); // base perm doubles as edit here, same as several single-flag modules

$message = '';
$error = '';

// ---- POST handlers -------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
    $formAction = $_POST['form_action'] ?? '';

    if ($formAction === 'create_role') {
        $roleName = trim((string) ($_POST['role_name'] ?? ''));
        $portalIn = $_POST['portal_type'] ?? 'tp';
        if (!in_array($portalIn, ['tp', 'marketing', 'salesbdm'], true)) { $portalIn = 'tp'; }
        if ($roleName === '') {
            $error = 'Role name is required.';
        } else {
            $stmt = $db_conn->prepare("INSERT INTO portal_roles (portal_type, role_name, is_default, allow_bridge) VALUES (?, ?, 0, 1)");
            $stmt->bind_param('ss', $portalIn, $roleName);
            $stmt->execute();
            $newId = (int) $db_conn->insert_id;
            $stmt->close();
            header("Location: manage-portal-roles.php?portal={$portalIn}&edit_role={$newId}&created=1");
            exit;
        }
    }

    if ($formAction === 'save_permissions') {
        $roleId = (int) ($_POST['role_id'] ?? 0);
        $allowBridge = isset($_POST['allow_bridge']) ? 1 : 0;

        $roleRow = db_q($db_conn, "SELECT id, portal_type, is_default FROM portal_roles WHERE id=?", [$roleId])->fetch_assoc();
        if (!$roleRow) {
            $error = 'Role not found.';
        } else {
            $stmt = $db_conn->prepare("UPDATE portal_roles SET allow_bridge=? WHERE id=?");
            $stmt->bind_param('ii', $allowBridge, $roleId);
            $stmt->execute();
            $stmt->close();

            foreach (portalRolePageGroups($roleRow['portal_type']) as $group => $pages) {
                foreach ($pages as $pk => $meta) {
                    $canView = isset($_POST["perm_{$pk}_view"]) ? 1 : 0;
                    $canAdd = isset($_POST["perm_{$pk}_add"]) ? 1 : 0;
                    $canEditFlag = isset($_POST["perm_{$pk}_edit"]) ? 1 : 0;
                    $canDelete = isset($_POST["perm_{$pk}_delete"]) ? 1 : 0;
                    $stmt = $db_conn->prepare(
                        "INSERT INTO portal_role_permissions (role_id, page_key, can_view, can_add, can_edit, can_delete)
                         VALUES (?, ?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE can_view=VALUES(can_view), can_add=VALUES(can_add), can_edit=VALUES(can_edit), can_delete=VALUES(can_delete)"
                    );
                    $stmt->bind_param('isiiii', $roleId, $pk, $canView, $canAdd, $canEditFlag, $canDelete);
                    $stmt->execute();
                    $stmt->close();

                    foreach (($meta['fields'] ?? []) as $fk => $fieldLabel) {
                        $isVisible = isset($_POST["field_{$pk}_{$fk}"]) ? 1 : 0;
                        $stmt = $db_conn->prepare(
                            "INSERT INTO portal_role_field_visibility (role_id, page_key, field_key, is_visible)
                             VALUES (?, ?, ?, ?)
                             ON DUPLICATE KEY UPDATE is_visible=VALUES(is_visible)"
                        );
                        $stmt->bind_param('issi', $roleId, $pk, $fk, $isVisible);
                        $stmt->execute();
                        $stmt->close();
                    }
                }
            }
            $message = 'Role permissions saved.';
        }
    }

    if ($formAction === 'set_member_role') {
        $portalIn = $_POST['portal_type'] ?? 'tp';
        if (!in_array($portalIn, ['tp', 'marketing', 'salesbdm'], true)) { $portalIn = 'tp'; }
        $memberId = (int) ($_POST['member_id'] ?? 0);
        $targetRoleId = (int) ($_POST['target_role_id'] ?? 0);
        $table = portalLoginTable($portalIn);
        ensurePortalRoleIdColumn($db_conn, $table);

        $validTarget = $targetRoleId === 0; // 0 = "Full Access (default)" option, stored as NULL
        if (!$validTarget) {
            $chk = db_q($db_conn, "SELECT id FROM portal_roles WHERE id=? AND portal_type=?", [$targetRoleId, $portalIn])->fetch_assoc();
            $validTarget = (bool) $chk;
        }

        if ($memberId > 0 && $validTarget) {
            $roleValue = $targetRoleId === 0 ? null : $targetRoleId;
            $stmt = $db_conn->prepare("UPDATE `{$table}` SET role_id=? WHERE id=?");
            $stmt->bind_param('ii', $roleValue, $memberId);
            $stmt->execute();
            $stmt->close();
            $message = 'Member role updated.';
        } else {
            $error = 'Invalid member or role selected.';
        }
        $portal = $portalIn;
    }

    if ($formAction === 'delete_role') {
        $roleId = (int) ($_POST['role_id'] ?? 0);
        $roleRow = db_q($db_conn, "SELECT id, portal_type, is_default FROM portal_roles WHERE id=?", [$roleId])->fetch_assoc();
        if (!$roleRow) {
            $error = 'Role not found.';
        } elseif ((int) $roleRow['is_default'] === 1) {
            $error = 'The default "Full Access" role cannot be deleted.';
        } else {
            $table = portalLoginTable($roleRow['portal_type']);
            $inUse = db_q($db_conn, "SELECT COUNT(*) AS c FROM `{$table}` WHERE role_id=?", [$roleId])->fetch_assoc();
            $movedCount = (int) $inUse['c'];
            if ($movedCount > 0) {
                // Every login currently in this role moves to the default
                // "Full Access" role (role_id=NULL) instead of being left
                // pointing at a role_id that no longer exists.
                $stmt = $db_conn->prepare("UPDATE `{$table}` SET role_id=NULL WHERE role_id=?");
                $stmt->bind_param('i', $roleId);
                $stmt->execute();
                $stmt->close();
            }
            $stmt = $db_conn->prepare("DELETE FROM portal_role_field_visibility WHERE role_id=?");
            $stmt->bind_param('i', $roleId);
            $stmt->execute();
            $stmt->close();
            $stmt = $db_conn->prepare("DELETE FROM portal_role_permissions WHERE role_id=?");
            $stmt->bind_param('i', $roleId);
            $stmt->execute();
            $stmt->close();
            $stmt = $db_conn->prepare("DELETE FROM portal_roles WHERE id=?");
            $stmt->bind_param('i', $roleId);
            $stmt->execute();
            $stmt->close();
            $message = 'Role deleted.' . ($movedCount > 0 ? " {$movedCount} login(s) that were in it moved to Full Access." : '');
        }
        $portal = $roleRow['portal_type'] ?? $portal;
    }
}

if (isset($_GET['created'])) { $message = 'Role created — set its permissions below.'; }

// ---- Data for render ------------------------------------------------------
ensureDefaultFullAccessRole($db_conn, $portal); // guarantee "Full Access" exists before listing
$roles = [];
$res = $db_conn->prepare("SELECT id, role_name, is_default, allow_bridge FROM portal_roles WHERE portal_type=? ORDER BY is_default DESC, role_name ASC");
$res->bind_param('s', $portal);
$res->execute();
$rolesResult = $res->get_result();
while ($r = $rolesResult->fetch_assoc()) {
    $table = portalLoginTable($portal);
    $cnt = db_q($db_conn, "SELECT COUNT(*) AS c FROM `{$table}` WHERE role_id=?", [$r['id']])->fetch_assoc();
    $r['login_count'] = (int) $cnt['c'];
    $roles[] = $r;
}
$res->close();

$editRoleId = isset($_GET['edit_role']) ? (int) $_GET['edit_role'] : null;
$editRole = null;
$editPermsByKey = [];
$editFieldsByKey = [];
if ($editRoleId) {
    foreach ($roles as $r) { if ((int) $r['id'] === $editRoleId) { $editRole = $r; break; } }
    if ($editRole) {
        $pres = $db_conn->prepare("SELECT page_key, can_view, can_add, can_edit, can_delete FROM portal_role_permissions WHERE role_id=?");
        $pres->bind_param('i', $editRoleId);
        $pres->execute();
        $pr = $pres->get_result();
        while ($row = $pr->fetch_assoc()) { $editPermsByKey[$row['page_key']] = $row; }
        $pres->close();

        $fres = $db_conn->prepare("SELECT page_key, field_key, is_visible FROM portal_role_field_visibility WHERE role_id=?");
        $fres->bind_param('i', $editRoleId);
        $fres->execute();
        $fr = $fres->get_result();
        while ($row = $fr->fetch_assoc()) { $editFieldsByKey[$row['page_key']][$row['field_key']] = (int) $row['is_visible']; }
        $fres->close();
    }
}

// ---- Members in the role being edited, + the pool available to add ------
$roleMembers = [];
$availableMembers = [];
if ($editRole) {
    $table = portalLoginTable($portal);
    $cols = portalMemberColumns($portal);
    $codeSelect = $cols['code'] ? "`{$cols['code']}` AS code" : "NULL AS code";
    $mobileSelect = $cols['mobile'] ? "`{$cols['mobile']}` AS mobile" : "NULL AS mobile";

    if ((int) $editRole['is_default'] === 1) {
        // the default role's own "members" are everyone with no role set at all,
        // PLUS anyone explicitly pointed at this row (both self-heal to the same place)
        $sql = "SELECT id, `{$cols['name']}` AS name, {$mobileSelect}, {$codeSelect}
                FROM `{$table}` WHERE (role_id = ? OR role_id IS NULL) AND deleted_at IS NULL ORDER BY name ASC";
    } else {
        $sql = "SELECT id, `{$cols['name']}` AS name, {$mobileSelect}, {$codeSelect}
                FROM `{$table}` WHERE role_id = ? AND deleted_at IS NULL ORDER BY name ASC";
    }
    $stmt = $db_conn->prepare($sql);
    $stmt->bind_param('i', $editRoleId);
    $stmt->execute();
    $rm = $stmt->get_result();
    while ($row = $rm->fetch_assoc()) { $roleMembers[] = $row; }
    $stmt->close();

    // Everyone else in this portal (not already shown above) — the pool to pick from to add into this role
    $memberIdsInRole = array_column($roleMembers, 'id');
    $excludeSql = $memberIdsInRole ? ('AND id NOT IN (' . implode(',', array_map('intval', $memberIdsInRole)) . ')') : '';
    $sqlAvail = "SELECT id, `{$cols['name']}` AS name, {$mobileSelect}, {$codeSelect}
                 FROM `{$table}` WHERE deleted_at IS NULL {$excludeSql} ORDER BY name ASC LIMIT 2000";
    $ra = $db_conn->query($sqlAvail);
    if ($ra) { while ($row = $ra->fetch_assoc()) { $availableMembers[] = $row; } }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manage Portal Roles</title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        .prl-tabs { display:flex; gap:8px; margin-bottom:16px; }
        .prl-tabs a { padding:8px 16px; border-radius:6px; background:#f1f1f1; color:#333; text-decoration:none; font-size:13.5px; }
        .prl-tabs a.active { background:#6b0f1a; color:#fff; }
        .prl-card { background:#fff; border-radius:8px; padding:18px; margin-bottom:18px; box-shadow:0 1px 3px rgba(0,0,0,.08); }
        .prl-role-row { display:flex; align-items:center; justify-content:space-between; padding:10px 0; border-bottom:1px solid #eee; }
        .prl-role-row:last-child { border-bottom:none; }
        .prl-badge { display:inline-block; padding:2px 8px; border-radius:10px; font-size:11.5px; margin-left:6px; }
        .prl-badge-default { background:#e0f2e9; color:#1b7a43; }
        .prl-badge-bridge { background:#eef2ff; color:#3b4ba0; }
        table.prl-perm-table { width:100%; border-collapse:collapse; font-size:13px; }
        table.prl-perm-table th, table.prl-perm-table td { padding:7px 8px; border-bottom:1px solid #f0f0f0; text-align:center; }
        table.prl-perm-table th:first-child, table.prl-perm-table td:first-child { text-align:left; }
        table.prl-perm-table th { background:#fafafa; position:sticky; top:0; }
        tr.prl-group-row td { background:#f6f3ea; font-weight:700; font-size:12.5px; text-transform:uppercase; letter-spacing:.03em; color:#6b0f1a; padding:9px 8px; cursor:pointer; user-select:none; }
        tr.prl-group-row:hover td { background:#efe9d8; }
        .prl-chevron { display:inline-block; width:14px; font-size:11px; }
        .prl-group-status { float:right; text-transform:none; letter-spacing:0; font-weight:600; font-size:11px; }
        .prl-group-status.customized { color:#b45309; }
        .prl-group-status.default { color:#15803d; }
        .prl-fields-link { font-size:11.5px; color:#3b4ba0; cursor:pointer; text-decoration:underline; margin-left:6px; }
        tr.prl-fields-row { display:none; background:#fbfbfb; }
        tr.prl-fields-row.open { display:table-row; }
        tr.prl-fields-row td { text-align:left; padding:8px 8px 10px 24px; font-size:12.5px; }
        tr.prl-fields-row label { margin-right:16px; font-weight:normal; }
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

            <div class="page-header"><h2>Manage Portal Roles</h2>
                <p style="color:#666;font-size:13px;">Controls what the Territory Partner / Marketing Staff / Sales BDM logins themselves can see and do (sidebar + action pages, and which fields show on a page) — separate from the "Add User Permission" screen above, which only governs Company's own sub-user logins.</p>
            </div>

            <?php if ($message): ?><div class="alert alert-success"><?=htmlspecialchars($message)?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger"><?=htmlspecialchars($error)?></div><?php endif; ?>

            <div class="prl-tabs">
                <a href="?portal=tp" class="<?=$portal==='tp'?'active':''?>">Territory Partner</a>
                <a href="?portal=marketing" class="<?=$portal==='marketing'?'active':''?>">Marketing Staff</a>
                <a href="?portal=salesbdm" class="<?=$portal==='salesbdm'?'active':''?>">Sales BDM</a>
            </div>

            <?php if (empty(portalRolePageGroups($portal)) && $portal !== 'tp'): ?>
            <div class="alert alert-warning">Page-level gating for the <?=htmlspecialchars(portalLabel($portal))?> portal is not wired yet — a Role here only controls the Bridge Allow toggle for now.</div>
            <?php endif; ?>

            <div class="prl-card">
                <h4>Roles — <?=htmlspecialchars(portalLabel($portal))?></h4>
                <?php foreach ($roles as $r): ?>
                <div class="prl-role-row">
                    <div>
                        <strong><?=htmlspecialchars($r['role_name'])?></strong>
                        <?php if ((int)$r['is_default']===1): ?><span class="prl-badge prl-badge-default">Default — everyone keeps this unless reassigned</span><?php endif; ?>
                        <?php if ((int)$r['allow_bridge']===1): ?><span class="prl-badge prl-badge-bridge">Bridge Allowed</span><?php endif; ?>
                        <span style="color:#888;font-size:12.5px;"> &middot; <?=$r['login_count']?> login(s) assigned</span>
                    </div>
                    <div>
                        <a href="?portal=<?=$portal?>&edit_role=<?=$r['id']?>" class="btn btn-sm btn-outline-primary">Edit Permissions</a>
                        <?php if ($canEdit && (int)$r['is_default']!==1): ?>
                        <form method="POST" style="display:inline;" onsubmit="return confirm(<?=(int)$r['login_count'] > 0 ? "'Delete this role? ".(int)$r['login_count']." login(s) in it will be moved to Full Access.'" : "'Delete this role?'"?>);">
                            <input type="hidden" name="form_action" value="delete_role">
                            <input type="hidden" name="role_id" value="<?=$r['id']?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php if ($canEdit): ?>
                <form method="POST" style="margin-top:14px;display:flex;gap:8px;">
                    <input type="hidden" name="form_action" value="create_role">
                    <input type="hidden" name="portal_type" value="<?=$portal?>">
                    <input type="text" name="role_name" placeholder="New role name, e.g. 'View Only'" class="form-control" style="max-width:280px;" required>
                    <button type="submit" class="btn btn-primary">+ Create Role</button>
                </form>
                <?php endif; ?>
            </div>

            <?php if ($editRole): ?>
            <div class="prl-card">
                <h4>Edit: <?=htmlspecialchars($editRole['role_name'])?></h4>
                <form method="POST" id="prlForm">
                    <input type="hidden" name="form_action" value="save_permissions">
                    <input type="hidden" name="role_id" value="<?=$editRole['id']?>">

                    <label style="display:block;margin-bottom:14px;">
                        <input type="checkbox" name="allow_bridge" <?=((int)$editRole['allow_bridge']===1)?'checked':''?> <?=$canEdit?'':'disabled'?>>
                        Allow Company "Login As" Bridge for this role
                    </label>

                    <?php $pageGroups = portalRolePageGroups($portal); ?>
                    <?php if (!empty($pageGroups)): ?>
                    <?php if ($canEdit): ?>
                    <div style="margin-bottom:10px;display:flex;gap:8px;">
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="prlSelectAllPages('view')">Select All (View Only)</button>
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="prlSelectAllPages('all')">Select All (Full Access)</button>
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="prlSelectAllPages('none')">Clear All</button>
                    </div>
                    <?php endif; ?>
                    <p style="color:#666;font-size:12.5px;margin:-4px 0 10px;">Click a sidebar section below to open it — same groups as this portal's own sidebar — then tick which pages, and which actions on each, this role can reach.</p>
                    <table class="prl-perm-table">
                        <thead><tr><th>Sidebar Section / Page</th><th>View</th><th>Add</th><th>Edit</th><th>Delete</th><th>All</th></tr></thead>
                        <tbody>
                        <?php $rowN = 0; $groupIdx = 0; foreach ($pageGroups as $group => $pages): $groupIdx++;
                            $groupHasOverride = false;
                            foreach ($pages as $pk => $meta) { if (isset($editPermsByKey[$pk])) { $groupHasOverride = true; break; } }
                        ?>
                            <tr class="prl-group-row" onclick="prlToggleGroup(<?=$groupIdx?>)">
                                <td colspan="6">
                                    <span class="prl-chevron" id="prl-chev-<?=$groupIdx?>" data-state="<?=$groupHasOverride?'open':'closed'?>"><?=$groupHasOverride?'&#9660;':'&#9654;'?></span>
                                    <?=htmlspecialchars($group)?>
                                    <span class="prl-group-status <?=$groupHasOverride?'customized':'default'?>"><?=$groupHasOverride?'Customized':'Full Access (default)'?> &middot; <?=count($pages)?> page<?=count($pages)===1?'':'s'?></span>
                                </td>
                            </tr>
                            <?php foreach ($pages as $pk => $meta): $existing = $editPermsByKey[$pk] ?? null; $rowN++; ?>
                            <tr class="prl-grp-<?=$groupIdx?>" style="<?=$groupHasOverride?'':'display:none;'?>">
                                <td>
                                    &nbsp;&nbsp;<?=htmlspecialchars($meta['label'])?>
                                    <?php if (!empty($meta['fields'])): ?>
                                        <span class="prl-fields-link" onclick="event.stopPropagation(); prlToggleFields('<?=$pk?>')">Customize Fields</span>
                                    <?php endif; ?>
                                </td>
                                <?php foreach (['view'=>'can_view','add'=>'can_add','edit'=>'can_edit','delete'=>'can_delete'] as $action=>$col): ?>
                                <td>
                                    <input type="checkbox" class="prl-cb-<?=$pk?>" name="perm_<?=$pk?>_<?=$action?>"
                                        <?= ($existing === null || (int)$existing[$col] === 1) ? 'checked' : '' ?>
                                        <?= $canEdit ? '' : 'disabled' ?>>
                                </td>
                                <?php endforeach; ?>
                                <td><input type="checkbox" onclick="prlToggleAll('<?=$pk?>', this.checked)" <?=$canEdit?'':'disabled'?> title="Tick/untick View+Add+Edit+Delete together"></td>
                            </tr>
                            <?php if (!empty($meta['fields'])): ?>
                            <tr class="prl-fields-row prl-grp-<?=$groupIdx?>" id="prl-fields-<?=$pk?>" style="<?=$groupHasOverride?'':'display:none;'?>">
                                <td colspan="6">
                                    <strong>Fields shown on this page:</strong><br>
                                    <?php foreach ($meta['fields'] as $fk => $fieldLabel): $fv = $editFieldsByKey[$pk][$fk] ?? 1; ?>
                                    <label><input type="checkbox" name="field_<?=$pk?>_<?=$fk?>" <?=$fv===1?'checked':''?> <?=$canEdit?'':'disabled'?>> <?=htmlspecialchars($fieldLabel)?></label>
                                    <?php endforeach; ?>
                                </td>
                            </tr>
                            <?php endif; ?>
                        <?php endforeach; endforeach; ?>
                        </tbody>
                    </table>
                    <p style="color:#888;font-size:12px;margin-top:8px;">A page/field with no row saved yet defaults to fully visible — saving this form makes every current tick explicit, it only changes behaviour where you've un-ticked something.</p>
                    <?php else: ?>
                        <p style="color:#888;">No pages are wired for role-gating in this portal yet.</p>
                    <?php endif; ?>

                    <?php if ($canEdit): ?><button type="submit" class="btn btn-primary" style="margin-top:10px;">Save Permissions</button><?php endif; ?>
                </form>
            </div>

            <div class="prl-card">
                <h4>Members in this Role <span style="color:#888;font-weight:normal;font-size:13px;">(<?=count($roleMembers)?>)</span></h4>
                <p style="color:#666;font-size:12.5px;">Who currently gets these permissions, and who to add — no need to go to each login's own Edit page.</p>
                <table class="prl-perm-table" style="margin-bottom:14px;">
                    <thead><tr><th>Name</th><th>Code</th><th>Mobile</th><th>Move to role</th></tr></thead>
                    <tbody>
                    <?php if (empty($roleMembers)): ?>
                        <tr><td colspan="4" style="text-align:center;color:#999;">No members in this role yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($roleMembers as $m): ?>
                        <tr>
                            <td style="text-align:left;"><?=htmlspecialchars($m['name'] ?? '')?></td>
                            <td><?=htmlspecialchars($m['code'] ?? '-')?></td>
                            <td><?=htmlspecialchars($m['mobile'] ?? '-')?></td>
                            <td>
                                <?php if ($canEdit): ?>
                                <form method="POST" style="display:flex;gap:6px;justify-content:center;">
                                    <input type="hidden" name="form_action" value="set_member_role">
                                    <input type="hidden" name="portal_type" value="<?=$portal?>">
                                    <input type="hidden" name="member_id" value="<?=(int)$m['id']?>">
                                    <select name="target_role_id" class="form-control" style="width:auto;font-size:12.5px;">
                                        <?php foreach ($roles as $rOpt): ?>
                                        <option value="<?=(int)$rOpt['is_default'] === 1 ? 0 : (int)$rOpt['id']?>" <?=((int)$rOpt['id']===(int)$editRole['id'])?'selected':''?>>
                                            <?=htmlspecialchars($rOpt['role_name'])?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-sm btn-outline-primary">Move</button>
                                </form>
                                <?php else: ?>&mdash;<?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <?php if ($canEdit): ?>
                <form method="POST" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <input type="hidden" name="form_action" value="set_member_role">
                    <input type="hidden" name="portal_type" value="<?=$portal?>">
                    <input type="hidden" name="target_role_id" value="<?=(int)$editRole['is_default']===1?0:(int)$editRole['id']?>">
                    <label style="font-weight:600;font-size:13px;">+ Add existing <?=htmlspecialchars(portalLabel($portal))?> to this role:</label>
                    <select name="member_id" class="form-control" style="max-width:380px;" required>
                        <option value="">-- type to search / pick --</option>
                        <?php foreach ($availableMembers as $am): ?>
                        <option value="<?=(int)$am['id']?>">
                            <?=htmlspecialchars($am['name'] ?? '')?><?=$am['code']?' ('.htmlspecialchars($am['code']).')':''?><?=$am['mobile']?' — '.htmlspecialchars($am['mobile']):''?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-primary btn-sm">Add to Role</button>
                </form>
                <?php endif; ?>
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
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
function prlSelectAllPages(mode) {
    document.querySelectorAll('#prlForm input[type=checkbox][name^="perm_"]').forEach(function (cb) {
        if (mode === 'all') { cb.checked = true; }
        else if (mode === 'none') { cb.checked = false; }
        else if (mode === 'view') { cb.checked = cb.name.endsWith('_view'); }
    });
}
function prlToggleFields(pk) {
    var row = document.getElementById('prl-fields-' + pk);
    if (row) { row.classList.toggle('open'); }
}
function prlToggleAll(pk, checked) {
    document.querySelectorAll('.prl-cb-' + pk).forEach(function (cb) { cb.checked = checked; });
}
function prlToggleGroup(idx) {
    var chev = document.getElementById('prl-chev-' + idx);
    if (!chev) { return; }
    var opening = chev.getAttribute('data-state') !== 'open';
    document.querySelectorAll('.prl-grp-' + idx).forEach(function (row) {
        if (row.classList.contains('prl-fields-row')) {
            // A field-customize row only ever shows via its own "Customize Fields" click;
            // collapsing the group always resets it closed so re-opening starts clean.
            if (!opening) { row.classList.remove('open'); }
            row.style.display = '';
        } else {
            row.style.display = opening ? '' : 'none';
        }
    });
    chev.innerHTML = opening ? '&#9660;' : '&#9654;';
    chev.setAttribute('data-state', opening ? 'open' : 'closed');
}
</script>
</body>
</html>

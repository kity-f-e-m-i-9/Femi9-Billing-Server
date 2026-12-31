<?php
/**
 * Server-side mirror of femi_menu.php's menu-gating logic.
 *
 * The sidebar menu hides links a "users" sub-user isn't permitted to see,
 * but until now nothing stopped that sub-user from loading the page
 * directly by URL. Call requirePermission($perm) right after
 * checksession.php + config.php on every permission-mapped page — it
 * enforces the exact same admin_log boolean column the menu already checks.
 *
 * Company owner (usertype='admin'), 'finance', and 'neksomo' always pass,
 * matching femi_menu.php where those roles' menu blocks have no per-item
 * checks. 'neksomo' is instead scoped at the data level via GodownAccess.php
 * (restricted to the NEKSOMO HYGIENE INDUSTRIES godown only).
 */

/**
 * Every admin_log boolean column requirePermission()/hasPermission() are
 * allowed to check. $perm is always a hardcoded literal at each call site,
 * never request data — this whitelist just guards against a typo
 * interpolating an unintended column name into the query.
 *
 * manage_input_stock_edit/manage_input_stock_delete are the pilot for a
 * granular View/Edit/Delete model under a module's base permission
 * (manage_input_stock = View) — see users_add.php/users_edit.php's "Edit" /
 * "Delete" sub-checkboxes and manage-input.php's use of hasPermission() to
 * show/hide its own Edit/Delete buttons.
 */
function allowedPermissionKeys(): array
{
    return [
        'dash', 'report', 'company_profile', 'users_demo', 'reward_points', 'demo_free',
        'demo_free_edit', 'demo_free_delete',
        'manage_return', 'manage_return_edit', 'manage_return_delete',
        'debit_note', 'debit_note_edit', 'debit_note_delete',
        'stock_request', 'products', 'products_edit', 'products_delete', 'add_input_stock',
        'manage_input_stock', 'manage_input_stock_edit', 'manage_input_stock_delete',
        'add_input_stock_users', 'manage_input_stock_users',
        'manage_input_stock_users_edit', 'manage_input_stock_users_delete',
        'ot_channels', 'location',
        'ss', 'ss_edit', 'ss_delete', 'st', 'st_edit', 'st_delete',
        'dt', 'dt_edit', 'dt_delete', 'sdt', 'sdt_edit', 'sdt_delete',
        'shop', 'shop_edit', 'shop_delete', 'cus', 'cus_edit', 'cus_delete',
        'ms', 'ms_edit', 'ms_delete',
        'salesbdm_manage', 'salesbdm_manage_edit', 'salesbdm_manage_delete',
        'unassigned',
        'remap', 'users_network', 'payment_entry', 'manage_payment_entry',
        'manage_payment_entry_edit', 'manage_payment_entry_delete',
        'consolidated_payment_entry', 'consolidated_payment_entry_edit', 'consolidated_payment_entry_delete',
        'bonus_calculator', 'manage_bonus_points', 'manage_bonus_points_edit', 'manage_bonus_points_delete',
        'partner_location',
        'channel_partner', 'channel_partner_edit', 'channel_partner_delete',
        'channel_partner_login_as', 'channel_partner_toggle_status',
        'territory_partner', 'territory_partner_edit', 'territory_partner_delete',
        'territory_partner_login_as', 'territory_partner_toggle_status',
        'stock_transfers', 'internal_transfer',
        'portal_roles', 'company_roles', 'stock_keeper',
    ];
}

/**
 * admin_log columns for the View/Edit/Delete/All rollout to products,
 * manage_return, debit_note, demo_free, manage_input_stock_users, ms,
 * manage_payment_entry, consolidated_payment_entry, manage_bonus_points —
 * added lazily (same SHOW COLUMNS-then-ALTER pattern as
 * TpShopInvoiceActionRequest.php's tpEnsureShopInvoiceEligibilityColumn())
 * instead of a one-off migration script, so a fresh/out-of-sync DB self-heals
 * on first use rather than silently erroring on an unknown column.
 */
function ensureGranularPermissionColumns(mysqli $db): void
{
    static $ensured = false;
    if ($ensured) { return; }
    $ensured = true;

    $newColumns = [
        'products_edit', 'products_delete',
        'manage_return_edit', 'manage_return_delete',
        'debit_note_edit', 'debit_note_delete',
        'demo_free_edit', 'demo_free_delete',
        'manage_input_stock_users_edit', 'manage_input_stock_users_delete',
        'ms_edit', 'ms_delete',
        'manage_payment_entry_edit', 'manage_payment_entry_delete',
        'consolidated_payment_entry_edit', 'consolidated_payment_entry_delete',
        'manage_bonus_points_edit', 'manage_bonus_points_delete',
        // 'portal_roles' is a plain base key (not a View/Edit/Delete sub-key
        // of an existing module like the others above), but it migrates in
        // the exact same way — a brand-new admin_log column added lazily
        // the first time anything touches it, so a fresh/out-of-sync DB
        // self-heals instead of a query failing on an unknown column.
        'portal_roles', 'company_roles', 'stock_keeper',
    ];
    foreach ($newColumns as $col) {
        $res = $db->query("SHOW COLUMNS FROM admin_log LIKE '{$col}'");
        if ($res && $res->num_rows === 0) {
            $db->query("ALTER TABLE admin_log ADD COLUMN `{$col}` TINYINT(1) NOT NULL DEFAULT 0");
        }
    }

    // Sales BDM used to be piggybacked on the 'ms' (Marketing Staff) column —
    // same pages, same checkbox. Splitting it into its own permission must not
    // silently revoke access from anyone who currently has it via 'ms', so the
    // new columns are backfilled from ms/ms_edit/ms_delete at creation time
    // only; after that the two permissions are independent.
    $sbdmCols = ['salesbdm_manage' => 'ms', 'salesbdm_manage_edit' => 'ms_edit', 'salesbdm_manage_delete' => 'ms_delete'];
    foreach ($sbdmCols as $col => $seedFrom) {
        $res = $db->query("SHOW COLUMNS FROM admin_log LIKE '{$col}'");
        if ($res && $res->num_rows === 0) {
            $db->query("ALTER TABLE admin_log ADD COLUMN `{$col}` TINYINT(1) NOT NULL DEFAULT 0");
            $db->query("UPDATE admin_log SET `{$col}` = `{$seedFrom}`");
        }
    }

    // "Login As" / "Active-Inactive toggle" used to be bundled inside the
    // plain *_edit permission for Channel Partner and Territory Partner (a
    // sub-user who could Edit could also always Login-As/Toggle-Status).
    // Splitting them into their own columns must not silently revoke that
    // existing access, so each new column is seeded from its own module's
    // *_edit value at creation time only — after that they're independent.
    $actionSplitCols = [
        'channel_partner_login_as' => 'channel_partner_edit',
        'channel_partner_toggle_status' => 'channel_partner_edit',
        'territory_partner_login_as' => 'territory_partner_edit',
        'territory_partner_toggle_status' => 'territory_partner_edit',
    ];
    foreach ($actionSplitCols as $col => $seedFrom) {
        $res = $db->query("SHOW COLUMNS FROM admin_log LIKE '{$col}'");
        if ($res && $res->num_rows === 0) {
            $db->query("ALTER TABLE admin_log ADD COLUMN `{$col}` TINYINT(1) NOT NULL DEFAULT 0");
            $db->query("UPDATE admin_log SET `{$col}` = `{$seedFrom}`");
        }
    }
}

function requirePermission(string $perm): void
{
    global $db_conn, $Login_user_TYPEvl;

    if (!in_array($perm, allowedPermissionKeys(), true)) {
        http_response_code(403);
        die('Access denied: unknown permission.');
    }

    // Sales BDM sessions never appear in admin_log — checksession.php already
    // scoped which pages they can even reach, so a BDM session hitting one of
    // the perms those pages check ('territory_partner', 'channel_partner') is
    // always allowed here. ms_edit/ms_delete are included alongside 'ms' so
    // splitting Marketing Staff into View/Edit/Delete for company "users"
    // sub-accounts doesn't change what a BDM could already reach. Likewise
    // territory_partner_edit/_delete and channel_partner_edit/_delete are
    // included alongside their base perms — the View/Edit/Delete split
    // (79a582e) must not silently revoke the Add/Edit/Delete access a BDM
    // already had via the base perm.
    if (($Login_user_TYPEvl ?? '') === 'salesbdm') {
        if (in_array($perm, [
            'territory_partner', 'territory_partner_edit', 'territory_partner_delete',
            'channel_partner', 'channel_partner_edit', 'channel_partner_delete',
            'ms', 'ms_edit', 'ms_delete',
            // Split out of the *_edit perms; a BDM already had these through them.
            'territory_partner_login_as', 'territory_partner_toggle_status',
            'channel_partner_login_as', 'channel_partner_toggle_status',
        ], true)) { return; }
        denyAccess();
    }

    $username = $_SESSION['LOGIN_USER'] ?? '';
    if ($username === '') {
        header('Location: index.php?sessionexpiry');
        exit;
    }

    ensureGranularPermissionColumns($db_conn);

    $stmt = mysqli_prepare($db_conn, "SELECT usertype, `{$perm}` AS perm_value FROM admin_log WHERE username=? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $username);
    mysqli_stmt_execute($stmt);
    $row = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if (!$row) {
        header('Location: index.php');
        exit;
    }

    if ($row['usertype'] === 'admin' || $row['usertype'] === 'finance' || $row['usertype'] === 'neksomo' || $row['usertype'] === 'stockviewer') {
        return;
    }

    if ((int)$row['perm_value'] !== 1) {
        denyAccess();
    }
}

/**
 * Same admin_log column check as requirePermission(), but returns a bool
 * instead of dying — for deciding whether to render a button/link (e.g. an
 * Edit or Delete icon) rather than gating an entire page.
 */
function hasPermission(string $perm): bool
{
    global $db_conn, $Login_user_TYPEvl;

    if (!in_array($perm, allowedPermissionKeys(), true)) {
        return false;
    }

    if (($Login_user_TYPEvl ?? '') === 'salesbdm') {
        return in_array($perm, [
            'territory_partner', 'territory_partner_edit', 'territory_partner_delete',
            'channel_partner', 'channel_partner_edit', 'channel_partner_delete',
            'ms', 'ms_edit', 'ms_delete',
            // Split out of the *_edit perms; a BDM already had these through them.
            'territory_partner_login_as', 'territory_partner_toggle_status',
            'channel_partner_login_as', 'channel_partner_toggle_status',
        ], true);
    }

    $username = $_SESSION['LOGIN_USER'] ?? '';
    if ($username === '') {
        return false;
    }

    ensureGranularPermissionColumns($db_conn);

    $stmt = mysqli_prepare($db_conn, "SELECT usertype, `{$perm}` AS perm_value FROM admin_log WHERE username=? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $username);
    mysqli_stmt_execute($stmt);
    $row = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if (!$row) {
        return false;
    }

    if (in_array($row['usertype'], ['admin', 'finance', 'neksomo', 'stockviewer'], true)) {
        return true;
    }

    return (int) $row['perm_value'] === 1;
}

/**
 * For the handful of pages gated to the company owner only (Change Password,
 * WhatsApp Settings) — these have no admin_log boolean column, they're just
 * usertype==='admin' in the header/menu. Kept separate from requirePermission()
 * since it's not a permission-column check.
 */
function requireAdminOnly(): void
{
    global $db_conn;

    $username = $_SESSION['LOGIN_USER'] ?? '';
    if ($username === '') {
        header('Location: index.php?sessionexpiry');
        exit;
    }

    $stmt = mysqli_prepare($db_conn, "SELECT usertype FROM admin_log WHERE username=? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $username);
    mysqli_stmt_execute($stmt);
    $row = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if (!$row) {
        header('Location: index.php');
        exit;
    }

    if ($row['usertype'] !== 'admin') {
        denyAccess();
    }
}

/**
 * Passes if the user holds AT LEAST ONE of the given permissions. For shared
 * handlers (one action file called from several permission-gated pages).
 */
function requireAnyPermission(array $perms): void
{
    foreach ($perms as $perm) {
        if (hasPermission($perm)) { return; }
    }
    denyAccess();
}

/**
 * For handlers no restricted "users" sub-account has any menu path to: lets
 * the company owner, finance, neksomo and stock-viewer roles through (the same
 * roles requirePermission() always passes) and refuses everyone else,
 * including sub-users and Sales BDM bridge sessions.
 */
function requireStaffOnly(): void
{
    global $db_conn;

    $username = $_SESSION['LOGIN_USER'] ?? '';
    if ($username === '') {
        header('Location: index.php?sessionexpiry');
        exit;
    }

    $stmt = mysqli_prepare($db_conn, "SELECT usertype FROM admin_log WHERE username=? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $username);
    mysqli_stmt_execute($stmt);
    $row = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if (!$row || !in_array($row['usertype'], ['admin', 'finance', 'neksomo', 'stockviewer'], true)) {
        denyAccess();
    }
}

/**
 * Ordered perm-key -> landing-page-URL map, in the same order as
 * shared/CompanyRoleTemplates.php's companyRolePermissionGroups() (which
 * mirrors the sidebar's own top-to-bottom order) — used by denyAccess() to
 * find the first page a "users" sub-account with a restricted role CAN
 * actually reach, so a denied Dashboard doesn't dead-end on a "Back to
 * Dashboard" link that just reopens this same page. Deliberately only
 * covers the common/primary landing page per module (not every submenu
 * link) — good enough to always land somewhere real for any role that has
 * at least one permission switched on.
 */
function companyFallbackPageMap(): array
{
    return [
        'dash' => ['dashboard', 'Dashboard'],
        'partner_location' => ['manage-partner-location', 'Partner Location'],
        'channel_partner' => ['manage-channel-partner', 'Channel Partner'],
        'territory_partner' => ['manage-territory-partner', 'Territory Partner'],
        'stock_transfers' => ['manage-pl-godown-transfers', 'Stock Transfers'],
        'internal_transfer' => ['internal_transfer_manage', 'Internal Stock Transfer'],
        'report' => ['mis-report', 'MIS Report'],
        'payment_entry' => ['add-advance-payment', 'Payment Entry'],
        'manage_payment_entry' => ['manage-advance-payments', 'Manage Payment Entry'],
        'consolidated_payment_entry' => ['consolidated-manage-advance-payments', 'Consolidated Payment Entry'],
        'bonus_calculator' => ['bonus-points-calculator', 'Bonus Calculator'],
        'manage_bonus_points' => ['bonus-advance-payments', 'Manage Bonus Points'],
        'company_profile' => ['godown', 'Company Profile'],
        'users_demo' => ['users_demo', 'Users Demo'],
        'reward_points' => ['reward_points_tp', 'Reward Points'],
        'demo_free' => ['demofree_manage', 'Demo/Free/Damage'],
        'manage_return' => ['manage-return', 'Manage Return'],
        'debit_note' => ['add-return', 'Debit Note'],
        'stock_request' => ['stock_request_pending', 'Stock Request'],
        'products' => ['manage-products', 'Products'],
        'add_input_stock' => ['add-input', 'Add Input Stock'],
        'manage_input_stock' => ['manage-input', 'Manage Input Stock'],
        'add_input_stock_users' => ['add-input-users', 'Add Input Stock Users'],
        'manage_input_stock_users' => ['manage-input-users', 'Manage Input Stock Users'],
        'ot_channels' => ['ot-sale-view', 'OT Channels'],
        'location' => ['manage-country', 'Location'],
        'ss' => ['manage_ss', 'Super Stockist'],
        'st' => ['stockist-manage', 'Stockist'],
        'sdt' => ['super_Distributor_manage', 'Super Distributor'],
        'dt' => ['Distributor-manage', 'Distributor'],
        'shop' => ['Shop-manage', 'Shop'],
        'cus' => ['manage-customer', 'Customer'],
        'ms' => ['ms_manage', 'Marketing Staff'],
        'salesbdm_manage' => ['salesbdm_manage', 'Sales BDM'],
        'unassigned' => ['undistrict', 'Unassigned'],
        'remap' => ['remapping-sst', 'Re-mapping'],
        'users_network' => ['users-network', 'Users Network'],
        'portal_roles' => ['manage-portal-roles.php', 'Manage Portal Roles'],
        'company_roles' => ['manage-company-roles.php', 'Manage Company Roles'],
    ];
}

/**
 * Finds the first page (in companyFallbackPageMap()'s order) this username
 * actually has admin_log access to — null if the account is admin/finance/
 * neksomo/stockviewer (handled elsewhere, never reaches denyAccess() for a
 * missing permission) or has literally every mapped permission off.
 */
function findFirstAccessiblePage(mysqli $db, string $username): ?array
{
    if ($username === '') { return null; }
    ensureGranularPermissionColumns($db);

    $map = companyFallbackPageMap();
    $cols = implode(',', array_map(fn($k) => "`{$k}`", array_keys($map)));
    $stmt = mysqli_prepare($db, "SELECT {$cols} FROM admin_log WHERE username=? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $username);
    mysqli_stmt_execute($stmt);
    $row = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);
    if (!$row) { return null; }

    foreach ($map as $key => [$url, $label]) {
        if ((int) ($row[$key] ?? 0) === 1) {
            return ['url' => $url, 'label' => $label];
        }
    }
    return null;
}

function denyAccess(): void
{
    global $db_conn;

    // Silently redirect straight to a page this user CAN use, instead of
    // showing an "Access Denied" interstitial — 2026-12-23, user-requested
    // ("dashboard access illaina... adutthu enna access irukko athu sidebar
    // la epadium pola as usual kattanum"): land them directly on a real,
    // permitted page so its own sidebar renders normally, rather than a
    // dead-end denial screen. Guarded by _pc_fb so a redirect loop (e.g. the
    // fallback page itself somehow denies too) falls back to the plain
    // static message instead of bouncing forever.
    if (empty($_GET['_pc_fb'])) {
        $fallback = findFirstAccessiblePage($db_conn, $_SESSION['LOGIN_USER'] ?? '');
        if ($fallback) {
            $sep = (strpos($fallback['url'], '?') === false) ? '?' : '&';
            header('Location: ' . $fallback['url'] . $sep . '_pc_fb=1');
            exit;
        }
    }

    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <title>Access Denied</title>
        <link href="../../assets/css/main.min.css" rel="stylesheet">
    </head>
    <body style="display:flex;align-items:center;justify-content:center;height:100vh;font-family:sans-serif;">
        <div style="text-align:center;">
            <h2>Access Denied</h2>
            <p>You don't have permission to view this page. Contact your administrator if you need access.</p>
            <a href="dashboard">Back to Dashboard</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

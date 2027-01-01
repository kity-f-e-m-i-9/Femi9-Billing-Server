<?php
/**
 * "Company Roles" — named, reusable PRESETS of the exact admin_log
 * permission columns users_add.php/users_edit.php already write per
 * sub-user. A role has no live link to any user: picking one on the Add
 * User screen just auto-ticks the matching checkboxes (which the admin can
 * still adjust before submitting) — the admin_log row that gets created is
 * a plain, independent set of booleans, exactly as it always was. Changing
 * a role's permissions later does NOT retroactively change any user who was
 * created from it before — same one-way "preset", not a dynamic link.
 */

function ensureCompanyRoleTables(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS company_roles (
        id INT AUTO_INCREMENT PRIMARY KEY,
        role_name VARCHAR(100) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS company_role_permissions (
        role_id INT NOT NULL,
        perm_key VARCHAR(100) NOT NULL,
        allowed TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY (role_id, perm_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** @return array<int,array{id:int,role_name:string}> */
function companyRoleListAll(mysqli $db): array
{
    ensureCompanyRoleTables($db);
    $out = [];
    $res = $db->query("SELECT id, role_name FROM company_roles ORDER BY role_name ASC");
    while ($row = $res->fetch_assoc()) { $out[] = $row; }
    return $out;
}

/** perm_key => 0|1 for every key this role has an explicit row for (unset keys mean "unchecked" — a role always stores its full chosen set). */
function companyRoleGetPermissionMap(mysqli $db, int $roleId): array
{
    ensureCompanyRoleTables($db);
    $map = [];
    $stmt = $db->prepare("SELECT perm_key, allowed FROM company_role_permissions WHERE role_id=?");
    $stmt->bind_param('i', $roleId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) { $map[$row['perm_key']] = (int) $row['allowed']; }
    $stmt->close();
    return $map;
}

/**
 * Every permission key a Company Role can carry, grouped EXACTLY the way the
 * real Company sidebar (company/femi_menu.php, the permission-gated
 * sub-account block) is grouped — one entry here per real top-level sidebar
 * item, same order, same label, with that item's own real submenu page
 * names attached (read-only, 'submenu') so the Create Role screen can show
 * "click this main menu item -> see its real pages" exactly like the
 * sidebar itself does.
 *
 * IMPORTANT, honest limitation: admin_log only has ONE set of switches per
 * section (View/Edit/Delete, plus Login As/Active-Inactive for Channel
 * Partner & Territory Partner) — it does NOT have a separate column per
 * individual submenu link. So "Manage CP Invoices" and "CP Stock" (for
 * example) cannot be independently shown/hidden — both live under the one
 * 'channel_partner' switch. The 'submenu' list is shown so the admin can
 * see exactly what a section's switch covers, not because each line is its
 * own separate toggle.
 *
 * 'type' says which real admin_log columns this row has:
 *   'view'   — only the base column (a report/calculator with no edit/delete)
 *   'add'    — only a standalone "Add" column (no separate manage screen)
 *   'ved'    — base + _edit + _delete (the normal View/Edit/Delete/All module)
 * 'field' overrides the submitted form field name when it doesn't match the
 * admin_log column (only 'payment_entry', same as users_add.php).
 * 'extra' lists additional real page-button permissions beyond the generic
 * View/Edit/Delete — e.g. Channel Partner's/Territory Partner's own
 * "Login As" and "Active/Inactive" buttons, which are gated by their own
 * dedicated admin_log columns (channel_partner_login_as, etc.), not folded
 * into _edit any more.
 */
function companyRolePermissionGroups(): array
{
    return [
        'Dashboard' => [
            ['key' => 'dash', 'label' => 'Dashboard', 'type' => 'view'],
        ],
        'Partner Location' => [
            ['key' => 'partner_location', 'label' => 'Partner Location', 'type' => 'view',
                'submenu' => ['Partner Location', 'Location Layers']],
        ],
        'Channel Partner' => [
            ['key' => 'channel_partner', 'label' => 'Channel Partner', 'type' => 'ved',
                'extra' => ['login_as' => 'Login As', 'toggle_status' => 'Active/Inactive'],
                'submenu' => ['Add Channel Partner', 'Manage Channel Partner', 'DM Shop Invoices', 'Manage Agreements (CP)', 'CP Stock', 'CP Wallet Commission Calculator', 'Manage CP Wallet Commission', 'District Sales Report', 'CP Purchase Orders', 'Manage CP Invoices']],
        ],
        'Territory Partner' => [
            ['key' => 'territory_partner', 'label' => 'Territory Partner', 'type' => 'ved',
                'extra' => ['login_as' => 'Login As', 'toggle_status' => 'Active/Inactive'],
                'submenu' => ['Add Territory Partner', 'Manage Territory Partner', 'Manage Agreements (TP)', 'TP Stock', 'Add TP Input Stock', 'Purchase Order', 'TP Emergency Stock Requests', 'TP Invoices', 'TP Return Invoice', 'TP Advance Payments', 'TP Advance Payment Submissions', 'TP Zone wise Advance Payments', 'TP Paid vs Billed by Zone', 'TP Month-wise Target Report', 'Active TP Status Check', 'PO Screenshot Review', 'Shop Invoice Permission Requests', 'TP Bonus Calculator', 'Manage TP Bonus Points', 'TP Wallet Referral Calculator', 'Manage Zones']],
        ],
        'Stock Transfers' => [
            ['key' => 'stock_transfers', 'label' => 'Stock Transfers', 'type' => 'view',
                'submenu' => ['Godown → Location', 'Location → Godown', 'All Transfers']],
            ['key' => 'internal_transfer', 'label' => 'Internal Stock Transfer', 'type' => 'view',
                'submenu' => ['Add/Manage Internal Stock Transfer, Credit Notes, Auto Transfer for Orders — real permission, but this sidebar link only shows for Finance logins, not a regular Company sub-user']],
        ],
        'Reports (Purchase Rate, Reports, GBC)' => [
            ['key' => 'report', 'label' => 'Report', 'type' => 'view',
                'submenu' => ['Purchase Rate (LLP) — Add/Manage Entry', 'MIS Report', 'Add Expense', 'Manage Expense', 'Company Report', 'B2B Report', 'Retail Report', 'OT Channel Report', 'Channel-wise Sales', 'Product-wise TP Sales', 'District-wise TP Stock', 'Multi-District TP Invoice Mismatch', 'TP Shop-wise Invoice Report', 'GBC Qualifier', 'GBC Zone Champions', 'GBC: TP Paid vs Billed by Zone']],
        ],
        'Payment Entry' => [
            ['key' => 'payment_entry', 'label' => 'Add Payment Entry', 'type' => 'add', 'field' => 'add_payment_entry'],
            ['key' => 'manage_payment_entry', 'label' => 'Manage Payment Entry', 'type' => 'ved'],
            ['key' => 'consolidated_payment_entry', 'label' => 'Consolidated Payment Entry', 'type' => 'ved'],
            ['key' => 'bonus_calculator', 'label' => 'Bonus Calculator', 'type' => 'view'],
            ['key' => 'manage_bonus_points', 'label' => 'Manage Bonus Points', 'type' => 'ved'],
        ],
        'Company Profile' => [
            ['key' => 'company_profile', 'label' => 'Company Profile', 'type' => 'view',
                'submenu' => ['Company Profile', 'Courier Payment QR', 'Courier Payments', 'Courier Amount Requests', 'No Transaction ID Requests', 'Track Users']],
        ],
        'Users Demo' => [
            ['key' => 'users_demo', 'label' => 'Users Demo', 'type' => 'view'],
        ],
        'Reward Points' => [
            ['key' => 'reward_points', 'label' => 'Reward Points', 'type' => 'view',
                'submenu' => ["Stockist's", "Territory Partner's"]],
        ],
        'Demo/Free/Damage' => [
            ['key' => 'demo_free', 'label' => 'Demo/Free/Damage', 'type' => 'ved',
                'submenu' => ['Add Demo/Free/Damage', 'Manage Demo/Free/Damage']],
        ],
        'Manage Return' => [
            ['key' => 'manage_return', 'label' => 'Manage Return', 'type' => 'ved'],
        ],
        'Debit Note' => [
            ['key' => 'debit_note', 'label' => 'Debit Note', 'type' => 'ved',
                'submenu' => ['Add Return Stock', 'Manage Return Stocks']],
        ],
        'Stock Request' => [
            ['key' => 'stock_request', 'label' => 'Stock Request', 'type' => 'view',
                'submenu' => ['Pending', 'Billed']],
        ],
        'Products' => [
            ['key' => 'products', 'label' => 'Products', 'type' => 'ved',
                'submenu' => ['Add Product', 'Manage Products', 'Set Opening Stock', 'Overall Stock (Company / Users)', 'Add/Manage Competitor Brand']],
        ],
        'Input Stock' => [
            ['key' => 'add_input_stock', 'label' => 'Add Input Stock', 'type' => 'add'],
            ['key' => 'manage_input_stock', 'label' => 'Manage Input Stock', 'type' => 'ved'],
            ['key' => 'add_input_stock_users', 'label' => 'Add Input Stock Users', 'type' => 'add'],
            ['key' => 'manage_input_stock_users', 'label' => 'Manage Input Stock Users', 'type' => 'ved'],
        ],
        'OT Channel Sales' => [
            ['key' => 'ot_channels', 'label' => 'OT Channels', 'type' => 'view',
                'submenu' => ['Category', 'Add Sale', 'Import Sales', 'Manage Sales', 'Manage Return', 'WhatsApp Order PDF']],
        ],
        'Location' => [
            ['key' => 'location', 'label' => 'Location', 'type' => 'view',
                'submenu' => ['Country', 'State', 'District', 'Taluk', 'Pincode (Add/Manage each)']],
        ],
        'Super Stockist' => [
            ['key' => 'ss', 'label' => 'Super Stockist', 'type' => 'ved',
                'submenu' => ['Add Super Stockist', 'Manage Category', 'Manage Super Stockist', 'Add/Manage Invoice', 'Deactive Users']],
        ],
        'Stockist' => [
            ['key' => 'st', 'label' => 'Stockist', 'type' => 'ved',
                'submenu' => ['Add Category', 'Manage Category', 'Add Stockist', 'Manage Stockist', 'Add/Manage Invoice', 'Overall Stockist', 'Deactive Users']],
        ],
        'Super Distributor' => [
            ['key' => 'sdt', 'label' => 'Super Distributor', 'type' => 'ved',
                'submenu' => ['Add/Manage Super-Distributor', 'Add/Manage Invoice', 'Overall / Onboardwise Super-Distributor', 'Deactive Users']],
        ],
        'Distributor' => [
            ['key' => 'dt', 'label' => 'Distributor', 'type' => 'ved',
                'submenu' => ['Add/Manage Distributor', 'Add/Manage Invoice', 'Overall Distributor', 'Deactive Users']],
        ],
        'Shop (Retailers)' => [
            ['key' => 'shop', 'label' => 'Shop', 'type' => 'ved',
                'submenu' => ['Add/Manage Category', 'Add/Manage Shop', 'Add/Manage Invoice']],
        ],
        'Customer' => [
            ['key' => 'cus', 'label' => 'Customer', 'type' => 'ved',
                'submenu' => ['Add/Manage Customer', 'Add/Manage Invoice']],
        ],
        'Marketing Staff' => [
            ['key' => 'ms', 'label' => 'Marketing Staff', 'type' => 'ved',
                'submenu' => ['Add/Manage Marketing Staff', 'Manage Team (Levels / Tree View / Shop View / Location Assignment)', 'New Shop Coverage', 'District TP Monthly Sales', 'Daily Assign District TPs', 'Daily Assign Report', 'Work Start Requests', 'MS Daily Visit Report', '(also unlocks the CRM Dashboard sidebar link)']],
        ],
        'Sales BDM' => [
            ['key' => 'salesbdm_manage', 'label' => 'Sales BDM', 'type' => 'ved',
                'submenu' => ['Add/Manage Sales BDM', 'Manage Team (Levels / Tree View / Our Team Report)', 'KPI', 'District Notes', 'Location Change Requests', 'TP Coverage Export (per BDM)']],
        ],
        'Unassigned' => [
            ['key' => 'unassigned', 'label' => 'Unassigned', 'type' => 'view',
                'submenu' => ['District', 'Taluk']],
        ],
        'Re-mapping' => [
            ['key' => 'remap', 'label' => 'Re-mapping', 'type' => 'view',
                'submenu' => ['Stockist', 'Distributor', 'Super Distributor', 'Shop', 'Territory Partner']],
        ],
        'Users Network' => [
            ['key' => 'users_network', 'label' => 'Users Network', 'type' => 'view'],
        ],
        'Portal & Admin Roles' => [
            ['key' => 'portal_roles', 'label' => 'Manage Portal Roles (TP / Marketing / Sales BDM logins)', 'type' => 'view'],
            ['key' => 'company_roles', 'label' => 'Manage Company Roles (this screen)', 'type' => 'view'],
        ],
    ];
}

/**
 * Re-applies a Role's CURRENT saved permissions + page-visibility onto every
 * admin_log user who has this Role applied (admin_log.applied_company_role_id
 * = $roleId) — same effect as opening each of those users' Edit screen,
 * clicking "Re-apply this Role's current permissions", and Saving, just done
 * for all of them in one go. Still a one-way copy at the moment this runs —
 * NOT a live/dynamic link; a user's permissions can be hand-adjusted again
 * afterwards, same as always. Returns how many users were resynced.
 */
function companyRoleResyncAllUsers(mysqli $db, int $roleId): int
{
    require_once __DIR__ . '/CompanyRolePageVisibility.php';
    ensureCompanyRoleTables($db);
    ensureCompanyRolePageVisibilityTables($db);
    if ($db->query("SHOW COLUMNS FROM admin_log LIKE 'applied_company_role_id'")->num_rows === 0) {
        $db->query("ALTER TABLE admin_log ADD COLUMN applied_company_role_id INT NULL DEFAULT NULL");
    }

    $usernames = [];
    $stmt = $db->prepare("SELECT username FROM admin_log WHERE applied_company_role_id=?");
    $stmt->bind_param('i', $roleId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) { $usernames[] = $row['username']; }
    $stmt->close();
    if (!$usernames) { return 0; }

    $permMap = companyRoleGetPermissionMap($db, $roleId);
    $cols = companyRoleAllPermColumns();
    $setSql = implode(',', array_map(fn($c) => "`{$c}`=?", $cols));
    $updateStmt = $db->prepare("UPDATE admin_log SET {$setSql} WHERE username=?");

    $resynced = 0;
    foreach ($usernames as $username) {
        $values = array_map(fn($c) => (int) ($permMap[$c] ?? 0), $cols);
        $types = str_repeat('i', count($values)) . 's';
        $bindArgs = array_merge([$types], $values, [$username]);
        $refs = [];
        foreach ($bindArgs as $k => $v) { $refs[$k] = &$bindArgs[$k]; }
        call_user_func_array([$updateStmt, 'bind_param'], $refs);
        $updateStmt->execute();

        try {
            $del = $db->prepare("DELETE FROM admin_log_page_visibility WHERE username=?");
            $del->bind_param('s', $username);
            $del->execute();
            $del->close();
            companyUserCopyPageVisibilityFromRole($db, $username, $roleId);
        } catch (\Throwable $e) {
            error_log('companyRoleResyncAllUsers: page-visibility resync failed for ' . $username . ': ' . $e->getMessage());
        }
        $resynced++;
    }
    $updateStmt->close();
    return $resynced;
}

/** Every real admin_log column name one row (from companyRolePermissionGroups()) can govern. */
function companyRoleColsForRow(array $r): array
{
    $cols = [$r['key']];
    if ($r['type'] === 'ved') {
        $cols[] = $r['key'] . '_edit';
        $cols[] = $r['key'] . '_delete';
    }
    foreach ($r['extra'] ?? [] as $suffix => $label) {
        $cols[] = $r['key'] . '_' . $suffix;
    }
    return $cols;
}

/** Every real admin_log column name a Company Role entry can govern, flattened (used to build the POST whitelist + the INSERT column list on save). */
function companyRoleAllPermColumns(): array
{
    $cols = [];
    foreach (companyRolePermissionGroups() as $rows) {
        foreach ($rows as $r) {
            $cols = array_merge($cols, companyRoleColsForRow($r));
        }
    }
    return $cols;
}

/**
 * Stable, deterministic slug for one real sidebar submenu line, derived from
 * the row's own admin_log key + the line's own display text — e.g.
 * ('channel_partner', 'Manage CP Invoices') -> 'channel_partner__manage_cp_invoices'.
 * Must stay in sync with how company/femi_menu.php computes the same slug
 * for its own companyPageVisible() checks (same key + same label text in).
 */
function companyRoleSlugify(string $rowKey, string $label): string
{
    $s = strtolower(trim($label));
    $s = preg_replace('/[^a-z0-9]+/', '_', $s);
    $s = trim($s, '_');
    return substr($rowKey . '__' . $s, 0, 80);
}

/**
 * Every individual real submenu page any Company Role group lists, flattened
 * — [['group'=>..,'row_key'=>..,'slug'=>..,'label'=>..], ...]. This is the
 * single source of truth both the Create Role grid's per-page checkboxes and
 * femi_menu.php's own companyPageVisible() slug whitelist are built from.
 */
function companyRoleAllPages(): array
{
    $pages = [];
    foreach (companyRolePermissionGroups() as $group => $rows) {
        foreach ($rows as $r) {
            foreach ($r['submenu'] ?? [] as $label) {
                $pages[] = [
                    'group' => $group,
                    'row_key' => $r['key'],
                    'slug' => companyRoleSlugify($r['key'], $label),
                    'label' => $label,
                ];
            }
        }
    }
    return $pages;
}

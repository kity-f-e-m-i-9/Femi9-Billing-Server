<?php
/**
 * Role-based page/action visibility for the TP, Marketing Staff and Sales BDM
 * PORTAL LOGINS themselves — a separate, parallel system from
 * company/include/PermissionCheck.php, which only governs the company
 * side's own "users" sub-accounts (admin_log). Those two systems do not
 * share a table or an id space; a TP/DM/BDM login has no admin_log row at
 * all, and vice versa.
 *
 * Model: each portal_type ('tp'|'marketing'|'salesbdm') has its own set of
 * Roles (portal_roles). Each Role has a row per page_key in
 * portal_role_permissions, with can_view/can_add/can_edit/can_delete flags.
 * Every login (territory_partners.role_id / marketing_staff.role_id /
 * sales_bdm_staff.role_id) points at one Role.
 *
 * Rollout safety: a page_key with NO row yet for a given role defaults to
 * fully ALLOWED (see portalRoleAllows()) — so wiring page-by-page never
 * silently locks out a page nobody has configured yet, and every existing
 * login keeps working exactly as before until Company explicitly creates a
 * restricted Role and assigns it.
 */

function ensurePortalRoleTables(mysqli $db): void
{
    static $ensured = false;
    if ($ensured) { return; }
    $ensured = true;

    $db->query("CREATE TABLE IF NOT EXISTS portal_roles (
        id INT AUTO_INCREMENT PRIMARY KEY,
        portal_type ENUM('tp','marketing','salesbdm') NOT NULL,
        role_name VARCHAR(100) NOT NULL,
        is_default TINYINT(1) NOT NULL DEFAULT 0,
        allow_bridge TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_portal_type (portal_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $db->query("CREATE TABLE IF NOT EXISTS portal_role_permissions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        role_id INT NOT NULL,
        page_key VARCHAR(100) NOT NULL,
        can_view TINYINT(1) NOT NULL DEFAULT 1,
        can_add TINYINT(1) NOT NULL DEFAULT 1,
        can_edit TINYINT(1) NOT NULL DEFAULT 1,
        can_delete TINYINT(1) NOT NULL DEFAULT 1,
        UNIQUE KEY uniq_role_page (role_id, page_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    // Field-level visibility within a page — a finer axis than
    // portal_role_permissions' page-level View/Add/Edit/Delete. Only used
    // for the handful of real sensitive fields identified in the TP audit
    // (mobile/GST/bank on My Profile, Wallet History, Shop/Customer
    // Add-Manage, Invoice-Add) — not every field on every page. Same
    // default-ALLOW-when-no-row rule as portal_role_permissions.
    $db->query("CREATE TABLE IF NOT EXISTS portal_role_field_visibility (
        id INT AUTO_INCREMENT PRIMARY KEY,
        role_id INT NOT NULL,
        page_key VARCHAR(100) NOT NULL,
        field_key VARCHAR(100) NOT NULL,
        is_visible TINYINT(1) NOT NULL DEFAULT 1,
        UNIQUE KEY uniq_role_page_field (role_id, page_key, field_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

/** Self-migrating role_id column on a portal's own login table. */
function ensurePortalRoleIdColumn(mysqli $db, string $table): void
{
    static $done = [];
    if (!empty($done[$table])) { return; }
    $done[$table] = true;

    $res = $db->query("SHOW COLUMNS FROM `{$table}` LIKE 'role_id'");
    if ($res && $res->num_rows === 0) {
        $db->query("ALTER TABLE `{$table}` ADD COLUMN role_id INT NULL DEFAULT NULL AFTER id");
    }
}

function portalLoginTable(string $portalType): string
{
    switch ($portalType) {
        case 'tp': return 'territory_partners';
        case 'marketing': return 'marketing_staff';
        case 'salesbdm': return 'sales_bdm_staff';
        default: throw new InvalidArgumentException("Unknown portal_type: {$portalType}");
    }
}

/**
 * Returns the id of the portal_type's "Full Access" role, creating it (and
 * giving it can_view/can_add/can_edit/can_delete=1 implicitly via the
 * default-allow rule in portalRoleAllows()) if it doesn't exist yet. No
 * portal_role_permissions rows are pre-created for it — a Role with zero
 * rows already means "everything allowed", so Full Access only needs to
 * exist as an id to assign.
 */
function ensureDefaultFullAccessRole(mysqli $db, string $portalType): int
{
    ensurePortalRoleTables($db);

    static $cache = [];
    if (isset($cache[$portalType])) { return $cache[$portalType]; }

    $stmt = $db->prepare("SELECT id FROM portal_roles WHERE portal_type=? AND is_default=1 LIMIT 1");
    $stmt->bind_param('s', $portalType);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row) {
        $cache[$portalType] = (int) $row['id'];
        return $cache[$portalType];
    }

    $stmt = $db->prepare("INSERT INTO portal_roles (portal_type, role_name, is_default, allow_bridge) VALUES (?, 'Full Access', 1, 1)");
    $stmt->bind_param('s', $portalType);
    $stmt->execute();
    $newId = (int) $db->insert_id;
    $stmt->close();

    $cache[$portalType] = $newId;
    return $newId;
}

/**
 * Resolves a login's role_id, self-healing in two ways: (1) the role_id
 * column migrates in lazily via ensurePortalRoleIdColumn(); (2) a login row
 * whose role_id is still NULL (never assigned, or pre-dates this feature)
 * is backfilled to that portal's Full Access role right here, so every
 * existing TP/DM/BDM keeps exactly their current access with zero manual
 * migration step.
 */
function getPortalLoginRoleId(mysqli $db, string $portalType, int $loginId): int
{
    static $cache = [];
    $cacheKey = $portalType . ':' . $loginId;
    if (isset($cache[$cacheKey])) { return $cache[$cacheKey]; }

    $table = portalLoginTable($portalType);
    ensurePortalRoleIdColumn($db, $table);
    $fullAccessId = ensureDefaultFullAccessRole($db, $portalType);

    $stmt = $db->prepare("SELECT role_id FROM `{$table}` WHERE id=? LIMIT 1");
    $stmt->bind_param('i', $loginId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row && $row['role_id'] !== null) {
        return $cache[$cacheKey] = (int) $row['role_id'];
    }

    $stmt = $db->prepare("UPDATE `{$table}` SET role_id=? WHERE id=? AND role_id IS NULL");
    $stmt->bind_param('ii', $fullAccessId, $loginId);
    $stmt->execute();
    $stmt->close();

    return $cache[$cacheKey] = $fullAccessId;
}

/**
 * Core check. A page_key with no configured row for this role is treated as
 * fully allowed (see file-level doc comment) — only an EXPLICIT row with the
 * requested action column set to 0 denies.
 */
function portalRoleAllows(mysqli $db, int $roleId, string $pageKey, string $action = 'view'): bool
{
    ensurePortalRoleTables($db);

    $col = match ($action) {
        'add' => 'can_add',
        'edit' => 'can_edit',
        'delete' => 'can_delete',
        default => 'can_view',
    };

    $stmt = $db->prepare("SELECT `{$col}` AS v FROM portal_role_permissions WHERE role_id=? AND page_key=? LIMIT 1");
    $stmt->bind_param('is', $roleId, $pageKey);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) { return true; }
    return (int) $row['v'] === 1;
}

/** Bool-returning check for sidebar links / buttons. */
function hasPortalPageAccess(mysqli $db, string $portalType, int $loginId, string $pageKey, string $action = 'view'): bool
{
    $roleId = getPortalLoginRoleId($db, $portalType, $loginId);
    return portalRoleAllows($db, $roleId, $pageKey, $action);
}

/**
 * Page-level gate — call right after checksession.php on any page that has
 * a page_key assigned. Mirrors company/include/PermissionCheck.php's
 * requirePermission()/denyAccess() shape so both systems feel the same to
 * work with, even though they're otherwise independent.
 */
function requirePortalPageAccess(mysqli $db, string $portalType, int $loginId, string $pageKey, string $action = 'view'): void
{
    if (!hasPortalPageAccess($db, $portalType, $loginId, $pageKey, $action)) {
        portalDenyAccess();
    }
}

/** Field-level counterpart to portalRoleAllows() — see table doc comment above. */
function portalRoleFieldVisible(mysqli $db, int $roleId, string $pageKey, string $fieldKey): bool
{
    ensurePortalRoleTables($db);
    $stmt = $db->prepare("SELECT is_visible FROM portal_role_field_visibility WHERE role_id=? AND page_key=? AND field_key=? LIMIT 1");
    $stmt->bind_param('iss', $roleId, $pageKey, $fieldKey);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) { return true; }
    return (int) $row['is_visible'] === 1;
}

/** Bool-returning, session-role-aware convenience wrapper for use directly inside a page template. */
function hasPortalFieldVisible(mysqli $db, string $portalType, int $loginId, string $pageKey, string $fieldKey): bool
{
    $roleId = getPortalLoginRoleId($db, $portalType, $loginId);
    return portalRoleFieldVisible($db, $roleId, $pageKey, $fieldKey);
}

function portalRoleAllowsBridge(mysqli $db, int $roleId): bool
{
    ensurePortalRoleTables($db);
    $stmt = $db->prepare("SELECT allow_bridge FROM portal_roles WHERE id=? LIMIT 1");
    $stmt->bind_param('i', $roleId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? ((int) $row['allow_bridge'] === 1) : true;
}

function portalDenyAccess(): void
{
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <title>Access Denied</title>
    </head>
    <body style="display:flex;align-items:center;justify-content:center;height:100vh;font-family:sans-serif;">
        <div style="text-align:center;">
            <h2>Access Denied</h2>
            <p>Your role doesn't have access to this page. Contact your administrator if you need access.</p>
            <a href="dashboard.php">Back to Dashboard</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

<?php
/**
 * Per-SUBMENU-PAGE sidebar visibility for Company Roles — a finer layer on
 * top of the coarse admin_log permission columns (channel_partner,
 * territory_partner, ...). A section's base column still gates whether the
 * WHOLE section's real action/endpoints work (defense in depth, unchanged);
 * this layer only controls which of that section's individual sidebar
 * links actually show, since several sections (Channel Partner, Territory
 * Partner, Reports, etc.) bundle many real pages under one single base
 * column with no way to show/hide them independently otherwise.
 *
 * Same default-allow, one-way-preset conventions as the rest of the
 * Company Roles system: no saved row for a (role, slug) or (username, slug)
 * pair means VISIBLE — so adding slugs here, or running this on an existing
 * install, changes nothing for anyone until a Role explicitly unchecks a
 * page and a user is created from it. A Role's page-visibility map is
 * copied onto admin_log_page_visibility at Add-User time only; changing a
 * Role afterwards does not retroactively change any user already created
 * from it (identical rule to company_role_permissions).
 */

function ensureCompanyRolePageVisibilityTables(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS company_role_page_visibility (
        role_id INT NOT NULL,
        page_slug VARCHAR(80) NOT NULL,
        visible TINYINT(1) NOT NULL DEFAULT 1,
        PRIMARY KEY (role_id, page_slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS admin_log_page_visibility (
        username VARCHAR(100) NOT NULL,
        page_slug VARCHAR(80) NOT NULL,
        visible TINYINT(1) NOT NULL DEFAULT 1,
        PRIMARY KEY (username, page_slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** slug => 0|1 for every page a Role has an explicit saved row for. */
function companyRoleGetPageVisibilityMap(mysqli $db, int $roleId): array
{
    ensureCompanyRolePageVisibilityTables($db);
    $map = [];
    $stmt = $db->prepare("SELECT page_slug, visible FROM company_role_page_visibility WHERE role_id=?");
    $stmt->bind_param('i', $roleId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) { $map[$row['page_slug']] = (int) $row['visible']; }
    $stmt->close();
    return $map;
}

/** Copies a Role's saved page-visibility map onto a brand-new admin_log username (one-way, at Add User time only). */
function companyUserCopyPageVisibilityFromRole(mysqli $db, string $username, int $roleId): void
{
    ensureCompanyRolePageVisibilityTables($db);
    $map = companyRoleGetPageVisibilityMap($db, $roleId);
    if (!$map) { return; }
    $ins = $db->prepare("INSERT INTO admin_log_page_visibility (username, page_slug, visible) VALUES (?,?,?)");
    foreach ($map as $slug => $visible) {
        $ins->bind_param('ssi', $username, $slug, $visible);
        $ins->execute();
    }
    $ins->close();
}

/**
 * The logged-in Company user's own full page-visibility map, slug => 0|1,
 * fetched once per request and cached (femi_menu.php calls this once; every
 * companyPageVisible() check after that is a plain array lookup).
 */
function getCompanyUserPageVisibilityMap(mysqli $db, string $username): array
{
    static $cache = [];
    if (isset($cache[$username])) { return $cache[$username]; }
    ensureCompanyRolePageVisibilityTables($db);
    $map = [];
    $stmt = $db->prepare("SELECT page_slug, visible FROM admin_log_page_visibility WHERE username=?");
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) { $map[$row['page_slug']] = (int) $row['visible']; }
    $stmt->close();
    $cache[$username] = $map;
    return $map;
}

/** Default-allow: a slug with no saved row is visible. */
function companyPageVisible(array $map, string $slug): bool
{
    return !isset($map[$slug]) || (int) $map[$slug] === 1;
}

/** Every page slug any Company Role group defines (used to build the save-time whitelist). */
function companyRoleAllPageSlugs(): array
{
    return array_column(companyRoleAllPages(), 'slug');
}

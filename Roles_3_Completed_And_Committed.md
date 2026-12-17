# `roles-wip-local` — Completed AND Committed (as of 2026-12-17)

Branch has no remote; "committed" here means landed in this branch's own local history (commit `284d5c8e`, "Reapply Add Company Roles... and Portal Roles"). Everything below is real, saved history — not pushed anywhere, no remote exists for this branch.

Background: this same feature set was first built directly on `jd` as commit `a98e059d` (73 files, +3171/-276), then **reverted on `jd`/`main`** as `a73d5897` because a leftover, unrelated file (`territory-partner/gbc-chapter5.php`) accidentally required a Portal Roles dependency that didn't exist on `jd`, causing a live HTTP 500. `roles-wip-local` branched off exactly at that revert point and re-applied the original commit as `284d5c8e` — so `jd`/`main` today permanently lack this feature; it only exists here.

## Company Roles — Role-based permission presets for Company's own Add User system
- New tables `company_roles` / `company_role_permissions` (role_id, perm_key, allowed) — one row per real `admin_log` permission column.
- `shared/CompanyRoleTemplates.php` — `companyRolePermissionGroups()` restructured into ~29 groups mirroring the real Company sidebar's own top-level sections (Dashboard, Channel Partner, Territory Partner, Stock Transfers, Reports, Payment Entry, Company Profile, Reward Points, Demo/Free/Damage, Manage Return, Debit Note, Stock Request, Products, Input Stock, OT Channel Sales, Location, Super Stockist, Stockist, Super Distributor, Distributor, Shop, Customer, Marketing Staff, Sales BDM, Unassigned, Re-mapping, Users Network, Portal & Admin Roles), each carrying a read-only `'submenu'` list of the real pages that section's single admin_log switch covers.
- `company/include/CompanyRolePermissionGrid.php` — shared accordion UI (collapsed-by-default sections, "Nothing granted yet"/"Some access granted" badges, Select All View-Only/Full-Access/Clear-All) used by both the Edit Role screen and the Add-User "+ Create New Role" modal.
- `company/manage-company-roles.php` — Create/Edit/Delete Role screen using the shared grid.
- `company/create-company-role-ajax.php` — AJAX endpoint letting the Add-User modal create a fully configured Role without leaving the page.
- **Per-row "Login As" / "Active/Inactive" columns**, specifically for Channel Partner and Territory Partner — split out of the shared `_edit` permission into their own independently-grantable columns (`channel_partner_login_as`, `channel_partner_toggle_status`, `territory_partner_login_as`, `territory_partner_toggle_status`), backfilled from each module's existing `_edit` value at creation time only (no disruption to existing sub-users).
- `company/users_add.php` rebuilt to be purely Role-driven: the entire checkbox grid was removed from the Add User screen; a required `company_role_id` select plus the "+ Create New Role" modal replace it. The INSERT is now built dynamically from `companyRoleAllPermColumns()` (column list / placeholder count / bound values all derived from the same array), eliminating the bind_param-count-mismatch risk the old ~80-column hardcoded INSERT had.
- `company/users_edit.php` rebuilt to show the same page-visibility picker grid as Add User, pre-filled from that specific user's own current saved permissions — replacing the old flat checkbox table. "Apply Role" still works as an optional fill-in, never writes back to the Role itself.
- `company/CheckLogin.php` — login landing page fixed so a Role-driven user without the "Dashboard" permission lands on the first real page their own permissions unlock (`companyLoginLandingPage()`, ~35-entry priority list) instead of hitting "Access Denied" immediately after logging in.
- `company/manage-portal-roles.php` — Delete Role on a role with real members now auto-reassigns them to the default "Full Access" role instead of refusing; permission table redesigned into the same collapsed-by-default accordion.
- `company/toggle-partner-status.php`, `company/login-as-cp.php`, `company/login-as-tp.php` — backend gates switched to the new split `_login_as`/`_toggle_status` keys (defense in depth, not just a hidden button).

## Company Roles — per-SUBMENU-PAGE visibility (finer layer on top of the above)
- New tables `company_role_page_visibility` (role_id, page_slug, visible) and `admin_log_page_visibility` (username, page_slug, visible) — default-allow when no row exists, so rolling this out changes nothing for anyone until a Role explicitly hides a page.
- `shared/CompanyRolePageVisibility.php` — the engine; `companyRoleSlugify()`/`companyRoleAllPages()` (in `CompanyRoleTemplates.php`) derive a stable slug straight from each group's existing `'submenu'` label text — single source of truth, no separate data entry.
- Create/Edit Role grid's submenu line replaced with a chip + searchable-checklist picker (matching the existing Zone/District picker convention already used elsewhere in this codebase), with per-group "Select All"/"Clear All" links.
- `company/femi_menu.php` — new `cpv(string $slug): bool` helper, always `true` for admin/non-Role logins (zero behavior change for them). Wired onto Channel Partner's 9 submenu links (both the admin-block and permission-gated copies) when first built, and — per the current working tree's own diff — also now wired onto the Products section's 5 submenu links (`products__add_product`, `products__manage_products`, `products__set_opening_stock`, `products__overall_stock_company_users`, `products__add_manage_competitor_brand`).
- Verified end-to-end via a throwaway Role + throwaway user created from it: unchecking 7 of Channel Partner's 9 pages correctly hid exactly those 7 in the rendered sidebar, nothing else.

## Portal Roles — role-based access control for TP / Marketing / SalesBDM logins (separate system, same commit)
- New tables `portal_roles`, `portal_role_permissions`, `portal_role_field_visibility` — independent of Company Roles, governs the portal LOGINS themselves (not Company's own sub-admin users).
- `shared/PortalRolePermissions.php` — `hasPortalPageAccess()` / `hasPortalFieldVisible()` / `requirePortalPageAccess()`, default-allow when unconfigured; every existing TP/DM/BDM self-heals to an auto-created "Full Access" role (`role_id = NULL`), so going live changed nothing for anyone until Company explicitly restricts a role and assigns someone into it.
- `company/manage-portal-roles.php` — Create/Edit/Delete Portal Role screen, same collapsed-accordion UX, covering all 3 portals (tp/marketing/salesbdm) via tabs.
- `territory-partner/femi_menu.php` gated by `tpMenuCan('page_key')` throughout its ~35 sidebar links; several individual TP screens (e.g. `customer-invoice-add.php`, `gbc-chapter5.php`) call `requirePortalPageAccess()`/`hasPortalFieldVisible()` directly.
- Field-level visibility: `territory-partner/customer-invoice-add.php` hides the customer mobile number, "Bank Transfer" payment option, and GSTIN field individually per-Role via `hasPortalFieldVisible(..., 'customer_invoice_add', 'mobile'/'bank'/'gst')`.

## Not-Roles work committed in the same reapplied commit (sat on the same branch, same sitting)
- `territory-partner/femi_menu.php` — ~40 files each got a small permission-check include line added uniformly as part of wiring `tpMenuCan()` through the sidebar.
- `territory-partner/dashboard.php` — GBC "Top 5 in your own zone" card gated by `tpMenuCan('zone_leaderboard')` (a Role without that permission no longer sees the zone-leaderboard card at all).

## Verification on record for this committed feature set
- Throwaway Role + throwaway admin_log user created from it: `channel_partner`/`channel_partner_edit`/`channel_partner_login_as` ticked, `channel_partner_toggle_status` left unticked — landed in the DB exactly as submitted, including the asymmetric case.
- Real login POST against the fixed `CheckLogin.php` with `dash=0, channel_partner=1` — confirmed it reaches `manage-channel-partner.php` instead of a dead-end "Access Denied", via a 5-case unit test of `companyLoginLandingPage()` (2x deterministic).
- `php -l` clean on every touched/new file at time of commit.
- No live-browser click-through test was ever done (see `Roles_1_Pending.md`, item 8) — all verification was CLI/DB-level only.

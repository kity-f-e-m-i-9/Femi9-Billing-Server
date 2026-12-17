# Femi9 Billing Server — Pending Work Snapshot (as of 2026-12-17, updated same day)

Generated on request to list everything still pending across branches. Nothing here has been committed, pushed, or uploaded live unless explicitly marked otherwise — standing rule stays: **no commit/push without a fresh explicit instruction.**

---

## 1. Branch `roles-wip-local` (current branch) — uncommitted, local-only

### Main feature: Company Roles + Portal Roles system
Role-driven Add User, per-page sidebar visibility, Portal Roles for TP/Marketing/SalesBDM logins. Touches:
`company/manage-company-roles.php`, `manage-portal-roles.php`, `include/CompanyRolePermissionGrid.php`,
`shared/CompanyRoleTemplates.php`, `users_add.php`, `users_edit.php`, `femi_menu.php`, and ~25 other company-side files (full list in `git status`).

### Made in the same sitting, NOT Roles work
- TP dashboard "All Features" card (mirrors TP's own sidebar as dashboard tiles) — `territory-partner/dashboard.php`
- Marketing dashboard Shop Invoices "Total" column Napkin/Diaper visible split — `marketing/dashboard.php`
- `company/export-diaper-invoices-by-zone-xlsx.php` (new) — Diaper-only invoice value per TP, zone-sheeted
- `company/export-hariprakash-dm-order-district-xlsx.php` (new) — South Zone ASM Hariprakash's team, district-sheeted, date-wise Get Order/TP-assigned/Converted/No-Order

### Bug found + fixed this session
**`marketing/dashboard.php:229-234`** — the query building "My District Managers" (BFS list under an ASM/SM) filtered only `deleted_at IS NULL`, missing `account_status = 'active'`. Result: an **inactive** DM (e.g. Sunilkumar, reports to ASM Hariprakash. P) still appeared in the ASM's own dashboard chip list and "Target vs Achieved" table. ✅ **Fixed** — added `AND ms.account_status = 'active'` to the WHERE clause. Verified by temporarily marking Sunilkumar inactive, confirming the BFS correctly excluded them while the other 4 active DMs (NIRMAL CLAUDIUS. R, MOHAMED RABIK, Arun, Siva.V) still showed, then reverting the test change — plus a full page-render test (2x, as HARIPRAKASH. P) confirming no fatal errors after the fix.

### Untracked diagnostic file
`company/diag-kanchipuram-check.php` — leftover diagnostic script, not yet cleaned up.

### Decision needed
Nothing on this branch gets committed/pushed without fresh explicit instruction this session — reaffirmed every session.

---

## 2. Branch `jd` — committed-but-unpushed + large uncommitted batch

### Unpushed commits (6, on top of `origin/jd`)
```
043f208f  2026-12-12  Merge branch 'main' into jd
c623346b  2026-12-11  Let Sales BDMs keep Login As / status toggle after the permission split
42c57b20  2026-12-11  Merge branch 'jd' into main
aaae9b3f  2026-12-11  Release session lock early on large pages (fixes Cloudflare 524s)
9b22742f  2026-12-09  Merge branch 'jd' into main
5da77333  2026-12-08  Fix Neksomo stock being created twice or short on diaper purchases
```
Needs a push decision from the user.

### Open items carried from recent sessions (see `CLAUDE_ARCHIVE.md` for full detail)
- **Backfill decision pending**: 850 unambiguous NULL-`district_id` legacy TP shop rows (Marketing Dashboard TP Invoice Amount fix) — not yet backfilled.
- **Not yet confirmed done**: `DELETE FROM marketing_staff_locations WHERE id IN (1385, 1386, 1387);` (ghost rows referencing a deleted `marketing_staff` id) — give-to-user SQL, confirm it was run on live.
- **Not yet deleted from live**: 3 diagnostic scripts (`live_check_chengalpattu.php`, `live_check_chengalpattu2.php`, `find_all_orphan_locations.php`) and 3 more from the invoice #82 CP-source fix (`diag-invoice-82-check.php`, `fix-invoice-82-cp-source.php`, `diag-cp2-nov-commission-check.php`) — confirm removed from live server.
- **Not yet fixed, awaiting confirmation**: `company/salesbdm_delete.php` does a hard `DELETE` instead of the soft-delete (`deleted_at`) pattern every sibling table uses (~30 files reference `bdm_id`/`salesbdm_id`) — flagged, not implemented.
- **User hasn't decided**: whether to fix `company/Retail-Report-Details-TP.php` (multi-district TP overcounting, confirmed on Vinith sangavi/TP-0096) to use the same per-invoice district attribution as the Marketing Dashboard.
- **Not yet written/run** (needs confirmation first): re-resolve `district_id` for ~874 shop rows bridged before the 2026-12-01 `OrderTpBridge.php` fix, using each shop's own trusted `ms_shop.district_name`.
- **Unconfirmed**: live screenshot of a CP Dispatch Slip, if the user still believes it differs from the TP version (code is already 100% identical — likely a live-deployment-lag issue instead).

### Stashes sitting on `jd`
- `stash@{0}` *(sibling-session-wip-before-roles-view-switch)* — one real pending change: `company/export-customer-invoices-walkin-xlsx.php` missing the `SafeSpreadsheetBinder` value-binder require+setValueBinder (2 lines) that other export files already have. Worth checking whether this was separately re-applied already, otherwise still pending.
- `stash@{1}` *(pre-merge stash: local log files)* — just `logs/*.log` noise (login attempts, OCR log), not real pending work, safe to drop whenever convenient.

---

## 3. Local environment notes (not code, but open items)
- Local MariaDB is `10.4.32`; any dump taken from the live server using a newer collation (`utf8mb4_uca1400_ai_ci`, hit during the 2026-12-16 reimport) needs the collation swapped to `utf8mb4_unicode_ci` before importing locally — now a known recurring step, not yet automated.

---

## 4. Fixed on `jd` this session (2026-12-17) — local only, NOT committed/pushed/uploaded live

### `company/ms-order-invoice-add.php` — DM Get Order → "Invoice" click crashed ("Could not create the invoice. Please try again.")
Both INSERT paths (CP-stock and Company-godown/Draft) were missing the `rwpoints` column entirely — `user_invoice_items.rwpoints` is `float NOT NULL` with no default, so every insert threw `mysqli_sql_exception: Field 'rwpoints' doesn't have a default value`, silently swallowed by the page's generic catch (`error_reporting(0)`, no `error_log`). Fixed: both product-SELECT queries now pull `rwpoints`, `$rwpoints = floatval($prod['rwpoints'] ?? 0) * $qty` computed, both INSERTs updated (column + bind_param type char + value). Verified via a read-only CLI simulation of the real failing order (LOGESH A / Sri senthil medi / 330mm XL qty 6) — 2x deterministic success after the fix.

### `channel-partner/shop-invoice-action.php` + `shop-invoice-action2.php` — reward points column swap (found during the same audit, unrelated to the DM-order bug above)
Both files' `INSERT INTO user_invoice_items` hardcoded the `rwpoints` column to `'0'` and put the real reward-points value into `rwpoints_sls` instead — the reverse of the correct convention (`territory-partner/shop-invoice-action.php`/`action2.php` set both columns to the same real value: `$rwpoints_sls = $rwpoints`). Effect: any Channel Partner-created shop invoice item recorded `rwpoints=0` (wrong) while `rwpoints_sls` happened to be correct. Fixed to put the real `$rwpoints` value in both columns, matching the TP convention.

### `company/ms_prorders.php` — Status filter "In Progress"/"Completed" caused Cloudflare 524 timeouts
Two parts to the fix:
1. **Missing index**: `receipt.receiptid` (146,072 rows) had no index at all — only `inv_id` did — so the page's per-row correlated `EXISTS (SELECT 1 FROM receipt WHERE receiptid = ...)` check did a full table scan every single time. Self-migrating `idx_receipt_receiptid` index added at the top of the file (same convention as other self-migrating schema checks already in this codebase).
2. **Query shape rewrite** (explicit follow-up ask — "query-ஐயும் proper-ஆ போடு", not just patch around it with an index): replaced the correlated `EXISTS(...EXISTS(...))` filter (evaluated once per candidate `ms_orders` row) with a 3-query batched approach — candidate order_ids first, then one batched invoice lookup (`source_ms_order_id IN (...)`), then one batched receipt lookup (`receiptid IN (...)`), with status computed in PHP via the same `msProrderStatus()` the cards/badge already use, then filtered down to a plain `order_id IN (...)`. Query count per page load is now fixed (≤3) regardless of how many orders match, with zero correlated per-row subqueries. Verified via CLI session simulation (company admin login) for all 4 status values (`all`/`pending`/`in_progress`/`completed`) — no fatal errors, no real PHP warnings, deterministic across repeat runs, response time ~0.34s.

### `marketing/dashboard.php` — inactive DM showing in ASM/SM's own dashboard
See item 1 above (now moved here as fixed) — `account_status = 'active'` added to the BFS staff query.

---

## 5. Full re-test pass done this session (final verification round, after all 4 fixes above)
- `php -l` clean on all 5 modified files.
- `marketing/dashboard.php` full page render (HARIPRAKASH. P / ASM login) — 2 separate process runs, byte-identical output length (3,592,480), zero fatal errors.
- `company/ms_prorders.php` — all 4 status values (`all`/`pending`/`in_progress`/`completed`), separate process runs, zero fatal errors; `completed` status timed at ~0.34s (was timing out as a Cloudflare 524 before the fix).
- Cross-checked `user_invoice_items`'s full list of `NOT NULL`-no-default columns (20 total) against both `channel-partner/shop-invoice-action.php`'s and `shop-invoice-action2.php`'s INSERT column lists — all 20 present, confirming those two files only ever had a wrong **value** (the rwpoints/rwpoints_sls swap), never a missing-column crash risk like `ms-order-invoice-add.php` had.
- Confirmed no leftover test invoice rows in `user_invoice` from any of this session's test runs (all test transactions were rolled back).

---

## Summary table

| Branch | What | Status |
|---|---|---|
| `roles-wip-local` | Company Roles + Portal Roles + extras | Uncommitted, local-only, **awaiting instruction** |
| `roles-wip-local` | Inactive DM showing in ASM dashboard | ✅ **Fixed 2026-12-17**, local only |
| `jd` | 6 commits | Committed, **not pushed** to `origin/jd` |
| `jd` | TP shop district_id backfill (850 rows) | **Awaiting user decision** |
| `jd` | Ghost `marketing_staff_locations` rows delete | **Unconfirmed** if run on live |
| `jd` | 6 diagnostic scripts | **Unconfirmed** if removed from live |
| `jd` | `salesbdm_delete.php` hard-delete fix | **Awaiting confirmation** |
| `jd` | Retail Report multi-district TP overcount | **Awaiting user decision** |
| `jd` | 874 stale shop.district_id rows | **Awaiting confirmation** to run fix |
| `jd` | stash@{0} walkin-invoice SafeSpreadsheetBinder fix | **Check if still needed** |
| `jd` | DM Get Order → Invoice crash (`ms-order-invoice-add.php`) | ✅ **Fixed 2026-12-17**, local only |
| `jd` | CP shop invoice rwpoints/rwpoints_sls swap | ✅ **Fixed 2026-12-17**, local only |
| `jd` | `ms_prorders.php` Status filter 524 timeout | ✅ **Fixed 2026-12-17**, local only |

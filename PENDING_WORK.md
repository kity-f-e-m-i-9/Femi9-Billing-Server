# Femi9 Billing Server — Pending Work Snapshot (as of 2026-12-17, updated 2026-12-22, updated again 2026-12-23, updated again later 2026-12-23, updated again 2026-12-28, updated again 2026-12-29, updated again later 2026-12-29, updated again later still 2026-12-29)

Generated on request to list everything still pending across branches. Nothing here has been committed, pushed, or uploaded live unless explicitly marked otherwise — standing rule stays: **no commit/push without a fresh explicit instruction.**

**⚠️ Sections 1–5 are from 2026-12-17, Section 6 from 2026-12-22 — both now stale for anything not already marked "Fixed"/"Done". See Section 7 for the earlier part of the 2026-12-23 session, Section 8 for the later part of the same day, and the final "Updated overall summary table" at the very bottom for the current state of everything.**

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

## Summary table (2026-12-17 items)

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

---

## 6. Session 2026-12-22 (today) — branch `roles-wip-local`, nothing committed/pushed

### Fixed this session (local only — not yet uploaded to the live server)

1. **`territory-partner/shop-invoice-add.php`** — Shop Name dropdown stayed empty on the Add-invoice flow after picking a District (reported for TP-0082 / Thilagavathy.D). Root cause: the global JS variable `TP_SHOW_INV_MOBILE` was declared only inside the Edit-mode-only `<?php if (isset($_REQUEST['InvoiceID'])) ?>` block, so on Add mode it was `undefined`, throwing a silent `ReferenceError` inside `loadShopsByDistrict()`'s success handler (swallowed by an empty `.catch()`), even though the backend/AJAX/JSON layer worked perfectly throughout. Fixed by declaring it unconditionally near the top of the page. Found via extensive live Chrome DevTools debugging (service worker, cache, and Device Toolbar theories were tried and ruled out first).
2. **`territory-partner/service-worker.js`** — removed a fragile `fetch` handler (`e.respondWith(fetch(e.request))`) left over from an earlier fix, matching `company/service-worker.js`'s already-proven no-fetch-handler pattern. Not the actual root cause of #1 (ruled out via live reproduction with zero service workers registered) but a legitimate defensive cleanup, kept in place.
3. **`marketing/include/TpInvoiceAmount.php`** — a draft (not-yet-completed, no `receipt` row) shop invoice's Napkin/Diaper amount was being counted in a DM/marketing staff's "Achieved" figures before the TP ever submitted it. Fixed by adding `AND EXISTS (SELECT 1 FROM receipt WHERE receipt.inv_id = ui.inv_id)` to `getTpInvoiceAmountForDistricts()`, `getTpInvoiceAmountByDateForDistricts()`, and `getTpDiaperInvoiceAmountForDistricts()`. Verified against real data: TP-82 district 18 (Erode) 2026 total dropped from ₹10,39,350 to ₹10,38,950 — exactly the ₹400 (two ₹200 draft invoices) expected.
4. **`territory-partner/include/ShopInvoiceHistory.php`** — same principle extended to "Removed Amount": a removal/qty-change/void logged against an invoice that was still a draft (no `receipt` row ever) should not count as "removed", since it was never counted as "achieved" to begin with. Added `AND EXISTS (SELECT 1 FROM receipt WHERE receipt.inv_id = ...)` to `getShopInvoiceRemovedAmountByInvId()`, `getShopInvoiceRemovedAmountByUser()`, and both sub-queries inside `getShopInvoiceRemovedAmountByUserAndCategory()`. **Important correction made mid-fix**: first attempt used a timestamp comparison (`receipt.created_at <= change_log.created_at`) to check completion-at-time-of-edit, but `receipt.created_at` is NULL for 145,812 of 146,072 rows (99.8% — a new, only-going-forward column) — that approach would have wrongly zeroed out almost all historical Removed Amount figures. Switched to a plain existence check instead (same pattern as item 3). Verified: real draft-only invoices with removed amounts (₹2,484–₹18,000) now correctly excluded; TP-82's Removed Amount dropped from ₹13,160.26 to ₹8,649.26 (₹4,511 difference, matching the excluded draft-only invoices).
5. **`marketing/dashboard.php`** — the Shop Invoices list's bottom footer "Total" was Napkin-only even under the "All Products" filter (by old design, to match a separate "Your TPs' Invoice Amount" card above), while every row above it visibly showed a Napkin+Diaper combined Total. User asked for the footer to also sum both. Fixed: footer now always sums Napkin+Diaper together (same formula as the per-row/per-TP Total column), tooltip text corrected to match. Known side-effect (expected, user-requested): this footer no longer matches the separate Napkin-only "Your TPs' Invoice Amount" card above it — it now matches the Napkin+Diaper card total instead.
6. **`territory-partner/reward-points.php`** + **`company/include/TpRewardPointsData.php`** — disabled (commented out, not deleted) the "2% referral only counts toward Team Points if the member TP was registered on/after 2026-08-01" cutoff rule, per explicit user request. All three affected queries (`reward-points.php`'s own Team Points query, `getTpTeamPointsBreakdown()`, `getTpRewardPointsData()`) now treat every 2% referral the same as a 10% referral — counts regardless of the member's registration date. The `TP_TEAM_POINTS_2PCT_START_DATE` constant is kept (unused) so this can be restored later by uncommenting.
7. **`territory-partner/dashboard.php`** — visual redesign of the "All Features" quick-access card (user-requested, "alaga irukanum"). Each of the 9 groups (Reports, DM Orders, Product Order, Points & Wallet, Shop, Customer, Stock & Returns, District Notes, Account) now has its own accent color (tile border/hover glow + a colored circular icon background), a gradient card header, and hover-lift animation. Two follow-up bugs found and fixed after the user screenshotted the live result:
   - Icons weren't picking up their group's color at all (stayed black/dark) — root cause: `material-icons-two-tone` is a font with a look baked into the glyph itself, not controllable via CSS `color`. Switched all 33 icons in this section to `material-icons-outlined`, which does respect `color`.
   - Several groups reused the exact same icon for every tile (e.g. Product Order's 5 tiles all showed a shopping-cart icon) — gave each tile within a group its own distinct, meaningful icon (23 icons changed: Reports, Product Order, Points & Wallet, Shop, Customer, Stock & Returns, District Notes).
   - Verified via CLI render simulation (TP-0090 A.Revathi's session) after each round — `php -l` clean, output length stable (~229KB), zero fatal errors both times.

### Not yet done — awaiting user action

- **Upload to live server** — none of the 8 files below have been uploaded yet:
  - `territory-partner/shop-invoice-add.php`
  - `territory-partner/service-worker.js`
  - `marketing/include/TpInvoiceAmount.php`
  - `territory-partner/include/ShopInvoiceHistory.php`
  - `marketing/dashboard.php`
  - `territory-partner/reward-points.php`
  - `company/include/TpRewardPointsData.php`
  - `territory-partner/dashboard.php` (All Features card redesign)
- **`origin/jd` push** — commit `6d05b1af` (items 1–6 above, 7 files — NOT including the `dashboard.php` redesign, item 7, which came after that commit) is on the local `jd` branch only, not pushed to `origin/jd`. The `dashboard.php` redesign (item 7) and `PENDING_WORK.md` itself are still sitting uncommitted on `roles-wip-local`, not yet applied to `jd` at all.
- **TP referral 10%→2% bulk DB change** — user wants every `territory_partners.referral_percentage = 10` row changed to `2`. Query was provided (`UPDATE territory_partners SET referral_percentage = 2 WHERE referral_percentage = 10;`) but **not yet confirmed run** on live. Per local DB snapshot (2026-12-17 dump, so likely stale), 56 TPs were at 10% (37 active / 15 inactive / 4 deleted).
  - This DB change alone only affects **future/not-yet-credited** months' wallet referral commission (uses the live `referral_percentage` at calculation time) and Team Points/export-list membership — it does **not** retroactively change any already-credited `wallet_monthly_sls_report` row (that table is insert/delete-only in this codebase, never updated; `commission_percentage`/`commission_amount` are a permanent snapshot of the value in effect at credit time).
  - If the user wants an **already-credited month's** wallet commission to reflect the new 2% retroactively, they must: (1) Rollback that execution in `company/tp-wallet-referral-calculator.php`, then (2) change the DB value, then (3) re-run dry-run/execute for that month. **Not yet done for any month.**
- **Live login investigation (resolved, no code change needed)** — a marketing staff login (`9787565656`, T. VENKATACHALAM, id=75) failed with "Invalid mobile number or password" despite account_status being `active` and the bcrypt hash being intact (60 chars, not truncated). Verified via a local synthetic-account test that the central login code (`findMatchingAccounts()`/`femi_password_verify()`) is correct — any password deviation (even a single leading/trailing space) correctly fails. Root cause was therefore a genuine wrong/stale password at submit time, not a code bug. User reset the password via Company admin's built-in Reset tool and confirmed login now works. **No file changes, no pending action** — recorded here only so a future session doesn't re-investigate the same false lead.
- **`company/export-dm-asm-recognition-xlsx.php`** (untracked, not from this session) — complete, working DM/ASM recognition export (verified `php -l` clean, 369 lines). User said to **skip it for now** — not committed anywhere.
- **`stash@{0}`** *(sibling-session-wip-before-roles-view-switch)* — a 2-line fix for `company/export-customer-invoices-walkin-xlsx.php` (missing `SafeSpreadsheetBinder`, same as every other export file — prevents Excel from mangling numbers like mobile numbers into scientific notation). Confirmed still needed (not separately applied). User was mid-decision on whether to apply it when the conversation moved on — **still sitting in the stash, not applied**.
- `stash@{1}` *(pre-merge stash: local log files)* — ✅ **done this session**: confirmed as pure log noise and dropped (`git stash drop`).

### Git operations actually performed this session (for the record)

- Created a temporary, isolated `git worktree` at `jd` (not touching the main `roles-wip-local` working directory), applied a patch of items 1–6's exact diff, verified `php -l` clean on all 6 PHP files, and committed as `6d05b1af` directly on `jd` — **local commit only, not pushed**. Worktree removed afterward.
- Dropped `stash@{1}` (confirmed log-noise-only) after explicit confirmation.

---

## Updated overall summary table

| Branch | What | Status |
|---|---|---|
| `jd` | Commit `6d05b1af` (items 1–6: shop-invoice-add.php, service-worker.js, TpInvoiceAmount.php, ShopInvoiceHistory.php, marketing/dashboard.php, reward-points.php, TpRewardPointsData.php) | ✅ Committed locally on `jd`, **not pushed to `origin/jd`**, not uploaded live |
| `roles-wip-local` | Item 7: `territory-partner/dashboard.php` All Features card redesign | Fixed locally, **uncommitted everywhere** (not on `jd` either), not uploaded live |
| `roles-wip-local` | TP referral 10%→2% bulk DB update | **Query given, not yet run** by user |
| `roles-wip-local` | Retroactive 2% fix for already-credited wallet months | **Not started** — needs Rollback + DB change + re-execute per month |
| `roles-wip-local` | Company Roles + Portal Roles + extras (2026-12-17 batch) | Uncommitted, local-only, **awaiting instruction** |
| (any) | `stash@{0}` export-customer-invoices-walkin-xlsx.php SafeSpreadsheetBinder fix | **Still pending** — user was deciding, not yet applied |
| (any) | `stash@{1}` log-noise | ✅ **Dropped this session** |
| (any) | `company/export-dm-asm-recognition-xlsx.php` untracked file | **Skipped per user** — left untouched |
| `jd` | See Section 2 items (backfills, ghost rows, diagnostic scripts, etc.) | Unchanged since 2026-12-17 — **still pending**, not touched this session |

---

## 7. Session 2026-12-23 (today) — branch `roles-wip-local`, nothing committed/pushed

### Fixed/changed this session (local only — not yet uploaded to the live server)

1. **TP Referral 2% cutoff restriction — RE-ENABLED** (reverses item 6 of Section 6). User asked to restore the "2% referral only counts toward Team Points if the member TP was registered on/after 2026-08-01" rule. `territory-partner/reward-points.php` and `company/include/TpRewardPointsData.php` (both `getTpTeamPointsBreakdown()` and `getTpRewardPointsData()`) now have the `AND (member.referral_percentage = 10 OR member.created_at >= '2026-08-01')` clause back in (uncommented, bind params restored). Verified by running both queries directly against the local DB with zero SQL errors.
2. **Performance audit + fixes — this session's 11 changed files** (background-agent review, see chat for full detail):
   - `territory-partner/include/ShopInvoiceHistory.php` — added a composite index on `shop_invoice_change_log(changed_by_user_type, changed_by_user_id, change_type, created_at)` (local DB only) — was a full table scan (39,496 rows) on 3 Removed-Amount queries.
   - `territory-partner/global-search.php` (new, untracked header search file) — added indexes on `shop(onboard_userID, onboard_userTYPE, deleted_at, pending_review)` and `customers(user_id)` (local DB only) — header search was full-scanning `shop` (34,925 rows) on every keystroke.
   - `territory-partner/customer-manage-invoice.php` — rewrote the invoice list from 4 queries-per-row (N+1: up to 1,300+ queries for a busy TP) to 4 batched queries total + added index `delivery_note(inv_id)` (local DB only). Verified byte-identical output, ~5.2x faster locally.
   - **Live DB still needs these 4 `ALTER TABLE` statements run** (not yet run live):
     ```sql
     ALTER TABLE shop_invoice_change_log ADD INDEX idx_scl_changed_by (changed_by_user_type, changed_by_user_id, change_type, created_at);
     ALTER TABLE shop ADD INDEX idx_shop_onboard_user (onboard_userID, onboard_userTYPE, deleted_at, pending_review);
     ALTER TABLE customers ADD INDEX idx_customers_user_id (user_id);
     ALTER TABLE delivery_note ADD INDEX idx_delivery_note_inv_id (inv_id);
     ```
3. **Performance audit + fixes — Company/Portal Roles system** (separate background-agent pass over `PortalRolePermissions.php`, `CompanyRolePageVisibility.php`, `manage-portal-roles.php`, `PermissionCheck.php`, `femi_menu.php` both company+TP, `CompanyRoleTemplates.php`, `CompanyRolePermissionGrid.php`, `users_add.php`/`users_edit.php`):
   - `shared/PortalRolePermissions.php` — `getPortalLoginRoleId()` now caches per-request (was re-querying 2-3x per page load on several TP pages).
   - Added `role_id` indexes on `territory_partners`, `marketing_staff`, `sales_bdm_staff` (local DB only, low-urgency — tables are small today, guards against growth).
   - **Live DB still needs these 3 more `ALTER TABLE` statements** (not yet run live — 7 total combined with item 2 above):
     ```sql
     ALTER TABLE territory_partners ADD INDEX idx_role_id (role_id);
     ALTER TABLE marketing_staff ADD INDEX idx_role_id (role_id);
     ALTER TABLE sales_bdm_staff ADD INDEX idx_role_id (role_id);
     ```
   - Everything else checked (`cpv()`/Company Roles page visibility, `PermissionCheck.php`'s `hasPermission()`/`ensureGranularPermissionColumns()`, `CompanyRolePermissionGrid.php`) was already correctly indexed/memoized — no changes needed.
4. **Marketing Staff + Sales BDM Portal Roles page-level gating — IMPLEMENTED, then put ON HOLD by user** ("Manage Portal Roles option athoda logic ipothaikkum venam, athu antha file ah nee enga yum push kuda panna venam" — don't need it right now, don't push/commit it anywhere). Code is complete and verified (byte-identical before/after smoke tests, `php -l` clean on all files) but **intentionally not committed/pushed per explicit instruction** — sits in the `roles-wip-local` working tree alongside everything else, untouched further until the user says otherwise:
   - Marketing Staff: 22 pages gated (`marketing/femi_menu.php` + 19 page files + `dashboard.php`), full `portalRolePageGroups('marketing')` entry added to `company/manage-portal-roles.php`.
   - Sales BDM: 15 own-pages gated (`salesbdm/femi_menu.php` + 15 page files), full `portalRolePageGroups('salesbdm')` entry added — deliberately excludes the shared `company/`-folder Territory Partner/Channel Partner/District Manager links (those stay governed by the pre-existing `salesbdm`-session special-case in `company/include/PermissionCheck.php`, untouched).
   - Zero behavior change for any existing login (default-allow semantics — nothing restricted until Company explicitly creates a role and unticks a box). No `portal_role_permissions` rows created.
5. **"Access Denied" page now redirects to an accessible page instead of dead-ending** (user-requested, `company/dashboard.php` access-denied screenshot: "dashboard access illaina, adutthu enna access irukko athu sidebar la epadium pola as usual kattanum"). `company/include/PermissionCheck.php`:
   - Added `companyFallbackPageMap()` — ordered perm-key → (URL, label) list matching the sidebar's own top-to-bottom order (39 entries, covers every `allowedPermissionKeys()` module).
   - Added `findFirstAccessiblePage()` — looks up the denied user's real `admin_log` row, returns the first page they actually have `=1` access to. Verified against real data (temporarily flipped permission columns on a live row, confirmed correct pick, then reverted the row back).
   - `denyAccess()` now **silently redirects** (not just a link) straight to that page when found — loop-guarded via a `_pc_fb=1` query-param marker so a failure on the fallback page itself can't bounce forever; falls back to the old static "Access Denied / Back to Dashboard" message only if the account genuinely has zero mapped permissions on.
   - `php -l` clean. **Not yet uploaded to live.**

### Not yet done — awaiting user action (2026-12-23 items)

- **Upload to live server** — in addition to the 8 files already listed in Section 6, these are also pending upload:
  - `company/include/PermissionCheck.php` (Access Denied redirect fix)
  - `territory-partner/reward-points.php` and `company/include/TpRewardPointsData.php` (content has changed AGAIN since Section 6 — now has the 2% restriction back ON, opposite of what Section 6 describes — upload the CURRENT file, not an earlier version)
  - `territory-partner/include/ShopInvoiceHistory.php` (index-only fix, no code change — but the live DB index below is required for the performance benefit)
  - `territory-partner/customer-manage-invoice.php` (rewritten for performance, also still carries whatever it had pending from Section 6's git status)
- **Live DB indexes** — 7 `ALTER TABLE` statements total (listed in items 2 and 3 above) still need to be run on the live database — none have been run there yet (only on local).
- **Marketing/Sales BDM Portal Roles gating** — implemented but **on hold per explicit user instruction** — do not commit, push, or otherwise act on these files until the user says so again.
- **`stash@{0}`** — still undecided. Explained in plain terms to the user this session (prevents Excel mangling numbers like mobile numbers into scientific notation on `export-customer-invoices-walkin-xlsx.php`); user has not yet said apply-or-drop.
- **`territory-partner/global-search.php` + `app-header.php`** (header search feature) — confirmed this session: still fully uncommitted, not on `jd`, not anywhere except this working tree.
- **`territory-partner/dashboard.php` All Features redesign** — still uncommitted everywhere (unchanged since Section 6).
- **`jd` push to `origin/jd`** — commit `6d05b1af` still not pushed (unchanged since Section 6).
- **TP referral 10%→2% bulk DB update** — still not confirmed run (unchanged since Section 6) — note this is now a live, active decision again since the related 2% Team Points cutoff rule was just restored.
- **Retroactive 2% fix for already-credited wallet months** — still not started (unchanged).
- **Section 2's `jd`-branch backlog** (TP shop district_id backfill, ghost marketing_staff_locations rows, diagnostic script cleanup, `salesbdm_delete.php` hard-delete, Retail Report multi-district overcount, 874 stale shop.district_id rows) — still untouched.
- **`roles-wip-local` known gaps** (user prefers to write themselves, per standing note): `femi_menu.php` Territory Partner sidebar section not wired to Company Roles' granular `cpv()` checks; `company/include/StockService.php`'s Neksomo stock `min()` bug.

---

## 8. Session 2026-12-23 (continued, later)

1. **`stash@{0}` — RESOLVED.** Applied the 2-line `SafeSpreadsheetBinder` fix to `company/export-customer-invoices-walkin-xlsx.php` (prevents Excel from mangling numeric-looking strings into scientific notation / stripping leading zeros) and **committed it to `jd`** via a temporary worktree (so the `roles-wip-local` working tree wasn't touched), commit `0a8d7b13`. Verified `php -l` clean before committing. Stash dropped afterwards. `jd` is now 2 commits ahead of `origin/jd` (`6d05b1af`, `0a8d7b13`) — **still not pushed**.

2. **New feature: Sales BDM per-Role View/Add/Edit/Delete control for "Manage Territory Partner"** (user-requested: "salesbdm manage territory partner ku poranga... enna enna button kattanum nu access define pannura mathiri vekkalama"). Previously a Sales BDM login's access to this shared `company/`-folder page was all-or-nothing (blanket-allowed via `PermissionCheck.php`'s hardcoded salesbdm allow-list). Now wired through the existing Portal Roles system (`shared/PortalRolePermissions.php`) with a new page_key:
   - `company/manage-portal-roles.php` — added a `territory_partner_manage` page_key under a new "Shared Company Pages" group in `portalRolePageGroups('salesbdm')`. The grid's View/Add/Edit/Delete checkboxes work automatically (grid is generic over any page_key).
   - `company/manage-territory-partner.php` — page itself now does `requirePortalPageAccess(..., 'territory_partner_manage', 'view')` for a salesbdm session, and `$canEditTp`/`$canDeleteTp` now come from `hasPortalPageAccess(..., 'edit'/'delete')` instead of the old blanket `hasPermission()` call, for salesbdm sessions only (non-BDM company users unaffected).
   - `company/add-territory-partner.php`, `edit-territory-partner.php`, `delete-territory-partner.php`, `territory-partner-action.php` (both insert and update action branches) — added matching **server-side** `requirePortalPageAccess()` calls (action `add`/`edit`/`delete` respectively) right after the existing `requirePermission('territory_partner_edit'/'territory_partner_delete')` calls, so this is real enforcement, not just UI button-hiding.
   - This is layered **on top of**, not instead of, the pre-existing `BdmTpScope.php` own-district scoping (a BDM still only ever sees/touches TPs in their own assigned districts — this new layer only controls which of View/Add/Edit/Delete they're allowed at all).
   - **Verified via CLI session-simulation** against local DB: (a) default "Full Access" role → `$canEditTp`/`$canDeleteTp` both `true` (unchanged behavior for every existing BDM); (b) created a temporary "TestNoDelete" role with `can_delete=0`, assigned to BDM Arun (id=1) → `$canDeleteTp` correctly flipped to `false`, AND a direct hit on `delete-territory-partner.php` was actually blocked server-side ("Access Denied" page, not just a hidden button); (c) all test role/bridge-token rows cleaned up afterward, Arun reverted to his original Full Access role_id. `php -l` clean on all 6 touched files.
   - **Not committed anywhere** — sits uncommitted in `roles-wip-local` alongside the already on-hold Marketing/SalesBDM gating work.
   - Only Territory Partner is wired this way so far. Channel Partner / District Manager shared pages are NOT — same pattern could be repeated for them later if asked.

3. **Found, not yet investigated: a discrepancy between two different "how many TPs does this BDM cover" numbers.** `salesbdm/dashboard.php`'s own "Total TPs" tile shows a smaller count (e.g. 33 or 48, depending on filters) than `salesbdm/include/BdmTpScope.php`'s `getBdmAssignedTpIds()` — the exact same function `manage-territory-partner.php`'s own list uses — returns for the same BDM (e.g. 50 for Swetha, bdm id=6, against 291 total TPs company-wide). Confirmed this is **not** the "showing everyone" bug reported earlier (that turned out to be a same-browser dual-session issue — see item 4) — the BDM-scoping itself does filter correctly, just to a different number than the dashboard tile shows. Root cause not yet dug into.

4. **Investigated and resolved as "working as intended, not a bug": Sales BDM clicking "Manage Territory Partner" from their own sidebar momentarily saw the full, unrestricted company-admin view (291 partners) instead of their district-scoped list.** Root cause: `company/checksession.php` has a deliberate guard — if a **real company login session** (`femi9_company_sess` cookie, `LOGIN_USER_TYPE==='company'`) is already active in the same browser, it always wins over the BDM bridge cookie (`femi9_bdm_bridge`), specifically so a dual-role BDM who used "Switch to Company Login" doesn't get silently downgraded back to their narrow BDM scope. The user had a company admin session active in another tab of the same browser while testing the BDM login. **Confirmed fixed/expected** by testing in an incognito window with only the BDM login active — district-scoped list showed correctly there. No code change was needed.

### Not yet done — awaiting user action (2026-12-23 items, continued)

- **New SalesBDM Territory Partner role-control feature (item 2 above)** — not committed/pushed anywhere yet; same hold status as the Marketing/SalesBDM page-gating work.
- **The dashboard-tile-vs-scope-function count mismatch (item 3 above)** — user has not yet said whether to dig into this now or leave it.
- **`global-search.php` + `app-header.php` (header search feature) `jd`-commit scope question** — still undecided: does bringing `customer-manage-invoice.php`'s N+1 performance fix to `jd` also mean bringing the `gsearch` pre-fill snippet (and therefore the whole header-search feature) along with it? User said "Include pannu" for the snippet but the full implication (committing `global-search.php`/`app-header.php` too) was not yet confirmed.
- **BDM `territory_partner_login_as`/`toggle_status` permission-removal — `jd`-commit scope question** — still undecided whether this unrelated (not from today's session) permission split should travel to `jd` along with the Access Denied redirect fix, or stay `roles-wip-local`-only.
- Everything else listed in Section 7's "Not yet done" list is still open and unchanged (live DB indexes, live file uploads, `jd` push, 10%→2% bulk update, retroactive 2% wallet fix, Section 2 backlog, etc.) — see above.

---

## Updated overall summary table (2026-12-23)

| Branch | What | Status |
|---|---|---|
| `roles-wip-local` | TP Referral 2% cutoff — re-enabled (reverses Section 6 item 6) | ✅ Done locally, **not uploaded live** |
| `roles-wip-local` | Performance fixes: ShopInvoiceHistory.php, global-search.php, customer-manage-invoice.php, PortalRolePermissions.php | ✅ Done locally, **7 live-DB indexes + file uploads still pending** |
| `roles-wip-local` | Marketing/Sales BDM Portal Roles page-level gating | ✅ Implemented, verified, **ON HOLD per user — do not commit/push** |
| `roles-wip-local` | Access Denied → redirect-to-accessible-page fix (`PermissionCheck.php`) | ✅ Done locally, **not uploaded live** |
| `roles-wip-local` | `global-search.php` + `app-header.php` (header search) | Uncommitted, **not on `jd`, not anywhere** |
| `jd` | Commits `6d05b1af`, `0a8d7b13` (Section 6 items 1–6, + stash@{0} SafeSpreadsheetBinder fix) | Committed locally, **2 commits ahead, not pushed to `origin/jd`** |
| `roles-wip-local` | Item 7: `territory-partner/dashboard.php` All Features redesign | Uncommitted everywhere |
| `roles-wip-local` | Sales BDM per-Role View/Add/Edit/Delete control for Manage Territory Partner (Section 8 item 2) | ✅ Implemented, verified, **uncommitted — same hold status as Marketing/SalesBDM gating** |
| `roles-wip-local` | TP referral 10%→2% bulk DB update | **Still not run** — now more relevant again since 2% cutoff rule is back on |
| `roles-wip-local` | Retroactive 2% fix for already-credited wallet months | **Not started** |
| (any) | `stash@{0}` export-customer-invoices-walkin-xlsx.php SafeSpreadsheetBinder fix | ✅ **RESOLVED** — applied + committed to `jd` as `0a8d7b13` |
| (any) | `company/export-dm-asm-recognition-xlsx.php` untracked file | **Skipped per user** |
| `jd` | Section 2 backlog items (backfills, ghost rows, diagnostics, etc.) | **Still pending**, untouched |
| `roles-wip-local` | `femi_menu.php` TP sidebar cpv() gap, `StockService.php` Neksomo bug | User prefers to write themselves |

---

## 9. Session 2026-12-24 — branch `roles-wip-local`, nothing committed/pushed

### Fixed this session (local only)
- **`marketing/dashboard.php` per-district breakdown table** — `napkin_balance` now = Napkin Target − Napkin Invoice Amount (was Achieved); `diaper_target` now = 50% of that row's own Napkin Target (was the mostly-empty real `diaper_target_amount` column); `diaper_balance` = that 50%-derived target − Diaper Invoice Amount. Verified via CLI (HARIPRAKASH P, ms_id=18) against real data, `php -l` clean. **Not committed/pushed.**

### Found, not yet fixed — awaiting user decision
- **`company/checksession.php` + `marketing/checksession.php`** — unconditional `ini_set('session.gc_maxlifetime', 18000)` on line 3 (before the `PHP_SESSION_NONE` check) throws a harmless-but-noisy warning (380 occurrences in the live log, 2026-12-23/24). Fix offered (move the `ini_set()` inside the `if` block): not yet applied.
- **`usertype='finance'` company login has zero restrictions** — bypasses `PermissionCheck.php` entirely (like `admin`/`neksomo`/`stockviewer`), and its `femi_menu.php` sidebar block is a separate hardcoded list with no `cpv()` calls, so Company Roles has no effect on it. No "Add Finance" screen exists either (finance logins are hand-inserted `admin_log` rows). User wants to reuse the existing Roles/`cpv()` concept (Channel Partner's pattern) rather than a standalone per-user toggle — scope (sidebar-only vs. also real `PermissionCheck.php` enforcement) not yet decided; **not implemented**.

---

## 10. Session 2026-12-25 — branch `roles-wip-local`, nothing committed/pushed

### Fixed this session (local only)
- **`company/femi_menu.php` admin sidebar — 8-group regroup rebuilt from scratch.** The 2026-12-23 "8 groups" restructuring recorded in `CLAUDE.md` turned out to not actually be present in the working file (`git diff HEAD` showed zero diff — flat/original, apparently lost by an earlier unrecorded revert; confirmed via the user's own browser screenshot). Rebuilt (fresh reorg, not a revert) into 8 groups — Dashboard, Network & Partners (+ nested "Trade Partners (Legacy Tiers)" subgroup), Staff & Teams, Stock & Inventory, Finance & Payments, Reports & Insights, Locations & Settings, Admin & Access — with a few misplaced items moved to better-fitting groups (Users Network → Reports, Company Profile → Locations & Settings, Track Users → Admin & Access). Only the `admin` branch touched; the Company-Roles-gated `users` branch further down the same file is still flat (open question since 2026-12-23, still unanswered). Verified: href-diff (all 601 original links preserved, only 8 new group-header `href="#"` added), `cpv()` count unchanged (30→30), CLI render test 0 fatal errors.
- **Icon-ligature fix**: 3 of the 8 new group-header icons (`hub`, `groups`, `payments`) weren't confirmed-supported Material Icons ligatures in this codebase's bundled font — looked like no gap between icon and label, not a missing icon (found via user screenshot: "icon ku word u nadula space ahh ikkka paaru"). Fixed: `hub`→`handshake`, `groups`→`group`, `payments`→`wallet`. `php -l` clean.

### Not yet done — awaiting user action
- **Upload to live server** — `company/femi_menu.php` (8-group regroup + icon fix) not yet uploaded.
- **Decide whether to also restructure the `users` (Company-Roles-gated) branch of `femi_menu.php`** the same way — still open since 2026-12-23.
- Everything else from Section 9 (checksession.php ini_set warning, finance-login restriction scope) is still open and unchanged.

---

## 11. Session 2026-12-26 — Custom Report builder work, nothing committed/pushed

### Fixed this session (local only)
- Extended the Custom Report builder (originally TP-only) to the Company admin login — see `CLAUDE.md`'s 2026-12-26 entry / `CLAUDE_ARCHIVE.md` for full data-source list and the perf/correctness bugs found along the way (sheet-title limits, wrong join column, non-sargable zone join, blank category column, fragile WHERE-extraction).
- Custom Report "Report" dropdown now confirms before switching if Calculated Fields/chart choice would be lost (`company/custom-report.php`, `territory-partner/custom-report.php`).
- Fixed a duplicate-row bug in "TP Paid vs Billed (by Zone)" (both the Custom Report data source and the standalone `company/tp-paid-vs-billed-by-zone.php` + its Excel export) — a TP was showing under both its real zone and "No Zone Assigned" because of a same-named node at the wrong depth (`"ERODE"` exists as both a DISTRICT and a Taluk). Fixed by pinning the zone-lookup join to `depth = 3`.
- Fixed a severe N+1 query bug in `company/tp-paid-vs-billed-by-zone.php` + `export-tp-paid-vs-billed-by-zone.php` (hundreds of per-zone/per-TP queries → exactly 3 queries total via a new `getAllTpZoneMap()` in `company/include/PartnerZones.php` + 2 batched `GROUP BY` aggregates).

### Not yet done — awaiting user action tomorrow
- **"Module wise" Excel export organization** — user wants everything requested so far in the way of Excel exports/reports organized by module: **Territory Partner / SalesBDM / Marketing Staff / Customer**. Said "nalaikku pannikulam" (we'll do it tomorrow) — explicitly deferred. **Deliverable format not yet decided** — 3 options were raised but none chosen: (a) a plain categorized list in chat (no code), (b) a "Module" grouping/filter added above the Custom Report dropdown in `custom-report.php`, (c) grouping the existing sidebar export links in `femi_menu.php`'s Reports submenu by these same 4 modules. **Ask the user which before starting anything.** — likely superseded by the 2026-12-28 "module group" Combined Report feature below; re-ask the user whether this separate deliverable is still wanted.

---

## 12. Session 2026-12-28 — Custom Report fixes + module-group feature + Superstockist invoice UI, nothing committed/pushed

### Fixed this session (local only)
- Custom Report dropdown's confirm-before-switch message fixed to plain English (was accidentally Tanglish) in both `company/custom-report.php` and `territory-partner/custom-report.php`.
- Removed the "default-landing report" auto-load (used to auto-run a query on page open) from both Custom Report pages — a page load must never run a query on its own.
- Chart/table were rendering at the same time — `crbRenderViz()` rewritten in both pages so it's strict either/or (table OR chart/Scorecard/Ranked-list, never both); 7 previously-disabled chart types (Stacked column/bar, Combo, Scatter, Bubble, Radar, Ranked list) now have real Chart.js configs.
- Real bug: Mobile/District/Zone/Active (string columns) were being charted as billion-scale numeric bars — `metricCols` only excluded `group_key`, not actual string columns. Fixed by adding a `type` field to the backend's JSON `columns` output (`company/custom-report-data.php`, `territory-partner/custom-report-data.php`) and filtering on `c.type === 'number'` client-side.
- Performance bug in the new `tp_group` module-group's `shop_invoices` module: `ON si.from_user_id = CAST(tp.id AS CHAR)` blocked MariaDB's auto-indexing of the derived table (full join-buffer scan of 36,000+ rows). Fixed by moving the CAST inside the subquery's own `SELECT`/`GROUP BY` instead — confirmed via EXPLAIN (`type=ALL`→`type=ref`) and timing (~276ms→~215ms with every module+field selected).
- **New: "module group" combined reports** (Company login only so far) — per explicit user direction, this replaces one-off fixed-combo reports with a report the user freely assembles themselves. First one: `tp_group` ("Territory Partner — Combined View") in `company/include/CustomReportDefinitions.php`'s new `companyCustomReportModuleGroups()` — base = one row per TP; combinable modules = Paid vs Billed, Shop Invoices, DM Orders (each a pre-aggregated LEFT JOIN subquery keyed to `tp.id`, so ticking modules never multiplies the TP row count). New engine functions `buildModuleGroupQuery()`/`buildModuleGroupTotalsQuery()` in `shared/CustomReportEngine.php`. Expanded twice more per follow-up "make it properly combinable" feedback: more `base_fields` (TP ID, Company Name, Email, Stock Initialized, Created At, Last Login) and a Napkin/Diaper split added to the `dm_orders` module. **Hard boundary explained to the user**: Sales BDM / Marketing Staff / Channel Partner Invoices / Firka Status can't be added as modules to this group — no TP relationship exists in the schema for them; a separate Combined View (e.g. `dm_group`) would be needed for those.
- **New feature: modernized Company→Superstockist invoice UI** (user-requested: replicate TP-invoicing's single-page cart UX, keep the existing draft→submit backend mechanism exactly as-is, scoped to Superstockist only — NOT the other 5 user types sharing the same legacy file). **Important correction mid-task**: first built as a separate new file (`company/add-ss-invoice.php`) — user was unhappy with this ("why make a separate page, I said fix it in the UI of the existing one"). **Reworked**: deleted the standalone file, and instead added an early-exit conditional branch directly inside `company/user-invoice-add.php` (`if ($getinvuser === 'super_stockiest') { ...modern cart UI...; exit; }`), so the existing "Add Invoice" sidebar link/URL is unchanged and the other 5 user types (candf, stockiest, super_distributor, distributor, outlet) fall through to the completely untouched original code below — verified by rendering both paths and diffing for the legacy title/form markers. New branch supports both a brand-new invoice and resuming a saved draft (pre-fills cart + locks Company Profile/Warehouse/Super Stockist to the draft's own values). Talks to the same, unmodified `user-invoice-action.php` (per-item add) and `user-invoice-submit.php` (finalize: advance-balance deduction + stock transfer + status→`submitted`) via sequential `fetch()` calls. **Fixed a follow-up bug**: invoice number wasn't auto-suggesting on page load — added the same `load_next_invoice_number.php`-based auto-suggest logic (napkin/diaper prefix, re-suggests on product pick, stops once user types their own number) the legacy page already had; skipped entirely in draft-resume mode.
  - **Verified end-to-end against the real local DB** (not just render): simulated the full Add Item → Submit flow via CLI session-simulation, confirmed via `stock_ledger`'s own before/after values that company stock deducted (−2 units), SS's own stock credited (+2), advance balance deducted exactly (₹681,040→₹680,760, split across 2 advance-payment rows via FIFO), invoice status flipped `draft`→`submitted`, and the print page rendered the finished invoice correctly. All test-created rows and balances were then reversed back to their exact original values (confirmed via the same ledger deltas) — no test data left in the local DB.
  - Files touched: `company/user-invoice-add.php` (new SS-only branch + invoice-number auto-suggest), `company/femi_menu.php` (reverted back to the single original "Add Invoice" link after the standalone-page attempt was undone — no net change from before this session).

### Found, not yet acted on
- **TP Rajalakshmi Murugan (Sivagangai district, TP id 57) requested deletion of 2 mis-entered draft shop invoices**, reported via her husband Murugan (WhatsApp 8754817910): `Diaper/R/26-27/032` (₹14,837, `user_invoice.id=75524`, to shop `69444FSHP23072645002`) and `Diaper/R/26-27/033` (₹6,357, `user_invoice.id=75526`, to shop `28124FSHP03082641808`), both dated 2026-12-18. **Confirmed via DB query: both still exist, `status='draft'`, `deleted_at IS NULL`** — safe to delete (draft = no stock/wallet impact yet). **Not yet deleted** — awaiting the user's go-ahead to actually delete the header + item rows.

### Not yet done — awaiting user action
- Decide whether/how to extend the `tp_group`-style module-group Combined Report concept to other entities (e.g. a `dm_group` for Sales BDM/DM data) — not requested yet, just flagged as the natural next step if asked.
- Re-ask whether the earlier "module-wise Excel export organization by Territory Partner/SalesBDM/Marketing Staff/Customer" request (2026-12-26, deferred) is superseded by the module-group feature, or still wanted separately.
- Everything from Section 11's "Not yet done" (module-wise export format decision) stays open until the above is resolved.
- Standing: nothing from this session committed or pushed anywhere, per standing rule.

---

## 13. Session 2026-12-28 (continued, separate later session) — TP Target popup, Manage Zones UI, shop-invoice-add fixes, new Stock Keeper login, TP Target export, GBC fixes, nothing committed/pushed

### Fixed/built this session (local only)
- Local MySQL "won't start" — not a code/data issue; the XAMPP Control Panel's launcher was the actual problem. Worked around by starting `mysqld.exe --standalone --console` directly.
- **New: TP "Target Achieved" celebration popup** (`shared/TpTargetAchievement.php`, hook in `territory-partner/dashboard.php`) — fires on the achieved day + the day after, capped 3 loads/day, trigger = `tp_advance_payments` SUM reaching the TP's Firka target (any source, Company or TP). Root-caused and fixed "popup never appears": `dashboard.php` linked SweetAlert2's CSS but never its JS — `Swal.fire()` was a silent no-op (also silently affected the pre-existing GBC level-up celebration). Restyled to a dark/gold premium theme per follow-up ask.
- **`company/manage-zones.php`**: State + District pickers converted from checkbox-lists to select2 search-dropdowns (matches the Retail Sales Report page's UX), keeping the existing assigned-elsewhere zone-badge and cross-state selection retention.
- **`territory-partner/shop-invoice-add.php`** (3 separate bugs, same page's 3-form structure):
  1. Invoice Date silently not saving on Submit — Form B (final submit) had no date field at all; added a hidden field synced from Form A's date picker just before submit.
  2. Invoice Number blank for field-order-originated edits — added auto-suggestion with a TP-wide fallback when the shop has no prior number.
  3. **Real bug**: "Warning! Invoice Number already exists" — `tp_suggest_next_invoice_number()` (`territory-partner/include/InvoiceNumberSuggest.php`) only guaranteed "higher than this shop's own last number," but real uniqueness is TP-wide; a TP running one continuous series across shops could get a number another shop already used. Fixed with a collision-avoidance retry loop inside the shared function (fixes all 3 callers at once).
  4. Invoice Date display next to the Invoice Number box was a static page-load-time echo, never updated live when the date picker above changed — fixed with a small JS sync listener.
- **New major feature: Stock Keeper login** — brand-new standalone login type (`stock-keeper/` folder, own `stock_keeper_users` table + session cookie, modeled on `track/`'s minimal pattern), for an internal godown's own stock, fully isolated from the shared `products`/`stock` tables (zero FKs, confirmed). Company admin creates logins via new `company/stock-keeper-users.php`, gated by a new self-migrating `stock_keeper` admin_log permission. Own tables `stock_keeper_products` (name/unit/min_qty/cached closing_qty) + `stock_keeper_stock_log` (input/used ledger); transactional write path rejects zero/negative qty, bad entry type, and any over-use. Low-stock alert (`closing_qty <= min_qty`) shown as a dashboard card + header badge + sidebar count badge. **Tested 10 full rounds** (random sequences, exact boundary cases, rejection paths, 10x byte-identical page renders, zero-FK isolation check, confirmed no regression to existing TP/Company logins) — all passed.
- **New export: `company/export-tp-target-list-xlsx.php`** (button on `company/manage-territory-partner.php`) — one row per active TP (Name / TP NO / Company Name / District / Firka / Mobile / Target Amount / Firka Count), multiple Firkas per TP combined with `" - "` + summed Target Amount (an earlier version wrongly repeated one row per TP-Firka pair — fixed per feedback). Verified: 222 TP rows, target total ₹1,22,85,000 matches raw DB sum exactly.
- **GBC Chapter 5 widget** (`territory-partner/dashboard.php`): removed a confusing auto-`scrollIntoView()` that fired when opening the "Stage Requirements" card (user-reported — looked like the page was randomly jumping, worsened by the separate fixed-position crown-fly animation overlapping it). A follow-up ask to swap the Royal Icon badge art for a user-supplied crown GIF was tried then explicitly reverted (GIF deleted, original `gbc-royal-icon.webp` kept) — net no change there.

### Not yet done — awaiting user action
- Nothing new deferred from this session — every reported issue was fixed and verified before the session ended.
- Standing: nothing from this session committed or pushed anywhere, per standing rule.

---

## 14. Session 2026-12-29 — Superstockist invoice reworked to OT-style draft/confirm split, nothing committed/pushed

### Context
`company/user-invoice-add.php`'s Superstockist branch (built 2026-12-28) originally matched TP-invoice-style "add items + finalize together on one page." User clarified this didn't match what they actually meant by their earlier "OT channel" reference ("ot channel ku epadi draft la pottu athukku parm auto transfer la pogi transfer pannuvom la athu na pesittu iruka" — draft now, confirm/transfer later) — i.e. OT Channel's own real mechanism: save as draft with zero stock impact, then separately click Confirm from the list page to finalize. Investigated `company/ot-sale-add.php`/`ot-sale-action.php`/`ot-sale-confirm-action.php` to confirm the real pattern, presented the difference via AskUserQuestion; user chose "Switch to OT-style (draft now, confirm later)."

### Fixed/built this session (local only)
- **`company/user-invoice-add.php`** (SS branch): "Create Invoice" button renamed to "Save as Draft"; its click handler now only runs the `addItem()` loop against the unmodified `user-invoice-action.php` (zero stock/balance impact) and stops — the old auto-`submitInvoice()` call was removed entirely. On success it redirects back into edit mode with a `drafted=1` banner pointing the user to Manage Invoice to Confirm. Hint text/banners updated to describe the new 2-step flow.
- **`company/user-manage-invoice.php`**: added a "Confirm" button inside the existing `super_stockiest`-only block, shown exactly where the list currently shows an "Incomplete" badge (`sub_total<=0`) for a `status='draft'` row — since the header's own `sub_total`/`total` are never populated by `user-invoice-action.php` until submit, the real subtotal is computed per-row at render time via `SELECT SUM(subtotal) FROM user_invoice_items WHERE inv_id=?` and embedded in a data attribute. Clicking it POSTs that computed SubTotal + the header's `courier_charges` straight to the same unmodified `user-invoice-submit.php` (the real finalize: advance-balance deduction, stock deduction, status→`submitted`, receipt creation) and redirects to the print page on success.
- **Explicit design decision, asked via AskUserQuestion (in Tanglish) and confirmed by the user**: `user-invoice-submit.php` currently *deletes the entire draft invoice* (items + header) if the advance-balance check fails at Confirm time — this was flagged as a risk (a days-old draft vanishing entirely on a failed Confirm, instead of staying retryable), but the **user explicitly chose to keep this existing delete-on-fail behavior unchanged**, matching the original single-page flow exactly. No code changed for this part.
- **Verified end-to-end via CLI session-simulation** (company admin `9585711510`, SS `87776FSPST240724102054`, product id 17 at warehouse 1, test invoice `SSTESTINV0001`):
  - Draft save: item added successfully; header confirmed `status='draft'`, `sub_total=0`, `total=0` (unchanged from creation); stock unchanged (881 before/after); advance balance unchanged.
  - List page render: Confirm button rendered with the correct computed `data-subtotal="190.00"` (5 × ₹38) and `data-courier="0.00"`.
  - Confirm click (simulated POST to `user-invoice-submit.php`): stock correctly deducted 881→876 (−5); advance balance correctly deducted via FIFO on one specific `advance_payments` row (balance 1043→853, logged in `advance_payment_adjustments`); `status`→`submitted`; header totals updated to the real 190; receipt row created; redirect to print page returned.
  - All test data (stock, advance balance, adjustment log row, receipt, items, header) then fully reversed back to exact original values, confirmed via a final re-query.
  - `php -l` clean on both touched files.

### Fixed same session, follow-up — N+1 queries in `user-manage-invoice.php`'s list loop
User flagged (after the draft/confirm rework above) that the new Confirm-button subtotal lookup ran one query per draft row inside the list loop. Fixed: batched into a single pre-loop query. User then asked to review every query in that loop for the same pattern, not just the new one — found 3 more pre-existing per-row queries (customer name/mobile lookup, return-item count, receipt-sum for the paid/partial/unpaid badge). Restructured the loop: buffered the page's rows via `mysqli_fetch_all()`, ran all 4 lookups as single `IN (...)` + `GROUP BY` queries before the loop, replaced each per-row query with an array lookup inside a `foreach` (was `while(mysqli_fetch_array(...))`). Verified for 3 different user types (`super_stockiest`/`stockiest`/`distributor`) via CLI render, and cross-checked every batched value (customer name/mobile, receipt sum, return count) against direct DB queries for a real invoice — exact matches. `php -l` clean. Scoped entirely to `company/user-manage-invoice.php` — no other files touched.

### Not yet done — awaiting user action
- TP Rajalakshmi Murugan's 2 draft-invoice deletion request (Section 12) is still open, unresolved, awaiting go-ahead.
- Standing: nothing from this session committed or pushed anywhere, per standing rule.

## 15. Session 2026-12-29 (later, separate session) — 6 more fixes found+fixed and pushed to `origin/jd`, 1 bug found+diagnosed-only

### Pushed to `origin/jd` (commit `8f342236`), per explicit user instruction this session
Isolated via a throwaway `git worktree add` against `jd` (so `roles-wip-local`'s own huge uncommitted working tree was never touched, stashed, or checked out) — see the `git worktree` method documented in `CLAUDE.md`'s standing rules.

1. **`company/return-action.php`** — a stock return now credits the **original invoice's own `warehouse_id`** (looked up via `user_invoice`), not a hardcoded "FEMI NAYAN LLP G1" destination (an earlier, explicitly-rejected design).
2. **`company/internal_transfer_auto.php`** — fixed 2 JS bugs: the Super Stockist tab's Napkin/Diaper/All counter badges were stuck at 0 (`ovUpdateTypeCounts()` had no `ovSsPane` branch); the "Apply" button's recompute silently dropped SS demand entirely (`applyOrdersOverview()`'s `accumulate()`/`capQtyBySource()`/`updateRequiredDisplay()` calls never included an `ss` parameter, even though the DOM/backend already supported one).
3. **`company/user-invoice-add.php`** — SS branch's `<head>` was missing the `Material Icons Two Tone` Google Font family, so sidebar icons rendered as literal text ("dashboard", "handshake") instead of icons.
4. **`company/include/AutoTransferDemand.php`** — added a **90-day age cutoff, Superstockist demand queries only** (`AUTO_TRANSFER_SS_DRAFT_MAX_AGE_DAYS = 90`, in all 5 SS-demand queries in the file; TP/CP/Shop/OT queries untouched, per explicit user scope choice via AskUserQuestion). Root cause: 338 of 339 "draft" SS invoices feeding Auto Transfer demand were 180+ days old (oldest 504 days, from 2025-08-12) — abandoned invoices nobody ever confirmed or deleted, inflating phantom demand by ~5.97L units.
5. **`territory-partner/delinvoice.php`** — deleting an empty draft shop invoice now also clears `tp_orders.invoiced_inv_id`/`invoiced_at` for any order that had been converted to it, so a DM/field order doesn't permanently point at a now-deleted invoice ("Continue Invoice" opening blank, Invoice Date showing `01/Jan/1970`). **Data cleanup also run on local DB** (one-time `UPDATE ... LEFT JOIN ... WHERE ui.inv_id IS NULL`): 358 pre-existing dangling `tp_orders` rows (119 distinct invoice ids) cleared, confirmed 0 remaining. **The same SQL still needs to be run once on the live/production DB** (separate, destructive step — confirm before running):
   ```sql
   UPDATE tp_orders o
   LEFT JOIN user_invoice ui ON ui.inv_id = o.invoiced_inv_id
   SET o.invoiced_inv_id = NULL, o.invoiced_at = NULL
   WHERE o.invoiced_inv_id IS NOT NULL AND o.invoiced_inv_id <> ''
     AND ui.inv_id IS NULL;
   ```
6. **`company/include/DatewiseStockReport.php`** — the Sales/Input/Return Qty transaction-history popup (`overall-stock.php`) now resolves `stock_ledger.ref_id` to the invoice's human-readable `inv_number` for `ref_type='user_invoice'` rows (via a correlated subquery, to avoid ambiguous-column errors against the existing unqualified `$godownCond`/`$warehouseCond`/`$dateCond` fragments), instead of showing the raw internal `inv_id` hash.

Also found and cleaned up (data-only, local DB, not a code change): 3 leftover test invoices (`SSTESTINV0001`, `SSBULK0001`, `SSBULK0002`) from this session's own earlier CLI testing had left an un-reversed +11 unit phantom stock credit on a real Superstockist account (`87776FSPST240724102054`, product 17) — reversed. A 4th dangling test `receipt` row (`TESTSSFLOW20261228`) with no backing invoice/items/ledger anywhere was also found and deleted. A broader scan confirmed no other `%TEST%`-named rows remain anywhere. (Separately flagged, not fixed, unrelated to this session: 45 pre-existing `stock` rows DB-wide with negative `closing_qty`, mostly old — offered as a possible future task.)

All 6 files `php -l` clean; each fix verified via CLI session-simulation or direct DB cross-check before being pushed.

### Found, not fixed — user to decide/implement (per standing "user writes own code" rule)
**DM order → shop invoice conversion always stamps today's date, and the edit-mode date picker can't correct it for any order older than 2 days.** `territory-partner/order-to-invoice-action.php` (line ~192) sets `$inv_date = date('Y-m-d')` unconditionally when a DM/field order is converted to a shop invoice — never the order's own date. Trying to fix the date afterward via "Continue Invoice" → `territory-partner/shop-invoice-add.php`'s edit-mode date picker is blocked by its hardcoded minimum date, `today − 2 days` (`territory-partner/include/InvoiceDateWindow.php`'s `TP_INVOICE_BACKDATE_DAYS = 2`, narrowed from 4 on 2026-12-10 for anti-backdating reasons) — so for any order more than 2 days old, the real date can never be selected and the invoice stays stuck on the conversion date. Two fix options given to the user: (a) use the order's own `order_date` at creation time instead of `date('Y-m-d')`, or (b) widen/special-case the edit-mode window for this specific path. Not implemented.

### Standing
Nothing from this session's 6-fix batch was committed anywhere beyond the explicit push described above; the DM-order-date issue has no code change at all yet.

## 16. Session 2026-12-29 (separate session, same day) — 17Track shipment-tracking feature built and pushed to `origin/jd` in 3 commits

### Context
Started as a request to verify the Track login's existing "Update Tracking" edit flow, which snowballed into a full courier-tracking feature once a real AWB number was tested live against 17Track.

### Built this session
- **`shared/Track17Service.php`** (new) — 17Track Track API v2.2 integration: register + poll a tracking number, carrier search support, and a carrier-required `param` field (e.g. postal code) some carriers reject registration without. A real `bind_param` type-string length bug was found+fixed in `track/include/InvoiceTracking.php`'s INSERT (7 chars for 8 params → `ArgumentCountError`).
- Amazon/Flipkart-style status pill + vertical dot-timeline UI on both the TP's "Track Your Order" modal (`territory-partner/manage-purchase-orders.php`) and the Track login's own modal (`track/include/tracking-modal.php`) — current step always green-dotted; timeline order corrected same-day to oldest-first top-to-bottom (real shipment-journey reading order) per user feedback on the display.
- **`track/updated-tracking.php`** — split into 3 tabs (Pending Entry / In Progress / Delivered), backed by a locally cached status (`tp_invoice_tracking.last_status` etc.) rather than live-polling 17Track on every page load, to avoid burning API quota.
- **`track/track17-webhook.php`** (new) — a public, signature-verified endpoint so 17Track can push a "Delivered" update automatically instead of requiring a manual re-check click (user's explicit choice, via AskUserQuestion, over polling or a manual button). Re-fetches the authoritative status via the same tested `checkTracking()` path rather than trusting the webhook's own raw status code.

### Verification
CLI session-simulation (byte-identical renders, bucket counts cross-checked against raw SQL) plus real CDP browser screenshots confirming tab-switching, the Pending tab's modal pre-fill, and the corrected oldest-first timeline order against the real live invoice `TP/26-27/2281`. Webhook tested with a real signed payload (accepted, correctly refreshed from 17Track) and a forged one (correctly rejected, logged). `php -l` clean on every touched/new file.

### Pushed to `origin/jd`, per explicit user instruction this session
Isolated via the same throwaway `git worktree add` method as Section 15 (so `roles-wip-local`'s own working tree was never touched) — 3 separate commits:
- `f8d6d971` — the full tracking feature (15 files).
- `f774eabe` — the webhook endpoint.
- `a1dcc63e` — the timeline oldest-first-order fix.

### Not yet done — needs the user's own action outside this codebase
- **Live `.env`**: add one new line, `TRACK17_API_KEY=` (copy the value from the local `.env` — never printed in chat since it's a live credential).
- **17Track webhook registration**: log into admin.17track.net → Settings → Webhook and set the callback URL to the live site's `track/track17-webhook.php` — without this, no automatic Delivered updates ever arrive (can't be done from here; 17Track can't reach localhost to test it first).
- **DB**: no manual step — `tp_invoice_tracking` and all its new columns self-migrate on first live page load.

### Standing
Nothing from this session was committed anywhere beyond the 3 explicit pushes described above.

## 17. Session 2026-12-30 — Diaper GST export, emergency Excel export (built then deleted), sidebar restructure x2, Customer Care, icon-spacing fix, roles-wip-local/jd divergence check

### Pushed to `origin/jd`, per explicit user instruction this session (each via the `git worktree` isolation method, `roles-wip-local`'s working tree never touched)
- **`eea3413f`** — Diaper GST breakdown columns (Taxable Value Excl. GST / CGST 2.5% / SGST 2.5%) added to `company/export_report_xlsx.php`'s B2B Sales Report Excel export. Verified: 5 spot-checked invoices' Excl+CGST+SGST sum back exactly to the invoice's own Sub Amount; GRAND TOTAL row correctly populated. `php -l` clean.
- **`29dbc7eb`** — sidebar icon-spacing CSS fix in `femi9/assets/css/custom.css`: nested sub-menu icons (e.g. "Manage Portal Roles", 2 levels deep) had no `margin-right` because `main.css`'s spacing rule only matches top-level direct-child selectors. Added a depth-independent rule mirroring an existing fix for the `.has-sub-menu` arrow icon. Verified: 57 icons across the sidebar, all covered regardless of nesting depth.

### Built, verified, then explicitly deleted per user request (not pushed, not kept)
**`company/export-tp-monthly-target-summary-xlsx.php`** — an "emergency" one-off Excel export (user wanted something live immediately rather than waiting for the Custom Report feature itself to go live): one row per active TP (Target/Advance Paid/Billed/Pending Billing/Balance for a date range). Verified against raw DB sums (226 TPs, Paid ₹92,28,019 / Billed ₹80,50,881 for 2026-12-01 to 2026-12-30); a genuine 2-TPs-sharing-one-name case ("R.Anitha") correctly produced 2 rows, not a bug. Follow-up fix: over-billed rows (Billed > Paid) now show the positive magnitude highlighted orange instead of a negative number, per explicit user choice. User uploaded this to the live server themselves via cPanel File Manager. Once the same logic was added as a `monthly_summary` module inside `company/include/CustomReportDefinitions.php`'s `tp_group` (for the long-term Custom Report feature), the user asked to delete the standalone file — done locally; **the user's own live-uploaded copy was left for them to remove from cPanel themselves.**

### `femi_menu.php` sidebar restructured twice, local-only (`roles-wip-local`)
1. First reverted the existing grouped-into-8-categories structure back to flat (via a forked agent, href-diff confirmed 224/224 links preserved, `php -l` clean) — the pre-revert grouped version was backed up to the session scratchpad per the user's own "keep this code, maybe needed later" instruction.
2. User then asked to restore the grouped version instead — restored from that same backup file.
3. User then shared 2 photos of a handwritten notebook sketch showing a specific nested-grouping style for "Channel Partner" and "Location", and asked for the same style applied to the rest of the sidebar (confirmed via AskUserQuestion that the agent should design the remaining groups itself, not wait for more sketch photos). Replaced the "Network & Partners" wrapper group with separate top-level groups: **Location** (Partner Location/Location Layers/Remapping sub-group), **Channel Partner** (with Wallet + Orders sub-groups, per the sketch), **CRM Dashboard**, **Territory Partner** (with Stock/Orders & Invoices/Payments/Rewards & Bonus/Reports sub-groups, agent-designed to match the same style), **Stock Transfers**, **Trade Partners (Legacy Tiers)**. Verified: 92/92 unique hrefs preserved (diff empty), `<li>`/`<ul>` tags balanced across the whole file (622/622, 111/111), CLI render test confirmed "Network & Partners" is gone and the new groups render.
   - This structural change is **not** extractable to `jd` — it depends on `cpv()`/the Company Roles permission system, which doesn't exist there.

### "Track Your Order" modal — Customer Care added (local-only, `roles-wip-local`)
`territory-partner/manage-purchase-orders.php`'s tracking modal now shows a Customer Care block (Deepan 9790824241, Rajesh 9843147440, clickable `tel:` links) at the bottom of every tracking result. `php -l` clean. Not extractable to `jd` yet (that branch's version of this page predates the 17Track feature entirely).

### `roles-wip-local` vs `jd` divergence investigated; user asked to merge everything + delete the branch, declined
User asked to check whether `roles-wip-local`'s code was already in `jd`, then asked to push everything (132 files) to `jd` and delete `roles-wip-local`. Investigation found the two branches have genuinely diverged (not a strict superset either way) — `jd` has its own earlier, differently-shaped Portal Roles merge (`177ea96c`) plus later features (17Track, dashboard fixes) never merged back into `roles-wip-local`'s own commit history. User was warned via AskUserQuestion about the risk of deploying 132 files of mixed finished/half-built work at once, and explicitly declined. **Branch and its full working tree left untouched.**

### Live DB cleanup still pending (from Section 15, re-confirmed this session, not yet run on live)
The 119-dangling-invoice `tp_orders` UPDATE (exact SQL in Section 15 above / `CLAUDE_ARCHIVE.md`) — already run on local (confirmed 0 remaining), still needs to be run once on the live/production DB (destructive, take a `tp_orders` backup first). Its blast radius was re-verified thoroughly on request this session: touches only `tp_orders` (no FK/triggers), matches both DM-bridged and TP-self-placed orders (no source filter in the SQL), and only corrects rows that already point at a deleted invoice (so the 35 files reading this column are already seeing broken data for them, not freshly broken by this fix).

### Not yet done — awaiting user action
- Live DB cleanup SQL (above) — awaiting user to run it on production.
- 17Track webhook registration at admin.17track.net, and the live `.env`'s `TRACK17_API_KEY=` line (both from Section 16, still outstanding).
- Neksomo pool-stock bug and the DM-order-conversion date bug (both long-standing, user prefers to fix themselves).

### Standing
Nothing from `roles-wip-local`'s own working tree was committed or pushed this session beyond the 2 explicit, surgically-isolated `jd` pushes described above.

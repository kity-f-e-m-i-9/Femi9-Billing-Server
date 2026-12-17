# `jd` Branch — Work Log (Page-wise / Logic-wise)

Compiled from `CLAUDE_ARCHIVE.md` (full session history) + `git log jd`. Scope: everything built/fixed on the **`jd`** branch (production branch). Company Roles / Portal Roles work lives on `roles-wip-local` and is **excluded** here — see `PENDING_WORK.md` for that.

Most of this is already committed+pushed to `origin/jd` (see commit hashes where noted). Anything marked **uncommitted** is still sitting as working-tree edits — do not commit/push without a fresh explicit instruction.

---

## INDEX — Major features built from scratch on `jd`

1. **GBC Chapter 5 program** (TP gamified purchase-tier program) — Stage Requirements ladder, roadmap unlock animations, Zone Champions (company), Zone Leaderboard (TP), Qualifier report, Cash Back rates, return/credit-note netting. Spans `territory-partner/dashboard.php`, `territory-partner/gbc-chapter5.php`, `territory-partner/my-zone-leaderboard.php`, `company/gbc-qualifier.php`, `company/gbc-zone-champions.php`, `shared/GbcQualifier.php`.
2. **DM Get Order → Invoice conversion flow** (replaced old Convert/Not-Convert) — shop dedupe-matching, new-shop review, invoicing. `territory-partner/order-confirm-shop.php`, `order-to-invoice-action.php`, `get-tp-shop-search.php`, `marketing/include/OrderTpBridge.php`, `marketing/manage_order_product.php`, `territory-partner/manage-orders.php`.
3. **CP Invoice Amount concept** — a third invoice universe (CP/Company-fulfilled Get Orders) alongside Get-Order-Achieved and TP-Invoice-Amount, to stop double-counting. `marketing/dashboard.php`, `company/include/TeamTargetRollup.php`.
4. **Daily Work Start / Daily Assign District TPs** — ASM/DM Firka-assignment workflow with a Company/ASM-accept gate, repeatedly hit by its own self-inflicted deadlock bug. `marketing/daily-work-start.php`, `daily-work-start-action.php`, `manage-daily-assign-district-tps.php` (+6 AJAX endpoints), `shared/TpWorkStart.php`, `company/work-start-requests.php`, `company/daily-assign-report.php`.
5. **TP Advance Paid vs Billed vs Balance reporting family** — `company/export-tp-paid-vs-billed-by-zone.php`, `tp-paid-vs-billed-by-zone.php` (screen page), `export-tp-advance-balance-points-xlsx.php`, `export-tp-cumulative-target-xlsx.php`, `export-stockist-tp-june-target-xlsx.php`, `export-zone-district-met-report-xlsx.php`.
6. **SalesBDM / DM month-end KPI feedback system made reachable** — `salesbdm/salesbdm-kpi.php`, `company/salesbdm-kpi-report.php`, `marketing/kpi.php`.
7. **Auto Transfer / Shop Invoice stock-release redesign** — DM Get Order Shop Invoices gated through Auto Transfer instead of immediate deduction; later split into its own standalone release action. `company/include/AutoTransferDemand.php`, `company/internal_transfer_auto.php`, `company/release-shop-invoice-stock-action.php`, `company/ms_prorders.php`.
8. **Track portal "Auto Later Pay" courier-collection flow** — `company/tp-today-orders.php`, `company/add-tp-invoice.php`, `track/dashboard.php`, `track/save-courier-note-ajax.php`.
9. **Reports built this period**: TP Shop-wise Invoice Report, TP Target Achievers Report, TP Multi-District Invoice Mismatch, District-wise TP Reward Points/Stock reports, Product-TP Sales report, My Team Get-Order breakdown enhancements.

---

## `marketing/dashboard.php` (DM/ASM/SM dashboard — the single most-iterated file on `jd`)

Chronological fixes/features, oldest→newest:

- **Division-scoped DM bug (1st spot)** — `$teamTpIds` used name-matching (`getMsDistrictTpIds()`) which returns nothing for a Division-depth-scoped DM; switched to node-id-based `$allTpIds`.
- **Weekly Target showed 6 weeks some months** — `$calendarWeeks` used Monday-start (`format('N')`) instead of the real Sunday-start calendar (`format('w')`).
- **"Namakkal invoice counted toward Erode DM"** (3-round root-cause):
  1. `shop.district_id` stale after Firka reassignment (133/195 TPs affected) → added `user_invoice.invoice_district_id`, frozen at invoice-creation time; attribution queries use `COALESCE(ui.invoice_district_id, s.district_id)`.
  2. Real bug was actually **client-side JS** (`updateStatCards()`) recomputing the stat card from unfiltered `r.total`/stale `r.tp_district` instead of `r.napkin_total`/`r.inv_district` — invisible to CLI-only testing.
  3. `'all'` district-filter view pulled in districts outside the DM's own scope — fixed with a `myDistrictNamesLower` allow-list.
- **"Your TPs' Invoice Amount" overcounted** — summed every shop invoice under a DM's scope with no per-invoice district/category filter, double-counting a TP whose Firkas span two DMs. Fixed via new `getTpInvoiceAmountForDistricts()`/`getTpInvoiceAmountByDateForDistricts()` (`marketing/include/TpInvoiceAmount.php`, new file) + `districtIdsFromScopeNodeIds()` (`marketing/include/AssignedLocations.php`), applied at all 5 call sites (per-DM table, no-DM-district rows, weekly breakdown, zone rollup, top cards).
  - **Perf regression found+fixed in the same pass**: `shop.temp_id` had no index at all — ~3s/call at SM scope. Added self-migrating `idx_shop_temp_id`/`idx_shop_district_id` + `STRAIGHT_JOIN` → ~15-20ms/call.
  - **Known gap, unresolved**: 866 shop rows have no `district_id` at all (pre-`created_at` era); 850 have an unambiguous single-TP district and could be safely backfilled — **user never confirmed, not done**.
- **Division-scoped DM bug (2nd spot)**, found for Prakashraj S (Chengalpattu/Madurantakam Division): same name-vs-node-id mismatch, this time in the Napkin/Diaper Invoice Amount cards (both PHP and the JS recompute) — fixed with `$realDistrictNames` derived from `districtIdsFromScopeNodeIds()`.
- **Target/Balance correction**: Napkin Target un-halved (full district target); Diaper Target stays 50%. "Balance Target Amount" = `Target − TP Invoice Amount` only, no Get-Order component.
- **"Target Completed Date" bug** — walked Get-Order-only achieved, disagreeing with the Balance card's TP-Invoice-based signal (could show Balance=₹0 while this card still said "Not yet" forever). Fixed to use the same TP Invoice Amount daily map. Also changed to show the day **after** the raw crossing day (Balance never opens at ₹0 until the next day).
- **"Shop Category Split" modal** rewritten dual-sourced (TP-added + DM-added, deduped) instead of DM-added only.
- **"Achieve Total" double-counted TP-fulfilled Get Orders** — a DM Get Order a TP fulfils becomes a real `user_invoice` row already counted under TP Invoice Amount; adding "Achieved" on top double-counted it. Fixed: **Achieve Total = TP Invoice Amount + CP Invoice Amount only**, everywhere (per-DM table, zone rollup, weekly modals, top cards) — "Achieved" stays its own informational column, never folded in.
- **CP Invoice Amount** (new concept) — CP/Company-fulfilled Get Orders (`user_invoice.source_ms_order_id`, napkin-only) never overlap TP Invoice Amount, safe to **add** into Balance/Achieve Total. New card/column everywhere TP Invoice Amount shows; netted into Napkin Balance (`Target − TP Invoice − CP Invoice`), including the client JS recompute.
- **CP Return / CP Removed** — informational-only columns next to CP Invoice Amount, same pattern as the pre-existing TP Return/Removed.
- **TP Removed column** added to the per-DM team table (parity with the existing TP Return column).
- **Product Type filter + per-invoice Napkin/Diaper split + line-item hover tooltip** on the Shop Invoices table — Product column (Napkin/Diaper/Mixed), filter dropdown that re-scopes Invoice Amount/Total/Grand Total to one category, hover tooltip listing every product+qty per invoice.
- **"Your TPs' Invoice Amount" card gained a per-TP hover breakdown** (grouped by `tp_code`, same scope as the main figure).
- **Shop Invoices table's "Total" column Napkin/Diaper split made visible inline** (2026-12-15/16, `roles-wip-local` sitting but logically continues this file's history) — `Napkin: ₹X + Diaper: ₹Y` line under every row's Total via new JS `tpSplitTotalsByCode()`.
- **Return/Removed Amount robustness fix**: originally scoped by currently-existing invoice ids, so a since-deleted invoice's whole history vanished. Fixed with TP-id-keyed (not invoice-id-keyed) lookups, `getShopInvoiceReturnAmountByUser()`/`getShopInvoiceRemovedAmountByUser()`. Also surfaced these as always-visible top stat cards for solo DMs (previously team-view-only).
- **N+1 query on `partner_location_nodes`** fixed (performance pass, commit `94a1c5f9`).
- **Inactive marketing staff still shown under an ASM's own "My District Managers" chip list / Target vs Achieved table** — found 2026-12-16/17, **not yet fixed**: the staff-roster query (`$_staffRows`, ~line 229-234) filters only `ms.deleted_at IS NULL`, missing `ms.account_status = 'active'`. One-line fix identified, left for the user to apply.

## `marketing/include/TpInvoiceAmount.php` (new file this period)

- Core district/category-scoped TP-invoice-amount functions (see dashboard.php above).
- **Single-district-TP fallback broadened**: originally only rescued a totally-NULL per-invoice district; flipped to `COALESCE($fallback, rd.id)` so it takes **priority** over a stale-but-real per-invoice district whenever the TP has exactly one assigned district (a single-district TP's form never offers ambiguity).
- `getSingleDistrictTpMap()` off-by-one fixed (253→252: a deleted zero-shop TP was being counted).

## `company/include/TeamTargetRollup.php`

- `getTargetCompletedDate()` +1-day rule (see dashboard.php).
- `getRawCpCompanyAchievedDailyByMsId()` (new) — day-by-day CP/Company achieved for the weekly-modal breakdown.
- `getCpCompanyGetOrderInvoiceIdsByMsId()` (new) — CP/Company half of the existing Get-Order-invoice-id resolver, used for CP Return/Removed.

## `marketing/include/KpiDataPrep.php` + `marketing/kpi.php`

- **KPI #1/#2/#3 "Achieved" was Get-Order-only** — replaced (not added) with napkin-only TP Invoice Amount per leaf id before the subtree rollup. Dashboard's own "Achieved" card deliberately left untouched/separate.
- **"Plan" shrank on a shorter date range** — fixed to always use the fixed full-month target, not the date-range-prorated one (KPI-specific override only; `TeamTargetRollup.php`'s shared function untouched).
- **KPI #2 ranking denominator** (`$companyMaxOverachPct`) still used old Get-Order-only figures for every *other* company DM — fixed to the same TP-Invoice-based method.
- **KPI #4 "Early Month Target Achievement"** rewritten to exact scoring table (30th=0 … ≤25th=5, out of 5) using the raw-crossing-date+1 rule.
- **KPI #6/#7 "New Shop/Category Onboarding"** counted only DM-added (`ms_shop`) rows, missing TP-onboarded shops entirely — new `kpiTotalNewShopsCountByMsId()` replicates the dashboard's own dedup'd TP+DM logic.
- **Promotional Activities (5%) removed** from the scorecard entirely (never actually included in the score formula — only the stale "/65" label was wrong); denominator now "/60" everywhere (table, cards, Excel export).
- **Eligibility proration bug**: `$newShopEligibility`/`$newCategoryEligibility` are flat monthly minimums (50/20), were wrongly shrunk for short date ranges — fixed to always use the flat constants.

## `marketing/export-shop-invoices-xlsx.php`

- Used the full invoice total for Mixed/Diaper invoices instead of the Napkin-only split the on-screen table uses (separate implementation, no shared code) — added `napkin_total`/`diaper_total`, split one "Invoice Amount" column into Product/Napkin Amount/Diaper Amount/Invoice Amount (Total), added `?product=` filter mirroring the on-screen dropdown.
- Known pre-existing small discrepancy vs the dashboard card: this export scopes TPs by district **name** (`getMsDistrictTpIds()`), dashboard uses node-id (`getMsNodeTpIds()`) — not fixed, flagged only.

## `territory-partner/shop-invoice-add.php` / `get-shop-list-by-district.php` / `shop-invoice-action.php` / `include/TpDistrictScope.php`

- Added mandatory **District** picker before Shop Name (`getTpAssignedDistricts()`), cascading to shops via `get-shop-list-by-district.php`.
- **`shop.district_id` stale for 133/195 active TPs** — the endpoint no longer hides any shop; returns `{matched, other}` split by whether `district_id` equals the clicked district, nothing hidden, district only controls sort order.
- Added required **Product Type** (Napkin/Diaper) picker, filters Product client-side.
- `shop-invoice-action.php` hardened: server-side re-validates submitted `shop_district_id` against `getTpAssignedDistricts()`, stores into `invoice_district_id`.
- **Select2 stale-search-index bug**: appending new `<optgroup>`s into a select2-initialized `<select>` left some real shops unsearchable (confirmed case: "Apple Metro Super Market") — fixed with explicit `select2('destroy')` + reinit after rebuilding optgroups, both the new-invoice and resume-draft forms.
- TP invoice backdate window narrowed 5→3 days (`TP_INVOICE_BACKDATE_DAYS` 4→2); the flatpickr JS in 4 places had the day-count **hardcoded separately**, needed its own fix beyond the PHP constant.
- Dropdown-arrow CSS fix (native arrow floated wrong on narrow columns) for District/Shop Name/Product Type.

## `territory-partner/order-confirm-shop.php` (new, "DM Get Order → Invoice" shop-matching screen)

Redesigned 3 times same day from live feedback:
1. Name+mobile-exact match too strict (missed a shop under a stale mobile) → switched to **name-only** match (case/whitespace-insensitive, `ocsNameKey()`).
2. 2+ same-name matches (different branch) → added a "Choose Shop" dropdown.
3. The order's own `shop_id` could already BE a real confirmed shop (excluded from its own name-match query) → check `$orderShopIsReal` first, before running any name-match.
- "Search your own shop" box made always-visible + auto-searching on load (was click-to-reveal).
- 0-match button relabeled "+ Add this shop to my login".
- `shop-edit-action.php`'s order-continuation now redirects back here instead of straight to invoicing.
- Standard sidebar/header chrome added (was a bare standalone card).
- Known low-priority side-effect, not fixed: picking a different match orphans the order's original bridged placeholder shop row (invisible, `pending_review=0` filters it out everywhere, just DB clutter).
- **Dependency gap found**: this page alone (without `shared/ShopPendingReview.php`, a new shared file) throws HTTP 500 on live if uploaded in isolation — full dependency set documented for the user.

## `marketing/include/OrderTpBridge.php`

- **Mobile-only duplicate match bug**: reused an existing shop on mobile-number match alone (`LIMIT 1`), silently misattributing a new order to an unrelated shop sharing that mobile — fixed to require name+mobile together (`otbDedupeKey()`).
- **district_id resolution used the legacy `district` table** (wrong id-space, e.g. Erode=8 there vs 18 in real `partner_location_nodes`) — fixed to resolve via `partner_location_nodes`. Shops bridged *before* this fix keep the wrong id permanently (~874 rows found later, not yet backfilled — see Known Open Items).
- taluk_id auto-resolution attempted, then **self-reverted** — a name-matched taluk can fall outside a TP's own narrower coverage; too unsafe to auto-fill. Reverted to hardcoded 0 (TP manually picks).

## `territory-partner/include/ShopStateIdResolver.php` (new) / `shop-action.php` / `shop-edit-action.php` / `geo_layers.php` / `shop-edit.php`

- **`shop.state_id` dual-reference-system bug**: should be a `state` table id but was often populated with `partner_location_nodes` ids or garbage — `resolveRealStateId()` added, wired into shop save actions.
- **`geo_layers.php`'s `$depthToField` mapping wrong**: `[2=>state_id,3=>district_id,4=>taluk_id,5=>firka_id]` — Division actually sits at depth 4 (shop has no `division_id` column), so this silently corrupted Division's id into `taluk_id` and dropped the real Firka entirely. Fixed to `[2=>state_id,3=>district_id,5=>taluk_id,6=>firka_id]`.
- `shop-edit.php` dropdown JS hardened to validate a saved geo id against real rendered options, falling back to single-option auto-select.
- One-time live-DB backfills written (`fix-single-district-tp-shop-districts-20261201.sql` — run live; `fix-shop-state-id-20261201.sql` — found to be local-DB-only drift, **not needed live**, confirmed via live sampling after a live-only COLLATE error was fixed by adding explicit `COLLATE utf8mb4_general_ci` to the cast comparison).

## GBC Chapter 5 program (several files)

**`shared/GbcQualifier.php`** (engine):
- `gbcStageRequirements(target)` — full 7-stage ₹ ladder.
- `gbcTpPurchaseByType()` now nets `gbcTpReturnByType()` (TP-initiated debit notes + Company-initiated credit notes, both `user_return_stock`/`status='accept'`) off gross `tp_invoices`, floored at 0 — a return/credit-note reduces GBC eligibility regardless of who raised it.
- `GBC_CASH_BACK_PER_POINT` raised: 2.00-5.00 → **3.00/3.50/4.00/4.50/5.00/5.50**.

**`territory-partner/dashboard.php`** (GBC-specific parts, same file as the dashboard section above but distinct feature):
- New always-visible "Stage Requirements" card (not hover-gated) under the hero card — later pulled out into its own page.
- Roadmap's "Need ₹X more" text made permanently visible (was tap-to-reveal).
- Lock→unlock celebration rebuilt from a one-time flag to a **10%-of-next-level-gap replay window** (`$gbcAnimWindowActive`) — replays on every refresh only while inside that window, not forever.
- Royal Icon unlock animation given its own travel-leg + in-place 360° spin leg before handing off to the shared sparkle sequence; fixed a CSS independent-property/`transform` composition bug that made the crown visibly jump.
- Clicking an achieved OR current roadmap node replays its unlock animation (`gbcFlyBadgeToNode()`, generalized from a current-node-only version).
- New "GBC Chapter 5 — Zone Leaderboard" card — TP's own zone's Napkin/Diaper champion + the TP's own rank if not champion. (Real bug: `bind_param()` can't take a `define()`d constant directly — assign to a local var first.)
- Zone Leaderboard card split into its own sibling card (zone-themed gradient + font colour matched to the 5 real zone logos), simplified to show only the points number (no champion name).
- "pts"→"points" wording; zone rank shows "Xth place".

**`territory-partner/gbc-chapter5.php`** (new, standalone page) — Stage Requirements card pulled out of the Dashboard entirely, after 3 rounds of narrowing (hidden-until-click → own sidebar link → fully standalone page, no hero card/roadmap/leaderboard). Later hit a live HTTP 500 from an orphaned Portal-Roles `require_once` left over from its original build session — fixed by removing it (that system was never meant to be on `jd`).

**`territory-partner/my-zone-leaderboard.php`** — split into two independent cards (Napkin/Femi9 left, Diaper/Lumi9 right, independently paginated); Napkin ranking switched to **% of Target achieved** (not raw points) — Diaper explicitly stays raw points. Target Amount column added then explicitly removed (TP must never see another TP's target) — kept internally for the % math.

**`company/gbc-qualifier.php`** — Category badge hover shows the full stage ladder; Category filter restyled to select2 with per-option colour dots (contrast bug on the "All Categories" selected state fixed).

**`company/gbc-zone-champions.php`** (new) — per-zone Femi9/Lumi9 Sales-Points champion + full ranked table; one-zone-at-a-time nav (fixed-arrows → later replaced with a normal Prev/Next button row after user feedback); per-zone table pagination; "Top Zone" badge (highest combined points); district chips per zone; mobile responsive; Napkin ranking also switched to % of Target (matching the TP-side change) with its own split Napkin/Diaper cards. Points-table cells clickable → invoice-level breakdown modal (`company/get-gbc-zone-champion-invoice-breakdown.php`, new). Real bug: a `(string)` array key gets silently re-cast to `int` by PHP's `foreach`, crashing `htmlspecialchars()` with zero visible output — fixed with explicit `(string)` cast; led to the standing-practice addition of a `register_shutdown_function`/`error_get_last()` catch in every CLI test harness.
- Pagination-row vertical misalignment between the Napkin/Diaper split columns fixed (`align-items:stretch` + `margin-top:auto`), later content-matched so Napkin's own cell also became 2-line like Diaper's.

**`company/tp-paid-vs-billed-by-zone.php`** (new, screen-first report) — DataTable styled to match `gbc-qualifier.php`'s convention, replacing auto-download as the primary entry point; separate Export Excel button still produces the workbook.

## Daily Work Start / Daily Assign District TPs (`marketing/daily-work-start.php`, `daily-work-start-action.php`, `shared/TpWorkStart.php`, `manage-daily-assign-district-tps.php` + 6 AJAX files, `company/work-start-requests.php`)

- `tp_approve` (DM self-accept) removed entirely — "ask ASM/Company" is the only path now; the backend still defensively rejects anything else.
- **Self-inflicted deadlock, hit TWICE in two different flows**: creating an unresolved `tp_daily_assignments` row immediately satisfies `dmHasBlockingWorkStartToday()` for the **creating ASM's own session** (since it's inside their own scope) — the gate then blocks the page's own follow-up AJAX call right after a successful save, making the UI wrongly show "Vacant Area" again. Fixed both times by adding the page + its AJAX endpoints to an exemption list (`marketing/manage-daily-assign-district-tps.php` set, then repeated for the company-side equivalent).
- **ASM's own portal was getting hard-locked by a subordinate DM's pending Firka** — the gate's recursive CTE walks down from a person's own nodes and matched a subordinate's narrower pending assignment underneath. Fixed: any person with subordinates (`manager_id` check) skips the gate entirely; a plain DM with none is still correctly gated.
- Date filter + Waiting/Resolved/Not-Escalated counts + "Requested:"/"Accepted:" IST timestamps added to the display (gate logic itself stays hardcoded to `CURDATE()`).
- Company-side "Daily Assign District TPs" — Delete button added (`delete-daily-assign-entry.php`, hard delete, no `deleted_at` column on this table).

## OT Channel Sales (`company/ot-sale-*.php`, `company/include/DatewiseStockReport.php`)

- **Phantom stock-credit root cause**: deleting a DRAFT OT sale line wrote its undo ledger entry under the line's own row id instead of its real `tempid` (the id the original deduct used), so the undo never netted against its pair — fixed in `ot-sale-delete.php`; `DatewiseStockReport.php` gained `nettedOtDeductUndo()` to net matched pairs. 2 confirmed-phantom live ledger rows deleted (Myntra product 47, product 51 — the latter only on explicit user instruction, not independently provable as phantom). 6 more suspicious entries found, never investigated (offered, no response).
- `ot-sale-item-edit.php` never passed `warehouse_id` to stock functions — always hit the nonexistent NULL-warehouse row, silently rolling back every edit of a warehouse-tracked line. Fixed to resolve/pass `warehouse_id`.
- WhatsApp Sales' Customer Mobile field was being hidden by the wallet-eligibility gate (`ot-sale-add.php`) — added an independent `showMobile` branch for this one category.
- Per-line Amount hover (SGST/CGST split) added to `ot-sale-print.php`, then (the page the user actually meant) `OT-Report-Detail-Page.php`'s existing Gross/Return tooltip, using `ot_sales.gst_amount` (sales side) + a fresh inclusive/exclusive-aware query (return side, no stored GST column there).
- Tooltip clipped at page top for the AMAZON row (5-line-tall tooltip popped upward past the viewport) — flipped to pop downward.
- "?" `cursor:help` icon swept repo-wide → `cursor:pointer` (6 files: `ot-sale-print.php`, `OT-Report-Detail-Page.php`, `shared/TpInvoiceHtml.php`, `marketing/kpi.php`, `company/manage-tp-invoices.php`, `company/tp-today-orders.php`, `super-stockist/tp-today-orders.php`).

## Invoice print pages (seller/GSTIN blanks)

- `company/shop-user-invoice-print.php`, `user-invoice-print.php`, `customer-user-invoice-print.php`, `internal_transfer_print.php` — godown lookup was wrongly filtered through `godown_finance_filter_sql()` (meant for active permission-scoping, not a print of an already-created record) — returned zero rows whenever the viewer's permission scope didn't cover that godown. Fixed by dropping the filter on these read-only print pages.
- `shop-user-invoice-print.php` separately fixed for a **TP-sourced** shop invoice: always looked up `company_godown` by `from_user_id`, which for a TP-origin invoice is a `territory_partners.id` — resolved to blank seller. Fixed to branch on `from_user_type` and resolve from `territory_partners`+`users_profile` when TP-sourced.
- `shared/TpInvoiceHtml.php` — jurisdiction line now follows the Channel Partner's own district when CP-sourced (`SUBJECT TO <district> JURISDICTION`), not a fixed "ERODE"; shared by both `company/tp-invoice-print.php` and `channel-partner/tp-invoice-print.php`.
- `shared/CpInvoiceHtml.php`/`CpInvoiceData.php` — CP invoice-cum-delivery-note restyled to the TP invoice's formal bordered layout (HSN column, Boxes column via the same `dispatchSlipComputeBoxes()` pooling math as the Dispatch Slip, "SUBJECT TO ERODE JURISDICTION" footer) — deliberately still NOT a GST tax invoice (no GST%/CGST/SGST columns), per original spec.
- `company/manage-cp-invoices.php` gained a "Dispatch Slip" action button (previously only reachable from CP Purchase Orders).

## Internal Transfer / Stock correctness (`company/internal_transfer_return_action.php`, `internal_transfer_delete.php`, `company/include/AutoTransferDemand.php`)

- **"Return" could silently succeed without actually moving stock at the destination** — pre-warehouse-tracking transfers (NULL `warehouse_id`) have no matching stock row once a godown's stock later splits into warehouse buckets; `reverseTransferIn()`'s `'no_stock_row'` failure was never checked (only one specific other failure reason was), so the transaction committed anyway with `returned_qty` incremented but physical stock untouched. Fixed: both `reverseTransferOut()` and `reverseTransferIn()` results are now checked for **any** failure in all 3 call sites (`internal_transfer_return_action.php`, `internal_transfer_delete.php`, `AutoTransferDemand.php`'s `undo_auto_transfer()`).
- **Data fix**: 7 broken historical lines (all Healthcare→LLP direction) found via a full system-wide audit, reconciled on both local and live DB with proper `stock_ledger` audit rows (not silent patches).
- Shop Invoice stock-release redesign (DM Get Order invoices must go through Auto Transfer, not immediate deduct-on-Submit) — multiple rounds, see the Major-Features index above; ended at a standalone `release-shop-invoice-stock-action.php` + per-order checkboxes on `ms_prorders.php`.
- `company/ms-order-invoice-add.php` — Company-godown branch never wrote `warehouse_id` (always NULL, guaranteed Submit failure) — replaced a hardcoded-godown guess with a required Warehouse dropdown.
- `company/shop-user-invoice-submit.php` — receipt row was inserted **before** the stock-deduction attempt, so a failed deduction still left a receipt, permanently hiding the invoice from Auto Transfer's demand radar. Fixed: receipt now only inserted after a successful deduction.

## Reward Points (`territory-partner/reward-points.php`, `reward-points-sls.php`)

- TP-side showed MORE points than company-side — missing `rwpoints_enable=1` filter (company's per-invoice points toggle) on both files' Shop Sales Points + Return Deductions queries.
- `reward-points.php`'s Return Deductions join needed an explicit `COLLATE utf8mb4_unicode_ci` (one side `utf8mb4_unicode_ci`, the other `utf8mb4_general_ci`) — without it, Return Deductions silently always showed 0 (separate pre-existing bug, fixed as a side effect).
- UI cleanup: merged "Total Reward Points"/"Sales Points" top cards into one row, removed the legacy "Your Stockist Points" duplicate card from both pages.
- TP "Daily Login Points" UI removed entirely (cards + breakdown modal) after the write-side feature (`invoice-reward-integration.php`) was found deleted by a concurrent/sibling session — read side now always shows 0, so the dead UI was removed rather than the write-side restored (open question, never answered).

## `company/ms_edit.php` / `get-ms-divisions-for-districts.php`

- Division picker stuck permanently locked after removing a conflicting district from an unrelated DM — the "taken" check never excluded the DM's own manager (who naturally holds the parent district). Fixed: endpoint now accepts `manager_id` for exclusion.
- Found via the same investigation (data, not code): 3 ghost `marketing_staff_locations` rows referencing a hard-deleted `ms_id` — SQL handed to user, **not yet confirmed run**.
- Zone/District "Fill from Zone" picker rebuilt from a native `<select multiple>` to the same chip+searchable-checklist UX as the District picker (`get-ms-zone-districts.php` now accepts a comma-separated zone-id list).
- District-reassignment now carries DM hierarchy with it: `msReassignManagersForTerritoryTakeover()` repoints a DM's `manager_id` when their stationed territory is taken over by a new owner.

## SalesBDM / DM KPI feedback (`salesbdm/salesbdm-kpi.php`, `company/salesbdm-kpi-report.php`, `marketing/kpi.php`)

- `salesbdm-kpi.php` was a pre-existing orphaned stub, linked from nowhere — rebuilt with standard chrome + date filter; own-login sees only their average score, Company/bridge view sees the per-TP breakdown with TP Code + "Given On (IST)" timestamp.
- New `company/salesbdm-kpi-report.php` — lists every BDM with ratings/average, "View Breakdown" reusing the existing bridge-token mechanism.
- `company/view-bdm-dashboard.php` gained a `?target=kpi` branch on the bridge-token issuer.
- `marketing/kpi.php`'s own per-TP feedback rows gained the IST submitted-at timestamp.

## Track portal (`track/dashboard.php`, `track/export-locations-xlsx.php`, `company/tp-today-orders.php`, `company/add-tp-invoice.php`)

- Locations modal rebuilt from district-only grouping to a per-TP breakdown (S.No/TP ID/Name/Location/Box Count); matching Excel export added.
- Order Count card fixed to count only POs actually converted to an invoice (`tp_invoice_id` set), not every placed PO.
- New "Auto Later Pay — Courier Amount Pending Collection" section — lists POs flagged `courier_resolution_method='auto_later_pay'` with editable Courier Amount (own AJAX save endpoint). Real bug: section's markup sat outside the page's own closing wrapper divs — present in raw HTML, never visible on the rendered page.
- `tp-today-orders.php`/`add-tp-invoice.php`: Invoice button now branches 3 ways on courier-payment state (accepted → direct; pending_review → blocking modal; none, including TP self-pickup → Pickup/Auto-Later-Pay choice modal), unifying what used to be a separate "Pickup" button.
- Invoice button also separately gated: a PO with a `pending_review` courier payment blocks straight through to the invoice form with a redirect+message; no-courier-payment-at-all passes through unaffected.
- `track/dashboard.php` HTTP 500 on live — investigated, **root cause never found** (a defensive schema guard was added but proven NOT the cause by a live `#1060 Duplicate column` error); needs the real PHP error log, never located.

## New reports built this period (standalone files, mostly Excel exports)

- `company/tp-shop-invoice-report.php` — Date+District+TP+Product-filtered, per-invoice, Shop+Customer combined, Return/Removed in their own tab, per-product quantity matrix.
- `company/tp-multi-district-invoice-report.php` + `include/MultiDistrictTpMismatch.php` — flags the 3 multi-district TPs whose old invoices lack `invoice_district_id`.
- `company/export-tp-district-coverage-xlsx.php`.
- `company/export-tp-cumulative-target-xlsx.php` (2 sheets: joined-within-span / joined-before-span, flat 5-month target vs napkin-only `tp_invoices` purchase — redefined twice from "resale value" to "purchase from Company/CP" per user correction) + `export-stockist-tp-june-target-xlsx.php` (single-month Stockist+TP target vs purchase, split out into its own file per explicit user rejection of a combined workbook).
- `company/export-zone-district-met-report-xlsx.php` — one Excel per Zone, one sheet per District; widened from "Met only" to everyone + a Status column; rows sorted high→low by %; metric switched from stock-movement "Purchase" to actual `tp_advance_payments`/`advance_payments` "Advance Paid" per explicit user correction (both TP and Stockist sides).
- `company/export-tp-advance-balance-points-xlsx.php` — flat TP-wise Paid/Billed/Balance(+Napkin/Diaper split)/GBC Points.
- `company/district-tp-reward-points-report.php`, `district-tp-stock-report.php`, `export-product-tp-sales-xlsx.php`, `product-tp-sales-report.php`, `marketing/my-assigned-tps.php`, `my-assigned-tp-reward-points.php` — all hit the same **Division-scoped-DM name-vs-node-id bug** (fixed via `getMsNodeTpIds()`), plus a pagination self-shrinking bug (`district-tp-stock-report.php`, fixed with a separate `data-search-match` attribute instead of reusing `style.display`), plus missing standard sidebar-JS footer block (recurring bug class across every brand-new page this period).
- `company/export-customer-invoices-walkin-xlsx.php` — Customer Invoice screen exported in the user's own hand-maintained "WALKIN CUSTOMER" Google-Sheet format (date-grouped blocks, dynamic per-product columns, TOTAL row). Hit a PhpSpreadsheet API-removal bug (`setCellValueByColumnAndRow()` doesn't exist on the installed 2.x version) — switched to coordinate-string `setCellValue()`.
- `company/export-diaper-invoices-by-zone-xlsx.php` (made on `roles-wip-local` but logically a `jd`-style report) — Diaper-only invoice value per TP, zone-sheeted + a combined Total sheet.

## Customer Invoice "Save as Draft" (`company/customer-user-invoice-add.php`, `-invoice-submit.php`, `-manage-invoice.php`)

- Same draft/confirm concept as the pre-existing OT Channel Sales draft model. New `invoice.status` ENUM('confirmed','draft'). Save-as-Draft skips the receipt insert and the entire stock-update section; Submit Invoice branch unchanged (now explicitly sets `status='confirmed'`). Status filter + DRAFT badge added to Manage Invoice.

## Misc fixes (smaller, single-file)

- `marketing/edit_order_product.php` — editing a CP-fulfilled DM Get Order silently **wiped the CP assignment** on Update (no "Assign To CP" field existed, re-insert SQL only carried `tp_id` forward). Fixed by porting the CP-dropdown pattern from `add_order.php`.
- `marketing/add_order.php` — rebuilt as a click-to-add SKU cart (was a per-row `<select>` table); enforces single-category-per-order (Napkin xor Diaper).
- `territory-partner/manage-orders.php` — Invoice/Not Convert button alignment fixed (flex column wrapper).
- `company/ms_prorders.php` — "Fulfilled By" column added (shows the invoice's *actual* `fulfilled_by_cp_id`, which can differ from the order's original `assigned_cp_id` pick).
- `channel-partner/dm-order-edit-action.php`/`dm-order-view.php` — CP can now add a brand-new product to an order (not just edit qty), category-validated server-side against the order's existing Napkin/Diaper category.
- `company/cp-district-sales-report.php` — Division-attribution fix for TP advance payments verified end-to-end against the real conversion function (not just raw SQL); sidebar-stuck-open bug fixed (page loaded the wrong jQuery/Bootstrap version pair).
- `shared/CpShopWalletCommission.php` / `channel-partner/wallet-history.php` / `company/cp-wallet-commission-calculator.php` — confirmed the 3% Shop Wallet commission and the 2%/6% monthly CP Commission tool are fully additive, no overwrite risk; added "Shop: <name>" to commission remarks; added a separate read-only review card rather than merging into the existing dry-run/execute tool.
- `company/ms_manage.php` / `toggle-ms-status.php` (new) — Active/Inactive status filter + toggle added for Marketing Staff (column existed, was never exposed in this UI).
- Invoice `TP/26-27/1701` (Akshara Traders) — one-off live data fix: wrongly recorded Company-godown-sourced instead of CP-sourced; full stock trail corrected (reversal + backdated real internal-transfer row + ledger entries), net balance effect zero, only the audit trail changed. Run live by the user, confirmed.
- `company/femi_menu.php` — "DM Shop Invoices" link moved from Marketing Staff submenu into Channel Partner submenu.
- `territory-partner/include/PurchaseOrderBlock.php` — TP Purchase Order creation re-opened (had been closed by an unrelated commit).

## Known open items (not yet fixed / not yet confirmed — needs user decision)

- **850 unambiguous NULL-`district_id` legacy TP shops** — backfill proposed, never confirmed.
- **~874 shop rows with stale `district_id` from before the `OrderTpBridge.php` legacy-table fix** — re-resolve-from-`ms_shop.district_name` fix proposed, never confirmed/run.
- **`company/Retail-Report-Details-TP.php` overcounts multi-district TPs** (scopes by "any Firka in this district" then sums 100% of that TP's invoices everywhere, instead of per-invoice district attribution) — user asked, never answered.
- **`company/salesbdm_delete.php` is a hard delete**, unlike every sibling soft-delete pattern — flagged, not implemented.
- **Ghost `marketing_staff_locations` rows** (ids 1385-1387, Chengalpattu; also id 1481, Kanchipuram) — DELETE SQL handed to user, never confirmed run on live.
- **3+ sets of diagnostic/fix scripts** left on live, asked to be deleted, never confirmed: Chengalpattu check scripts, Thirunindravur fix scripts, invoice-82 fix scripts, Kanchipuram check script.
- **`track/dashboard.php` HTTP 500 on live** — root cause never found (no PHP error log access).
- **District→DM attribution gap for pre-2026-11-21 invoices** on the 2 multi-district TPs still resolving ambiguously (Thilagavathy.D, Chandra.C.P) — needs manual per-invoice review, user has shop list, never responded.
- **TP Daily Login Rewards write-side** — deleted by a sibling session; whether to restore it was never decided.
- **marketing/dashboard.php inactive-staff bug** (see dashboard.php section) — identified 2026-12-17, not yet fixed.

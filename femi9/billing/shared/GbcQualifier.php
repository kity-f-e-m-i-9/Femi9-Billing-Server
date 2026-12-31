<?php
// GBC (Global Business Connect) Chapter 5 scheme — shared logic.
// Extracted (2026-12-03) from company/gbc-qualifier.php so the company-side
// report and the TP's own dashboard widget use the exact same target/
// purchase/category computation — never two copies that could drift.
//
// Scheme (per the GBC Chapter 5 graphic):
//   - Entry qualification (mandatory, BOTH required): Napkin Purchase >=
//     100% of Target, AND Diaper Purchase >= 50% of Target. A TP who misses
//     either is "Not Qualified" — no achievement level at all.
//   - The mandatory minimum itself (100%+50% = 150% of Target combined) IS
//     the "Qualifier" level — it is NOT required again on top before
//     counting toward the next level. Everything purchased ABOVE that
//     150%-of-Target baseline (napkin extra or diaper extra, either counts)
//     pushes the TP into Rising Star/Leader/Legend/Elite/Champion/Royal
//     Icon, using the published % bands (125/150/180/210/250/300) measured
//     from this baseline: levelPct = (combined/target*100) - 50.

require_once __DIR__ . '/TpFirkaAssignmentLog.php';

const GBC_PROGRAM_FROM = '2026-12-01';
const GBC_PROGRAM_TO   = '2027-03-31';

const GBC_VALID_CATEGORIES = [
    'not_qualified', 'qualifier', 'rising_star', 'leader', 'legend', 'elite', 'champion', 'royal_icon',
];

// Order matters here — used both for display and for "did the TP just move
// up a level" comparisons on the TP dashboard.
const GBC_CATEGORY_ORDER = [
    'not_qualified', 'qualifier', 'rising_star', 'leader', 'legend', 'elite', 'champion', 'royal_icon',
];

const GBC_CATEGORY_LABELS = [
    'not_qualified' => 'Not Qualified',
    'qualifier'     => 'Qualifier',
    'rising_star'   => 'Rising Star',
    'leader'        => 'Leader',
    'legend'        => 'Legend',
    'elite'         => 'Elite',
    'champion'      => 'Champion',
    'royal_icon'    => 'Royal Icon',
];

const GBC_CATEGORY_BADGE_CLASS = [
    'not_qualified' => 'badge-not-qualified',
    'qualifier'     => 'badge-qualifier',
    'rising_star'   => 'badge-rising-star',
    'leader'        => 'badge-leader',
    'legend'        => 'badge-legend',
    'elite'         => 'badge-elite',
    'champion'      => 'badge-champion',
    'royal_icon'    => 'badge-royal-icon',
];

// Theme colours matching the GBC Chapter 5 graphic's own banner colours, used
// by the TP dashboard's "your level" hero card + lock/unlock game widget.
// 'icon' = Material Icons fallback (always available); 'image' = the TP's own
// real GBC Chapter 5 badge artwork (2026-12-04 ask — real badge images, not
// just font icons), relative to the project's shared assets/images folder.
// royal_icon's real badge artwork supplied 2026-12-07 (a crown).
const GBC_CATEGORY_THEME = [
    'not_qualified' => ['from' => '#4b5563', 'to' => '#6b7280', 'icon' => 'lock', 'image' => null],
    'qualifier'     => ['from' => '#14532d', 'to' => '#1f8a4c', 'icon' => 'verified', 'image' => 'gbc/gbc-qualifier.png'],
    'rising_star'   => ['from' => '#1e3a8a', 'to' => '#2563eb', 'icon' => 'star', 'image' => 'gbc/gbc-rising-star.webp'],
    'leader'        => ['from' => '#0f766e', 'to' => '#10b981', 'icon' => 'trending_up', 'image' => 'gbc/gbc-leader.webp'],
    'legend'        => ['from' => '#78350f', 'to' => '#b45309', 'icon' => 'emoji_events', 'image' => 'gbc/gbc-legend.webp'],
    'elite'         => ['from' => '#831843', 'to' => '#db2777', 'icon' => 'diamond', 'image' => 'gbc/gbc-elite.webp'],
    'champion'      => ['from' => '#4c1d95', 'to' => '#7c3aed', 'icon' => 'military_tech', 'image' => 'gbc/gbc-champion.webp'],
    'royal_icon'    => ['from' => '#7f1d1d', 'to' => '#b91c1c', 'icon' => 'workspace_premium', 'image' => 'gbc/gbc-royal-icon.webp'],
];

// The published % band each level starts at, measured as levelPct (i.e.
// already offset -50 from raw combinedPct) — see file header. Used both to
// resolve a category and to compute "how much more to reach the next one."
const GBC_LEVEL_PCT_THRESHOLDS = [
    'qualifier'   => 0,
    'rising_star' => 125,
    'leader'      => 150,
    'legend'      => 180,
    'elite'       => 210,
    'champion'    => 250,
    'royal_icon'  => 300,
];

// Cash Back per Point (₹), per the GBC Chapter 5 "Achievement Level
// Recognition" table — Combined Points (PP) = Combined Purchase Value / 100;
// Total Cash Back = Points x this rate. 'not_qualified'/'qualifier' aren't on
// that published table (it starts at Rising Star) — 0, no cash back yet.
const GBC_CASH_BACK_PER_POINT = [
    'not_qualified' => 0,
    'qualifier'     => 0,
    'rising_star'   => 3.00,
    'leader'        => 3.50,
    'legend'        => 4.00,
    'elite'         => 4.50,
    'champion'      => 5.00,
    'royal_icon'    => 5.50,
];

// Combined Points (PP) = Combined Purchase Value / 100, per the published
// table (e.g. Rising Star: ₹2,50,000 -> 2,500 points).
function gbcCombinedPoints(float $combinedPurchase): float {
    return $combinedPurchase / 100;
}

// The ACTUAL purchase value that earns Purchase Points, for a TP's real
// achieved Napkin+Diaper purchase (2026-12-08 correction — "diaper 50%
// mandatory-ah kattina andha value purchase points-ku koodathu, athu
// eligibility-ku mattum" / the Diaper amount used to satisfy the mandatory
// 50%-of-target gate earns NO points at all — only Napkin's full value, plus
// whatever Diaper was purchased ABOVE that mandatory floor, actually counts).
// Worked example confirmed with the user: Napkin ₹2,00,000 + Diaper exactly
// at its ₹1,00,000 mandatory floor (no extra) -> exactly 2,000 points, not
// 3,000 — the floor itself is purely a qualifying gate, never a points
// source. This is distinct from gbcStageRequirements()'s own
// combined_required figures (a HYPOTHETICAL "how much more to reach stage X"
// target, not an actual achieved purchase) — those stay on the raw combined
// formula unchanged; only a TP's real, already-achieved points use this.
function gbcPointsCountedPurchase(float $napkinPurchase, float $diaperPurchase, float $target): float {
    $diaperFloor = $target * 0.5;
    $diaperCounted = max(0.0, $diaperPurchase - $diaperFloor);
    return $napkinPurchase + $diaperCounted;
}

// Same points-counted formula as gbcPointsCountedPurchase() above, shared by
// the TP dashboard's own breakdown tooltip AND company/gbc-qualifier.php's
// real Cash Back payout calculation (both must agree, never two copies that
// could drift).
// 2026-12-09 correction: $napkinPurchase/$diaperPurchase (normally straight
// from gbcComputeTpProgress()) are now ALREADY net of any rwpoints_enable=0
// disabled invoice (gbcTpPurchaseByType() excludes it directly at the
// source, for eligibility too, not just Points) — so this function no longer
// subtracts disabled amounts itself (doing so again here would double-count
// them). The 'napkin_disabled'/'diaper_disabled_above_floor' fields below are
// now purely informational — the raw disabled-invoice value already folded
// out of the net figures above, shown back to the TP as "this much of your
// invoiced purchase doesn't count at all" rather than "subtract this."
// @return array{napkin_eligible:float,diaper_extra:float,diaper_extra_eligible:float,
//               points_counted:float,napkin_disabled:float,diaper_disabled_above_floor:float}
function gbcPointsEligiblePurchase(mysqli $db_conn, int $tpId, float $napkinPurchase, float $diaperPurchase, float $target, string $from, string $to): array {
    // Display-only — how much of the raw tp_invoices total was marked
    // Disabled (same convention as the floor: a disabled Diaper invoice is
    // treated as sitting inside the mandatory 50% floor first, which never
    // earned points anyway, before any excess is attributed to the
    // points-earning "extra" portion).
    $napkinDisabled = gbcTpDisabledPurchaseByType($db_conn, $tpId, 'napkin', $from, $to);
    $diaperDisabled = gbcTpDisabledPurchaseByType($db_conn, $tpId, 'diaper', $from, $to);
    return gbcPointsEligiblePurchaseFromValues($napkinPurchase, $diaperPurchase, $target, $napkinDisabled, $diaperDisabled);
}

// Same computation as gbcPointsEligiblePurchase() above, but given the
// Disabled napkin/diaper totals already fetched elsewhere — no DB access.
// See gbcComputeTpProgressFromPurchases()'s doc comment for why this split
// exists (company/gbc-qualifier.php batches every TP's figures up front
// instead of re-querying Disabled twice per TP here on top of the 6 queries
// gbcComputeTpProgress() already ran).
function gbcPointsEligiblePurchaseFromValues(float $napkinPurchase, float $diaperPurchase, float $target, float $napkinDisabled, float $diaperDisabled): array {
    $diaperFloor = $target * 0.5;
    $diaperExtra = max(0.0, $diaperPurchase - $diaperFloor);
    $diaperDisabledAboveFloor = max(0.0, $diaperDisabled - $diaperFloor);

    return [
        'napkin_eligible'             => $napkinPurchase,
        'diaper_extra'                => $diaperExtra,
        'diaper_extra_eligible'       => $diaperExtra,
        'points_counted'              => $napkinPurchase + $diaperExtra,
        'napkin_disabled'             => $napkinDisabled,
        'diaper_disabled_above_floor' => $diaperDisabledAboveFloor,
    ];
}

// Total Cash Back (₹) = Combined Points x the category's own Cash Back per
// Point rate.
function gbcTotalCashBack(float $combinedPurchase, string $category): float {
    $rate = GBC_CASH_BACK_PER_POINT[$category] ?? 0;
    return gbcCombinedPoints($combinedPurchase) * $rate;
}

// Per-TP "what do I need to reach each stage" ladder, in ₹ terms, derived
// from THIS TP's own target (2026-12-04 ask — "ovoru stage ku evvalavu amount
// pannanum nu anvaga anvaga target amount ahh base panni kattu"). Qualifier
// is the only stage with a separate Napkin/Diaper split (the entry gate
// itself); every stage above it is a single combined-purchase figure, same
// formula gbcComputeTpProgress() already uses for "next level needed".
// @return array<int,array{key:string,label:string,combined_required:?float,napkin_required:?float,diaper_required:?float}>
function gbcStageRequirements(float $target): array {
    $out = [];
    foreach (GBC_LEVEL_PCT_THRESHOLDS as $key => $levelPct) {
        if ($key === 'qualifier') {
            $out[] = [
                'key' => $key,
                'label' => GBC_CATEGORY_LABELS[$key],
                'combined_required' => $target * 1.5,
                'napkin_required' => $target,
                'diaper_required' => $target * 0.5,
            ];
            continue;
        }
        // 2026-12-09: raw published % x target, no +50 baseline offset —
        // matches the printed poster, per the user's own explicit, repeated
        // correction (both the TP dashboard's "Achievement Level
        // Recognition" table and its roadmap "Need ₹X more" text were
        // switched the same way, same day). Kept consistent across every
        // caller of this shared function (this TP dashboard's own "Stage
        // Requirements" card, company/gbc-qualifier.php's hover tooltip).
        $out[] = [
            'key' => $key,
            'label' => GBC_CATEGORY_LABELS[$key],
            'combined_required' => $levelPct / 100 * $target,
            'napkin_required' => null,
            'diaper_required' => null,
        ];
    }
    return $out;
}

function validateDate_gbc(?string $d, string $default): string {
    if (empty($d)) return $default;
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : $default;
}

// Number of whole calendar months from $from's own month through $to's own
// month, inclusive — same convention as export-tp-cumulative-target-xlsx.
// php's monthsCovered().
function gbcMonthsCovered(string $from, string $to): int {
    $fromMonthStart = date('Y-m-01', strtotime($from));
    $toMonthStart   = date('Y-m-01', strtotime($to));
    $months = 0;
    $cursor = strtotime($fromMonthStart);
    $endTs  = strtotime($toMonthStart);
    while ($cursor <= $endTs) {
        $months++;
        $cursor = strtotime('+1 month', $cursor);
    }
    return $months;
}

// Every TP's fixed monthly target — SUM of target_amount across every Firka
// assigned to them (same definition tp-target-achievers-report.php and
// export-tp-cumulative-target-xlsx.php both already use).
function gbcTpMonthlyTarget(mysqli $db_conn, int $tpId): float {
    $stmt = $db_conn->prepare("
        SELECT COALESCE(SUM(leaf.target_amount), 0) AS monthly_target
        FROM territory_partner_locations tpl
        JOIN partner_location_nodes leaf ON leaf.id = tpl.location_id
        WHERE tpl.territory_partner_id = ?
    ");
    $stmt->bind_param('i', $tpId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (float)($row['monthly_target'] ?? 0);
}

// 2027-01-01 fix (explicit user request, after confirming it should affect
// the real Cash Back calculation, not just a display tooltip), refined the
// same day to use the real Firka assignment HISTORY log rather than only
// the TP's current Firka set — a Firka removed mid-program must still
// count for every earlier month it was genuinely held, exactly as a newly
// added one must never count for a month before it existed for this TP.
// shared/TpFirkaAssignmentLog.php's tpFirkaMonthlyBreakdown() is the single
// implementation of this (also used by company/tp-monthwise-target-report.
// php) so the two can never drift apart.
function gbcTpMonthlyTargetBreakdown(mysqli $db_conn, int $tpId, string $from, string $to): array {
    $months = [];
    $cursor = strtotime(date('Y-m-01', strtotime($from)));
    $endTs  = strtotime(date('Y-m-01', strtotime($to)));
    while ($cursor <= $endTs) {
        $months[] = ['ym' => date('Y-m', $cursor)];
        $cursor = strtotime('+1 month', $cursor);
    }
    $full = tpFirkaMonthlyBreakdown($db_conn, $tpId, $months);
    $totals = [];
    foreach ($full as $ym => $data) { $totals[$ym] = $data['total']; }
    return $totals;
}

// Total target over [$from, $to] — sum of gbcTpMonthlyTargetBreakdown()'s
// own per-month amounts, the history-aware replacement for the old
// "current monthly target x number of months" flat multiplication.
function gbcTpAssignmentAwareTarget(mysqli $db_conn, int $tpId, string $from, string $to): float {
    return array_sum(gbcTpMonthlyTargetBreakdown($db_conn, $tpId, $from, $to));
}

// Purchase FROM the Company/CP (tp_invoices), by product_type, over the
// chosen span — same convention as export-tp-cumulative-target-xlsx.php's
// tpTotalPurchase() (counts regardless of Company-godown vs CP source).
function gbcTpPurchaseByType(mysqli $db_conn, int $tpId, string $productType, string $spanStart, string $spanEnd): float {
    $stmt = $db_conn->prepare("
        SELECT COALESCE(SUM(total_amount), 0) AS total FROM tp_invoices
        WHERE territory_partner_id = ? AND product_type = ?
          AND invoice_date BETWEEN ? AND ?
    ");
    $stmt->bind_param('isss', $tpId, $productType, $spanStart, $spanEnd);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $gross = (float)$row['total'];

    // 2026-12-05, user-requested: a return/credit note against a TP's own
    // purchase invoice (raised either from the TP's own login — debit-note —
    // or from Company side — the Credit Note / tp-cnote-* flow, both write to
    // the same user_return_stock(+items) table with from_usertype=
    // 'territory_partner') must reduce the TP's GBC eligible amount by
    // exactly the returned value, same category only.
    $returned = gbcTpReturnByType($db_conn, $tpId, $productType, $spanStart, $spanEnd);

    // 2026-12-09 correction — a TP invoice Company has explicitly marked
    // "Reward Points: Disabled" (rwpoints_enable=0) must not count AT ALL —
    // not just for Points/Cash Back, but for GBC qualification/level/target
    // eligibility too ("points ku mattum illa target eligiblity kuda edutha
    // kudathu" — this must be excluded not only from points, but from target
    // eligibility as well). This is now the single net figure every GBC
    // consumer (TP dashboard headline, level/category resolution,
    // gbcComputeTpProgress()'s target-remaining math, company/
    // gbc-qualifier.php's report + Cash Back payout) reads — never a
    // gross-with-a-note display, so nothing can silently drift.
    $disabled = gbcTpDisabledPurchaseByType($db_conn, $tpId, $productType, $spanStart, $spanEnd);

    // Floored at 0 so returns/disabled invoices in the same span can never
    // push a category's net purchase negative.
    return max(0.0, $gross - $returned - $disabled);
}

// Of a TP's own purchase (tp_invoices) over the span, how much sits on
// invoices Company has explicitly marked rwpoints_enable=0 — these invoices
// still count toward the TP's real purchase/eligibility (gbcTpPurchaseByType
// above is untouched), but must earn ZERO GBC Points/Cash Back, same rule
// the regular Reward Points system already applies to this same column
// (2026-12-09 ask — "disable panna invoice ku points illa" / a
// points-disabled invoice must show its own value and points, 0, separately,
// not silently folded into the main Points figure).
function gbcTpDisabledPurchaseByType(mysqli $db_conn, int $tpId, string $productType, string $spanStart, string $spanEnd): float {
    $stmt = $db_conn->prepare("
        SELECT COALESCE(SUM(total_amount), 0) AS total FROM tp_invoices
        WHERE territory_partner_id = ? AND product_type = ? AND rwpoints_enable = 0
          AND invoice_date BETWEEN ? AND ?
    ");
    $stmt->bind_param('isss', $tpId, $productType, $spanStart, $spanEnd);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (float)$row['total'];
}

function gbcTpReturnByType(mysqli $db_conn, int $tpId, string $productType, string $spanStart, string $spanEnd): float {
    $tpIdStr = (string)$tpId;
    $stmt = $db_conn->prepare("
        SELECT COALESCE(SUM(uri.total), 0) AS total
        FROM user_return_stock_items uri
        INNER JOIN user_return_stock urs ON urs.returnid = uri.returnid
        INNER JOIN products p ON p.id = uri.prid AND p.category = ?
        WHERE urs.from_usertype = 'territory_partner' AND urs.from_userid = ?
          AND urs.status = 'accept' AND urs.deleted_at IS NULL
          AND uri.deleted_at IS NULL
          AND urs.date BETWEEN ? AND ?
    ");
    $stmt->bind_param('ssss', $productType, $tpIdStr, $spanStart, $spanEnd);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (float)$row['total'];
}

// Batched version of gbcTpPurchaseByType() for a report that needs every
// TP's own net purchase at once (company/gbc-qualifier.php) instead of
// looping gbcTpPurchaseByType()'s 3 queries per TP (3 x N round-trips for N
// TPs). Runs the same 3 underlying queries (gross / returned / disabled),
// each ONE GROUP BY across every requested TP, then nets them per TP in
// PHP — identical math to gbcTpPurchaseByType(), just batched. Returns
// [tpId => ['net' => float, 'disabled' => float]], with every requested id
// present (0.0 default) — 'disabled' is exposed too so a caller looping
// many TPs (gbc-qualifier.php) can feed it straight into
// gbcPointsEligiblePurchaseFromValues() instead of re-querying Disabled a
// 2nd time per TP.
function gbcTpPurchaseByTypeBatchMap(mysqli $db_conn, array $tpIds, string $productType, string $spanStart, string $spanEnd): array {
    $tpIds = array_values(array_unique(array_map('intval', $tpIds)));
    $out = array_fill_keys($tpIds, ['net' => 0.0, 'disabled' => 0.0]);
    if (empty($tpIds)) return $out;
    $idListInt = implode(',', $tpIds);
    $idListStr = implode(',', array_map(fn($id) => "'" . $db_conn->real_escape_string((string)$id) . "'", $tpIds));

    $gross = array_fill_keys($tpIds, 0.0);
    $stmt = $db_conn->prepare("
        SELECT territory_partner_id AS tp_id, COALESCE(SUM(total_amount), 0) AS total
        FROM tp_invoices
        WHERE territory_partner_id IN ($idListInt) AND product_type = ?
          AND invoice_date BETWEEN ? AND ?
        GROUP BY territory_partner_id
    ");
    $stmt->bind_param('sss', $productType, $spanStart, $spanEnd);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) { $gross[(int)$row['tp_id']] = (float)$row['total']; }
    $stmt->close();

    $returned = array_fill_keys($tpIds, 0.0);
    $stmt = $db_conn->prepare("
        SELECT urs.from_userid AS tp_id, COALESCE(SUM(uri.total), 0) AS total
        FROM user_return_stock_items uri
        INNER JOIN user_return_stock urs ON urs.returnid = uri.returnid
        INNER JOIN products p ON p.id = uri.prid AND p.category = ?
        WHERE urs.from_usertype = 'territory_partner' AND urs.from_userid IN ($idListStr)
          AND urs.status = 'accept' AND urs.deleted_at IS NULL
          AND uri.deleted_at IS NULL
          AND urs.date BETWEEN ? AND ?
        GROUP BY urs.from_userid
    ");
    $stmt->bind_param('sss', $productType, $spanStart, $spanEnd);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) { $returned[(int)$row['tp_id']] = (float)$row['total']; }
    $stmt->close();

    $disabled = array_fill_keys($tpIds, 0.0);
    $stmt = $db_conn->prepare("
        SELECT territory_partner_id AS tp_id, COALESCE(SUM(total_amount), 0) AS total
        FROM tp_invoices
        WHERE territory_partner_id IN ($idListInt) AND product_type = ? AND rwpoints_enable = 0
          AND invoice_date BETWEEN ? AND ?
        GROUP BY territory_partner_id
    ");
    $stmt->bind_param('sss', $productType, $spanStart, $spanEnd);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) { $disabled[(int)$row['tp_id']] = (float)$row['total']; }
    $stmt->close();

    foreach ($tpIds as $id) {
        $out[$id] = [
            'net'      => max(0.0, $gross[$id] - $returned[$id] - $disabled[$id]),
            'disabled' => $disabled[$id],
        ];
    }
    return $out;
}

function gbcResolveCategory(float $napkinPurchase, float $diaperPurchase, float $target): string {
    if ($target <= 0) { return 'not_qualified'; }
    $diaperRequirement = $target * 0.5;
    $gateMet = ($napkinPurchase >= $target) && ($diaperPurchase >= $diaperRequirement);
    if (!$gateMet) { return 'not_qualified'; }

    $combinedPct = ($napkinPurchase + $diaperPurchase) / $target * 100;
    $levelPct = $combinedPct - 50;
    if ($levelPct >= 300) return 'royal_icon';
    if ($levelPct >= 250) return 'champion';
    if ($levelPct >= 210) return 'elite';
    if ($levelPct >= 180) return 'legend';
    if ($levelPct >= 150) return 'leader';
    if ($levelPct >= 125) return 'rising_star';
    return 'qualifier';
}

// Full progress snapshot for one TP over one span — target/purchases/
// category plus "what's left to reach the next level," used by the TP's own
// dashboard gamified widget. $monthlyTarget (the TP's CURRENT Firka-summed
// monthly target, gbcTpMonthlyTarget()) is kept as a parameter for backward
// compatibility with existing callers, but is no longer used to compute the
// program target — see gbcTpAssignmentAwareTarget()'s own comment (2027-01-01
// fix): each Firka only counts toward a given month once it was actually
// assigned to this TP, so a Firka taken mid-program doesn't inflate earlier
// months' target retroactively.
function gbcComputeTpProgress(mysqli $db_conn, int $tpId, float $monthlyTarget, string $from, string $to): array {
    $months = gbcMonthsCovered($from, $to);
    $target = gbcTpAssignmentAwareTarget($db_conn, $tpId, $from, $to);
    $napkinPurchase = gbcTpPurchaseByType($db_conn, $tpId, 'napkin', $from, $to);
    $diaperPurchase = gbcTpPurchaseByType($db_conn, $tpId, 'diaper', $from, $to);
    $progress = gbcComputeTpProgressFromPurchases($napkinPurchase, $diaperPurchase, $target, $months);
    $progress['monthly_breakdown'] = gbcTpMonthlyTargetBreakdown($db_conn, $tpId, $from, $to);
    return $progress;
}

// Same computation as gbcComputeTpProgress() above, but given the TP's own
// net Napkin/Diaper purchase AND own already-resolved $target already
// computed elsewhere — no DB access at all. Split out so a caller looping
// over MANY TPs (company/gbc-qualifier.php — previously called
// gbcComputeTpProgress() per TP, 6 queries each, ~1500 total round-trips for
// ~250 TPs) can batch-fetch every TP's purchase figures in a handful of
// GROUP BY queries up front, then run this pure function per TP with zero
// extra DB calls. $months is gbcMonthsCovered($from, $to), passed in rather
// than recomputed per TP since it's the same for every TP in one report's
// date range. 2027-01-01: $target is now passed in directly (the caller's
// own already-resolved, assignment-history-aware figure — see
// gbcTpAssignmentAwareTarget()) rather than computed here as a flat
// $monthlyTarget * $months, so this pure function stays agnostic to how the
// target was derived.
function gbcComputeTpProgressFromPurchases(float $napkinPurchase, float $diaperPurchase, float $target, int $months): array {
    $combined = $napkinPurchase + $diaperPurchase;
    $combinedPct = $target > 0 ? round($combined / $target * 100, 1) : 0.0;
    $levelPct = round($combinedPct - 50, 1);
    $category = gbcResolveCategory($napkinPurchase, $diaperPurchase, $target);

    $diaperRequirement = $target * 0.5;
    $napkinRemaining = max(0.0, $target - $napkinPurchase);
    $diaperRemaining = max(0.0, $diaperRequirement - $diaperPurchase);

    // "What's left to unlock the next level" — in combined-purchase ₹ terms,
    // since above the entry gate either Napkin or Diaper extra counts the
    // same toward progression (per the user's own 2026-12-03 correction).
    $categoryIndex = array_search($category, GBC_CATEGORY_ORDER, true);
    $nextCategory = null;
    $combinedNeededForNext = null;
    $combinedRemainingForNext = null;
    if ($category !== 'not_qualified' && $categoryIndex !== false && $categoryIndex < count(GBC_CATEGORY_ORDER) - 1) {
        $nextCategory = GBC_CATEGORY_ORDER[$categoryIndex + 1];
        $nextLevelPct = GBC_LEVEL_PCT_THRESHOLDS[$nextCategory] ?? null;
        if ($nextLevelPct !== null && $target > 0) {
            $combinedNeededForNext = ($nextLevelPct + 50) / 100 * $target;
            $combinedRemainingForNext = max(0.0, $combinedNeededForNext - $combined);
        }
    }

    return [
        'months'                     => $months,
        'target'                     => $target,
        'monthly_breakdown'          => gbcTpMonthlyTargetBreakdown($db_conn, $tpId, $from, $to),
        'napkin_purchase'            => $napkinPurchase,
        'diaper_purchase'            => $diaperPurchase,
        'diaper_requirement'         => $diaperRequirement,
        'napkin_remaining'           => $napkinRemaining,
        'diaper_remaining'           => $diaperRemaining,
        'combined'                   => $combined,
        'combined_pct'               => $combinedPct,
        'level_pct'                  => $levelPct,
        'category'                   => $category,
        'next_category'              => $nextCategory,
        'combined_needed_for_next'   => $combinedNeededForNext,
        'combined_remaining_for_next'=> $combinedRemainingForNext,
    ];
}

// Has this TP already been shown the "you unlocked <level>" celebration for
// their current category? Tracked on territory_partners itself (self-
// migrating column) so the popup only ever fires once per level-up, not on
// every single dashboard load. 2026-12-03, user-requested "game-style unlock"
// concept.
function ensureGbcLastNotifiedColumn(mysqli $db_conn): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $res = $db_conn->query("SHOW COLUMNS FROM territory_partners LIKE 'gbc_last_notified_category'");
    if ($res && $res->num_rows === 0) {
        $db_conn->query("ALTER TABLE territory_partners ADD COLUMN gbc_last_notified_category VARCHAR(20) NULL DEFAULT NULL");
    }
}

function gbcGetLastNotifiedCategory(mysqli $db_conn, int $tpId): ?string {
    ensureGbcLastNotifiedColumn($db_conn);
    $stmt = $db_conn->prepare("SELECT gbc_last_notified_category FROM territory_partners WHERE id = ?");
    $stmt->bind_param('i', $tpId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row['gbc_last_notified_category'] ?? null;
}

function gbcSetLastNotifiedCategory(mysqli $db_conn, int $tpId, string $category): void {
    ensureGbcLastNotifiedColumn($db_conn);
    $stmt = $db_conn->prepare("UPDATE territory_partners SET gbc_last_notified_category = ? WHERE id = ?");
    $stmt->bind_param('si', $category, $tpId);
    $stmt->execute();
    $stmt->close();
}

// When the TP's CURRENT category was actually first reached — shown on the TP
// dashboard ("Achieved on <date>") per the 2026-12-04 ask ("achieve panna date
// full ahh login pannura apola kattanum"). Stamped to NOW() only the moment a
// TP's rank actually goes up (never on every login) via
// gbcMaybeStampCategoryAchievedAt() below — this column has no history before
// this feature shipped, so a TP's very first computed category also gets
// stamped "now" as a one-time baseline (its true achieve date pre-dates
// tracking and can't be recovered).
function ensureGbcCategoryAchievedAtColumn(mysqli $db_conn): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $res = $db_conn->query("SHOW COLUMNS FROM territory_partners LIKE 'gbc_category_achieved_at'");
    if ($res && $res->num_rows === 0) {
        $db_conn->query("ALTER TABLE territory_partners ADD COLUMN gbc_category_achieved_at DATETIME NULL DEFAULT NULL");
    }
}

function gbcGetCategoryAchievedAt(mysqli $db_conn, int $tpId): ?string {
    ensureGbcCategoryAchievedAtColumn($db_conn);
    $stmt = $db_conn->prepare("SELECT gbc_category_achieved_at FROM territory_partners WHERE id = ?");
    $stmt->bind_param('i', $tpId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row['gbc_category_achieved_at'] ?? null;
}

function gbcSetCategoryAchievedAt(mysqli $db_conn, int $tpId, string $datetime): void {
    ensureGbcCategoryAchievedAtColumn($db_conn);
    $stmt = $db_conn->prepare("UPDATE territory_partners SET gbc_category_achieved_at = ? WHERE id = ?");
    $stmt->bind_param('si', $datetime, $tpId);
    $stmt->execute();
    $stmt->close();
}

// Stamps gbc_category_achieved_at = NOW() whenever the TP's rank just went up,
// OR nothing has ever been stamped for them yet (this column has no history
// before 2026-12-04 — a TP whose category was already being tracked via
// gbc_last_notified_category pre-dates this column too, so checking the
// stored achieved_at itself for NULL, not gbc_last_notified_category, is what
// actually catches every "never stamped" case, not just a brand-new TP).
// Returns the achieved-at datetime that should be displayed for their CURRENT
// category. Call once per dashboard load, right where
// gbcSetLastNotifiedCategory() is already called.
function gbcMaybeStampCategoryAchievedAt(mysqli $db_conn, int $tpId, bool $justLeveledUp): ?string {
    $existing = gbcGetCategoryAchievedAt($db_conn, $tpId);
    if ($justLeveledUp || $existing === null) {
        $now = date('Y-m-d H:i:s');
        gbcSetCategoryAchievedAt($db_conn, $tpId, $now);
        return $now;
    }
    return $existing;
}

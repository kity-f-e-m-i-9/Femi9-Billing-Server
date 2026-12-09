<?php
// Shared computation for the District-wise Active TP Target report
// (company/district-active-tp-target-report.php) and its Excel export
// (company/export-district-active-tp-target-xlsx.php) — pulled out so both
// places always agree on exactly who counts as "active" and what their
// per-district target/active-days figures are, instead of two copies that
// can silently drift apart.
//
// "Active at any point during the period": a TP qualifies if there is ANY
// moment within [period_start, period_end] (clipped to when they actually
// existed per created_at/deleted_at) where they were Active, using the real
// territory_partner_status_log history table (not just today's is_active
// snapshot) — confirmed with the user via AskUserQuestion on 2026-12-09.

function datrWasActiveAnyPointInRange(int $tpId, int $currentIsActive, ?string $createdAt, ?string $deletedAt, array $statusLog, string $periodStart, string $periodEnd): bool {
    $periodStartTs = strtotime($periodStart);
    $periodEndTs   = strtotime($periodEnd);
    $createdTs     = $createdAt !== null ? strtotime($createdAt) : null;
    $deletedTs     = $deletedAt !== null ? strtotime($deletedAt) : null;

    // Never existed during any part of the range at all.
    if ($createdTs !== null && $createdTs > $periodEndTs) return false;
    if ($deletedTs !== null && $deletedTs <= $periodStartTs) return false;

    // Clip the window we actually check to when the TP existed within the range.
    $effStart = ($createdTs !== null && $createdTs > $periodStartTs) ? $createdTs : $periodStartTs;
    $effEnd   = ($deletedTs !== null && $deletedTs < $periodEndTs) ? $deletedTs : $periodEndTs;
    if ($effStart > $effEnd) return false;

    $logs = $statusLog[$tpId] ?? [];

    // State right at the effective window's start: the most recent toggle
    // at/before it, else (logs exist but all come later) the state just
    // before the first ever logged toggle, else (never toggled) today's flag.
    $stateAtStart = null;
    foreach ($logs as $entry) {
        if (strtotime($entry['changed_at']) <= $effStart) { $stateAtStart = $entry['new']; }
    }
    if ($stateAtStart === null) {
        $stateAtStart = !empty($logs) ? $logs[0]['old'] : $currentIsActive;
    }
    if ($stateAtStart === 1) return true;

    // Otherwise, any toggle-to-active strictly inside the effective window
    // means they were active for at least part of it.
    foreach ($logs as $entry) {
        $t = strtotime($entry['changed_at']);
        if ($t > $effStart && $t <= $effEnd && $entry['new'] === 1) return true;
    }
    return false;
}

// Counts, calendar-day by calendar-day, every day within the (existence-
// clipped) range where the TP was Active for at least some part of that day.
function datrActiveDaysInRange(int $tpId, int $currentIsActive, ?string $createdAt, ?string $deletedAt, array $statusLog, string $periodStart, string $periodEnd): int {
    $periodStartTs = strtotime($periodStart);
    $periodEndTs   = strtotime($periodEnd);
    $createdTs     = $createdAt !== null ? strtotime($createdAt) : null;
    $deletedTs     = $deletedAt !== null ? strtotime($deletedAt) : null;

    $effStart = ($createdTs !== null && $createdTs > $periodStartTs) ? $createdTs : $periodStartTs;
    $effEnd   = ($deletedTs !== null && $deletedTs < $periodEndTs) ? $deletedTs : $periodEndTs;
    if ($effStart > $effEnd) return 0;

    $logs = $statusLog[$tpId] ?? [];
    $count = 0;
    $dayCursor = strtotime(date('Y-m-d', $effStart));
    $endDay = strtotime(date('Y-m-d', $effEnd));
    while ($dayCursor <= $endDay) {
        $dayStart = max($dayCursor, $effStart);
        $dayEnd = min($dayCursor + 86399, $effEnd);

        $state = null;
        foreach ($logs as $e) { if (strtotime($e['changed_at']) <= $dayStart) { $state = $e['new']; } }
        if ($state === null) { $state = !empty($logs) ? $logs[0]['old'] : $currentIsActive; }

        if ($state === 1) {
            $count++;
        } else {
            foreach ($logs as $e) {
                $t = strtotime($e['changed_at']);
                if ($t > $dayStart && $t <= $dayEnd && $e['new'] === 1) { $count++; break; }
            }
        }
        $dayCursor += 86400;
    }
    return $count;
}

// Returns ['rows' => flat list, 'byDistrict' => grouped, 'grandTpCount' => int, 'grandTotalTarget' => float].
function datrComputeReport(mysqli $db_conn, string $period_start, string $period_end): array {
    $rows = [];
    $res = $db_conn->query("
        SELECT district.id AS district_id, district.name AS district_name,
               tp.id AS tp_id, tp.tp_id AS tp_code, tp.name AS tp_name,
               tp.is_active AS current_is_active, tp.created_at, tp.deleted_at,
               COALESCE(SUM(leaf.target_amount), 0) AS tp_district_target
        FROM territory_partners tp
        JOIN territory_partner_locations tpl ON tpl.territory_partner_id = tp.id
        JOIN partner_location_nodes leaf     ON leaf.id = tpl.location_id
        JOIN partner_location_nodes taluk    ON taluk.id = leaf.parent_id
        JOIN partner_location_nodes division ON division.id = taluk.parent_id
        JOIN partner_location_nodes district ON district.id = division.parent_id
        GROUP BY district.id, tp.id
        HAVING tp_district_target > 0
        ORDER BY district.name ASC, tp.name ASC
    ");
    while ($r = $res->fetch_assoc()) { $rows[] = $r; }

    $statusLog = [];
    $logRes = $db_conn->query("SELECT territory_partner_id, old_is_active, new_is_active, changed_at FROM territory_partner_status_log ORDER BY changed_at ASC");
    while ($lr = $logRes->fetch_assoc()) {
        $statusLog[(int)$lr['territory_partner_id']][] = [
            'changed_at' => $lr['changed_at'],
            'old' => (int)$lr['old_is_active'],
            'new' => (int)$lr['new_is_active'],
        ];
    }

    $rows = array_values(array_filter($rows, function ($r) use ($statusLog, $period_start, $period_end) {
        return datrWasActiveAnyPointInRange((int)$r['tp_id'], (int)$r['current_is_active'], $r['created_at'], $r['deleted_at'], $statusLog, $period_start, $period_end);
    }));

    foreach ($rows as &$__r) {
        $__r['active_days'] = datrActiveDaysInRange((int)$__r['tp_id'], (int)$__r['current_is_active'], $__r['created_at'], $__r['deleted_at'], $statusLog, $period_start, $period_end);
    }
    unset($__r);

    $byDistrict = [];
    foreach ($rows as $r) {
        $did = (int)$r['district_id'];
        if (!isset($byDistrict[$did])) {
            $byDistrict[$did] = ['name' => $r['district_name'], 'tps' => [], 'total_target' => 0.0];
        }
        $byDistrict[$did]['tps'][] = $r;
        $byDistrict[$did]['total_target'] += (float)$r['tp_district_target'];
    }
    uasort($byDistrict, fn($a, $b) => strcmp($a['name'], $b['name']));

    return [
        'rows' => $rows,
        'byDistrict' => $byDistrict,
        'grandTpCount' => count($rows),
        'grandTotalTarget' => array_sum(array_map(fn($d) => $d['total_target'], $byDistrict)),
    ];
}

function datrValidateDate(?string $d, string $default): string {
    if (empty($d)) return $default;
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : $default;
}

<?php
// TP Month-wise Target report — user-requested (2026-12-30), then refined
// (2027-01-01) to use the real Firka assignment HISTORY log, not just a
// TP's CURRENT Firka set — see shared/TpFirkaAssignmentLog.php's
// tpFirkaMonthlyBreakdown() for the actual reconstruction logic (and its
// header comment for the bug this whole thing traces back to).
//
// Concrete rule, confirmed by the user with a worked example: a TP who had
// 3 Firkas on 31-12-2026 and removes one on 01-01-2027 must still show
// December's target at the OLD 3-Firka amount — removing a Firka in
// January must never retroactively shrink December's own figure, exactly
// as adding one must never inflate an earlier month. Where a removed
// Firka went (vacant, or to another TP) is irrelevant here — only this
// TP's own month-by-month history matters for this report.
require_once __DIR__ . '/../../shared/TpFirkaAssignmentLog.php';

function tmtValidateMonth(?string $m, string $default): string {
    if (empty($m) || !preg_match('/^\d{4}-\d{2}$/', $m)) return $default;
    return $m;
}

// Builds the ordered list of calendar months (inclusive) between two
// 'YYYY-MM' strings, each as ['ym'=>'2026-12','label'=>'Dec 2026',
// 'start'=>'2026-12-01','end'=>'2026-12-31'].
function tmtBuildMonthRange(string $startYm, string $endYm): array {
    $months = [];
    $cursor = strtotime($startYm . '-01');
    $endTs  = strtotime($endYm . '-01');
    if ($cursor > $endTs) { [$cursor, $endTs] = [$endTs, $cursor]; }
    while ($cursor <= $endTs) {
        $months[] = [
            'ym'    => date('Y-m', $cursor),
            'label' => date('M Y', $cursor),
            'start' => date('Y-m-01', $cursor),
            'end'   => date('Y-m-t', $cursor),
        ];
        $cursor = strtotime('+1 month', $cursor);
    }
    return $months;
}

// Returns ['tps' => [...], 'months' => [...], 'grandTotalsByMonth' => [ym=>total], 'grandTotal' => x]
function tmtComputeReport(mysqli $db_conn, array $months): array {
    ensureTpFirkaAssignmentLogTable($db_conn);

    $tps = [];
    $res = $db_conn->query("
        SELECT tp.id, tp.tp_id AS tp_code, tp.name, tp.mobile, tp.is_active, tp.created_at
        FROM territory_partners tp
        WHERE tp.deleted_at IS NULL
        ORDER BY tp.name ASC
    ");
    while ($r = $res->fetch_assoc()) {
        $tps[(int)$r['id']] = [
            'id'         => (int)$r['id'],
            'name'       => $r['name'],
            'tp_code'    => $r['tp_code'],
            'mobile'     => $r['mobile'],
            'is_active'  => (int)$r['is_active'],
            'created_at' => $r['created_at'],
            'firkas'     => [],      // currently-held, for display/current_target
            'districts'  => [],
        ];
    }

    // Every Firka CURRENTLY held by any TP (for the "Firka(s) Taken" chip
    // list / "Current Monthly Target" column — unaffected by the history
    // fix, those two always reflect right-now).
    $hasAnyFirkaEver = []; // tpId => true (current OR ever logged)
    $firkaRes = $db_conn->query("
        SELECT tpl.territory_partner_id, tpl.assigned_at,
               n.id AS firka_id, n.name AS firka_name, n.target_amount,
               d.name AS district_name
        FROM territory_partner_locations tpl
        JOIN partner_location_nodes n ON n.id = tpl.location_id
        JOIN partner_location_nodes taluk ON taluk.id = n.parent_id
        JOIN partner_location_nodes division ON division.id = taluk.parent_id
        JOIN partner_location_nodes d ON d.id = division.parent_id
        WHERE n.target_amount IS NOT NULL AND n.target_amount > 0
    ");
    while ($f = $firkaRes->fetch_assoc()) {
        $tpId = (int)$f['territory_partner_id'];
        if (!isset($tps[$tpId])) continue; // Firka's owner was soft-deleted
        $tps[$tpId]['firkas'][] = [
            'id'           => (int)$f['firka_id'],
            'name'         => $f['firka_name'],
            'district'     => $f['district_name'],
            'target'       => (float)$f['target_amount'],
            'assigned_at'  => $f['assigned_at'],
            'assigned_ym'  => date('Y-m', strtotime($f['assigned_at'])),
        ];
        if (!in_array($f['district_name'], $tps[$tpId]['districts'], true)) {
            $tps[$tpId]['districts'][] = $f['district_name'];
        }
        $hasAnyFirkaEver[$tpId] = true;
    }
    // A TP who currently holds nothing but has removed-Firka history still
    // needs a row (e.g. the user's own example, viewed right after the
    // removal) — pick those up too.
    $logTpRes = $db_conn->query("SELECT DISTINCT territory_partner_id FROM tp_firka_assignment_log");
    while ($row = $logTpRes->fetch_assoc()) {
        $tpId = (int)$row['territory_partner_id'];
        if (isset($tps[$tpId])) { $hasAnyFirkaEver[$tpId] = true; }
    }

    $grandTotalsByMonth = [];
    foreach ($months as $m) { $grandTotalsByMonth[$m['ym']] = 0.0; }
    $grandTotal = 0.0;

    $rows = [];
    foreach ($tps as $tpId => $t) {
        if (empty($hasAnyFirkaEver[$tpId])) continue;

        $breakdown = tpFirkaMonthlyBreakdown($db_conn, $tpId, $months);
        $monthlyTotals = [];
        $monthlyBreakdown = [];
        foreach ($months as $m) {
            $monthlyTotals[$m['ym']] = $breakdown[$m['ym']]['total'];
            $monthlyBreakdown[$m['ym']] = $breakdown[$m['ym']]['firkas'];
            $grandTotalsByMonth[$m['ym']] += $breakdown[$m['ym']]['total'];
            $grandTotal += $breakdown[$m['ym']]['total'];
        }

        sort($t['districts']);
        usort($t['firkas'], fn($a, $b) => strcmp($a['name'], $b['name']));

        $rows[] = [
            'id'                => $tpId,
            'name'              => $t['name'],
            'tp_code'           => $t['tp_code'],
            'mobile'            => $t['mobile'],
            'is_active'         => $t['is_active'],
            'districts'         => $t['districts'],
            'firkas'            => $t['firkas'],
            'current_target'    => array_sum(array_column($t['firkas'], 'target')),
            'monthly'           => $monthlyTotals,
            'monthly_breakdown' => $monthlyBreakdown,
            'period_total'      => array_sum($monthlyTotals),
        ];
    }

    usort($rows, fn($a, $b) => strcmp($a['name'], $b['name']));

    return [
        'tps'                => $rows,
        'months'             => $months,
        'grandTotalsByMonth' => $grandTotalsByMonth,
        'grandTotal'         => $grandTotal,
    ];
}

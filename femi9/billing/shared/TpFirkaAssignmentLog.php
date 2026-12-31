<?php
// Territory Partner <-> Firka assignment history — added 2027-01-01 after a
// real bug was traced: territory-partner-action.php's old "update" path
// re-synced a TP's Firkas by DELETing every one of their
// territory_partner_locations rows and INSERTing the submitted list fresh,
// EVERY save, even when the Firka list itself didn't change (e.g. an admin
// only edited the TP's mobile number). Since assigned_at is DEFAULT
// CURRENT_TIMESTAMP, that silently reset "when this Firka was assigned to
// this TP" to the save moment for every Firka the TP held — corrupting the
// one signal company/tp-monthwise-target-report.php and
// shared/GbcQualifier.php's gbcTpAssignmentAwareTarget() both rely on to
// work out a TP's real target month by month. Confirmed via DB: a TP's
// territory_partners.updated_at exactly matching one of their Firkas'
// assigned_at is the fingerprint of this happening.
//
// Fix: syncTpFirkaAssignments() below only touches what's ACTUALLY
// changing — a Firka already held by this TP keeps its original
// assigned_at untouched; only a genuinely newly-added Firka gets a fresh
// assigned_at, and only a genuinely removed one is deleted. Every add/
// remove is additionally written to tp_firka_assignment_log, a permanent
// audit trail (the single-row territory_partner_locations table only ever
// shows the CURRENT holder — this log is what lets a later report
// reconstruct "who held Firka X on date Y", which this bug's wrong
// `assigned_at` already destroyed for any TP edited between whenever this
// bug started and 2027-01-01, with no way to recover their true original
// assignment dates).

function ensureTpFirkaAssignmentLogTable(mysqli $db_conn): void {
    static $done = false;
    if ($done) return;
    $db_conn->query("
        CREATE TABLE IF NOT EXISTS tp_firka_assignment_log (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            location_id INT UNSIGNED NOT NULL,
            territory_partner_id INT UNSIGNED NOT NULL,
            action ENUM('assigned','removed') NOT NULL,
            changed_by VARCHAR(100) DEFAULT NULL,
            changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_tfal_location (location_id),
            KEY idx_tfal_tp (territory_partner_id),
            KEY idx_tfal_changed_at (changed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $done = true;
}

function logTpFirkaAssignmentChange(mysqli $db_conn, int $locationId, int $tpId, string $action, string $changedBy): void {
    $stmt = $db_conn->prepare("
        INSERT INTO tp_firka_assignment_log (location_id, territory_partner_id, action, changed_by)
        VALUES (?, ?, ?, ?)
    ");
    $stmt->bind_param('iiss', $locationId, $tpId, $action, $changedBy);
    $stmt->execute();
    $stmt->close();
}

// Re-syncs one TP's Firka set to exactly $desiredLocationIds, touching only
// what actually changes:
//   - A Firka already assigned to this TP and still in $desiredLocationIds
//     is left completely alone (its own assigned_at is never reset).
//   - A Firka in $desiredLocationIds the TP doesn't already hold is newly
//     INSERTed (fresh assigned_at = now) and logged 'assigned'. If it's
//     already held by a DIFFERENT TP, INSERT IGNORE silently skips it (same
//     as the old behavior) — this function does not steal a Firka already
//     owned elsewhere; free it from its current TP first.
//   - A Firka this TP currently holds that is NOT in $desiredLocationIds is
//     removed and logged 'removed' — but ONLY if it is within
//     $removalScope (a list of location_ids the caller is actually allowed
//     to edit; pass null for "everything", used for a full-access company
//     edit). A Sales BDM's edit form only ever shows/submits Firkas inside
//     their own assigned districts, so their $desiredLocationIds can never
//     include a TP's Firkas from OTHER districts — without this scope
//     guard, every one of those out-of-scope Firkas would look "removed"
//     and get wrongly deleted on every BDM save.
function syncTpFirkaAssignments(mysqli $db_conn, int $tpId, array $desiredLocationIds, string $changedBy, ?array $removalScope = null): void {
    ensureTpFirkaAssignmentLogTable($db_conn);

    $existing = [];
    $stmt = $db_conn->prepare("SELECT location_id FROM territory_partner_locations WHERE territory_partner_id = ?");
    $stmt->bind_param('i', $tpId);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $existing[] = (int)$row['location_id'];
    }
    $stmt->close();

    $desired = array_values(array_unique(array_map('intval', $desiredLocationIds)));

    $toAdd = array_values(array_diff($desired, $existing));
    $removableExisting = $removalScope === null ? $existing : array_values(array_intersect($existing, $removalScope));
    $toRemove = array_values(array_diff($removableExisting, $desired));

    if (!empty($toRemove)) {
        $placeholders = implode(',', array_fill(0, count($toRemove), '?'));
        $types = 'i' . str_repeat('i', count($toRemove));
        $stmt = $db_conn->prepare("DELETE FROM territory_partner_locations WHERE territory_partner_id = ? AND location_id IN ($placeholders)");
        $stmt->bind_param($types, $tpId, ...$toRemove);
        $stmt->execute();
        $stmt->close();
        foreach ($toRemove as $lid) {
            logTpFirkaAssignmentChange($db_conn, $lid, $tpId, 'removed', $changedBy);
        }
    }

    if (!empty($toAdd)) {
        $stmt = $db_conn->prepare("INSERT IGNORE INTO territory_partner_locations (territory_partner_id, location_id) VALUES (?, ?)");
        foreach ($toAdd as $lid) {
            $stmt->bind_param('ii', $tpId, $lid);
            $stmt->execute();
            if ($stmt->affected_rows > 0) {
                logTpFirkaAssignmentChange($db_conn, $lid, $tpId, 'assigned', $changedBy);
            }
        }
        $stmt->close();
    }
}

// $events: one (TP, Firka) pair's log rows, each ['action'=>'assigned'|
// 'removed', 'ym'=>'YYYY-MM'], already sorted ascending by changed_at.
// Returns true/false if the log settles whether it was held during $ym, or
// null if this pair has no log history at all (caller falls back to the
// current single-row territory_partner_locations.assigned_at snapshot —
// the only case left uncovered is a Firka assigned AND removed again
// entirely before this log existed, which has no recoverable record at
// all, as already explained to the user).
function tpFirkaHeldInMonth(array $events, string $ym): ?bool {
    $latestAtOrBefore = null;
    foreach ($events as $e) {
        if ($e['ym'] <= $ym) { $latestAtOrBefore = $e; } else { break; }
    }
    if ($latestAtOrBefore !== null) {
        return $latestAtOrBefore['action'] === 'assigned';
    }
    if (!empty($events)) {
        // Every logged event for this pair happens AFTER $ym. If the very
        // first one is a removal, that removal proves the Firka was held
        // right up until then — so it was held during $ym too (removing
        // something implies it was held just before). If the first one is
        // an assignment, the Firka simply wasn't with this TP yet.
        return $events[0]['action'] === 'removed';
    }
    return null;
}

// Full month-by-month target breakdown for one TP across $months (each
// ['ym'=>'YYYY-MM', ...], as tmtBuildMonthRange()/gbcMonthsCovered() build),
// reconstructed from the real assignment history rather than just the
// TP's current Firka set — a Firka removed last month still counts for
// every earlier month it was actually held, and a Firka added this month
// never counts for any month before it existed for this TP.
// Returns ['ym' => ['total' => float, 'firkas' => [['name','target'],...]]].
function tpFirkaMonthlyBreakdown(mysqli $db_conn, int $tpId, array $months): array {
    ensureTpFirkaAssignmentLogTable($db_conn);

    $current = []; // firkaId => ['name'=>,'target'=>,'assigned_ym'=>]
    $stmt = $db_conn->prepare("
        SELECT n.id AS firka_id, n.name AS firka_name, n.target_amount, tpl.assigned_at
        FROM territory_partner_locations tpl
        JOIN partner_location_nodes n ON n.id = tpl.location_id
        WHERE tpl.territory_partner_id = ? AND n.target_amount IS NOT NULL AND n.target_amount > 0
    ");
    $stmt->bind_param('i', $tpId);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $current[(int)$row['firka_id']] = [
            'name'        => $row['firka_name'],
            'target'      => (float)$row['target_amount'],
            'assigned_ym' => date('Y-m', strtotime($row['assigned_at'])),
        ];
    }
    $stmt->close();

    $eventsByFirka = []; // firkaId => [['action','ym'], ...] ascending
    $stmt = $db_conn->prepare("
        SELECT location_id, action, changed_at FROM tp_firka_assignment_log
        WHERE territory_partner_id = ? ORDER BY location_id, changed_at ASC
    ");
    $stmt->bind_param('i', $tpId);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $eventsByFirka[(int)$row['location_id']][] = ['action' => $row['action'], 'ym' => date('Y-m', strtotime($row['changed_at']))];
    }
    $stmt->close();

    $candidateFirkaIds = array_unique(array_merge(array_keys($current), array_keys($eventsByFirka)));
    $neededHistorical = array_diff($candidateFirkaIds, array_keys($current));
    $historicalNodeInfo = [];
    if (!empty($neededHistorical)) {
        $ids = implode(',', array_map('intval', $neededHistorical));
        $nodeRes = $db_conn->query("SELECT id, name, target_amount FROM partner_location_nodes WHERE id IN ($ids)");
        while ($n = $nodeRes->fetch_assoc()) {
            $historicalNodeInfo[(int)$n['id']] = ['name' => $n['name'], 'target' => (float)$n['target_amount']];
        }
    }

    $breakdown = [];
    foreach ($months as $m) {
        $total = 0.0;
        $firkas = [];
        foreach ($candidateFirkaIds as $firkaId) {
            $events = $eventsByFirka[$firkaId] ?? [];
            $held = tpFirkaHeldInMonth($events, $m['ym']);
            if ($held === null) {
                $held = isset($current[$firkaId]) && $current[$firkaId]['assigned_ym'] <= $m['ym'];
            }
            if (!$held) continue;
            if (isset($current[$firkaId])) {
                $name = $current[$firkaId]['name'];
                $amt = $current[$firkaId]['target'];
            } else {
                $name = $historicalNodeInfo[$firkaId]['name'] ?? ('Firka #' . $firkaId);
                $amt = $historicalNodeInfo[$firkaId]['target'] ?? 0.0;
            }
            $total += $amt;
            $firkas[] = ['name' => $name, 'target' => $amt];
        }
        $breakdown[$m['ym']] = ['total' => $total, 'firkas' => $firkas];
    }
    return $breakdown;
}

<?php
/**
 * TpApproverContext — resolves whether a TP's PO / advance-payment
 * submission is routed to Company or to their assigned Super Stockist.
 *
 * territory_partners.onboard_ss_id stores super_stockiest.temp_id (varchar),
 * same as company/remapping-tp-ss.php's own join — so tpGetAssignedSs()
 * mirrors that join exactly to stay consistent with what "assigned" means
 * everywhere else in the codebase.
 */

/**
 * @return array{id:int,temp_id:string,name:string}|null null when the TP has
 *   no onboard_ss_id, or it doesn't resolve to a live SS row.
 */
function tpGetAssignedSs(mysqli $db, int $tpId): ?array
{
    $stmt = $db->prepare(
        "SELECT ss.id, ss.temp_id, ss.name
           FROM territory_partners tp
           JOIN super_stockiest ss ON ss.temp_id COLLATE utf8mb4_general_ci = tp.onboard_ss_id COLLATE utf8mb4_general_ci
          WHERE tp.id = ? AND tp.onboard_ss_id IS NOT NULL AND tp.onboard_ss_id != ''
          LIMIT 1"
    );
    $stmt->bind_param('i', $tpId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) return null;

    return ['id' => (int)$row['id'], 'temp_id' => $row['temp_id'], 'name' => $row['name']];
}

/**
 * Server-side authoritative resolution of who a PO/submission is routed to.
 * Never trust a client-submitted approver type on its own — a TP could POST
 * approver_type=ss without actually having an SS assignment, so this always
 * re-verifies against tpGetAssignedSs() before honoring 'ss'.
 *
 * $requestedSsId (2026-12-04, Advance Payment page only — "super stockist ku
 * kila advance payment panna mattum restriction vekkatha" / no restriction on
 * which SS a TP can pick for an advance payment): when given, trusts this
 * SPECIFIC super_stockiest.id instead of requiring it match the TP's own
 * assigned SS — still re-verified against a real, non-deleted SS row, just
 * not restricted to "assigned to this TP" like the PO flow still is (callers
 * that don't pass this param, e.g. add-purchase-order.php, keep the original
 * assigned-only behavior unchanged).
 *
 * @return array{type:'company'|'ss',ss_id:?int}
 */
function tpResolveApprover(mysqli $db, int $tpId, ?string $requestedApprover, ?int $requestedSsId = null): array
{
    if ($requestedApprover === 'ss') {
        if ($requestedSsId !== null && $requestedSsId > 0) {
            $stmt = $db->prepare("SELECT id FROM super_stockiest WHERE id = ? AND deleted_at IS NULL AND account_status = 'active' LIMIT 1");
            $stmt->bind_param('i', $requestedSsId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row) {
                return ['type' => 'ss', 'ss_id' => (int)$row['id']];
            }
        }
        $ss = tpGetAssignedSs($db, $tpId);
        if ($ss !== null) {
            return ['type' => 'ss', 'ss_id' => $ss['id']];
        }
    }

    return ['type' => 'company', 'ss_id' => null];
}

/**
 * Every active Super Stockist, for the Advance Payment page's free-choice SS
 * dropdown (2026-12-04) — deliberately NOT scoped to this TP's own assigned
 * SS, unlike tpGetAssignedSs() above.
 * @return array<int,array{id:int,name:string}>
 */
function tpGetAllSuperStockists(mysqli $db): array
{
    $res = $db->query("SELECT id, name FROM super_stockiest WHERE deleted_at IS NULL AND account_status = 'active' ORDER BY name ASC");
    $out = [];
    while ($row = $res->fetch_assoc()) {
        $out[] = ['id' => (int)$row['id'], 'name' => $row['name']];
    }
    return $out;
}

/**
 * This TP's own distinct Divisions (partner_location_nodes depth=4), derived
 * from their assigned Firka locations — for the Advance Payment page's
 * "Channel Partner" option (2026-12-04): a TP picks which of their OWN
 * divisions this payment is for, and the system resolves that division's own
 * Channel Partner (same division->CP mapping convention already used by
 * company/cp-district-sales-report.php).
 * @return array<int,array{id:int,name:string}>
 */
function tpGetOwnDivisions(mysqli $db, int $tpId): array
{
    $stmt = $db->prepare(
        "SELECT DISTINCT dv.id, dv.name
           FROM territory_partner_locations tpl
           JOIN partner_location_nodes leaf ON leaf.id = tpl.location_id
           JOIN partner_location_nodes taluk ON taluk.id = leaf.parent_id
           JOIN partner_location_nodes dv    ON dv.id = taluk.parent_id
          WHERE tpl.territory_partner_id = ? AND dv.depth = 4
          ORDER BY dv.name ASC"
    );
    $stmt->bind_param('i', $tpId);
    $stmt->execute();
    $res = $stmt->get_result();
    $out = [];
    while ($row = $res->fetch_assoc()) {
        $out[] = ['id' => (int)$row['id'], 'name' => $row['name']];
    }
    $stmt->close();
    return $out;
}

/**
 * Resolve a Division (depth=4 node) to the Channel Partner directly assigned
 * to it — same mapping company/cp-district-sales-report.php's own comment
 * documents ("TP's firka [division] maps to CP's division"); every division
 * maps to at most one CP. Null when no CP is assigned to this division.
 * @return array{id:int,name:string}|null
 */
function tpResolveCpForDivision(mysqli $db, int $divisionId): ?array
{
    if ($divisionId <= 0) return null;
    $stmt = $db->prepare(
        "SELECT cp.id, cp.name
           FROM channel_partner_locations cpl
           JOIN channel_partners cp ON cp.id = cpl.channel_partner_id
          WHERE cpl.location_id = ? AND cp.is_active = 1
          LIMIT 1"
    );
    $stmt->bind_param('i', $divisionId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? ['id' => (int)$row['id'], 'name' => $row['name']] : null;
}

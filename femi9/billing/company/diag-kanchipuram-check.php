<?php
// Read-only diagnostic — Kanchipuram district not showing under Sundar raj.A
// on marketing/my-team.php, reported "locked" elsewhere. Delete this file
// from the live server once the output has been reviewed.
include("checksession.php");
include("config.php");
header('Content-Type: text/plain');

echo "=== Kanchipuram location-node chain (is_active) ===\n";
$res = $db_conn->query("
    SELECT id, name, depth, parent_id, is_active
    FROM partner_location_nodes
    WHERE name LIKE '%Kanchipuram%' OR name LIKE '%Kancheepuram%'
    ORDER BY depth
");
while ($r = $res->fetch_assoc()) {
    echo "id={$r['id']} name={$r['name']} depth={$r['depth']} parent_id={$r['parent_id']} is_active={$r['is_active']}\n";
}

echo "\n=== marketing_staff rows: Duraimurugan / Sundar raj / Deepak ===\n";
$res = $db_conn->query("
    SELECT id, ms_name, manager_id, team_level_id, deleted_at
    FROM marketing_staff
    WHERE ms_name LIKE '%Duraimurugan%' OR ms_name LIKE '%Sundar raj%' OR ms_name LIKE '%DEEPAK%'
");
$msIds = [];
while ($r = $res->fetch_assoc()) {
    echo "id={$r['id']} name={$r['ms_name']} manager_id={$r['manager_id']} team_level_id={$r['team_level_id']} deleted_at=" . ($r['deleted_at'] ?? 'NULL') . "\n";
    $msIds[] = (int)$r['id'];
}

if (!empty($msIds)) {
    $idList = implode(',', $msIds);
    echo "\n=== marketing_staff_locations rows for those ids ===\n";
    $res = $db_conn->query("
        SELECT msl.ms_id, msl.location_id, pln.name AS location_name, pln.depth, pln.is_active
        FROM marketing_staff_locations msl
        LEFT JOIN partner_location_nodes pln ON pln.id = msl.location_id
        WHERE msl.ms_id IN ($idList)
        ORDER BY msl.ms_id
    ");
    if ($res->num_rows === 0) {
        echo "(no marketing_staff_locations rows at all for these ids)\n";
    }
    while ($r = $res->fetch_assoc()) {
        echo "ms_id={$r['ms_id']} location_id={$r['location_id']} location_name=" . ($r['location_name'] ?? 'MISSING/ORPHANED') . " depth=" . ($r['depth'] ?? '?') . " is_active=" . ($r['is_active'] ?? '?') . "\n";
    }
}

echo "\n=== Every marketing_staff_locations row pointing at the Kanchipuram district node itself ===\n";
$res = $db_conn->query("
    SELECT msl.ms_id, ms.ms_name, ms.deleted_at, msl.location_id
    FROM marketing_staff_locations msl
    JOIN partner_location_nodes pln ON pln.id = msl.location_id
    LEFT JOIN marketing_staff ms ON ms.id = msl.ms_id
    WHERE pln.name LIKE '%Kanchipuram%' AND pln.depth = 3
");
if ($res->num_rows === 0) {
    echo "(no one at all is assigned to the Kanchipuram DISTRICT-level node)\n";
}
while ($r = $res->fetch_assoc()) {
    echo "ms_id={$r['ms_id']} ms_name=" . ($r['ms_name'] ?? 'MISSING/ORPHANED (deleted ms row)') . " deleted_at=" . ($r['deleted_at'] ?? 'n/a') . "\n";
}

echo "\n=== Does a marketing_staff row with id=2528 exist at all (even soft-deleted)? ===\n";
$res = $db_conn->query("SELECT id, ms_name, deleted_at FROM marketing_staff WHERE id = 2528");
if ($res->num_rows === 0) {
    echo "No such row AT ALL in marketing_staff — this id is completely gone (hard-deleted or never existed), not just soft-deleted.\n";
} else {
    while ($r = $res->fetch_assoc()) {
        echo "id={$r['id']} ms_name={$r['ms_name']} deleted_at=" . ($r['deleted_at'] ?? 'NULL') . "\n";
    }
}

echo "\n=== Every marketing_staff_locations row held by ghost ms_id=2528 (not just Kanchipuram) ===\n";
$res = $db_conn->query("
    SELECT msl.id, msl.location_id, pln.name, pln.depth
    FROM marketing_staff_locations msl
    LEFT JOIN partner_location_nodes pln ON pln.id = msl.location_id
    WHERE msl.ms_id = 2528
");
if ($res->num_rows === 0) {
    echo "(none)\n";
}
while ($r = $res->fetch_assoc()) {
    echo "marketing_staff_locations.id={$r['id']} location_id={$r['location_id']} name=" . ($r['name'] ?? '?') . " depth=" . ($r['depth'] ?? '?') . "\n";
}

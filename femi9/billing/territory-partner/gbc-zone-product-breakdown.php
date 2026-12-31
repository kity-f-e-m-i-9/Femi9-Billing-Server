<?php
// AJAX endpoint behind the "Your Retail Shop Points" card's Femi9/Lumi9 rows
// on dashboard.php: on click, shows product-wise qty/amount behind that
// category's Sales Points figure for THIS TP, for the same GBC program
// window and same category/invoice-type filters the points themselves are
// computed from (see dashboard.php's own $gbcZoneInfo block) — so the
// numbers always agree with what the card already shows.
// 2026-12-26, user-requested: "ethula hover panna modal option aganum antha
// modal la product wise ahh enna enna product la evvalvau qty nu kattanum"
// (hovering/clicking that percentage should open a modal showing, product
// by product, how much quantity).
include("checksession.php");
include("config.php");
require_once(__DIR__ . '/../shared/GbcQualifier.php');

header('Content-Type: application/json');

$category = $_GET['cat'] ?? '';
if (!in_array($category, ['napkin', 'diaper'], true)) {
    echo json_encode(['error' => 'Invalid category']);
    exit;
}

$myTpId = (int)$Login_user_IDvl;

$stmt = $db_conn->prepare("
    SELECT p.productName AS name, p.unit_type AS unit,
           COALESCE(SUM(uii.qty), 0) AS qty,
           COALESCE(SUM(uii.total), 0) AS amt
    FROM user_invoice ui
    STRAIGHT_JOIN user_invoice_items uii ON uii.inv_id = ui.inv_id
    STRAIGHT_JOIN products p ON p.id = uii.pr_id
    WHERE ui.from_user_type = 'territory_partner' AND ui.to_user_type = 'shop'
      AND ui.sub_total > 0 AND ui.rwpoints_enable = 1
      AND ui.from_user_id = ?
      AND ui.date BETWEEN ? AND ?
      AND p.category = ?
    GROUP BY p.id, p.productName, p.unit_type
    ORDER BY amt DESC
");
$from = GBC_PROGRAM_FROM;
$to   = GBC_PROGRAM_TO;
$stmt->bind_param('isss', $myTpId, $from, $to, $category);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$totalQty = 0;
$totalAmt = 0.0;
foreach ($rows as $r) { $totalQty += (int)$r['qty']; $totalAmt += (float)$r['amt']; }

echo json_encode([
    'category'  => $category,
    'from'      => $from,
    'to'        => $to,
    'rows'      => $rows,
    'total_qty' => $totalQty,
    'total_amt' => $totalAmt,
]);

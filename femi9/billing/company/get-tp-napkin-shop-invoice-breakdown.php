<?php
// Powers reward_points_tp.php's "October/November Pts" click-to-drill-down
// modal — invoice-wise Napkin-only Shop Invoice breakdown for one TP, one
// calendar month. See TpRewardPointsData.php's getTpMonthlyNapkinShopInvoiceBreakdown().
header('Content-Type: application/json');

require_once("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('reward_points');
require_once("config.php");
require_once("include/TpRewardPointsData.php");

$tpId       = (int)($_GET['tp_id'] ?? 0);
$monthStart = $_GET['month_start'] ?? '';
$monthEnd   = $_GET['month_end'] ?? '';

if ($tpId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $monthStart) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $monthEnd)) {
    echo json_encode(['success' => false, 'message' => 'Invalid parameters.']);
    exit;
}

$tpStmt = $db_conn->prepare("SELECT name, tp_id AS tp_code FROM territory_partners WHERE id = ?");
$tpStmt->bind_param('i', $tpId);
$tpStmt->execute();
$tpRow = $tpStmt->get_result()->fetch_assoc();
$tpStmt->close();

if (!$tpRow) {
    echo json_encode(['success' => false, 'message' => 'Territory Partner not found.']);
    exit;
}

$invoices = getTpMonthlyNapkinShopInvoiceBreakdown($db_conn, $tpId, $monthStart, $monthEnd);
$napkinTotal = array_sum(array_column($invoices, 'napkin_amount'));

echo json_encode([
    'success'      => true,
    'tp_name'      => $tpRow['name'],
    'tp_code'      => $tpRow['tp_code'],
    'invoices'     => $invoices,
    'napkin_total' => $napkinTotal,
    'points_total' => round($napkinTotal * TP_MONTHLY_NAPKIN_POINT_RATE, 2),
]);

<?php
// Powers gbc-zone-champions.php's Femi9/Lumi9 Points column click-to-drill-down
// modal — invoice-wise Napkin-only (or Diaper-only) Shop Invoice breakdown for
// one TP over the selected GBC span. Same Sales Points formula as the main
// page (amount / 100), same rwpoints_enable=1 gate, so the modal's own Total
// always reconciles exactly with the table cell that opened it.
declare(strict_types=1);
header('Content-Type: application/json');

require_once("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
require_once("config.php");

$tpId     = (int)($_GET['tp_id'] ?? 0);
$category = ($_GET['category'] ?? '') === 'diaper' ? 'diaper' : 'napkin';
$from     = $_GET['from'] ?? '';
$to       = $_GET['to'] ?? '';

if ($tpId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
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

$stmt = $db_conn->prepare("
    SELECT ui.inv_id, ui.inv_number, ui.`date` AS inv_date, s.name AS shop_name,
           COALESCE((
               SELECT SUM(uii.total) FROM user_invoice_items uii JOIN products p ON p.id = uii.pr_id
               WHERE uii.inv_id = ui.inv_id AND p.category = ?
           ), 0) AS amount
    FROM user_invoice ui
    LEFT JOIN shop s ON s.temp_id = ui.to_user_id
    WHERE ui.from_user_type = 'territory_partner' AND ui.from_user_id = ? AND ui.to_user_type = 'shop'
      AND ui.sub_total > 0 AND ui.rwpoints_enable = 1
      AND ui.`date` BETWEEN ? AND ?
    HAVING amount > 0
    ORDER BY ui.`date` ASC, ui.inv_number ASC
");
$stmt->bind_param('siss', $category, $tpId, $from, $to);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$invoices = [];
$totalAmount = 0.0;
foreach ($rows as $r) {
    $amt = (float)$r['amount'];
    $totalAmount += $amt;
    $invoices[] = [
        'inv_id'     => $r['inv_id'],
        'inv_number' => $r['inv_number'],
        'inv_date'   => $r['inv_date'],
        'shop_name'  => $r['shop_name'] ?? '',
        'amount'     => $amt,
        'points'     => round($amt / 100, 2),
    ];
}

echo json_encode([
    'success'      => true,
    'tp_name'      => $tpRow['name'],
    'tp_code'      => $tpRow['tp_code'],
    'category'     => $category,
    'invoices'     => $invoices,
    'total_amount' => $totalAmount,
    'total_points' => round($totalAmount / 100, 2),
]);

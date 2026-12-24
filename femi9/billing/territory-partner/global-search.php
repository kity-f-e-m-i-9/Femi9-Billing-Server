<?php
// Global search (header search modal) — searches this TP's own Shops,
// Customers, Shop Invoices and Customer Invoices in one go and returns a
// grouped list of jump-to links. Scoped strictly to the logged-in TP's own
// records, same ownership columns each entity's own manage page already
// filters by. 2026-12-23, user-requested.
include("checksession.php");
include("config.php");
header('Content-Type: application/json');
error_reporting(0);

$tp_id   = (string)$Login_user_IDvl;
$tp_type = (string)$Login_user_TYPEvl;
$q       = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) < 2) { echo json_encode([]); exit; }

$like = '%' . addcslashes($q, '%_\\') . '%';
$results = [];

// Shops
$stmt = $db_conn->prepare("
    SELECT id, name, mobile_number
    FROM shop
    WHERE onboard_userID = ? AND onboard_userTYPE = ? AND deleted_at IS NULL AND pending_review = 0
      AND (name LIKE ? OR mobile_number LIKE ?)
    ORDER BY name ASC LIMIT 8
");
$stmt->bind_param('ssss', $tp_id, $tp_type, $like, $like);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $results[] = [
        'category' => 'Shop',
        'title'    => $r['name'],
        'subtitle' => $r['mobile_number'],
        'url'      => 'shop-edit.php?prid=' . urlencode(base64_encode((string)$r['id'])),
    ];
}
$stmt->close();

// Customers
$stmt = $db_conn->prepare("
    SELECT id, name, mobile
    FROM customers
    WHERE user_id = ? AND (name LIKE ? OR mobile LIKE ?)
    ORDER BY name ASC LIMIT 8
");
$stmt->bind_param('sss', $tp_id, $like, $like);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $results[] = [
        'category' => 'Customer',
        'title'    => $r['name'],
        'subtitle' => $r['mobile'],
        'url'      => 'customer-edit.php?prid=' . urlencode(base64_encode((string)$r['id'])),
    ];
}
$stmt->close();

// Shop invoices — jumps straight into shop-manage-invoice.php's own ?q=
// search (already paginated/server-filtered there).
$stmt = $db_conn->prepare("
    SELECT ui.inv_number, ui.date, ui.total, s.name AS shop_name
    FROM user_invoice ui
    LEFT JOIN shop s ON s.temp_id = ui.to_user_id
    WHERE ui.from_user_id = ? AND ui.from_user_type = ? AND ui.to_user_type = 'shop'
      AND (ui.inv_number LIKE ? OR s.name LIKE ?)
    ORDER BY ui.date DESC LIMIT 8
");
$stmt->bind_param('ssss', $tp_id, $tp_type, $like, $like);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $results[] = [
        'category' => 'Shop Invoice',
        'title'    => $r['inv_number'] . ' — ' . ($r['shop_name'] ?? ''),
        'subtitle' => $r['date'] . '  ·  ₹' . number_format((float)$r['total'], 2),
        'url'      => 'shop-manage-invoice.php?q=' . urlencode($r['inv_number']),
    ];
}
$stmt->close();

// Customer invoices — "invoice" table (TP's own customer billing), jumps to
// customer-manage-invoice.php with ?gsearch= which that page reads to
// pre-fill its DataTable's own client-side search box (see the small script
// block added there) since that page has no server-side ?q= search of its
// own yet.
$stmt = $db_conn->prepare("
    SELECT inv.inv_number, inv.date, inv.total, c.name AS cust_name
    FROM invoice inv
    LEFT JOIN customers c ON c.id = inv.customer_id
    WHERE inv.user_id = ? AND inv.user_type = ?
      AND (inv.inv_number LIKE ? OR c.name LIKE ?)
    ORDER BY inv.date DESC LIMIT 8
");
$stmt->bind_param('ssss', $tp_id, $tp_type, $like, $like);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $results[] = [
        'category' => 'Customer Invoice',
        'title'    => $r['inv_number'] . ' — ' . ($r['cust_name'] ?? 'Walking Customer'),
        'subtitle' => $r['date'] . '  ·  ₹' . number_format((float)$r['total'], 2),
        'url'      => 'customer-manage-invoice.php?gsearch=' . urlencode($r['inv_number']),
    ];
}
$stmt->close();

// Purchase Orders (tp_purchase_orders) — this table has no text "order
// number" of its own (just a numeric id), so matching is by product name
// (via its items), status, or an exact numeric id. Jumps to
// manage-purchase-orders.php with the order's own date as the from/to
// range, since that page defaults to only the last 6 days and an older
// match would otherwise not be visible on arrival.
$qIdExact = ctype_digit($q) ? (int)$q : 0;
$stmt = $db_conn->prepare("
    SELECT DISTINCT o.id, o.order_date, o.status
    FROM tp_purchase_orders o
    LEFT JOIN tp_purchase_order_items i ON i.po_id = o.id
    LEFT JOIN products p ON p.id = i.product_id
    WHERE o.territory_partner_id = ?
      AND (p.productName LIKE ? OR o.status LIKE ? OR o.id = ?)
    ORDER BY o.order_date DESC LIMIT 8
");
$stmt->bind_param('issi', $tp_id, $like, $like, $qIdExact);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $results[] = [
        'category' => 'Purchase Order',
        'title'    => 'PO #' . $r['id'] . ' — ' . ucfirst($r['status']),
        'subtitle' => $r['order_date'],
        'url'      => 'manage-purchase-orders.php?frdate=' . urlencode($r['order_date']) . '&todate=' . urlencode($r['order_date']),
    ];
}
$stmt->close();

echo json_encode($results);

<?php
// AJAX backend for user-invoice-add.php's Superstockist branch — populates
// the product dropdown with each product's Available qty (at the chosen
// Company Profile + Warehouse) and its Superstockist rate, same shape
// add-tp-invoice.php's own get-tp-location-products.php/get-godown-products.php
// give the TP page. Unlike those, zero-stock products are NOT filtered out
// and qty is never capped against availability here — a draft Superstockist
// invoice is demand-first (2026-12-29 OT-style draft/confirm rework): the
// line is only ever a request Auto Transfer can later fulfill, real stock is
// only actually checked for real at Confirm time (user-invoice-submit.php).
include("checksession.php"); require_once("include/PermissionCheck.php"); requirePermission('ss');
require_once("include/GodownAccess.php");
header('Content-Type: application/json');
error_reporting(0);

$godownId    = (int) ($_GET['godown_id'] ?? 0);
$warehouseId = filter_var($_GET['warehouse_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
if (!$godownId || !is_godown_allowed($db_conn, $godownId)) { echo json_encode([]); exit; }

if ($warehouseId !== null) {
    $stmt = $db_conn->prepare("
        SELECT p.id AS product_id, p.productName, p.supersstock_price AS rate,
               COALESCE(s.closing_qty, 0) AS available_qty
        FROM products p
        LEFT JOIN stock s ON s.product_id = p.id AND s.user_type = 'company' AND s.user_id = ? AND s.warehouse_id = ?
        WHERE p.deleted_at IS NULL AND (p.temp_id NOT LIKE 'NKS-%' OR p.temp_id IS NULL)
        ORDER BY p.productName
    ");
    $godownIdStr = (string) $godownId;
    $stmt->bind_param("si", $godownIdStr, $warehouseId);
} else {
    $stmt = $db_conn->prepare("
        SELECT p.id AS product_id, p.productName, p.supersstock_price AS rate,
               COALESCE(SUM(s.closing_qty), 0) AS available_qty
        FROM products p
        LEFT JOIN stock s ON s.product_id = p.id AND s.user_type = 'company' AND s.user_id = ?
        WHERE p.deleted_at IS NULL AND (p.temp_id NOT LIKE 'NKS-%' OR p.temp_id IS NULL)
        GROUP BY p.id, p.productName, p.supersstock_price
        ORDER BY p.productName
    ");
    $godownIdStr = (string) $godownId;
    $stmt->bind_param("s", $godownIdStr);
}
$stmt->execute();
$products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

echo json_encode($products);

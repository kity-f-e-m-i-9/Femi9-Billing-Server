<?php
// Returns the suggested next invoice number for the shop picked on the
// Invoice - Shop "new invoice" form, continuing THAT shop's own last invoice
// number instead of the TP's numbering across all shops (shop-invoice-add.php
// can only compute the TP-wide suggestion at initial page render, since no
// shop is chosen yet at that point — the District->Shop cascade picks it
// afterward via JS). 2026-12-23, user-requested.
require_once __DIR__ . '/../shared/db-helpers.php';
include("checksession.php");
require_once __DIR__ . '/include/InvoiceNumberSuggest.php';
header('Content-Type: application/json');
error_reporting(0);

$shopTempId = trim($_GET['shop_id'] ?? '');
if ($shopTempId === '') {
    echo json_encode(['suggested' => '']);
    exit;
}

$suggested = tp_suggest_next_invoice_number($db_conn, $Login_user_TYPEvl, $Login_user_IDvl, 'user_invoice', 'from_user_type', 'from_user_id', 'CMPSHP', $shopTempId, 'to_user_id');
echo json_encode(['suggested' => $suggested]);

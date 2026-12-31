<?php
// AJAX drill-down for mis-report.php's Channel Breakdown table — lists the
// individual invoices behind one channel's row (clicked from the Invoices
// count), respecting the same date range / Product Type filter the parent
// report page is showing. Company scope only (the only scope Channel
// Breakdown itself renders for).
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('report');
include("config.php");
error_reporting(0);
header('Content-Type: application/json');

function cq($db, $sql, $types = '', $params = []) {
    if (!$types) {
        $r = $db->query($sql);
        return $r ?: null;
    }
    $s = $db->prepare($sql);
    if (!$s) return null;
    $s->bind_param($types, ...$params);
    $s->execute();
    $r = $s->get_result();
    $s->close();
    return $r;
}
function call_rows($db, $sql, $types = '', $params = []) {
    $r = cq($db, $sql, $types, $params);
    return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}

$channel = $_GET['channel'] ?? '';
$validChannels = ['company', 'shop', 'super_stockiest', 'stockiest', 'distributor', 'super_distributor', 'territory_partner', 'ot'];
if (!in_array($channel, $validChannels, true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid channel']);
    exit;
}

$from = isset($_GET['from']) && $_GET['from'] ? date('Y-m-d', strtotime($_GET['from'])) : date('Y-m-d', strtotime('-29 days'));
$to   = isset($_GET['to'])   && $_GET['to']   ? date('Y-m-d', strtotime($_GET['to']))   : date('Y-m-d');
$product_type = $_GET['product_type'] ?? 'all';
if (!in_array($product_type, ['all', 'napkin', 'diaper'], true)) $product_type = 'all';
$pt_filter = $product_type !== 'all';
$pt_lit = $product_type; // whitelisted above — safe to inline as a SQL literal

$rows = [];

if ($channel === 'company') {
    // Mirrors mis-report.php's $ch_a query (invoice / invoice_items, user_type='company').
    if ($pt_filter) {
        $res = call_rows($db_conn,
            "SELECT i.inv_id, i.inv_number, i.`date`, c.name cust_name, COALESCE(SUM(ii.subtotal),0) val
             FROM invoice_items ii JOIN invoice i ON i.inv_id = ii.inv_id JOIN products p ON p.id = ii.pr_id
             LEFT JOIN customers c ON c.id = i.customer_id
             WHERE i.user_type='company' AND i.sub_total>0 AND i.`date` BETWEEN ? AND ? AND p.category='{$pt_lit}'
             GROUP BY i.inv_id ORDER BY i.`date` DESC, i.inv_id DESC",
            'ss', [$from, $to]);
    } else {
        $res = call_rows($db_conn,
            "SELECT i.inv_id, i.inv_number, i.`date`, c.name cust_name, (i.total-i.courier_charges) val
             FROM invoice i LEFT JOIN customers c ON c.id = i.customer_id
             WHERE i.user_type='company' AND i.sub_total>0 AND i.`date` BETWEEN ? AND ?
             ORDER BY i.`date` DESC, i.inv_id DESC",
            'ss', [$from, $to]);
    }
    foreach ($res as $r) {
        $rows[] = [
            'name'       => $r['cust_name'] ?: '—',
            'date'       => $r['date'],
            'inv_number' => $r['inv_number'],
            'value'      => (float)$r['val'],
            'print_url'  => 'invoice-print?invoiceid=' . (int)$r['inv_id'],
        ];
    }
} elseif (in_array($channel, ['shop', 'super_stockiest', 'stockiest', 'distributor', 'super_distributor'], true)) {
    // Mirrors mis-report.php's $ch_b query (user_invoice, from_user_type='company').
    if ($pt_filter) {
        $res = call_rows($db_conn,
            "SELECT ui.inv_id, ui.inv_number, ui.`date`, ui.to_user_id, COALESCE(SUM(uii.subtotal),0) val
             FROM user_invoice_items uii JOIN user_invoice ui ON ui.inv_id = uii.inv_id JOIN products p ON p.id = uii.pr_id
             WHERE ui.from_user_type='company' AND ui.to_user_type=? AND ui.sub_total>0 AND ui.`date` BETWEEN ? AND ? AND p.category='{$pt_lit}'
             GROUP BY ui.inv_id ORDER BY ui.`date` DESC, ui.inv_id DESC",
            'sss', [$channel, $from, $to]);
    } else {
        $res = call_rows($db_conn,
            "SELECT ui.inv_id, ui.inv_number, ui.`date`, ui.to_user_id, (ui.total-ui.courier_charges) val
             FROM user_invoice ui
             WHERE ui.from_user_type='company' AND ui.to_user_type=? AND ui.sub_total>0 AND ui.`date` BETWEEN ? AND ?
             ORDER BY ui.`date` DESC, ui.inv_id DESC",
            'sss', [$channel, $from, $to]);
    }
    $custIds = array_values(array_unique(array_column($res, 'to_user_id')));
    $nameMap = [];
    if ($custIds) {
        $ph = implode(',', array_fill(0, count($custIds), '?'));
        $stmt = $db_conn->prepare("SELECT temp_id, name FROM `{$channel}` WHERE temp_id IN ($ph)");
        $stmt->bind_param(str_repeat('s', count($custIds)), ...$custIds);
        $stmt->execute();
        $r2 = $stmt->get_result();
        while ($row = $r2->fetch_assoc()) $nameMap[$row['temp_id']] = $row['name'];
        $stmt->close();
    }
    $printFile = $channel === 'shop' ? 'shop-user-invoice-print' : 'user-invoice-print';
    foreach ($res as $r) {
        $rows[] = [
            'name'       => $nameMap[$r['to_user_id']] ?? '—',
            'date'       => $r['date'],
            'inv_number' => $r['inv_number'],
            'value'      => (float)$r['val'],
            'print_url'  => $printFile . '?invoiceid=' . base64_encode($r['inv_id']),
        ];
    }
} elseif ($channel === 'territory_partner') {
    // Mirrors mis-report.php's $tpi_row query (tp_invoices, non-SS-sourced).
    $pt_cond = $pt_filter ? " AND tpi.product_type='{$pt_lit}'" : "";
    $res = call_rows($db_conn,
        "SELECT tpi.id, tpi.invoice_number, tpi.invoice_date, (tpi.total_amount-COALESCE(tpi.courier_charges,0)) val, tp.name tp_name
         FROM tp_invoices tpi JOIN territory_partners tp ON tp.id = tpi.territory_partner_id
         WHERE (tpi.created_by_user_type != 'super_stockiest') AND tpi.invoice_date BETWEEN ? AND ?{$pt_cond}
         ORDER BY tpi.invoice_date DESC, tpi.id DESC",
        'ss', [$from, $to]);
    foreach ($res as $r) {
        $rows[] = [
            'name'       => $r['tp_name'],
            'date'       => $r['invoice_date'],
            'inv_number' => $r['invoice_number'],
            'value'      => (float)$r['val'],
            'print_url'  => 'tp-invoice-print?id=' . base64_encode($r['id']),
        ];
    }
} elseif ($channel === 'ot') {
    // Mirrors mis-report.php's $ot_row query (ot_sales, grouped per tempid).
    if ($pt_filter) {
        $res = call_rows($db_conn,
            "SELECT os.tempid, MIN(os.`date`) dt, MAX(os.customer_name) cust_name, COALESCE(SUM(os.sub_total),0) val
             FROM ot_sales os JOIN products p ON p.id = os.prid
             WHERE os.`date` BETWEEN ? AND ? AND p.category='{$pt_lit}'
             GROUP BY os.tempid ORDER BY dt DESC",
            'ss', [$from, $to]);
    } else {
        $res = call_rows($db_conn,
            "SELECT os.tempid, MIN(os.`date`) dt, MAX(os.customer_name) cust_name, COALESCE(SUM(os.total),0) val
             FROM ot_sales os
             WHERE os.`date` BETWEEN ? AND ?
             GROUP BY os.tempid ORDER BY dt DESC",
            'ss', [$from, $to]);
    }
    $tempids = array_column($res, 'tempid');
    $invNumMap = [];
    if ($tempids) {
        $ph = implode(',', array_fill(0, count($tempids), '?'));
        $stmt = $db_conn->prepare("SELECT tempid, inv_number FROM ot_sales_invoice WHERE tempid IN ($ph)");
        $stmt->bind_param(str_repeat('s', count($tempids)), ...$tempids);
        $stmt->execute();
        $r2 = $stmt->get_result();
        while ($row = $r2->fetch_assoc()) $invNumMap[$row['tempid']] = $row['inv_number'];
        $stmt->close();
    }
    foreach ($res as $r) {
        $rows[] = [
            'name'       => $r['cust_name'] ?: '—',
            'date'       => $r['dt'],
            'inv_number' => $invNumMap[$r['tempid']] ?? '',
            'value'      => (float)$r['val'],
            'print_url'  => 'ot-sale-print?tempid=' . urlencode($r['tempid']),
        ];
    }
}

echo json_encode(['invoices' => $rows, 'count' => count($rows)]);

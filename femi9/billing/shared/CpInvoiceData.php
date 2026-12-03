<?php
require_once __DIR__ . '/DispatchSlipSettings.php';

/**
 * Loads everything render_cp_invoice_html() (CpInvoiceHtml.php) needs for
 * one CP invoice (which doubles as its delivery note). Mirrors the shape of
 * shared/TpInvoiceData.php but deliberately simpler — no GST computation,
 * since the CP invoice-cum-delivery-note is not a GST tax invoice (see
 * spec: "New print view").
 *
 * Returns null if the invoice id doesn't resolve to a real invoice.
 */

function load_cp_invoice_data(mysqli $db_conn, int $inv_id): ?array {
    $stmt = $db_conn->prepare("
        SELECT cpi.*,
               cp.name AS cp_name, cp.cp_id AS cp_code, cp.mobile AS cp_mobile, cp.gstin AS cp_gstin,
               cp.branch_line1, cp.branch_line2, cp.branch_city, cp.branch_district, cp.branch_state, cp.branch_country, cp.branch_pincode,
               gd.gname AS godown_name, gd.address_line1 AS godown_address_line1, gd.address_line2 AS godown_address_line2,
               gd.gstin AS godown_gstin, gd.state AS godown_state, gd.state_code AS godown_state_code,
               gd.contact AS godown_contact, gd.email AS godown_email
        FROM cp_invoices cpi
        JOIN channel_partners cp ON cp.id = cpi.channel_partner_id
        LEFT JOIN company_godown gd ON gd.id = cpi.source_godown_id
        WHERE cpi.id = ?
    ");
    $stmt->bind_param("i", $inv_id);
    $stmt->execute();
    $result_Invoice_Details = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$result_Invoice_Details) {
        return null;
    }

    $stmt2 = $db_conn->prepare("
        SELECT cpii.quantity, cpii.rate, cpii.amount, p.productName, p.hsn, p.packs_per_carton
        FROM cp_invoice_items cpii
        JOIN products p ON p.id = cpii.product_id
        WHERE cpii.cp_invoice_id = ?
        ORDER BY cpii.id ASC
    ");
    $stmt2->bind_param("i", $inv_id);
    $stmt2->execute();
    $result_Items = $stmt2->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt2->close();

    // Boxes column (2026-12-02, user request) — same cross-product box-
    // pooling math dispatchSlipComputeBoxes() already gives the TP Dispatch
    // Slip, so a CP invoice's own Box count always agrees with it.
    $po_items_for_boxes = array_map(fn($r) => [
        'qty' => (int)$r['quantity'],
        'packs_per_carton' => $r['packs_per_carton'],
        'productName' => $r['productName'],
    ], $result_Items);
    $cp_box_totals = dispatchSlipComputeBoxes($db_conn, $po_items_for_boxes);
    foreach ($result_Items as $i => &$row) {
        $row['box_display'] = $po_items_for_boxes[$i]['box_display'] ?? '';
    }
    unset($row);

    global $business_name;

    return [
        'result_Invoice_Details' => $result_Invoice_Details,
        'result_Items'           => $result_Items,
        'business_name'          => $business_name ?? '',
        'cp_box_totals'          => $cp_box_totals,
    ];
}

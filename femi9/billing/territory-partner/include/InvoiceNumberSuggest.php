<?php
// Suggests the next invoice number for a TP's new shop/customer invoice —
// one more than the HIGHEST invoice number they've actually used so far
// (not simply their most-recently-created row — those can differ whenever
// invoices weren't created in strict numeric order, e.g. C0028/C0029/C0030
// inserted out of sequence, which made an earlier "last row by id" approach
// suggest an already-used number). Only a starting suggestion: the field
// stays a free-text input the TP can still edit, and the existing
// duplicate-check (loadInvoiceNumberUSER.php / load_InvoiceNumber_customer.php)
// still runs on it either way. Confirmed 2026-09-23.
//
// $table/$typeCol/$idCol let this serve both TP invoice tables, which use
// different column names for the same "who issued this" concept:
// user_invoice (shop/B2B invoices) uses from_user_type/from_user_id, while
// invoice (direct customer invoices) uses user_type/user_id.
//
// $idPrefixMarker excludes rows whose inv_number is really a leftover
// internal inv_id (never a TP-typed number) — some historical rows never
// got a real invoice number typed in and defaulted to storing inv_id itself
// (shape: 10 random digits + "CMPSHP"/"CMPCUST" + a date/time string), which
// carries a huge trailing numeric run that would otherwise hijack the "true
// max" as if it were a real, enormous invoice number. Confirmed 2026-09-23
// (shop-invoice-add.php's own $invidprefix, e.g. "CMPSHP").
// $toId (with $toIdCol, default 'to_user_id') optionally narrows the scan to
// invoices raised for one specific shop/customer, so the suggestion
// continues that shop's own numbering instead of the TP's numbering across
// all shops. Omit it (null) to keep the original TP-wide behavior.
function tp_suggest_next_invoice_number(mysqli $db_conn, string $fromType, string $fromId, string $table = 'user_invoice', string $typeCol = 'from_user_type', string $idCol = 'from_user_id', ?string $idPrefixMarker = null, ?string $toId = null, string $toIdCol = 'to_user_id'): string {
    // Bounded to the most recent 500 — plenty to find the true max for any
    // real TP's numbering pattern without scanning their entire history.
    if ($toId !== null) {
        $stmt = $db_conn->prepare(
            "SELECT inv_number FROM `$table` WHERE `$typeCol` = ? AND `$idCol` = ? AND `$toIdCol` = ? ORDER BY id DESC LIMIT 500"
        );
        $stmt->bind_param('sss', $fromType, $fromId, $toId);
    } else {
        $stmt = $db_conn->prepare(
            "SELECT inv_number FROM `$table` WHERE `$typeCol` = ? AND `$idCol` = ? ORDER BY id DESC LIMIT 500"
        );
        $stmt->bind_param('ss', $fromType, $fromId);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (empty($rows)) { return ''; }

    $bestPrefix = null;
    $bestWidth  = 0;
    $bestValue  = -1;
    foreach ($rows as $row) {
        $invNum = (string)($row['inv_number'] ?? '');
        if ($idPrefixMarker !== null && stripos($invNum, $idPrefixMarker) !== false) { continue; }
        // Needs a trailing numeric run to compare — a one-off number with no
        // such pattern (e.g. a payment-gateway reference string) is skipped
        // rather than corrupting the comparison.
        if (!preg_match('/^(.*?)(\d+)$/', $invNum, $m)) { continue; }
        $value = (int)$m[2];
        if ($value > $bestValue) {
            $bestValue  = $value;
            $bestPrefix = $m[1];
            $bestWidth  = strlen($m[2]);
        }
    }

    if ($bestPrefix === null) { return ''; }

    // The real uniqueness constraint (loadInvoiceNumberUSER.php) is
    // inv_number + from_user_type + from_user_id — TP-wide across every
    // shop, not per shop. A per-shop $toId scope only picks which pattern
    // to continue; some TPs actually run ONE continuous series across all
    // their shops (e.g. "R/26-27/NNN"), so "this shop's own last number + 1"
    // can already belong to a different shop's invoice raised in between.
    // Keep bumping past any value that's already taken, instead of handing
    // back a number the live duplicate-check would immediately reject.
    // 2026-12-28, user-reported ("Warning! Invoice Number already exists"
    // on a freshly auto-suggested number).
    $existsStmt = $db_conn->prepare("SELECT 1 FROM `$table` WHERE `$typeCol` = ? AND `$idCol` = ? AND inv_number = ? LIMIT 1");
    $value = $bestValue;
    $candidate = '';
    for ($attempt = 0; $attempt < 10000; $attempt++) {
        $value++;
        $candidate = $bestPrefix . str_pad((string)$value, $bestWidth, '0', STR_PAD_LEFT);
        $existsStmt->bind_param('sss', $fromType, $fromId, $candidate);
        $existsStmt->execute();
        $taken = (bool)$existsStmt->get_result()->fetch_assoc();
        if (!$taken) { break; }
    }
    $existsStmt->close();

    return $candidate;
}
